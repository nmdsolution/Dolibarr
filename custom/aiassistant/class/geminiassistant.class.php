<?php
/**
 * \file       custom/aiassistant/class/geminiassistant.class.php
 * \ingroup    aiassistant
 * \brief      Agent Gemini (function calling) qui interroge la base Dolibarr en lecture seule
 */

/**
 * Assistant IA : envoie la question à Gemini, exécute les outils demandés (liste des tables,
 * structure d'une table, requête SELECT) puis renvoie la réponse finale.
 */
class GeminiAssistant
{
	/** @var DoliDB */
	private $db;

	/** @var string Dernière erreur */
	public $error = '';

	/** @var string Type MIME du dernier audio généré */
	public $audioMime = 'audio/wav';

	/** @var array Requêtes SQL exécutées pendant la dernière question */
	public $queries = array();

	const MAX_STEPS = 8;
	const FALLBACK_MODEL = 'gemini-3.5-flash';
	const MAX_RESULT_CHARS = 30000;

	/** Colonnes jamais renvoyées à l'IA, quelle que soit la requête */
	private static $hiddenColumns = array('pass', 'pass_crypted', 'pass_temp', 'api_key', 'smtp_password', 'password', 'openid', 'token', 'secret');

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Pose une question à l'assistant.
	 *
	 * @param string $question Question de l'utilisateur
	 * @param array  $history  Tours précédents : array(array('role'=>'user|model','text'=>'...'))
	 * @return string|false    Réponse, ou false (voir $this->error)
	 */
	public function ask($question, array $history = array())
	{
		global $conf;

		if ($this->provider() === 'openai') {
			return $this->askOpenAI($question, $history);
		}
		$apikey = getDolGlobalString('AIASSISTANT_GEMINI_API_KEY');
		if ($apikey === '') {
			$this->error = 'NoKey';
			return false;
		}
		$model = preg_replace('/[^A-Za-z0-9._-]/', '', getDolGlobalString('AIASSISTANT_GEMINI_MODEL', 'gemini-2.5-flash'));
		$this->queries = array();

		$contents = array();
		foreach (array_slice($history, -12) as $turn) {
			$text = isset($turn['text']) ? trim((string) $turn['text']) : '';
			if ($text === '') {
				continue;
			}
			$contents[] = array('role' => (isset($turn['role']) && $turn['role'] === 'model') ? 'model' : 'user', 'parts' => array(array('text' => mb_substr($text, 0, 4000))));
		}
		$contents[] = array('role' => 'user', 'parts' => array(array('text' => $question)));

		for ($step = 0; $step < self::MAX_STEPS; $step++) {
			$resp = $this->callGemini($apikey, $model, $contents);
			if ($resp === false) {
				return false;
			}
			$content = isset($resp['candidates'][0]['content']) ? $resp['candidates'][0]['content'] : null;
			if (!$content || empty($content['parts'])) {
				$this->error = 'Réponse vide de Gemini'.(isset($resp['candidates'][0]['finishReason']) ? ' ('.$resp['candidates'][0]['finishReason'].')' : '');
				return false;
			}

			$calls = array();
			$text = '';
			foreach ($content['parts'] as $part) {
				if (isset($part['functionCall'])) {
					$calls[] = $part['functionCall'];
				} elseif (isset($part['text']) && empty($part['thought'])) {
					$text .= $part['text'];
				}
			}
			if (empty($calls)) {
				return trim($text) !== '' ? trim($text) : 'Je n\'ai pas pu formuler de réponse.';
			}

			// Le contenu du modèle est renvoyé tel quel (signatures de réflexion incluses)
			$contents[] = $content;
			$responses = array();
			foreach ($calls as $call) {
				$args = isset($call['args']) && is_array($call['args']) ? $call['args'] : array();
				$responses[] = array('functionResponse' => array(
					'name' => $call['name'],
					'response' => array('result' => $this->runTool($call['name'], $args)),
				));
			}
			$contents[] = array('role' => 'user', 'parts' => $responses);
		}

		$this->error = 'Trop d\'étapes sans réponse finale : reformulez la question plus précisément.';
		return false;
	}

	/**
	 * Synthèse vocale Gemini : renvoie un fichier WAV (mono, 16 bits, 24 kHz) encodé en base64.
	 *
	 * @param string $text Texte à lire
	 * @return string|false
	 */
	public function speech($text)
	{
		$this->audioMime = 'audio/wav';
		if ($this->provider() === 'openai') {
			return $this->speechOpenAI($text);
		}
		$apikey = getDolGlobalString('AIASSISTANT_GEMINI_API_KEY');
		if ($apikey === '') {
			$this->error = 'NoKey';
			return false;
		}
		$text = trim(preg_replace('/\s+/u', ' ', $text));
		if (mb_strlen($text) > 1200) {
			$cut = mb_substr($text, 0, 1200);
			$pos = max((int) mb_strrpos($cut, '. '), (int) mb_strrpos($cut, ' '));
			$text = ($pos > 600 ? mb_substr($cut, 0, $pos + 1) : $cut);
		}
		if ($text === '') {
			$this->error = 'Texte vide';
			return false;
		}
		$model = preg_replace('/[^A-Za-z0-9._-]/', '', getDolGlobalString('AIASSISTANT_TTS_MODEL', 'gemini-2.5-flash-preview-tts'));
		$voice = preg_replace('/[^A-Za-z]/', '', getDolGlobalString('AIASSISTANT_TTS_VOICE', 'Kore'));
		$cfg = array(
			'responseModalities' => array('AUDIO'),
			'speechConfig' => array('voiceConfig' => array('prebuiltVoiceConfig' => array('voiceName' => $voice))),
		);
		$resp = $this->callGemini($apikey, $model, array(array('role' => 'user', 'parts' => array(array('text' => $text)))), false, $cfg);
		if ($resp === false) {
			return false;
		}
		$b64 = isset($resp['candidates'][0]['content']['parts'][0]['inlineData']['data']) ? $resp['candidates'][0]['content']['parts'][0]['inlineData']['data'] : '';
		$pcm = base64_decode($b64, true);
		if ($pcm === false || $pcm === '') {
			$this->error = "Gemini n'a pas renvoyé d'audio";
			return false;
		}
		$len = strlen($pcm);
		$wav = 'RIFF'.pack('V', 36 + $len).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16).'data'.pack('V', $len).$pcm;
		return base64_encode($wav);
	}

	/**
	 * Fournisseur d'IA actif : 'gemini' (Google) ou 'openai' (ChatGPT).
	 *
	 * @return string
	 */
	public function provider()
	{
		return getDolGlobalString('AIASSISTANT_PROVIDER', 'gemini') === 'openai' ? 'openai' : 'gemini';
	}

	/**
	 * La clé API du fournisseur actif est-elle renseignée ?
	 *
	 * @return bool
	 */
	public function hasKey()
	{
		return getDolGlobalString($this->provider() === 'openai' ? 'AIASSISTANT_OPENAI_API_KEY' : 'AIASSISTANT_GEMINI_API_KEY') !== '';
	}

	/**
	 * POST JSON générique (SSL toujours vérifié). Réessaie sur 429/500/502/503.
	 *
	 * @param string $url     URL
	 * @param array  $headers En-têtes HTTP
	 * @param array  $body    Corps JSON
	 * @return array array(code, raw, curl_error)
	 */
	protected function postJson($url, array $headers, array $body)
	{
		$payload = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
		for ($try = 1; $try <= 3; $try++) {
			$ch = curl_init($url);
			curl_setopt_array($ch, array(
				CURLOPT_POST => true,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT => 90,
				CURLOPT_CONNECTTIMEOUT => 15,
				CURLOPT_HTTPHEADER => array_merge(array('Content-Type: application/json'), $headers),
				CURLOPT_POSTFIELDS => $payload,
			));
			if (!ini_get('curl.cainfo') && !ini_get('openssl.cafile') && is_readable(dirname(__DIR__).'/ssl/cacert.pem')) {
				curl_setopt($ch, CURLOPT_CAINFO, dirname(__DIR__).'/ssl/cacert.pem');
			}
			$raw = curl_exec($ch);
			$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
			$err = curl_error($ch);
			curl_close($ch);
			if ($raw !== false && in_array($code, array(429, 500, 502, 503), true) && $try < 3) {
				sleep($try * 3);
				continue;
			}
			break;
		}
		return array($code, $raw, $err);
	}

	/**
	 * Appel à l'API OpenAI Chat Completions.
	 *
	 * @param string $apikey Clé API
	 * @param array  $body   Corps de la requête
	 * @return array|false
	 */
	private function callOpenAI($apikey, array $body)
	{
		list($code, $raw, $curlerr) = $this->postJson('https://api.openai.com/v1/chat/completions', array('Authorization: Bearer '.$apikey), $body);
		if ($raw === false) {
			$this->error = 'Connexion à OpenAI impossible : '.$curlerr;
			return false;
		}
		$data = json_decode($raw, true);
		if ($code !== 200 || !is_array($data)) {
			$msg = is_array($data) && isset($data['error']['message']) ? $data['error']['message'] : mb_substr($raw, 0, 300);
			if ($code === 401) {
				$msg = 'Clé API OpenAI refusée : '.$msg;
			} elseif ($code === 429) {
				$msg = 'Limite ou crédit OpenAI atteint (vérifiez le solde sur platform.openai.com) : '.$msg;
			}
			$this->error = 'OpenAI ('.$code.') : '.$msg;
			return false;
		}
		return $data;
	}

	/**
	 * Déclarations d'outils au format OpenAI (types JSON Schema en minuscules).
	 *
	 * @return array
	 */
	private function openaiTools()
	{
		$lower = function ($node) use (&$lower) {
			if (!is_array($node)) {
				return $node;
			}
			$out = array();
			foreach ($node as $k => $v) {
				$out[$k] = ($k === 'type' && is_string($v)) ? strtolower($v) : $lower($v);
			}
			return $out;
		};
		$tools = array();
		foreach ($this->toolDeclarations() as $decl) {
			$tools[] = array('type' => 'function', 'function' => $lower($decl));
		}
		return $tools;
	}

	/**
	 * Question à l'assistant via OpenAI (function calling).
	 *
	 * @param string $question Question
	 * @param array  $history  Tours précédents
	 * @return string|false
	 */
	private function askOpenAI($question, array $history)
	{
		$apikey = getDolGlobalString('AIASSISTANT_OPENAI_API_KEY');
		if ($apikey === '') {
			$this->error = 'NoKey';
			return false;
		}
		$model = preg_replace('/[^A-Za-z0-9._:-]/', '', getDolGlobalString('AIASSISTANT_OPENAI_MODEL', 'gpt-4o-mini'));
		$this->queries = array();

		$messages = array(array('role' => 'system', 'content' => $this->systemPrompt()));
		foreach (array_slice($history, -12) as $turn) {
			$text = isset($turn['text']) ? trim((string) $turn['text']) : '';
			if ($text !== '') {
				$messages[] = array('role' => (isset($turn['role']) && $turn['role'] === 'model') ? 'assistant' : 'user', 'content' => mb_substr($text, 0, 4000));
			}
		}
		$messages[] = array('role' => 'user', 'content' => $question);
		$tools = $this->openaiTools();

		for ($step = 0; $step < self::MAX_STEPS; $step++) {
			$resp = $this->callOpenAI($apikey, array('model' => $model, 'messages' => $messages, 'tools' => $tools));
			if ($resp === false) {
				return false;
			}
			$msg = isset($resp['choices'][0]['message']) ? $resp['choices'][0]['message'] : null;
			if (!$msg) {
				$this->error = 'Réponse vide d\'OpenAI';
				return false;
			}
			if (empty($msg['tool_calls'])) {
				$text = isset($msg['content']) ? trim((string) $msg['content']) : '';
				return $text !== '' ? $text : 'Je n\'ai pas pu formuler de réponse.';
			}
			$messages[] = $msg;
			foreach ($msg['tool_calls'] as $tc) {
				$args = json_decode(isset($tc['function']['arguments']) ? $tc['function']['arguments'] : '{}', true);
				$result = $this->runTool(isset($tc['function']['name']) ? $tc['function']['name'] : '', is_array($args) ? $args : array());
				$messages[] = array(
					'role' => 'tool',
					'tool_call_id' => $tc['id'],
					'content' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
				);
			}
		}
		$this->error = 'Trop d\'étapes sans réponse finale : reformulez la question plus précisément.';
		return false;
	}

	/**
	 * Synthèse vocale OpenAI : renvoie un MP3 en base64.
	 *
	 * @param string $text Texte à lire
	 * @return string|false
	 */
	private function speechOpenAI($text)
	{
		$apikey = getDolGlobalString('AIASSISTANT_OPENAI_API_KEY');
		if ($apikey === '') {
			$this->error = 'NoKey';
			return false;
		}
		$text = $this->shortenForSpeech($text);
		if ($text === '') {
			$this->error = 'Texte vide';
			return false;
		}
		$model = preg_replace('/[^A-Za-z0-9._-]/', '', getDolGlobalString('AIASSISTANT_OPENAI_TTS_MODEL', 'gpt-4o-mini-tts'));
		$voice = preg_replace('/[^A-Za-z]/', '', getDolGlobalString('AIASSISTANT_OPENAI_TTS_VOICE', 'nova'));
		list($code, $raw, $curlerr) = $this->postJson('https://api.openai.com/v1/audio/speech', array('Authorization: Bearer '.$apikey), array(
			'model' => $model, 'input' => $text, 'voice' => $voice, 'response_format' => 'mp3',
		));
		if ($raw === false) {
			$this->error = 'Connexion à OpenAI impossible : '.$curlerr;
			return false;
		}
		if ($code !== 200) {
			$data = json_decode($raw, true);
			$this->error = 'OpenAI voix ('.$code.') : '.(is_array($data) && isset($data['error']['message']) ? $data['error']['message'] : mb_substr($raw, 0, 200));
			return false;
		}
		$this->audioMime = 'audio/mpeg';
		return base64_encode($raw);
	}

	/**
	 * Raccourcit un texte à lire (max ~1200 caractères, coupé à une fin de phrase).
	 *
	 * @param string $text Texte
	 * @return string
	 */
	private function shortenForSpeech($text)
	{
		$text = trim(preg_replace('/\s+/u', ' ', $text));
		if (mb_strlen($text) > 1200) {
			$cut = mb_substr($text, 0, 1200);
			$pos = max((int) mb_strrpos($cut, '. '), (int) mb_strrpos($cut, ' '));
			$text = ($pos > 600 ? mb_substr($cut, 0, $pos + 1) : $cut);
		}
		return $text;
	}

	/**
	 * Teste la connexion avec une requête minimale.
	 *
	 * @return bool
	 */
	public function testConnection()
	{
		if ($this->provider() === 'openai') {
			$apikey = getDolGlobalString('AIASSISTANT_OPENAI_API_KEY');
			if ($apikey === '') {
				$this->error = 'NoKey';
				return false;
			}
			$model = preg_replace('/[^A-Za-z0-9._:-]/', '', getDolGlobalString('AIASSISTANT_OPENAI_MODEL', 'gpt-4o-mini'));
			return $this->callOpenAI($apikey, array('model' => $model, 'messages' => array(array('role' => 'user', 'content' => 'Réponds uniquement : OK')))) !== false;
		}
		$apikey = getDolGlobalString('AIASSISTANT_GEMINI_API_KEY');
		if ($apikey === '') {
			$this->error = 'NoKey';
			return false;
		}
		$model = preg_replace('/[^A-Za-z0-9._-]/', '', getDolGlobalString('AIASSISTANT_GEMINI_MODEL', 'gemini-2.5-flash'));
		$resp = $this->callGemini($apikey, $model, array(array('role' => 'user', 'parts' => array(array('text' => 'Réponds uniquement : OK')))), false);
		return $resp !== false;
	}

	/**
	 * Appel HTTP à l'API Gemini.
	 *
	 * @param string $apikey   Clé API
	 * @param string $model    Modèle
	 * @param array  $contents Conversation
	 * @param bool   $withTools Déclarer les outils SQL
	 * @return array|false
	 */
	private function callGemini($apikey, $model, array $contents, $withTools = true, $genConfig = null)
	{
		$body = array(
			'contents' => $contents,
			'generationConfig' => $genConfig !== null ? $genConfig : array('temperature' => 0.2),
		);
		if ($withTools) {
			$body['system_instruction'] = array('parts' => array(array('text' => $this->systemPrompt())));
			$body['tools'] = array(array('function_declarations' => $this->toolDeclarations()));
		}

		$url = 'https://generativelanguage.googleapis.com/v1beta/models/'.$model.':generateContent';
		$payload = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
		// Jusqu'à 3 essais : l'offre gratuite renvoie parfois 503 (forte demande) ou 429 (quota par minute)
		for ($try = 1; $try <= 3; $try++) {
			$ch = curl_init($url);
			curl_setopt_array($ch, array(
				CURLOPT_POST => true,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT => 90,
				CURLOPT_CONNECTTIMEOUT => 15,
				CURLOPT_HTTPHEADER => array('Content-Type: application/json', 'x-goog-api-key: '.$apikey),
				CURLOPT_POSTFIELDS => $payload,
			));
			// Vérification SSL toujours active ; certificats Mozilla du module si PHP n'en configure pas
			if (!ini_get('curl.cainfo') && !ini_get('openssl.cafile') && is_readable(dirname(__DIR__).'/ssl/cacert.pem')) {
				curl_setopt($ch, CURLOPT_CAINFO, dirname(__DIR__).'/ssl/cacert.pem');
			}
			$raw = curl_exec($ch);
			$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
			$curlerr = curl_error($ch);
			curl_close($ch);
			if ($raw !== false && ($code === 503 || $code === 429) && $try < 3) {
				sleep($try * 3);
				continue;
			}
			break;
		}

		// Modèle principal saturé : bascule une fois sur le modèle de secours
		if ($code === 503 && $genConfig === null && $model !== self::FALLBACK_MODEL) {
			return $this->callGemini($apikey, self::FALLBACK_MODEL, $contents, $withTools);
		}

		if ($raw === false) {
			$this->error = 'Connexion à Gemini impossible : '.$curlerr;
			return false;
		}
		$data = json_decode($raw, true);
		if ($code !== 200 || !is_array($data)) {
			$msg = is_array($data) && isset($data['error']['message']) ? $data['error']['message'] : mb_substr($raw, 0, 300);
			if ($code === 429) {
				$msg = 'Limite de l\'offre gratuite atteinte (trop de requêtes). Réessayez dans une minute. '.$msg;
			} elseif ($code === 400 && stripos($msg, 'API key') !== false || $code === 403) {
				$msg = 'Clé API refusée par Google : '.$msg;
			}
			$this->error = 'Gemini ('.$code.') : '.$msg;
			return false;
		}
		return $data;
	}

	/**
	 * Consignes données à l'IA.
	 *
	 * @return string
	 */
	private function systemPrompt()
	{
		global $mysoc;
		$prefix = MAIN_DB_PREFIX;
		$companyname = (is_object($mysoc) && !empty($mysoc->name)) ? $mysoc->name : 'Lekolos';
		return "Tu es l'assistant du logiciel de gestion Dolibarr de l'entreprise ".$companyname." (ERP/CRM : tiers, devis, commandes, factures, paiements, projets, stocks, fournisseurs, banque). "
			."Tu réponds en français, de façon claire et concise, avec des chiffres réels tirés de la base de données.\n\n"
			."RÈGLES :\n"
			."- Pour toute question sur des données, utilise TOUJOURS les outils (list_tables, describe_table, run_sql). N'invente jamais un chiffre, un nom ou une référence. Si les données n'existent pas, dis-le.\n"
			."- Avant d'écrire une requête sur une table que tu ne connais pas avec certitude, appelle describe_table pour vérifier les colonnes.\n"
			."- Tu es en LECTURE SEULE : uniquement des SELECT. Tu ne peux ni créer, ni modifier, ni supprimer. Si on te le demande, explique comment le faire dans le logiciel.\n"
			."- Préfixe des tables : {$prefix} (ex. {$prefix}societe). Une seule requête SELECT par appel, sans point-virgule ni commentaire.\n"
			."- Les montants sont dans la devise de l'entreprise. Formate-les lisiblement (séparateur de milliers). Utilise des tableaux Markdown pour les listes de plus de 3 lignes.\n"
			."- Si le résultat est tronqué, précise-le et propose d'affiner.\n"
			."- Pour une question sur l'utilisation du logiciel (où cliquer, comment faire), réponds avec tes connaissances de Dolibarr et des menus en français.\n\n"
			."AIDE-MÉMOIRE DU SCHÉMA DOLIBARR :\n"
			."- {$prefix}societe (tiers : nom, client, fournisseur, town) ; {$prefix}projet (projets : ref, title, fk_soc, fk_statut 0=brouillon 1=ouvert 2=clos, budget_amount, opp_amount) ; {$prefix}projet_task (tâches) ; {$prefix}product ; {$prefix}product_stock (stock par entrepôt) ; {$prefix}entrepot.\n"
			."- {$prefix}facture = factures CLIENTS (ref, fk_soc, fk_projet, datef, date_lim_reglement, total_ht, total_tva, total_ttc, fk_statut 0=brouillon 1=validée 2=payée 3=abandonnée, paye 0/1, type 0=standard 2=avoir). {$prefix}facturedet = lignes. Paiements clients : {$prefix}paiement et {$prefix}paiement_facture (fk_facture, amount). Reste à payer d'une facture = total_ttc - somme des paiement_facture.amount (hors brouillons et abandonnées).\n"
			."- {$prefix}facture_fourn = factures FOURNISSEURS (même logique, paiements : {$prefix}paiementfourn et {$prefix}paiementfourn_facturefourn).\n"
			."- {$prefix}propal = devis/proformas clients (fk_statut 0=brouillon 1=validé 2=signé 3=refusé 4=facturé) ; {$prefix}commande = commandes clients ; {$prefix}commande_fournisseur = commandes fournisseurs ; {$prefix}expedition ; {$prefix}reception.\n"
			."- Banque : {$prefix}bank_account, {$prefix}bank (écritures). Utilisateurs : {$prefix}user (login, lastname, firstname).\n"
			."- Module projectanalytic : {$prefix}projectanalytic_expense et {$prefix}projectanalytic_expense_det (dépenses analytiques par projet, lignes de détail).\n"
			."- Dates au format SQL ; date du jour : ".dol_print_date(dol_now(), '%Y-%m-%d')." (utilise CURDATE() dans les requêtes).";
	}

	/**
	 * Déclaration des outils pour Gemini.
	 *
	 * @return array
	 */
	private function toolDeclarations()
	{
		return array(
			array(
				'name' => 'list_tables',
				'description' => 'Liste les tables de la base Dolibarr. Optionnel : filtre sur un mot-clé du nom (ex. "facture").',
				'parameters' => array('type' => 'OBJECT', 'properties' => array(
					'keyword' => array('type' => 'STRING', 'description' => 'Mot-clé à chercher dans le nom des tables'),
				)),
			),
			array(
				'name' => 'describe_table',
				'description' => 'Donne les colonnes (nom, type, commentaire) d\'une table.',
				'parameters' => array('type' => 'OBJECT', 'properties' => array(
					'table' => array('type' => 'STRING', 'description' => 'Nom complet de la table avec préfixe, ex. '.MAIN_DB_PREFIX.'facture'),
				), 'required' => array('table')),
			),
			array(
				'name' => 'run_sql',
				'description' => 'Exécute UNE requête SELECT en lecture seule et renvoie les lignes (max '.$this->maxRows().').',
				'parameters' => array('type' => 'OBJECT', 'properties' => array(
					'query' => array('type' => 'STRING', 'description' => 'Requête SELECT MySQL, sans point-virgule ni commentaire'),
				), 'required' => array('query')),
			),
		);
	}

	/**
	 * @return int
	 */
	private function maxRows()
	{
		return max(10, min(1000, (int) getDolGlobalString('AIASSISTANT_MAX_ROWS', '200')));
	}

	/**
	 * Exécute un outil demandé par l'IA.
	 *
	 * @param string $name Nom de l'outil
	 * @param array  $args Arguments
	 * @return array|string
	 */
	private function runTool($name, array $args)
	{
		switch ($name) {
			case 'list_tables':
				return $this->toolListTables(isset($args['keyword']) ? (string) $args['keyword'] : '');
			case 'describe_table':
				return $this->toolDescribeTable(isset($args['table']) ? (string) $args['table'] : '');
			case 'run_sql':
				return $this->toolRunSql(isset($args['query']) ? (string) $args['query'] : '');
		}
		return array('error' => 'Outil inconnu : '.$name);
	}

	/**
	 * @param string $keyword Filtre
	 * @return array
	 */
	private function toolListTables($keyword)
	{
		$keyword = preg_replace('/[^A-Za-z0-9_]/', '', $keyword);
		$res = $this->db->query("SHOW TABLES");
		if (!$res) {
			return array('error' => $this->db->lasterror());
		}
		$tables = array();
		while ($row = $this->db->fetch_row($res)) {
			$t = $row[0];
			if (strpos($t, MAIN_DB_PREFIX) !== 0 || $this->isHiddenTable($t)) {
				continue;
			}
			if ($keyword !== '' && stripos($t, $keyword) === false) {
				continue;
			}
			$tables[] = $t;
		}
		return array('count' => count($tables), 'tables' => array_slice($tables, 0, 400));
	}

	/**
	 * @param string $table Table
	 * @return array
	 */
	private function toolDescribeTable($table)
	{
		if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || strpos($table, MAIN_DB_PREFIX) !== 0 || $this->isHiddenTable($table)) {
			return array('error' => 'Table non autorisée ou nom invalide.');
		}
		$res = $this->db->query("SHOW FULL COLUMNS FROM `".$table."`");
		if (!$res) {
			return array('error' => 'Table introuvable.');
		}
		$cols = array();
		while ($c = $this->db->fetch_object($res)) {
			if (in_array(strtolower($c->Field), self::$hiddenColumns, true)) {
				continue;
			}
			$cols[] = trim($c->Field.' '.$c->Type.($c->Key ? ' ['.$c->Key.']' : '').($c->Comment ? ' -- '.$c->Comment : ''));
		}
		return array('table' => $table, 'columns' => $cols);
	}

	/**
	 * Tables sensibles jamais accessibles.
	 *
	 * @param string $table Nom de table
	 * @return bool
	 */
	private function isHiddenTable($table)
	{
		$short = strtolower(substr($table, strlen(MAIN_DB_PREFIX)));
		return in_array($short, array('const', 'oauth_token', 'oauth_state', 'user_alert', 'blockedlog', 'blockedlog_authority'), true);
	}

	/**
	 * Valide qu'une requête est un SELECT simple et sans danger.
	 *
	 * @param string $sql Requête
	 * @return string|true  Message d'erreur, ou true si valide
	 */
	public function validateSql($sql)
	{
		$q = trim($sql);
		$q = rtrim($q, "; \t\r\n");
		if ($q === '') {
			return 'Requête vide.';
		}
		if (strpos($q, ';') !== false) {
			return 'Une seule requête, sans point-virgule.';
		}
		if (preg_match('#/\*|\*/|--|\#|:=|`\s*`#', $q)) {
			return 'Les commentaires et affectations sont interdits.';
		}
		if (!preg_match('/^\s*(SELECT|WITH)\b/i', $q)) {
			return 'Seules les requêtes SELECT sont autorisées.';
		}
		$forbidden = '/\b(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|CREATE|GRANT|REVOKE|CALL|EXECUTE|HANDLER|LOAD|LOCK|UNLOCK|RENAME|INTO|OUTFILE|DUMPFILE|LOAD_FILE|SLEEP|BENCHMARK|GET_LOCK|RELEASE_LOCK|INFORMATION_SCHEMA|PERFORMANCE_SCHEMA|MYSQL|SYS|UNION\s+ALL\s+SELECT\s+NULL)\b/i';
		if (preg_match($forbidden, $q, $m)) {
			return 'Mot-clé interdit : '.strtoupper($m[1]);
		}
		if (preg_match('/\bREPLACE\s+INTO\b|\bFOR\s+UPDATE\b|\bLOCK\s+IN\s+SHARE\b/i', $q)) {
			return 'Requête non autorisée.';
		}
		if (preg_match('/\b'.preg_quote(MAIN_DB_PREFIX, '/').'(const|oauth_token|oauth_state|user_alert|blockedlog\w*)\b/i', $q)) {
			return 'Table non accessible.';
		}
		return true;
	}

	/**
	 * @param string $sql Requête SELECT
	 * @return array
	 */
	private function toolRunSql($sql)
	{
		$check = $this->validateSql($sql);
		if ($check !== true) {
			return array('error' => $check);
		}
		$q = rtrim(trim($sql), "; \t\r\n");
		$max = $this->maxRows();
		if (!preg_match('/\bLIMIT\s+\d+/i', $q)) {
			$q .= ' LIMIT '.($max + 1);
		}
		$this->queries[] = $q;

		// Transaction en lecture seule : MySQL refuse toute écriture même si la requête en tentait une
		$this->db->query("SET SESSION max_execution_time=15000");
		$this->db->query("START TRANSACTION READ ONLY");
		$res = $this->db->query($q);
		$err = $res ? '' : $this->db->lasterror();
		$rows = array();
		$truncated = false;
		if ($res) {
			while ($obj = $this->db->fetch_array($res)) {
				if (count($rows) >= $max) {
					$truncated = true;
					break;
				}
				$row = array();
				foreach ($obj as $k => $v) {
					if (is_int($k) || in_array(strtolower($k), self::$hiddenColumns, true)) {
						continue;
					}
					$row[$k] = is_string($v) ? mb_substr($v, 0, 300) : $v;
				}
				$rows[] = $row;
			}
		}
		$this->db->query("ROLLBACK");

		if ($err !== '') {
			return array('error' => 'Erreur SQL : '.$err);
		}
		$out = array('row_count' => count($rows), 'truncated' => $truncated, 'rows' => $rows);
		while (strlen(json_encode($out, JSON_INVALID_UTF8_SUBSTITUTE)) > self::MAX_RESULT_CHARS && count($out['rows']) > 1) {
			$out['rows'] = array_slice($out['rows'], 0, (int) (count($out['rows']) * 0.7));
			$out['row_count'] = count($out['rows']);
			$out['truncated'] = true;
		}
		return $out;
	}
}
