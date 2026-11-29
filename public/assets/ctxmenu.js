// OpenWebRSAT — menus contextuels (clic droit) : Utilisateurs et ordinateurs, Stratégies de groupe, DNS
(() => {
  'use strict';
  const meta = document.querySelector('meta[name=section]')?.content;
  const section = meta === 'cleanup' ? 'aduc' : meta;
  if (!['aduc', 'gpo', 'dns'].includes(section)) return;
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const url = (p, params = {}) => 'index.php?' + new URLSearchParams({ p, ...params }).toString();
  const go = (p, params) => { location.href = url(p, params); };
  const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));
  const SEP = '-';
  let menu = null;

  function close() { menu?.remove(); menu = null; }
  document.addEventListener('click', e => { if (menu && !menu.contains(e.target)) close(); });
  document.addEventListener('keydown', e => { if (e.key === 'Escape') close(); });
  window.addEventListener('blur', close);
  window.addEventListener('scroll', close, true);

  document.addEventListener('contextmenu', e => {
    const spec = ({ aduc: aducMenu, gpo: gpoMenu, dns: dnsMenu })[section](e);
    if (!spec) return;
    e.preventDefault();
    show(e.clientX, e.clientY, spec.title, spec.items);
  });

  /** items : [libellé, fonction, classe?] | '-' */
  const CAP = {
    'Nouvel utilisateur…': 'objects.manage', 'Nouveau groupe…': 'objects.manage', 'Nouvel ordinateur…': 'objects.manage', 'Nouvelle unité d\'organisation…': 'objects.manage',
    'Copier…': 'objects.manage', 'Réinitialiser le mot de passe…': 'user.password', 'Déverrouiller': 'user.password',
    'Activer le compte': 'user.enable', 'Désactiver le compte': 'user.enable', 'Activer les comptes': 'user.enable', 'Désactiver les comptes': 'user.enable',
    'Ajouter à un groupe…': 'objects.manage', 'Ajouter des membres…': 'objects.manage', 'Déplacer…': 'objects.manage', 'Supprimer…': 'objects.manage',
    'Stratégies de groupe liées': 'view.gpo', 'Stratégies appliquées': 'view.rsop',
  };
  function show(x, y, title, items) {
    close();
    items = items.filter(it => {
      if (it === SEP) return true;
      const label = it[0];
      if (CAP[label]) return OWRCAN(CAP[label]);
      if (section === 'gpo' && !['Modifier', 'Paramètres ordinateur…', 'Paramètres utilisateur…', 'Lecteurs réseau…', 'Ouvrir', 'Afficher dans l\'annuaire', 'Qu\'est-ce qui s\'applique ?'].includes(label)) return OWRCAN('gpo.manage');
      if (section === 'dns' && !['Ouvrir', 'Ouvrir le dossier', 'Copier la valeur'].includes(label)) return OWRCAN('dns.manage');
      return true;
    });
    items = items.filter((it, i, a) => it !== SEP || (i > 0 && a[i - 1] !== SEP));
    while (items.length && items[items.length - 1] === SEP) items.pop();
    if (!items.length) return;
    menu = document.createElement('div');
    menu.className = 'ctxmenu';
    menu.setAttribute('role', 'menu');
    menu.innerHTML = '<div class="ctx-title">' + esc(title) + '</div>' + items.map((it, i) => it === SEP
      ? '<div class="ctx-sep"></div>'
      : `<button type="button" role="menuitem" data-i="${i}" class="${it[2] || ''}">${esc(it[0])}</button>`).join('');
    document.body.appendChild(menu);
    const r = menu.getBoundingClientRect();
    menu.style.left = Math.max(4, Math.min(x, window.innerWidth - r.width - 8)) + 'px';
    menu.style.top = Math.max(4, Math.min(y, window.innerHeight - r.height - 8)) + 'px';
    menu.addEventListener('click', e => {
      const b = e.target.closest('button[data-i]');
      if (!b) return;
      const fn = items[+b.dataset.i][1];
      close();
      fn();
    });
    menu.querySelector('button')?.focus();
    menu.addEventListener('keydown', e => {
      const btns = $$('button', menu); const i = btns.indexOf(document.activeElement);
      if (e.key === 'ArrowDown') { e.preventDefault(); btns[(i + 1) % btns.length].focus(); }
      if (e.key === 'ArrowUp') { e.preventDefault(); btns[(i - 1 + btns.length) % btns.length].focus(); }
    });
  }

  function dialog(title, body, okLabel, danger = false) {
    return new Promise(resolve => {
      const d = document.createElement('dialog');
      d.className = 'picker small-dialog';
      d.innerHTML = `<form method="dialog" class="picker-box">
        <header><h2>${esc(title)}</h2><button value="" class="icon-x" aria-label="Fermer">×</button></header>
        <div class="dlg-body">${body}</div>
        <footer><span></span>${okLabel ? '<button value="" class="btn">Annuler</button>' : ''}<button value="ok" class="btn ${danger ? 'danger' : 'primary'}">${esc(okLabel || 'Fermer')}</button></footer>
      </form>`;
      document.body.appendChild(d);
      d.addEventListener('close', () => { const ok = d.returnValue === 'ok'; const fd = new FormData(d.querySelector('form')); d.remove(); resolve(ok ? fd : null); });
      d.showModal();
      const f = d.querySelector('.dlg-body input:not([type=checkbox]):not([type=radio]), .dlg-body select');
      if (f) { f.focus(); f.select?.(); }
    });
  }
  const confirmDel = (title, html) => dialog(title, `<p>Cette opération est <strong>définitive</strong>.</p>${html || ''}`, 'Supprimer définitivement', true);

  // ======================================================================
  // Utilisateurs et ordinateurs
  // ======================================================================
  function aducMenu(e) {
    const row = e.target.closest('table.dnd tr[data-dn]');
    const node = !row && e.target.closest('.side .tv-row[data-drop]');
    if (!row && !node) return null;
    let objs;
    if (row) {
      const cb = row.querySelector('.sel-cb');
      if (cb && !cb.checked) {
        $$('table.dnd .sel-cb').forEach(c => { c.checked = false; });
        cb.checked = true;
        cb.dispatchEvent(new Event('change', { bubbles: true }));
      }
      const rows = $$('table.dnd tr[data-dn]').filter(r => r.querySelector('.sel-cb')?.checked);
      objs = (rows.length ? rows : [row]).map(r => ({ dn: r.dataset.dn, name: r.dataset.name, type: r.dataset.type,
        sam: r.dataset.sam || '', disabled: r.dataset.disabled === '1', locked: r.dataset.locked === '1' }));
    } else {
      const dn = node.dataset.drop;
      objs = [{ dn, name: node.dataset.dropName, type: /^OU=/i.test(dn) ? 'ou' : (/^DC=/i.test(dn) ? 'domain' : 'container') }];
    }
    const one = objs.length === 1 ? objs[0] : null;
    const accounts = objs.filter(o => o.type === 'user' || o.type === 'computer');
    const onlyAccounts = accounts.length === objs.length;
    const isContainer = one && ['ou', 'container', 'domain'].includes(one.type);
    const label = one ? one.name : objs.length + ' objets';
    const it = [];
    if (one) {
      if (isContainer) it.push(['Ouvrir', () => go('aduc', { dn: one.dn })]);
      it.push(['Propriétés', () => go('object', { dn: one.dn })], SEP);
    }
    if (isContainer) {
      it.push(['Nouvel utilisateur…', () => go('create', { type: 'user', parent: one.dn })],
              ['Nouveau groupe…', () => go('create', { type: 'group', parent: one.dn })],
              ['Nouvel ordinateur…', () => go('create', { type: 'computer', parent: one.dn })],
              ['Nouvelle unité d\'organisation…', () => go('create', { type: 'ou', parent: one.dn })],
              ['Stratégies de groupe liées', () => go('gpo', { som: one.dn })], SEP);
    }
    if (one?.type === 'user') {
      it.push(['Copier…', () => go('create', { type: 'user', copy: one.dn })],
              ['Réinitialiser le mot de passe…', () => resetPwd(one)]);
    }
    if (one && (one.type === 'user' || one.type === 'computer') && one.sam) {
      it.push(['Stratégies appliquées', () => go('rsop', one.type === 'computer' ? { computer: one.sam.replace(/\$$/, '') } : { user: one.sam })]);
    }
    if (onlyAccounts) {
      if (accounts.some(o => o.disabled)) it.push([accounts.length > 1 ? 'Activer les comptes' : 'Activer le compte', () => OWR.run({ op: 'set_enabled', on: '1', items: accounts.map(o => o.dn) })]);
      if (accounts.some(o => !o.disabled)) it.push([accounts.length > 1 ? 'Désactiver les comptes' : 'Désactiver le compte', () => OWR.run({ op: 'set_enabled', on: '0', items: accounts.map(o => o.dn) })]);
      if (accounts.some(o => o.locked)) it.push(['Déverrouiller', () => OWR.run({ op: 'unlock', items: accounts.map(o => o.dn) })]);
    }
    if (objs.every(o => ['user', 'computer', 'group'].includes(o.type))) {
      it.push(['Ajouter à un groupe…', () => window.OWRPicker({ mode: 'group', targets: objs.map(o => o.dn), targetName: label, existing: [] })]);
    }
    if (one?.type === 'group') it.push(['Ajouter des membres…', () => window.OWRPicker({ mode: 'member', targets: [one.dn], targetName: one.name, existing: [] })]);
    if (!objs.some(o => o.type === 'domain')) it.push(['Déplacer…', () => moveDialog(objs, label)]);
    if (objs.every(o => ['user', 'computer', 'group', 'ou', 'contact'].includes(o.type))) it.push(SEP, ['Supprimer…', () => deleteObjects(objs, label), 'danger']);
    return { title: label, items: it };
  }

  async function moveDialog(objs, label) {
    const src = document.getElementById('seltarget');
    const fd = await dialog('Déplacer ' + label, `<label>Vers le conteneur<select name="target">${src ? src.innerHTML : ''}</select></label>`, 'Déplacer');
    if (fd) OWR.run({ op: 'move', target: fd.get('target'), items: objs.map(o => o.dn) });
  }

  async function deleteObjects(objs, label) {
    const hasOu = objs.some(o => o.type === 'ou');
    const list = objs.slice(0, 12).map(o => '<li>' + esc(o.name) + '</li>').join('') + (objs.length > 12 ? '<li>…</li>' : '');
    const fd = await confirmDel('Supprimer ' + label + ' ?', `<ul class="small">${list}</ul>`
      + (hasOu ? '<label class="check"><input type="checkbox" name="recursive" value="1"> Supprimer aussi tout le contenu des unités d\'organisation</label>' : ''));
    if (fd) OWR.run({ op: 'delete', items: objs.map(o => o.dn), recursive: fd.get('recursive') || '0' });
  }

  async function resetPwd(o) {
    const fd = await dialog('Réinitialiser le mot de passe de « ' + o.name + ' »',
      `<label>Nouveau mot de passe<input name="password" type="text" autocomplete="off" placeholder="Laisser vide pour en générer un"></label>
       <label class="check"><input type="checkbox" name="mustChange" value="1" checked> Doit le changer à la prochaine ouverture de session</label>
       <label class="check"><input type="checkbox" name="unlock" value="1" checked> Déverrouiller le compte</label>`, 'Réinitialiser');
    if (!fd) return;
    const res = await OWR.api({ op: 'reset_pwd', items: [o.dn], password: fd.get('password') || '', mustChange: fd.get('mustChange') || '0', unlock: fd.get('unlock') || '0' });
    if (!res.ok) { OWR.toast(res); return; }
    await dialog(res.msg, `<p>Nouveau mot de passe :</p><p class="genpwd"><code class="genpwd-out">${esc(res.password)}</code>
      <button type="button" class="btn small" data-copy>Copier</button></p><p class="small muted">Communiquez-le à l'utilisateur par un canal sûr.</p>`, '');
  }

  // ======================================================================
  // Stratégies de groupe
  // ======================================================================
  const STATUS = [['0', 'Activé'], ['1', 'Paramètres utilisateur désactivés'], ['2', 'Paramètres ordinateur désactivés'], ['3', 'Tous les paramètres désactivés']];

  function gpoMenu(e) {
    const row = e.target.closest('tr[data-gpo], tr[data-gpolink]');
    const node = !row && e.target.closest('.side .tv-row[data-drop], .side .tv-row[data-gporoot]');
    if (!row && !node) return null;

    if (node && node.dataset.gporoot) {
      return { title: 'Objets de stratégie de groupe', items: [
        ['Nouvelle GPO…', () => createGpo('')],
        ['Qu\'est-ce qui s\'applique ?', () => go('rsop')]] };
    }
    if (node) {
      const som = node.dataset.drop, name = node.dataset.dropName, isDomain = /^DC=/i.test(som);
      return { title: name, items: [
        ['Ouvrir', () => go('gpo', { som })],
        SEP,
        ['Créer une GPO et la lier ici…', () => createGpo(som, name)],
        ['Lier une GPO existante…', () => linkExisting(som, name)],
        ...(isDomain ? [] : [SEP, ['Bloquer / rétablir l\'héritage', () => OWR.run({ op: 'gpo_block', target: som })]]),
        SEP,
        ['Afficher dans l\'annuaire', () => go('aduc', { dn: som })]] };
    }
    const guid = row.dataset.gpo || row.dataset.gpolink, name = row.dataset.name;
    const common = [
      ['Modifier', () => go('gpo_view', { guid })],
      ['Paramètres ordinateur…', () => go('admx', { guid, scope: 'machine' })],
      ['Paramètres utilisateur…', () => go('admx', { guid, scope: 'user' })],
      ['Lecteurs réseau…', () => go('gpo_drives', { guid })]];
    if (row.dataset.gpolink) {
      const som = row.dataset.from, enf = row.dataset.enforced === '1', en = row.dataset.enabled === '1';
      const order = +row.dataset.order, count = +row.dataset.count;
      return { title: name, items: [...common, SEP,
        [enf ? 'Ne plus appliquer (enforced)' : 'Appliqué (enforced)', () => OWR.run({ op: 'gpo_linkflag', guid, target: som, flag: 'enforced', on: enf ? '0' : '1' })],
        [en ? 'Désactiver le lien' : 'Activer le lien', () => OWR.run({ op: 'gpo_linkflag', guid, target: som, flag: 'disabled', on: en ? '1' : '0' })],
        ...(order > 1 ? [['Monter (priorité plus haute)', () => OWR.run({ op: 'gpo_order', guid, target: som, dir: 'up' })]] : []),
        ...(order < count ? [['Descendre', () => OWR.run({ op: 'gpo_order', guid, target: som, dir: 'down' })]] : []),
        SEP,
        ['Supprimer le lien', () => OWR.run({ op: 'gpo_unlink', guid, target: som, name }), 'danger']] };
    }
    const flags = String(+row.dataset.flags || 0);
    return { title: name, items: [...common, SEP,
      ['Renommer…', () => renameGpo(guid, name)],
      ['État de la GPO…', () => statusGpo(guid, name, flags)],
      ['Sauvegarder (.tar.gz)', () => backupGpo(guid)],
      SEP,
      ['Supprimer la GPO…', () => deleteGpo(guid, name), 'danger']] };
  }

  async function createGpo(som, somName) {
    const fd = await dialog(som ? 'Nouvelle GPO liée à « ' + somName + ' »' : 'Nouvelle GPO', '<label>Nom<input name="name" required placeholder="ex. Lecteurs Comptabilité"></label>', 'Créer');
    if (fd && fd.get('name').trim()) OWR.run({ op: 'gpo_create', name: fd.get('name').trim(), target: som });
  }
  async function linkExisting(som, somName) {
    const data = await (await fetch(url('api', { kind: 'gpos' }), { credentials: 'same-origin' })).json();
    const opts = (data.items || []).map(g => `<option value="${esc(g.guid)}">${esc(g.name)}</option>`).join('');
    const fd = await dialog('Lier une GPO à « ' + somName + ' »', `<label>GPO<select name="guid">${opts}</select></label>`, 'Lier');
    if (fd) OWR.run({ op: 'gpo_link', guid: fd.get('guid'), target: som, name: (data.items || []).find(g => g.guid === fd.get('guid'))?.name || '' });
  }
  async function renameGpo(guid, name) {
    const fd = await dialog('Renommer la GPO', `<label>Nouveau nom<input name="name" value="${esc(name)}" required></label>`, 'Renommer');
    if (fd && fd.get('name').trim() && fd.get('name').trim() !== name) OWR.run({ op: 'gpo_rename', guid, name: fd.get('name').trim() });
  }
  async function statusGpo(guid, name, flags) {
    const fd = await dialog('État de « ' + name + ' »', STATUS.map(([v, l]) =>
      `<label class="check"><input type="radio" name="flags" value="${v}" ${v === flags ? 'checked' : ''}> ${esc(l)}</label>`).join(''), 'Appliquer');
    if (fd && fd.get('flags') !== flags) OWR.run({ op: 'gpo_status', guid, flags: fd.get('flags') });
  }
  async function deleteGpo(guid, name) {
    if (await confirmDel('Supprimer la GPO « ' + name + ' » ?', '<p class="small">Tous ses liens et ses paramètres seront supprimés.</p>')) OWR.run({ op: 'gpo_delete', guid });
  }
  function backupGpo(guid) {
    const f = document.createElement('form');
    f.method = 'post'; f.action = url('gpo_view', { guid });
    f.innerHTML = `<input type="hidden" name="_csrf" value="${esc(document.querySelector('meta[name=csrf]').content)}"><input type="hidden" name="action" value="backup">`;
    document.body.appendChild(f); f.submit(); f.remove();
  }

  // ======================================================================
  // DNS
  // ======================================================================
  function dnsMenu(e) {
    const row = e.target.closest('tr[data-dns-type], tr[data-dns-folder]');
    const node = !row && e.target.closest('.side .tv-row[data-zone], .side .tv-row[data-dnsroot]');
    if (!row && !node) return null;
    if (node && node.dataset.dnsroot) {
      return { title: node.textContent.trim(), items: [['Nouvelle zone…', () => { const d = document.querySelector('.side-form'); if (d) { d.open = true; d.querySelector('input')?.focus(); } }]] };
    }
    if (node) {
      const zone = node.dataset.zone;
      return { title: zone, items: [
        ['Ouvrir', () => go('dns', { zone })],
        ['Nouvel enregistrement…', () => go('dns', { zone, add: '1' })],
        ...(node.dataset.main === '1' ? [] : [SEP, ['Supprimer la zone…', async () => {
          if (await confirmDel('Supprimer la zone « ' + zone + ' » ?', '<p class="small">Tous ses enregistrements seront supprimés.</p>')) OWR.run({ op: 'dns_zone_delete', zone });
        }, 'danger']])] };
    }
    const d = row.dataset;
    if (!d.dnsType) return { title: d.name, items: [['Ouvrir', () => { location.href = d.dnsFolder; }]] };
    const rec = { zone: d.dnsZone, name: d.dnsName, type: d.dnsType, data: d.dnsData };
    const items = [];
    if (d.dnsFolder) items.push(['Ouvrir le dossier', () => { location.href = d.dnsFolder; }], SEP);
    if (rec.type !== 'SOA') {
      items.push(['Modifier…', () => editRecord(rec, d.dnsLabel)]);
    }
    items.push(['Copier la valeur', () => navigator.clipboard?.writeText(rec.type === 'TXT' ? rec.data.replace(/^"|"$/g, '') : rec.data.split(' ')[0]).then(() => OWR.toast({ ok: true, msg: 'Valeur copiée.' }))]);
    items.push(['Ajouter un enregistrement ici…', () => focusAdd(rec)]);
    if (rec.type !== 'SOA') items.push(SEP, ['Supprimer', () => OWR.run({ op: 'dns_delete', ...rec }), 'danger']);
    return { title: rec.type + ' — ' + d.dnsLabel, items };
  }

  async function editRecord(rec, label) {
    const show = rec.type === 'TXT' ? rec.data.replace(/^"|"$/g, '').replace(/\\"/g, '"') : rec.data;
    const hint = { MX: 'serveur priorité', SRV: 'cible port priorité poids' }[rec.type] || '';
    const fd = await dialog('Modifier ' + rec.type + ' « ' + label + ' »',
      `<label>Valeur${hint ? ' (' + hint + ')' : ''}<input name="data" value="${esc(show)}" required></label>`, 'Enregistrer');
    if (fd && fd.get('data').trim() && fd.get('data').trim() !== show) OWR.run({ op: 'dns_update', zone: rec.zone, name: rec.name, type: rec.type, old: rec.data, data: fd.get('data').trim() });
  }

  function focusAdd(rec) {
    const input = document.getElementById('rname'), type = document.getElementById('rtype');
    if (!input) return;
    const base = document.querySelector('input[name=base]')?.value || '@';
    let rel = rec.name === base || rec.name === '@' ? '' : rec.name;
    if (base !== '@' && rel.endsWith('.' + base)) rel = rel.slice(0, -(base.length + 1));
    input.value = rel;
    if (type && rec.type !== 'SOA') { type.value = rec.type; type.dispatchEvent(new Event('change')); }
    input.closest('section')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    document.getElementById('rdata')?.focus();
  }

  // Ouverture directe du formulaire d'ajout (?add=1)
  if (section === 'dns' && new URLSearchParams(location.search).get('add') === '1') {
    document.addEventListener('DOMContentLoaded', () => document.getElementById('rdata')?.focus());
  }
})();
