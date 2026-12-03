<?php
/**
 * \file       custom/aiassistant/ajax.php
 * \ingroup    aiassistant
 * \brief      Point d'entrée JSON du chat : reçoit la question, renvoie la réponse de Gemini
 */

if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', 1);
}
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', 1);
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', 1);
}

$res = 0;
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

dol_include_once('/aiassistant/class/geminiassistant.class.php');
$langs->loadLangs(array("aiassistant@aiassistant"));

header('Content-Type: application/json; charset=utf-8');

if (!$user->admin && !$user->hasRight('aiassistant', 'use')) {
	http_response_code(403);
	print json_encode(array('error' => 'Accès refusé'));
	exit;
}

if (GETPOST('action', 'aZ09') === 'tts') {
	@set_time_limit(120);
	$ai = new GeminiAssistant($db);
	$audio = $ai->speech(GETPOST('text', 'restricthtml'));
	print json_encode($audio === false ? array('error' => $ai->error) : array('audio' => $audio, 'mime' => $ai->audioMime), JSON_UNESCAPED_UNICODE);
	$db->close();
	exit;
}

$question = trim(GETPOST('question', 'restricthtml'));
if ($question === '') {
	print json_encode(array('error' => 'Question vide'));
	exit;
}
$history = json_decode(GETPOST('history', 'restricthtml'), true);
if (!is_array($history)) {
	$history = array();
}

@set_time_limit(180);
$ai = new GeminiAssistant($db);
$answer = $ai->ask(mb_substr($question, 0, 2000), $history);

if ($answer === false) {
	print json_encode(array('error' => $ai->error === 'NoKey' ? $langs->trans('AiAssistantNoKey') : $ai->error, 'queries' => $ai->queries), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} else {
	print json_encode(array('answer' => $answer, 'queries' => $ai->queries), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}
$db->close();
