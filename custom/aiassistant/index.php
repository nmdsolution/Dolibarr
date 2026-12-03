<?php
/**
 * \file       custom/aiassistant/index.php
 * \ingroup    aiassistant
 * \brief      Page de discussion avec l'assistant IA
 */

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

$langs->loadLangs(array("aiassistant@aiassistant"));

if (!$user->admin && !$user->hasRight('aiassistant', 'use')) {
	accessforbidden();
}

llxHeader('', $langs->trans("AiAssistantMenu"));
print load_fiche_titre($langs->trans("AiAssistantTitle"), '<button type="button" class="butAction" id="ai-clear">'.$langs->trans("AiAssistantClear").'</button>', 'generic');

dol_include_once('/aiassistant/class/geminiassistant.class.php');
if (!(new GeminiAssistant($db))->hasKey()) {
	print '<div class="warning">'.$langs->trans("AiAssistantNoKey").($user->admin ? ' <a href="admin/setup.php">'.$langs->trans("Setup").'</a>' : '').'</div>';
}
print '<div class="opacitymedium small marginbottomonly">'.$langs->trans("AiAssistantReadOnly").'<br>'.$langs->trans("AiAssistantPrivacy").'</div>';
?>
<style>
#ai-chat { border: 1px solid #ccc; border-radius: 6px; height: 55vh; min-height: 300px; overflow-y: auto; padding: 12px; }
.ai-msg { margin: 0 0 12px 0; padding: 8px 12px; border-radius: 8px; max-width: 92%; line-height: 1.45; word-wrap: break-word; }
.ai-user { background: #e8f0fe; color: #1a1a1a; margin-left: auto; width: fit-content; }
.ai-bot { background: #f1f1f1; color: #1a1a1a; }
.ai-err { background: #fdecea; color: #a1281c; }
.ai-msg table { border-collapse: collapse; margin: 6px 0; font-size: 0.95em; }
.ai-msg th, .ai-msg td { border: 1px solid #bbb; padding: 3px 8px; text-align: left; }
.ai-msg th { background: #e0e0e0; }
.ai-msg pre { background: #272822; color: #f8f8f2; padding: 8px; border-radius: 4px; overflow-x: auto; white-space: pre-wrap; }
.ai-msg details { margin-top: 6px; font-size: 0.85em; opacity: 0.85; }
#ai-form { display: flex; gap: 8px; margin-top: 10px; }
#ai-input { flex: 1; min-height: 48px; resize: vertical; }
#ai-mic.ai-rec { background: #c0392b; color: #fff; animation: ai-pulse 1s infinite; }
@keyframes ai-pulse { 50% { opacity: .55; } }
.ai-voicebar { margin-top: 6px; font-size: 0.9em; }
.ai-speak { cursor: pointer; opacity: .7; margin-left: 6px; }
</style>
<div id="ai-chat"></div>
<form id="ai-form">
	<textarea id="ai-input" class="flat" placeholder="<?php echo dol_escape_htmltag($langs->trans("AiAssistantPlaceholder")); ?>" rows="2"></textarea>
	<button type="button" class="button" id="ai-mic" title="<?php echo dol_escape_htmltag($langs->trans("AiAssistantMic")); ?>">&#127908;</button>
	<button type="submit" class="button" id="ai-send"><?php echo $langs->trans("AiAssistantAsk"); ?></button>
</form>
<div class="ai-voicebar">
	<label><input type="checkbox" id="ai-autospeak"> <?php echo $langs->trans("AiAssistantReadAloud"); ?></label>
	<button type="button" class="button smallpaddingimp" id="ai-stop"><?php echo $langs->trans("AiAssistantStopVoice"); ?></button>
	<span id="ai-voicemsg" class="opacitymedium"></span>
</div>
<script>
(function () {
	var ENDPOINT = <?php echo json_encode(dol_buildpath('/aiassistant/ajax.php', 1)); ?>;
	var TOKEN = <?php echo json_encode(newToken()); ?>;
	var T_THINK = <?php echo json_encode($langs->trans("AiAssistantThinking")); ?>;
	var T_QUERIES = <?php echo json_encode($langs->trans("AiAssistantQueries")); ?>;
	var TTS_GEMINI = <?php echo json_encode(getDolGlobalString('AIASSISTANT_TTS_MODE', 'gemini') !== 'browser'); ?>;
	var T_LISTEN = <?php echo json_encode($langs->trans("AiAssistantListening")); ?>;
	var T_NOVOICE = <?php echo json_encode($langs->trans("AiAssistantNoVoice")); ?>;
	var chat = document.getElementById('ai-chat'), input = document.getElementById('ai-input'), btn = document.getElementById('ai-send');
	var history = [];
	try { history = JSON.parse(sessionStorage.getItem('ai_history') || '[]'); } catch (e) {}

	function esc(s) { return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }
	function inline(s) { return s.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>').replace(/`([^`]+)`/g, '<code>$1</code>'); }
	function render(md) {
		var lines = esc(md).split('\n'), out = [], i = 0, inList = false;
		function closeList() { if (inList) { out.push('</ul>'); inList = false; } }
		while (i < lines.length) {
			var l = lines[i];
			if (/^```/.test(l)) {
				closeList(); var code = []; i++;
				while (i < lines.length && !/^```/.test(lines[i])) { code.push(lines[i]); i++; }
				out.push('<pre>' + code.join('\n') + '</pre>'); i++; continue;
			}
			if (/^\s*\|.*\|\s*$/.test(l)) {
				closeList(); var rows = [];
				while (i < lines.length && /^\s*\|.*\|\s*$/.test(lines[i])) { rows.push(lines[i]); i++; }
				var html = '<table>', hdr = true;
				rows.forEach(function (r, idx) {
					if (/^\s*\|[\s:|-]+\|\s*$/.test(r)) { hdr = false; return; }
					var cells = r.trim().replace(/^\||\|$/g, '').split('|');
					var tag = (idx === 0 && hdr) ? 'th' : 'td';
					html += '<tr>' + cells.map(function (c) { return '<' + tag + '>' + inline(c.trim()) + '</' + tag + '>'; }).join('') + '</tr>';
				});
				out.push(html + '</table>'); continue;
			}
			var m = l.match(/^\s*[-*]\s+(.*)/);
			if (m) { if (!inList) { out.push('<ul>'); inList = true; } out.push('<li>' + inline(m[1]) + '</li>'); i++; continue; }
			closeList();
			var h = l.match(/^#{1,4}\s+(.*)/);
			out.push(h ? '<strong>' + inline(h[1]) + '</strong><br>' : (l.trim() === '' ? '<br>' : inline(l) + '<br>'));
			i++;
		}
		closeList();
		return out.join('');
	}
	function add(cls, html) { var d = document.createElement('div'); d.className = 'ai-msg ' + cls; d.innerHTML = html; chat.appendChild(d); chat.scrollTop = chat.scrollHeight; return d; }
	function save() { try { sessionStorage.setItem('ai_history', JSON.stringify(history.slice(-12))); } catch (e) {} }

	// ----- Voix : dictée (SpeechRecognition) et lecture (speechSynthesis), natives du navigateur -----
	var micBtn = document.getElementById('ai-mic'), vmsg = document.getElementById('ai-voicemsg');
	var auto = document.getElementById('ai-autospeak');
	try { auto.checked = localStorage.getItem('ai_autospeak') === '1'; } catch (e) {}
	auto.addEventListener('change', function () { try { localStorage.setItem('ai_autospeak', auto.checked ? '1' : '0'); } catch (e) {} if (!auto.checked) stopSpeak(); });
	var SR = window.SpeechRecognition || window.webkitSpeechRecognition, rec = null, listening = false;
	if (!SR) { micBtn.disabled = true; vmsg.textContent = T_NOVOICE; }
	micBtn.addEventListener('click', function () {
		if (!SR) return;
		if (listening) { rec.stop(); return; }
		stopSpeak();
		rec = new SR(); rec.lang = 'fr-FR'; rec.interimResults = true; rec.continuous = false;
		var finalText = '';
		rec.onstart = function () { listening = true; micBtn.classList.add('ai-rec'); vmsg.textContent = T_LISTEN; };
		rec.onresult = function (ev) {
			var t = '';
			for (var k = 0; k < ev.results.length; k++) { t += ev.results[k][0].transcript; if (ev.results[k].isFinal) finalText = t; }
			input.value = t;
		};
		rec.onerror = function (ev) { vmsg.textContent = (ev.error === 'not-allowed' ? 'Micro refusé : autorisez-le dans le navigateur (HTTPS requis).' : 'Erreur micro : ' + ev.error); };
		rec.onend = function () {
			listening = false; micBtn.classList.remove('ai-rec');
			if (vmsg.textContent === T_LISTEN) vmsg.textContent = '';
			var q = input.value.trim();
			if (q && !btn.disabled) { input.value = ''; ask(q, true); }
		};
		rec.start();
	});
	function plain(md) {
		return md.replace(/```[\s\S]*?```/g, ' ').replace(/^\s*\|[\s:|-]+\|\s*$/gm, '').replace(/\|/g, ', ')
			.replace(/[*_`#>]/g, '').replace(/^\s*-\s+/gm, '').replace(/\s+/g, ' ').trim();
	}
	var player = null, speakId = 0;
	function stopSpeak() { speakId++; if (player) { player.pause(); player = null; } if (window.speechSynthesis) window.speechSynthesis.cancel(); vmsg.textContent = ''; }
	function speak(md) {
		stopSpeak();
		if (!TTS_GEMINI) { speakBrowser(md); return; }
		var id = speakId, fd = new FormData();
		fd.append('token', TOKEN); fd.append('action', 'tts'); fd.append('text', plain(md));
		vmsg.textContent = 'Préparation de la voix...';
		fetch(ENDPOINT, { method: 'POST', body: fd, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (d) {
				if (id !== speakId) return;
				if (d.error || !d.audio) { vmsg.textContent = 'Voix IA indisponible (' + (d.error || '?') + ') : voix du navigateur.'; speakBrowser(md); return; }
				vmsg.textContent = '';
				player = new Audio('data:' + (d.mime || 'audio/wav') + ';base64,' + d.audio); player.play();
			})
			.catch(function () { if (id === speakId) speakBrowser(md); });
	}
	function speakBrowser(md) {
		if (!window.speechSynthesis) return;
		var u = new SpeechSynthesisUtterance(plain(md).slice(0, 3000)); u.lang = 'fr-FR'; u.rate = 1;
		var fr = window.speechSynthesis.getVoices().filter(function (x) { return /^fr/i.test(x.lang); });
		function score(x) { return (/natural|neural|online/i.test(x.name) ? 4 : 0) + (/google/i.test(x.name) ? 2 : 0) + (/fr[-_]FR/i.test(x.lang) ? 1 : 0); }
		fr.sort(function (a, b) { return score(b) - score(a); });
		var v = fr[0];
		if (v) u.voice = v;
		window.speechSynthesis.speak(u);
	}
	document.getElementById('ai-stop').addEventListener('click', stopSpeak);
	window.addEventListener('beforeunload', stopSpeak);
	chat.addEventListener('click', function (e) { var t = e.target.closest ? e.target.closest('.ai-speak') : null; if (t) speak(decodeURIComponent(t.getAttribute('data-t'))); });
	history.forEach(function (t) { add(t.role === 'user' ? 'ai-user' : 'ai-bot', t.role === 'user' ? esc(t.text) : render(t.text)); });

	function ask(q, fromVoice) {
		add('ai-user', esc(q));
		var wait = add('ai-bot', '<em>' + esc(T_THINK) + '</em>');
		btn.disabled = true;
		var fd = new FormData();
		fd.append('token', TOKEN); fd.append('question', q); fd.append('history', JSON.stringify(history.slice(-10)));
		fetch(ENDPOINT, { method: 'POST', body: fd, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (d) {
				wait.remove();
				if (d.error) { add('ai-err', esc(d.error)); return; }
				var html = render(d.answer);
				if (d.queries && d.queries.length) {
					html += '<details><summary>' + esc(T_QUERIES) + ' (' + d.queries.length + ')</summary><pre>' + esc(d.queries.join('\n\n')) + '</pre></details>';
				}
				html += ' <span class="ai-speak" title="Lire" data-t="' + encodeURIComponent(d.answer) + '">&#128266;</span>';
				add('ai-bot', html);
				if (auto.checked || fromVoice) speak(d.answer);
				history.push({ role: 'user', text: q }, { role: 'model', text: d.answer }); save();
			})
			.catch(function (e) { wait.remove(); add('ai-err', esc('Erreur réseau : ' + e)); })
			.then(function () { btn.disabled = false; input.focus(); });
	}
	document.getElementById('ai-form').addEventListener('submit', function (e) {
		e.preventDefault(); var q = input.value.trim(); if (!q || btn.disabled) return; input.value = ''; ask(q);
	});
	input.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); document.getElementById('ai-form').dispatchEvent(new Event('submit', { cancelable: true })); } });
	document.getElementById('ai-clear').addEventListener('click', function () { history = []; save(); chat.innerHTML = ''; });
})();
</script>
<?php
llxFooter();
$db->close();
