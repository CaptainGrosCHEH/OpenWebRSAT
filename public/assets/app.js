// Droits de l'utilisateur (masquage des actions non autorisées — le serveur contrôle de toute façon)
window.OWRCAN = (() => {
  let caps = [];
  try { caps = JSON.parse(document.querySelector('meta[name=caps]')?.content || '[]'); } catch (e) {}
  return c => !c || caps.includes('*') || caps.includes(c);
})();
document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('[data-cap]').forEach(el => { if (!OWRCAN(el.dataset.cap)) el.remove(); });
  const main = document.querySelector('main[data-writecap]');
  if (main && !OWRCAN(main.dataset.writecap)) {
    main.querySelectorAll('form[method=post]:not([data-cap]), [data-run]:not([data-cap]), [data-picker]:not([data-cap]), .side-form').forEach(el => el.remove());
    main.querySelectorAll('[draggable="true"]').forEach(el => el.removeAttribute('draggable'));
    document.body.classList.add('readonly');
  }
  if (!OWRCAN('objects.manage')) {
    document.querySelectorAll('table.dnd tr[draggable], .tv-row[draggable]').forEach(el => el.removeAttribute('draggable'));
  }
});

// OpenWebRSAT — comportements légers (aucune dépendance)
document.addEventListener('DOMContentLoaded', () => {
  // Confirmation avant les actions sensibles
  document.querySelectorAll('form[data-confirm]').forEach(f => {
    f.addEventListener('submit', e => { if (!confirm(f.dataset.confirm)) e.preventDefault(); });
  });

  // Nom complet = Prénom + Nom (tant que l'utilisateur ne l'a pas modifié à la main)
  const full = document.getElementById('fullname');
  if (full) {
    let touched = false;
    full.addEventListener('input', () => { touched = true; });
    document.querySelectorAll('[data-fullname]').forEach(i => i.addEventListener('input', () => {
      if (touched) return;
      const g = document.querySelector('[name=givenName]').value.trim();
      const s = document.querySelector('[name=sn]').value.trim();
      full.value = (g + ' ' + s).trim();
    }));
  }

  // Autocomplétion (utilisateurs / groupes / ordinateurs)
  document.querySelectorAll('input[data-autocomplete]').forEach(inp => {
    const dl = document.getElementById(inp.getAttribute('list'));
    let timer = null, last = '';
    inp.addEventListener('input', () => {
      clearTimeout(timer);
      const q = inp.value.trim();
      if (q.length < 2 || q === last) return;
      timer = setTimeout(async () => {
        last = q;
        try {
          const r = await fetch('index.php?p=api&kind=' + encodeURIComponent(inp.dataset.autocomplete) + '&q=' + encodeURIComponent(q),
                                { credentials: 'same-origin' });
          const raw = await r.json();
          const data = Array.isArray(raw) ? raw : (raw.items || []);
          dl.innerHTML = '';
          data.forEach(o => {
            const opt = document.createElement('option');
            opt.value = o.sam;
            opt.label = o.name + ' — ' + (o.typeLabel || o.type);
            dl.appendChild(opt);
          });
        } catch (e) { /* silencieux */ }
      }, 250);
    });
  });

  // Aide contextuelle des types DNS
  const rtype = document.getElementById('rtype'), rdata = document.getElementById('rdata'), hint = document.getElementById('rhint');
  if (rtype && rdata && hint) {
    const H = {
      A:     ['192.168.1.20', 'A : adresse IPv4.'],
      AAAA:  ['2001:db8::20', 'AAAA : adresse IPv6.'],
      CNAME: ['serveur.corp.lan', 'CNAME : nom canonique (alias vers un autre nom).'],
      MX:    ['mail.corp.lan 10', 'MX : « serveur priorité ».'],
      TXT:   ['v=spf1 mx -all', 'TXT : texte libre (les guillemets sont ajoutés automatiquement).'],
      PTR:   ['poste1.corp.lan', 'PTR : nom d\'hôte (zones inverses ; le nom est le dernier octet, ex. 20).'],
      SRV:   ['srv.corp.lan 443 0 100', 'SRV : « cible port priorité poids » ; nom du type _service._tcp.'],
      NS:    ['dc2.corp.lan', 'NS : serveur de noms faisant autorité.'],
    };
    const upd = () => { const v = H[rtype.value] || ['', '']; rdata.placeholder = v[0]; hint.textContent = v[1]; };
    rtype.addEventListener('change', upd); upd();
  }
});

// Éditeur ADMX : les options ne sont actives que si « Activé » est coché
document.addEventListener('DOMContentLoaded', () => {
  const opts = document.getElementById('admx-options');
  if (!opts) return;
  document.querySelectorAll('input[name=state]').forEach(r => r.addEventListener('change', () => {
    opts.disabled = document.querySelector('input[name=state]:checked').value !== 'enabled';
  }));
});

// Arborescence : centre l'élément sélectionné et mémorise la largeur du panneau
document.addEventListener('DOMContentLoaded', () => {
  const side = document.querySelector('.side');
  if (!side) return;
  const key = 'owr.side.' + (side.classList.contains('side-wide') ? 'wide' : 'std');
  try { const w = localStorage.getItem(key); if (w && window.innerWidth > 900) side.style.width = w; } catch (e) {}
  const sel = side.querySelector('.tv-row.sel');
  if (sel) {
    const top = sel.getBoundingClientRect().top - side.getBoundingClientRect().top;
    if (top > side.clientHeight - 40) side.scrollTop = top - side.clientHeight / 2;
  }
  if (window.ResizeObserver) {
    let t; new ResizeObserver(() => { clearTimeout(t); t = setTimeout(() => {
      try { if (window.innerWidth > 900) localStorage.setItem(key, side.style.width || (side.offsetWidth + 'px')); } catch (e) {}
    }, 300); }).observe(side);
  }
});

// Rafraîchissement automatique (opérations en cours)
document.addEventListener('DOMContentLoaded', () => {
  const el = document.querySelector('[data-autorefresh]');
  if (el) setTimeout(() => location.reload(), (parseInt(el.dataset.autorefresh, 10) || 5) * 1000);
});

// Générateur de mot de passe (complexité AD, sans caractères ambigus)
document.addEventListener('click', e => {
  const gen = e.target.closest('[data-genpwd]');
  const cp = e.target.closest('[data-copy]');
  if (gen) {
    const sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!#$%*+-=?@_'];
    const all = sets.join('');
    const rnd = n => { const a = new Uint32Array(1); crypto.getRandomValues(a); return a[0] % n; };
    const chars = sets.map(s => s[rnd(s.length)]);
    while (chars.length < 14) chars.push(all[rnd(all.length)]);
    for (let i = chars.length - 1; i > 0; i--) { const j = rnd(i + 1); [chars[i], chars[j]] = [chars[j], chars[i]]; }
    const pwd = chars.join('');
    const form = gen.closest('form');
    form.querySelectorAll('input[name=password], input[name=password2]').forEach(i => { i.value = pwd; });
    const box = gen.parentElement;
    const out = box.querySelector('.genpwd-out'); out.textContent = pwd; out.hidden = false;
    box.querySelector('[data-copy]').hidden = false;
  }
  if (cp) {
    const txt = cp.dataset.copy ? (document.querySelector(cp.dataset.copy)?.textContent || '') : (cp.parentElement.querySelector('.genpwd-out')?.textContent || '');
    navigator.clipboard?.writeText(txt).then(() => { cp.textContent = 'Copié ✓'; setTimeout(() => { cp.textContent = 'Copier'; }, 1500); });
  }
});

// Recherche de paramètres ADMX : suggestions pendant la frappe
document.addEventListener('DOMContentLoaded', () => {
  const input = document.querySelector('[data-admx-search]');
  if (!input) return;
  const form = input.form;
  const guid = form.querySelector('[name=guid]').value;
  const scope = form.querySelector('[name=scope]').value;
  const box = document.createElement('div');
  box.className = 'suggest'; box.hidden = true; box.setAttribute('role', 'listbox');
  input.parentNode.style.position = 'relative';
  input.after(box);
  input.setAttribute('aria-autocomplete', 'list');
  let timer = null, items = [], active = -1, last = '';
  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const link = it => 'index.php?' + new URLSearchParams({ p: 'admx', guid, scope: it.scope, pol: it.id });
  const render = () => {
    if (!items.length) { box.hidden = true; return; }
    box.innerHTML = items.map((it, i) => `<a href="${esc(link(it))}" class="${i === active ? 'on' : ''}" role="option">
        <span class="sg-name">${it.html}</span><span class="sg-meta">${esc(it.cls)} · ${esc(it.path)}</span></a>`).join('')
      + `<button type="button" class="sg-all">Tous les résultats pour « ${esc(input.value.trim())} » ↵</button>`;
    box.hidden = false;
    box.querySelector('.sg-all').onclick = () => form.submit();
  };
  input.addEventListener('input', () => {
    clearTimeout(timer);
    const q = input.value.trim();
    if (q.length < 2) { items = []; render(); return; }
    timer = setTimeout(async () => {
      if (q === last) return;
      last = q;
      try {
        const r = await fetch('index.php?' + new URLSearchParams({ p: 'api', kind: 'admxsearch', q, sc: scope }), { credentials: 'same-origin' });
        items = (await r.json()).items || [];
      } catch (e) { items = []; }
      active = -1; render();
    }, 160);
  });
  input.addEventListener('keydown', e => {
    if (box.hidden) return;
    if (e.key === 'ArrowDown') { e.preventDefault(); active = Math.min(active + 1, items.length - 1); render(); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); active = Math.max(active - 1, -1); render(); }
    else if (e.key === 'Enter' && active >= 0) { e.preventDefault(); location.href = link(items[active]); }
    else if (e.key === 'Escape') { box.hidden = true; }
  });
  document.addEventListener('click', e => { if (!box.contains(e.target) && e.target !== input) box.hidden = true; });
  input.addEventListener('focus', () => { if (items.length) box.hidden = false; });
});

// Rôles : afficher les délégations de l'OU choisie
document.addEventListener('click', e => {
  const a = e.target.closest('#deleg-show');
  if (!a) return;
  e.preventDefault();
  location.href = 'index.php?' + new URLSearchParams({ p: 'roles', ou: document.getElementById('deleg-ou').value });
});

// Actions groupées (page Ménage) et listes auto-validées
document.addEventListener('click', e => {
  const b = e.target.closest('[data-bulk]');
  if (!b) return;
  const items = Array.from(document.querySelectorAll('table.dnd tr[data-dn]')).filter(r => r.querySelector('.sel-cb')?.checked).map(r => r.dataset.dn);
  if (!items.length) return;
  if (b.dataset.confirmBulk && !confirm(b.dataset.confirmBulk + ' (' + items.length + ')')) return;
  window.OWR.run({ op: b.dataset.bulk, items, ...JSON.parse(b.dataset.extra || '{}') });
});
document.addEventListener('change', e => { if (e.target.matches('[data-autosubmit]')) e.target.form.submit(); });

// Impression et confirmations sur boutons
document.addEventListener('click', e => {
  if (e.target.closest('[data-print]')) { window.print(); return; }
  const c = e.target.closest('[data-confirm-click]');
  if (c && !confirm(c.dataset.confirmClick)) e.preventDefault();
});

// ---------------------------------------------------------------------------
// Arborescence : mémorise les nœuds ouverts/fermés, la largeur et le défilement du
// panneau de gauche, pour les retrouver après un rechargement (déplacement, action…)
// ---------------------------------------------------------------------------
(() => {
  const KEY = 'owr.tree.open', POS = 'owr.pos';
  const load = (k, d) => { try { return JSON.parse(sessionStorage.getItem(k)) ?? d; } catch (e) { return d; } };
  const save = (k, v) => { try { sessionStorage.setItem(k, JSON.stringify(v)); } catch (e) {} };
  const nodeKey = det => { const s = det.querySelector(':scope > summary'); return s && (s.dataset.drop || s.querySelector('a')?.getAttribute('href')); };
  const section = () => document.querySelector('meta[name=section]')?.content || '';

  document.addEventListener('DOMContentLoaded', () => {
    const side = document.querySelector('.side');
    const state = load(KEY, {});
    document.querySelectorAll('.side details').forEach(det => {
      const k = nodeKey(det);
      if (!k) return;
      // Le chemin vers l'élément sélectionné reste toujours ouvert
      if (det.querySelector('.tv-row.sel')) det.open = true;
      else if (k in state) det.open = state[k];
      det.addEventListener('toggle', () => { const s = load(KEY, {}); s[k] = det.open; save(KEY, s); });
    });
    // Mémoriser aussi les nœuds ouverts par le serveur (chemin de l'UO affichée) :
    // en cliquant sur une autre UO, ils restent ouverts au lieu de se replier
    const snap = load(KEY, {});
    document.querySelectorAll('.side details').forEach(det => { const k = nodeKey(det); if (k) snap[k] = det.open; });
    save(KEY, snap);
    const pos = load(POS, null);
    if (side && pos && pos.section === section()) {
      if (pos.sideW) side.style.width = pos.sideW + 'px';
      side.scrollTop = pos.sideTop || 0;
    }
    if (pos && pos.url === location.href) window.scrollTo(0, pos.y || 0);
    // L'élément sélectionné doit rester visible dans le panneau
    const sel = side && side.querySelector('.tv-row.sel');
    if (side && sel) {
      const r = sel.getBoundingClientRect(), b = side.getBoundingClientRect();
      if (r.top < b.top || r.bottom > b.bottom) sel.scrollIntoView({ block: 'center' });
    }
  });

  window.addEventListener('pagehide', () => {
    const side = document.querySelector('.side');
    save(POS, { url: location.href, y: window.scrollY, section: section(),
                sideTop: side ? side.scrollTop : 0, sideW: side && side.style.width ? side.offsetWidth : 0 });
  });
})();
