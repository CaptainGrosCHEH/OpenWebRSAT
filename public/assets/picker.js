// OpenWebRSAT — fenêtre de sélection de groupes / membres (multi-sélection)
(() => {
  'use strict';
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const norm = s => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
  const ICON = { user: '#5b8def', group: '#5b8def', computer: '#6f7f99' };

  // Boutons « × » : action immédiate (avec annulation dans la notification)
  document.addEventListener('click', e => {
    const b = e.target.closest('[data-run]');
    if (!b) return;
    e.preventDefault();
    b.disabled = true;
    try { window.OWR.run(JSON.parse(b.dataset.run)); } catch (err) { b.disabled = false; }
  });

  // Filtre local d'une liste (membres)
  document.addEventListener('input', e => {
    const f = e.target.closest('.list-filter');
    if (!f) return;
    const q = norm(f.value.trim());
    document.querySelectorAll(f.dataset.filter + ' > li').forEach(li => { li.hidden = q !== '' && !norm(li.textContent).includes(q); });
  });

  document.addEventListener('click', e => {
    const btn = e.target.closest('[data-picker]');
    if (btn) openPicker({ mode: btn.dataset.picker, targets: [btn.dataset.target], targetName: btn.dataset.targetName,
                          existing: JSON.parse(btn.dataset.existing || '[]') });
  });
  window.OWRPicker = (opts) => openPicker(opts);

  function svg(type) {
    const paths = {
      user: '<circle cx="8" cy="5.2" r="3" fill="#5b8def"/><path d="M2.5 14c0-3 2.5-5 5.5-5s5.5 2 5.5 5z" fill="#5b8def"/>',
      group: '<circle cx="11" cy="5.5" r="2.3" fill="#9db8f2"/><path d="M8.2 13.5c.2-2.3 1.4-4 3.3-4 2 0 3.2 1.7 3.3 4z" fill="#9db8f2"/><circle cx="6" cy="5.2" r="2.7" fill="#5b8def"/><path d="M1.2 14c0-2.8 2.1-4.6 4.8-4.6s4.8 1.8 4.8 4.6z" fill="#5b8def"/>',
      computer: '<rect x="1.75" y="2.5" width="12.5" height="8.5" rx="1.2" fill="#6f7f99"/><rect x="3" y="3.75" width="10" height="6" rx=".4" fill="#cfe0ff"/><path d="M5.5 14h5M8 11v3" stroke="#6f7f99" stroke-width="1.4" stroke-linecap="round"/>',
    };
    return '<svg class="ic" viewBox="0 0 16 16" aria-hidden="true">' + (paths[type] || paths.user) + '</svg>';
  }

  async function openPicker(opts) {
    const mode = opts.mode;                           // 'group' : choisir des groupes ; 'member' : choisir des membres
    const targets = opts.targets;
    const target = targets[0];
    const btn = { dataset: { targetName: opts.targetName } };
    const existing = new Set((opts.existing || []).map(d => d.toLowerCase()));
    const chosen = new Map();                         // dn -> item
    let items = [], filter = 'all', serverQuery = null, timer = null;

    const dlg = document.createElement('dialog');
    dlg.className = 'picker';
    dlg.innerHTML = `
      <form method="dialog" class="picker-box">
        <header>
          <h2>${mode === 'group' ? 'Ajouter ' + (targets.length > 1 ? esc(btn.dataset.targetName) : '« ' + esc(btn.dataset.targetName) + ' »') + ' à des groupes' : 'Ajouter des membres à « ' + esc(btn.dataset.targetName) + ' »'}</h2>
          <button value="cancel" class="icon-x" aria-label="Fermer">×</button>
        </header>
        <div class="picker-tools">
          <input type="search" class="picker-q" placeholder="${mode === 'group' ? 'Rechercher un groupe…' : 'Rechercher un utilisateur, un groupe ou un ordinateur…'}" autofocus>
          <div class="seg">
            ${mode === 'group'
              ? '<button type="button" data-f="all" class="on">Tous</button><button type="button" data-f="sec">Sécurité</button><button type="button" data-f="dist">Distribution</button>'
              : '<button type="button" data-f="all" class="on">Tous</button><button type="button" data-f="user">Utilisateurs</button><button type="button" data-f="group">Groupes</button><button type="button" data-f="computer">Ordinateurs</button>'}
          </div>
        </div>
        <ul class="picker-list" role="listbox" aria-multiselectable="true"><li class="picker-empty">Chargement…</li></ul>
        <div class="picker-chosen"></div>
        <footer>
          <span class="muted small picker-info"></span>
          <button value="cancel" class="btn">Annuler</button>
          <button type="button" class="btn primary picker-ok" disabled>Ajouter</button>
        </footer>
      </form>`;
    document.body.appendChild(dlg);
    const $ = s => dlg.querySelector(s);
    dlg.addEventListener('close', () => dlg.remove());
    dlg.addEventListener('click', e => { if (e.target === dlg) dlg.close(); });   // clic hors de la boîte
    dlg.showModal();

    async function load(q) {
      const r = await fetch('index.php?p=api&kind=' + (mode === 'group' ? 'group' : 'member') + '&q=' + encodeURIComponent(q || ''), { credentials: 'same-origin' });
      const data = await r.json();
      const self = new Set(targets.map(t => t.toLowerCase()));
      items = (data.items || []).filter(i => !self.has(i.dn.toLowerCase()));
      $('.picker-info').textContent = data.truncated ? 'Résultats limités : affinez la recherche.' : '';
      render();
    }

    function visible() {
      const q = norm($('.picker-q').value.trim());
      return items.filter(i => {
        if (filter === 'sec' && i.security !== true) return false;
        if (filter === 'dist' && i.security !== false) return false;
        if (['user', 'group', 'computer'].includes(filter) && i.type !== filter) return false;
        if (mode === 'group' && q && !norm(i.name + ' ' + i.sam + ' ' + i.desc).includes(q)) return false;
        return true;
      });
    }

    function render() {
      const list = visible();
      const ul = $('.picker-list');
      if (!list.length) { ul.innerHTML = '<li class="picker-empty">Aucun résultat.</li>'; updateChosen(); return; }
      ul.innerHTML = list.slice(0, 400).map(i => {
        const already = existing.has(i.dn.toLowerCase());
        const on = chosen.has(i.dn);
        return `<li role="option" aria-selected="${on}" class="${already ? 'already' : ''}${on ? ' on' : ''}" data-dn="${esc(i.dn)}">
          <input type="checkbox" ${on || already ? 'checked' : ''} ${already ? 'disabled' : ''} tabindex="-1">
          ${svg(i.type)}
          <span class="pk-main"><strong>${esc(i.name)}</strong>${i.disabled ? ' <span class="pk-off">désactivé</span>' : ''}
            <span class="pk-sub">${esc(i.typeLabel)}${i.desc ? ' · ' + esc(i.desc) : ''}</span></span>
          ${already ? '<span class="pk-already">déjà membre</span>' : `<span class="pk-where" title="${esc(i.where)}">${esc(i.where.split(',')[0].replace(/^\w+=/, ''))}</span>`}
        </li>`;
      }).join('');
      updateChosen();
    }

    function updateChosen() {
      const n = chosen.size;
      $('.picker-ok').disabled = n === 0;
      $('.picker-ok').textContent = n ? 'Ajouter (' + n + ')' : 'Ajouter';
      $('.picker-chosen').innerHTML = [...chosen.values()].map(i =>
        `<span class="chip">${svg(i.type)}${esc(i.name)}<button type="button" class="icon-x" data-unpick="${esc(i.dn)}" aria-label="Retirer ${esc(i.name)}">×</button></span>`).join('');
    }

    $('.picker-list').addEventListener('click', e => {
      const li = e.target.closest('li[data-dn]');
      if (!li || li.classList.contains('already')) return;
      const dn = li.dataset.dn;
      if (chosen.has(dn)) chosen.delete(dn); else chosen.set(dn, items.find(i => i.dn === dn));
      render();
    });
    $('.picker-chosen').addEventListener('click', e => {
      const b = e.target.closest('[data-unpick]');
      if (b) { chosen.delete(b.dataset.unpick); render(); }
    });
    dlg.querySelectorAll('.seg button').forEach(b => b.addEventListener('click', () => {
      dlg.querySelectorAll('.seg button').forEach(x => x.classList.toggle('on', x === b));
      filter = b.dataset.f; render();
    }));
    $('.picker-q').addEventListener('input', () => {
      if (mode === 'group') { render(); return; }                  // groupes : filtre local
      clearTimeout(timer);                                          // membres : recherche serveur
      timer = setTimeout(() => { const q = $('.picker-q').value.trim(); if (q !== serverQuery) { serverQuery = q; load(q); } }, 250);
    });
    $('.picker-q').addEventListener('keydown', e => {
      if (e.key === 'Enter') {                                      // Entrée : coche le premier résultat
        e.preventDefault();
        const first = dlg.querySelector('.picker-list li[data-dn]:not(.already)');
        if (first) first.click();
      }
    });
    $('.picker-ok').addEventListener('click', () => {
      const dns = [...chosen.keys()];
      if (!dns.length) return;
      $('.picker-ok').disabled = true;
      window.OWR.run(mode !== 'group' ? { op: 'add_members', group: target, items: dns }
        : targets.length > 1 ? { op: 'add_many_to_groups', items: targets, groups: dns }
        : { op: 'add_to_groups', member: target, items: dns });
    });

    try { await load(''); } catch (err) { $('.picker-list').innerHTML = '<li class="picker-empty">Erreur de chargement : rechargez la page.</li>'; }
  }
})();
