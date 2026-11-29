/* Schnellsuche: Strg/Cmd+K oder «/» öffnet eine Suche über Seiten und Verträge (nur Anzeige – die Zugriffsprüfung läuft serverseitig,
   die Vorschläge kommen vom bestehenden Endpunkt /vertraege/vorschlaege und enthalten nur sichtbare Verträge). Ohne JavaScript bleibt die normale Navigation. */
(function () {
  'use strict';
  var trigger = document.querySelector('[data-palette-open]');
  if (!trigger || typeof HTMLDialogElement === 'undefined') { return; }
  var pages = [];
  try { pages = JSON.parse(trigger.getAttribute('data-pages') || '[]'); } catch (e) { pages = []; }
  var dlg = document.createElement('dialog');
  dlg.className = 'palette';
  dlg.setAttribute('aria-label', 'Schnellsuche');
  dlg.innerHTML = '<div class="palette-box"><div class="palette-field"><i class="bx bx-search" aria-hidden="true"></i>'
    + '<input type="text" class="palette-input" role="combobox" aria-expanded="true" aria-controls="palette-list" aria-autocomplete="list" placeholder="Seite oder Vertrag suchen …" autocomplete="off" maxlength="60">'
    + '<kbd>Esc</kbd></div><ul class="palette-list" id="palette-list" role="listbox"></ul>'
    + '<p class="palette-hint muted small">Pfeiltasten zum Wählen, Enter zum Öffnen. Verträge ab zwei Zeichen.</p></div>';
  document.body.appendChild(dlg);
  var input = dlg.querySelector('.palette-input');
  var list = dlg.querySelector('.palette-list');
  var items = [];
  var active = 0;
  var timer = null;
  var seq = 0;

  function el(tag, cls, text) { var n = document.createElement(tag); if (cls) { n.className = cls; } if (text) { n.textContent = text; } return n; }
  function render() {
    list.textContent = '';
    items.forEach(function (it, i) {
      var li = el('li', 'palette-item' + (i === active ? ' is-active' : ''));
      li.setAttribute('role', 'option');
      li.setAttribute('aria-selected', i === active ? 'true' : 'false');
      li.id = 'palette-opt-' + i;
      var a = el('a', '');
      a.href = it.href;
      var ic = el('i', 'bx ' + (it.icon || 'bx-file'));
      ic.setAttribute('aria-hidden', 'true');
      a.appendChild(ic);
      a.appendChild(el('span', '', it.label));
      if (it.kind) { a.appendChild(el('span', 'palette-kind', it.kind)); }
      li.appendChild(a);
      list.appendChild(li);
    });
    input.setAttribute('aria-activedescendant', items.length ? 'palette-opt-' + active : '');
    var cur = list.querySelector('.is-active');
    if (cur && cur.scrollIntoView) { cur.scrollIntoView({ block: 'nearest' }); }
  }
  function pageMatches(q) {
    q = q.toLowerCase();
    return pages.filter(function (p) { return q === '' || p.label.toLowerCase().indexOf(q) !== -1; }).slice(0, 8)
      .map(function (p) { return { label: p.label, href: p.href, icon: p.icon, kind: 'Seite' }; });
  }
  var contracts = [];
  function rebuild() {
    var q = input.value.trim();
    items = pageMatches(q).concat(contracts);
    if (q.length >= 2) { items.push({ label: 'Alle Treffer für «' + q + '» in Verträgen', href: '/vertraege?q=' + encodeURIComponent(q), icon: 'bx-search-alt', kind: 'Suche' }); }
    active = Math.min(active, Math.max(0, items.length - 1));
    render();
  }
  function fetchContracts() {
    var q = input.value.trim();
    var mine = ++seq;
    if (q.length < 2) { contracts = []; rebuild(); return; }
    fetch('/vertraege/vorschlaege?q=' + encodeURIComponent(q), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : { items: [] }; })
      .then(function (d) {
        if (mine !== seq) { return; }
        contracts = (d.items || []).map(function (c) { return { label: c.label, href: '/vertraege/' + encodeURIComponent(c.id), icon: 'bx-file', kind: 'Vertrag' }; });
        rebuild();
      })
      .catch(function () { /* Netzfehler: nur Seiten anzeigen */ });
  }
  function open() {
    if (dlg.open) { return; }
    input.value = ''; contracts = []; active = 0; seq++;
    rebuild();
    dlg.showModal();
    input.focus();
  }
  function go() { var it = items[active]; if (it) { window.location.href = it.href; } }

  trigger.addEventListener('click', open);
  document.addEventListener('keydown', function (ev) {
    var t = ev.target;
    var typing = t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT' || t.isContentEditable);
    if (((ev.ctrlKey || ev.metaKey) && ev.key.toLowerCase() === 'k') || (ev.key === '/' && !typing && !ev.ctrlKey && !ev.metaKey && !ev.altKey)) {
      ev.preventDefault(); open();
    }
  });
  input.addEventListener('input', function () { active = 0; rebuild(); window.clearTimeout(timer); timer = window.setTimeout(fetchContracts, 160); });
  input.addEventListener('keydown', function (ev) {
    if (ev.key === 'ArrowDown') { ev.preventDefault(); active = Math.min(items.length - 1, active + 1); render(); }
    else if (ev.key === 'ArrowUp') { ev.preventDefault(); active = Math.max(0, active - 1); render(); }
    else if (ev.key === 'Enter') { ev.preventDefault(); go(); }
  });
  dlg.addEventListener('click', function (ev) { if (ev.target === dlg) { dlg.close(); } });
})();
