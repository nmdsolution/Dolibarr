<?php
/**
 * \file       custom/aiassistant/admin/setup.php
 * \ingroup    aiassistant
 * \brief      Configuration du module AiAssistant (clé API Gemini, modèle)
 */

$res = 0;
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
dol_include_once('/aiassistant/class/geminiassistant.class.php');

$langs->loadLangs(array("admin", "aiassistant@aiassistant"));

if (!$user->admin) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');
$testmsg = '';

if ($action == 'save' && GETPOST('token') == newToken()) {
	$provider = GETPOST('AIASSISTANT_PROVIDER', 'aZ09') === 'openai' ? 'openai' : 'gemini';
	dolibarr_set_const($db, 'AIASSISTANT_PROVIDER', $provider, 'chaine', 0, '', $conf->entity);
	$okey = trim(GETPOST('AIASSISTANT_OPENAI_API_KEY', 'alphanohtml'));
	if ($okey !== '') {
		dolibarr_set_const($db, 'AIASSISTANT_OPENAI_API_KEY', $okey, 'chaine', 0, 'Clé API OpenAI', $conf->entity);
	}
	foreach (array('AIASSISTANT_OPENAI_MODEL', 'AIASSISTANT_OPENAI_TTS_MODEL') as $oconst) {
		$oval = preg_replace('/[^A-Za-z0-9._:-]/', '', GETPOST($oconst, 'alphanohtml'));
		if ($oval !== '') {
			dolibarr_set_const($db, $oconst, $oval, 'chaine', 0, '', $conf->entity);
		}
	}
	$ovoice = preg_replace('/[^A-Za-z]/', '', GETPOST('AIASSISTANT_OPENAI_TTS_VOICE', 'alphanohtml'));
	if ($ovoice !== '') {
		dolibarr_set_const($db, 'AIASSISTANT_OPENAI_TTS_VOICE', $ovoice, 'chaine', 0, '', $conf->entity);
	}
	$key = trim(GETPOST('AIASSISTANT_GEMINI_API_KEY', 'alphanohtml'));
	if ($key !== '') {
		dolibarr_set_const($db, 'AIASSISTANT_GEMINI_API_KEY', $key, 'chaine', 0, 'Clé API Google Gemini', $conf->entity);
	}
	$model = preg_replace('/[^A-Za-z0-9._-]/', '', GETPOST('AIASSISTANT_GEMINI_MODEL', 'alphanohtml'));
	if ($model !== '') {
		dolibarr_set_const($db, 'AIASSISTANT_GEMINI_MODEL', $model, 'chaine', 0, '', $conf->entity);
	}
	$ttsmode = GETPOST('AIASSISTANT_TTS_MODE', 'aZ09') === 'browser' ? 'browser' : 'gemini';
	dolibarr_set_const($db, 'AIASSISTANT_TTS_MODE', $ttsmode, 'chaine', 0, '', $conf->entity);
	$voice = preg_replace('/[^A-Za-z]/', '', GETPOST('AIASSISTANT_TTS_VOICE', 'alphanohtml'));
	if ($voice !== '') {
		dolibarr_set_const($db, 'AIASSISTANT_TTS_VOICE', $voice, 'chaine', 0, '', $conf->entity);
	}
	$maxrows = (int) GETPOST('AIASSISTANT_MAX_ROWS', 'int');
	if ($maxrows > 0) {
		dolibarr_set_const($db, 'AIASSISTANT_MAX_ROWS', (string) min(1000, $maxrows), 'chaine', 0, '', $conf->entity);
	}
	setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
	header("Location: ".$_SERVER["PHP_SELF"]);
	exit;
}

if ($action == 'test' && GETPOST('token') == newToken()) {
	$ai = new GeminiAssistant($db);
	$testmsg = $ai->testConnection() ? '<div class="ok">'.$langs->trans("AiAssistantTestOk").'</div>' : '<div class="error">'.dol_escape_htmltag($ai->error).'</div>';
}

llxHeader('', $langs->trans("AiAssistantSetup"));
print load_fiche_titre($langs->trans("AiAssistantSetup"), '<a href="'.DOL_URL_ROOT.'/admin/modules.php">'.$langs->trans("BackToModuleList").'</a>', 'title_setup');

print '<div class="center"><a class="butAction" href="'.dol_buildpath('/aiassistant/index.php', 1).'">'.img_picto('', 'generic', 'class="pictofixedwidth"').$langs->trans("AiAssistantOpen").'</a></div><br>';
print '<div class="warning">'.$langs->trans("AiAssistantPrivacy").'</div><br>';
print '<div class="info">'.$langs->trans("AiAssistantReadOnly").'</div><br>';
print $testmsg;

print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="save">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans("Parameter").'</td><td>'.$langs->trans("Value").'</td></tr>';
$provider = getDolGlobalString('AIASSISTANT_PROVIDER', 'gemini') === 'openai' ? 'openai' : 'gemini';
print '<tr class="oddeven"><td><strong>'.$langs->trans("AiAssistantProvider").'</strong></td><td><select name="AIASSISTANT_PROVIDER" class="flat">';
print '<option value="gemini"'.($provider == 'gemini' ? ' selected' : '').'>Google Gemini</option>';
print '<option value="openai"'.($provider == 'openai' ? ' selected' : '').'>OpenAI (ChatGPT)</option>';
print '</select></td></tr>';
$hasokey = getDolGlobalString('AIASSISTANT_OPENAI_API_KEY') !== '';
print '<tr class="oddeven"><td>'.$langs->trans("AiAssistantOpenaiKey").'<br><span class="opacitymedium small">'.$langs->trans("AiAssistantOpenaiKeyHelp").'</span></td><td>';
print '<input type="password" name="AIASSISTANT_OPENAI_API_KEY" class="minwidth400" autocomplete="off" placeholder="'.($hasokey ? '••••••••••••' : 'sk-...').'"> ';
print $hasokey ? '<span class="badge badge-status4">'.$langs->trans("AiAssistantKeySet").'</span>' : '<span class="badge badge-status8">'.$langs->trans("AiAssistantKeyMissing").'</span>';
print '</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans("AiAssistantOpenaiModel").'</td><td><input type="text" name="AIASSISTANT_OPENAI_MODEL" class="minwidth300" value="'.dol_escape_htmltag(getDolGlobalString('AIASSISTANT_OPENAI_MODEL', 'gpt-4o-mini')).'"></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans("AiAssistantOpenaiTts").'</td><td><input type="text" name="AIASSISTANT_OPENAI_TTS_MODEL" class="minwidth200" value="'.dol_escape_htmltag(getDolGlobalString('AIASSISTANT_OPENAI_TTS_MODEL', 'gpt-4o-mini-tts')).'"> ';
$curov = getDolGlobalString('AIASSISTANT_OPENAI_TTS_VOICE', 'nova');
print '<select name="AIASSISTANT_OPENAI_TTS_VOICE" class="flat">';
foreach (array('nova', 'shimmer', 'alloy', 'echo', 'fable', 'onyx') as $v) {
	print '<option value="'.$v.'"'.($curov == $v ? ' selected' : '').'>'.$v.'</option>';
}
print '</select></td></tr>';
$haskey = getDolGlobalString('AIASSISTANT_GEMINI_API_KEY') !== '';
print '<tr class="oddeven"><td>'.$langs->trans("AiAssistantApiKey").'<br><span class="opacitymedium small">'.$langs->trans("AiAssistantApiKeyHelp").'</span></td><td>';
print '<input type="password" name="AIASSISTANT_GEMINI_API_KEY" class="minwidth400" autocomplete="off" placeholder="'.($haskey ? '••••••••••••' : '').'"> ';
print $haskey ? '<span class="badge badge-status4">'.$langs->trans("AiAssistantKeySet").'</span>' : '<span class="badge badge-status8">'.$langs->trans("AiAssistantKeyMissing").'</span>';
print '</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans("AiAssistantModel").'</td><td><input type="text" name="AIASSISTANT_GEMINI_MODEL" class="minwidth300" value="'.dol_escape_htmltag(getDolGlobalString('AIASSISTANT_GEMINI_MODEL', 'gemini-2.5-flash')).'"></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans("AiAssistantMaxRows").'</td><td><input type="number" name="AIASSISTANT_MAX_ROWS" min="10" max="1000" value="'.((int) getDolGlobalString('AIASSISTANT_MAX_ROWS', '200')).'"></td></tr>';
$ttsmode = getDolGlobalString('AIASSISTANT_TTS_MODE', 'gemini');
print '<tr class="oddeven"><td>'.$langs->trans("AiAssistantTtsMode").'<br><span class="opacitymedium small">'.$langs->trans("AiAssistantTtsHelp").'</span></td><td><select name="AIASSISTANT_TTS_MODE" class="flat">';
print '<option value="gemini"'.($ttsmode == 'gemini' ? ' selected' : '').'>'.$langs->trans("AiAssistantTtsGemini").'</option>';
print '<option value="browser"'.($ttsmode == 'browser' ? ' selected' : '').'>'.$langs->trans("AiAssistantTtsBrowser").'</option>';
print '</select></td></tr>';
$curvoice = getDolGlobalString('AIASSISTANT_TTS_VOICE', 'Kore');
print '<tr class="oddeven"><td>'.$langs->trans("AiAssistantTtsVoice").'</td><td><select name="AIASSISTANT_TTS_VOICE" class="flat">';
foreach (array('Kore', 'Aoede', 'Leda', 'Zephyr', 'Puck', 'Charon', 'Fenrir', 'Orus') as $v) {
	print '<option value="'.$v.'"'.($curvoice == $v ? ' selected' : '').'>'.$v.'</option>';
}
print '</select></td></tr>';
print '</table><br>';
print '<div class="center"><input type="submit" class="button button-save" value="'.$langs->trans("Save").'"></div>';
print '</form>';

if ($haskey || $hasokey) {
	print '<br><form method="POST" action="'.$_SERVER["PHP_SELF"].'"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="test">';
	print '<div class="center"><input type="submit" class="button" value="'.$langs->trans("AiAssistantTest").'"></div></form>';
}

llxFooter();
$db->close();
