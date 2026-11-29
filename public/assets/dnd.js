// OpenWebRSAT — glisser-déposer (déplacement d'objets, ajout à un groupe, liens de GPO)
(() => {
  'use strict';
  const csrf = document.querySelector('meta[name=csrf]')?.content || '';
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const parentDn = dn => { const m = dn.match(/^(?:[^,\\]|\\.)*,(.*)$/); return m ? m[1] : ''; };

  // ------------------------------------------------------------------ API
  async function api(params) {
    const fd = new FormData();
    fd.append('_csrf', csrf);
    for (const [k, v] of Object.entries(params)) {
      if (v === null || v === undefined) continue;
      if (Array.isArray(v)) v.forEach(x => fd.append(k + '[]', x)); else fd.append(k, v);
    }
    try {
      const r = await fetch('index.php?p=api_dnd', { method: 'POST', body: fd, credentials: 'same-origin' });
      return await r.json();
    } catch (e) {
      return { ok: false, msg: 'Session expirée ou erreur serveur : rechargez la page.' };
    }
  }

  // Exécute, mémorise le résultat pour l'afficher après rechargement
  async function run(params) {
    busy(true);
    const res = await api(params);
    try { sessionStorage.setItem('owr.toast', JSON.stringify(res)); } catch (e) {}
    if (res.ok) { if (res.go) location.href = res.go; else location.reload(); return; }
    busy(false);
    toast(res);
  }

  // ---------------------------------------------------------------- Toast
  function toast(res) {
    let t = document.getElementById('toast');
    if (!t) { t = document.createElement('div'); t.id = 'toast'; t.setAttribute('role', 'status'); document.body.appendChild(t); }
    const errs = (res.errors || []).map(e => '<li>' + esc(e) + '</li>').join('');
    t.className = 'toast ' + (res.ok ? (errs ? 'warn' : 'ok') : 'err');
    t.innerHTML = '<div class="toast-msg">' + esc(res.msg || '') + (errs ? '<ul>' + errs + '</ul>' : '') + '</div>'
      + (res.undo ? '<button type="button" class="toast-undo">Annuler</button>' : '')
      + '<button type="button" class="toast-close" aria-label="Fermer">×</button>';
    t.querySelector('.toast-close').onclick = () => t.remove();
    if (res.undo) t.querySelector('.toast-undo').onclick = () => run(res.undo);
    clearTimeout(t._timer);
    t._timer = setTimeout(() => t.remove(), res.undo ? 12000 : 6000);
  }
  function busy(on) { document.documentElement.classList.toggle('busy', on); }

  window.OWR = { run, api, toast };

  document.addEventListener('DOMContentLoaded', () => {
    try {
      const saved = sessionStorage.getItem('owr.toast');
      if (saved) { sessionStorage.removeItem('owr.toast'); toast(JSON.parse(saved)); }
    } catch (e) {}
    initSelection();
  });

  // ------------------------------------------------------------ Sélection
  function selectedRows() { return $$('table.dnd tr[data-dn]').filter(r => r.querySelector('.sel-cb')?.checked); }

  function initSelection() {
    const bar = document.getElementById('selbar');
    const update = () => {
      const rows = selectedRows();
      $$('table.dnd tr[data-dn]').forEach(r => r.classList.toggle('selected', !!r.querySelector('.sel-cb')?.checked));
      if (bar) { bar.hidden = rows.length === 0; document.getElementById('selcount').textContent = rows.length; }
      const all = document.querySelector('.sel-all');
      if (all) { const n = $$('.sel-cb').length; all.checked = rows.length > 0 && rows.length === n; all.indeterminate = rows.length > 0 && rows.length < n; }
    };
    document.addEventListener('change', e => {
      if (e.target.matches('.sel-all')) $$('.sel-cb').forEach(c => { c.checked = e.target.checked; });
      if (e.target.matches('.sel-all, .sel-cb')) update();
    });
    // clic sur la ligne (hors lien / case) = sélection ; Ctrl/Maj pour ajouter
    let last = null;
    document.addEventListener('click', e => {
      const row = e.target.closest('table.dnd tr[data-dn]');
      if (!row || e.target.closest('a, input, button')) return;
      const rows = $$('table.dnd tr[data-dn]');
      const cb = row.querySelector('.sel-cb');
      if (e.shiftKey && last) {
        const [a, b] = [rows.indexOf(last), rows.indexOf(row)].sort((x, y) => x - y);
        rows.slice(a, b + 1).forEach(r => { r.querySelector('.sel-cb').checked = true; });
      } else if (e.ctrlKey || e.metaKey) {
        cb.checked = !cb.checked;
      } else {
        const only = !(cb.checked && selectedRows().length === 1);
        rows.forEach(r => { r.querySelector('.sel-cb').checked = false; });
        cb.checked = only;
      }
      last = row;
      update();
    });
    document.getElementById('selclear')?.addEventListener('click', () => { $$('.sel-cb, .sel-all').forEach(c => { c.checked = false; }); update(); });
    document.getElementById('selmove')?.addEventListener('click', () => {
      const target = document.getElementById('seltarget').value;
      run({ op: 'move', target, items: selectedRows().map(r => r.dataset.dn) });
    });
    update();
  }

  // -------------------------------------------------------- Glisser-déposer
  let payload = null;
  let ghost = null;
  let hoverTimer = null, hoverEl = null;

  function makeGhost(text, iconType) {
    ghost?.remove();
    ghost = document.createElement('div');
    ghost.className = 'drag-ghost';
    ghost.textContent = text;
    if (iconType) ghost.dataset.type = iconType;
    document.body.appendChild(ghost);
    return ghost;
  }

  document.addEventListener('dragstart', e => {
    const row = e.target.closest?.('[draggable="true"]');
    if (!row) return;
    if (row.dataset.dn) {
      let rows = row.querySelector('.sel-cb')?.checked ? selectedRows() : [row];
      if (!rows.length) rows = [row];
      payload = { kind: 'objects', items: rows.map(r => ({ dn: r.dataset.dn, name: r.dataset.name, type: r.dataset.type })) };
      rows.forEach(r => r.classList.add('dragging'));
      const label = rows.length > 1 ? rows.length + ' objets' : row.dataset.name;
      e.dataTransfer.setDragImage(makeGhost(label, rows.length > 1 ? 'multi' : row.dataset.type), 12, 12);
    } else if (row.dataset.gpo) {
      payload = { kind: 'gpo', guid: row.dataset.gpo, name: row.dataset.name };
      row.classList.add('dragging');
      e.dataTransfer.setDragImage(makeGhost('Lier « ' + row.dataset.name + ' »', 'gpo'), 12, 12);
    } else if (row.dataset.gpolink) {
      payload = { kind: 'gpolink', guid: row.dataset.gpolink, from: row.dataset.from, name: row.dataset.name };
      row.classList.add('dragging');
      e.dataTransfer.setDragImage(makeGhost('Déplacer le lien « ' + row.dataset.name + ' »', 'gpo'), 12, 12);
    } else return;
    e.dataTransfer.effectAllowed = 'all';
    e.dataTransfer.setData('text/plain', payload.name || (payload.items || []).map(i => i.name).join(', '));
    document.body.classList.add('is-dragging');
  });

  document.addEventListener('dragend', () => {
    payload = null;
    ghost?.remove(); ghost = null;
    clearTimeout(hoverTimer);
    $$('.dragging').forEach(el => el.classList.remove('dragging'));
    $$('.drop-ok').forEach(el => el.classList.remove('drop-ok'));
    document.body.classList.remove('is-dragging');
  });

  /** Cible valide pour la charge en cours ? Retourne 'move' | 'link' | 'copy' | null */
  function accept(el) {
    if (!payload || !el) return null;
    if (payload.kind === 'objects') {
      if (el.dataset.drop) {
        const t = el.dataset.drop.toLowerCase();
        const ok = payload.items.every(i => { const d = i.dn.toLowerCase(); return t !== d && !t.endsWith(',' + d); });
        const useful = payload.items.some(i => parentDn(i.dn).toLowerCase() !== t);
        return ok && useful ? 'move' : null;
      }
      if (el.dataset.group) {
        return payload.items.every(i => i.dn.toLowerCase() !== el.dataset.group.toLowerCase() && i.type !== 'ou' && i.type !== 'container') ? 'copy' : null;
      }
      return null;
    }
    if (!el.dataset.drop || el.closest('table')) return null;                  // GPO : uniquement sur l'arborescence
    if (payload.kind === 'gpo') return 'link';
    if (payload.kind === 'gpolink') return el.dataset.drop.toLowerCase() !== (payload.from || '').toLowerCase() ? 'move' : null;
    return null;
  }

  const targetOf = e => e.target.closest?.('[data-drop], [data-group]');

  document.addEventListener('dragover', e => {
    if (!payload) return;
    autoScroll(e);
    const el = targetOf(e);
    const effect = accept(el);
    $$('.drop-ok').forEach(x => { if (x !== el) x.classList.remove('drop-ok'); });
    if (!effect) { clearTimeout(hoverTimer); hoverEl = null; return; }
    e.preventDefault();
    e.dataTransfer.dropEffect = effect;
    el.classList.add('drop-ok');
    // ouvre un dossier replié après un court survol
    if (hoverEl !== el) {
      hoverEl = el;
      clearTimeout(hoverTimer);
      const det = el.tagName === 'SUMMARY' ? el.parentElement : null;
      if (det && !det.open) hoverTimer = setTimeout(() => { det.open = true; }, 650);
    }
  });

  document.addEventListener('drop', e => {
    if (!payload) return;
    const el = targetOf(e);
    const effect = accept(el);
    if (!effect) return;
    e.preventDefault();
    const p = payload;
    if (p.kind === 'objects' && el.dataset.drop) run({ op: 'move', target: el.dataset.drop, items: p.items.map(i => i.dn) });
    else if (p.kind === 'objects' && el.dataset.group) run({ op: 'add_members', group: el.dataset.group, items: p.items.map(i => i.dn) });
    else if (p.kind === 'gpo') run({ op: 'gpo_link', guid: p.guid, target: el.dataset.drop, name: p.name });
    else if (p.kind === 'gpolink') run({ op: 'gpo_movelink', guid: p.guid, from: p.from, target: el.dataset.drop, name: p.name });
  });

  // Défilement automatique du panneau latéral et de la page près des bords
  function autoScroll(e) {
    const side = document.querySelector('.side');
    const zone = 40, step = 14;
    if (side) {
      const r = side.getBoundingClientRect();
      if (e.clientX >= r.left && e.clientX <= r.right) {
        if (e.clientY < r.top + zone) side.scrollTop -= step;
        else if (e.clientY > r.bottom - zone) side.scrollTop += step;
      }
    }
    if (e.clientY < zone) window.scrollBy(0, -step);
    else if (e.clientY > window.innerHeight - zone) window.scrollBy(0, step);
  }
})();
