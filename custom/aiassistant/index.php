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

if (getDolGlobalString('AIASSISTANT_GEMINI_API_KEY') === '') {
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
</style>
<div id="ai-chat"></div>
<form id="ai-form">
	<textarea id="ai-input" class="flat" placeholder="<?php echo dol_escape_htmltag($langs->trans("AiAssistantPlaceholder")); ?>" rows="2"></textarea>
	<button type="submit" class="button" id="ai-send"><?php echo $langs->trans("AiAssistantAsk"); ?></button>
</form>
<script>
(function () {
	var ENDPOINT = <?php echo json_encode(dol_buildpath('/aiassistant/ajax.php', 1)); ?>;
	var TOKEN = <?php echo json_encode(newToken()); ?>;
	var T_THINK = <?php echo json_encode($langs->trans("AiAssistantThinking")); ?>;
	var T_QUERIES = <?php echo json_encode($langs->trans("AiAssistantQueries")); ?>;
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
	history.forEach(function (t) { add(t.role === 'user' ? 'ai-user' : 'ai-bot', t.role === 'user' ? esc(t.text) : render(t.text)); });

	function ask(q) {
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
				add('ai-bot', html);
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
