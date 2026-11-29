<?php
declare(strict_types=1);

function page_start(string $title, string $section = ''): void
{
    $app = h(cfg('app_name', 'OpenWebRSAT'));
    $nav = [
        'aduc'   => ['aduc', 'Utilisateurs et ordinateurs'],
        'cleanup'=> ['cleanup', 'Ménage'],
        'dns'    => ['dns', 'DNS'],
        'gpo'    => ['gpo', 'Stratégies de groupe'],
        'domain' => ['domain', 'Domaine'],
        'health' => ['dcs', 'Contrôleurs'],
        'admin'  => ['audit', 'Administration'],
    ];
    $nav = array_filter($nav, fn($n) => Roles::PAGES[$n[0]] === null || can(Roles::PAGES[$n[0]]));
    echo "<!DOCTYPE html>\n<html lang=\"fr\"><head><meta charset=\"utf-8\">"
       . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">"
       . "<title>" . h($title) . " — $app</title>"
       . "<meta name=\"csrf\" content=\"" . h(csrf_token()) . "\">"
       . "<meta name=\"section\" content=\"" . h($section) . "\">"
       . "<meta name=\"caps\" content=\"" . h(json_encode(array_values($_SESSION['caps'] ?? []))) . "\">"
       . "<link rel=\"stylesheet\" href=\"assets/style.css\"><script src=\"assets/app.js\" defer></script><script src=\"assets/dnd.js\" defer></script><script src=\"assets/picker.js\" defer></script><script src=\"assets/ctxmenu.js\" defer></script></head><body>";
    if (!empty($_SESSION['auth'])) {
        echo '<header class="top"><a class="brand" href="index.php">' . $app . '</a><nav>';
        foreach ($nav as $k => [$p, $label]) {
            echo '<a href="' . h(url($p)) . '"' . ($section === $k ? ' class="active"' : '') . '>' . h($label) . '</a>';
        }
        echo '</nav><div class="who"><span title="' . h($_SESSION['auth']['user']) . '">' . h($_SESSION['display'] ?? $_SESSION['auth']['user'])
           . (!empty($_SESSION['role']) ? ' <span class="role-tag">' . h($_SESSION['role']) . '</span>' : '') . '</span>'
           . '<form method="post" action="' . h(url('logout')) . '">' . csrf_field() . '<button class="link">Déconnexion</button></form></div></header>';
    }
    $wc = Roles::WRITE[(string)($GLOBALS['page'] ?? '')] ?? '';
    echo '<main' . ($wc !== '' ? ' data-writecap="' . h($wc) . '"' : '') . '>';
    foreach (flashes() as [$type, $msg]) echo '<div class="flash ' . h($type) . '">' . h($msg) . '</div>';
}

function page_end(): void
{
    echo '</main><footer>' . h(cfg('app_name')) . ' · ' . h(cfg('realm')) . ' · ' . h(cfg('dc_host')) . '</footer></body></html>';
}

function icon(string $type): string
{
    $map = ['user' => 'user', 'computer' => 'computer', 'group' => 'group', 'ou' => 'ou', 'container' => 'container',
            'domain' => 'domain', 'contact' => 'contact', 'other' => 'container', 'gpo' => 'gpo', 'zone' => 'zone',
            'disabled' => 'disabled', 'setting' => 'setting', 'server' => 'server', 'reverse' => 'reverse', 'check' => 'check'];
    return svg_icon($map[$type] ?? 'container');
}

/** Bouton POST autonome (avec confirmation optionnelle) */
function post_button(string $action, string $label, array $fields = [], string $confirm = '', string $class = '', string $page = '', string $cap = ''): string
{
    $h = '<form method="post" class="inline"' . ($page ? ' action="' . h($page) . '"' : '') . ($cap !== '' ? ' data-cap="' . h($cap) . '"' : '')
       . ($confirm ? ' data-confirm="' . h($confirm) . '"' : '') . '>' . csrf_field()
       . '<input type="hidden" name="action" value="' . h($action) . '">';
    foreach ($fields as $k => $v) $h .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    return $h . '<button class="btn ' . h($class) . '">' . h($label) . '</button></form>';
}

// ---------------------------------------------------------------------------
// Arborescence (composant commun ADUC / GPO / ADMX / DNS)
// ---------------------------------------------------------------------------
function svg_icon(string $name): string
{
    static $P = [
        'folder'    => '<path class="f1" d="M1.75 3.5c0-.55.45-1 1-1h3.4c.27 0 .52.1.71.29L8.1 4h5.15c.55 0 1 .45 1 1v7.25c0 .55-.45 1-1 1H2.75c-.55 0-1-.45-1-1z"/>',
        'folder-open' => '<path class="f2" d="M1.75 3.5c0-.55.45-1 1-1h3.4c.27 0 .52.1.71.29L8.1 4h5.15c.55 0 1 .45 1 1v1H4.6c-.43 0-.82.28-.95.69L1.75 12.4z"/><path class="f1" d="M3.65 7.19c.13-.41.52-.69.95-.69h9.9c.68 0 1.16.67.95 1.31l-1.4 4.25c-.14.41-.52.69-.95.69H2.2c-.34 0-.58-.33-.47-.66z"/>',
        'ou'        => '<path class="f1" d="M1.75 3.5c0-.55.45-1 1-1h3.4c.27 0 .52.1.71.29L8.1 4h5.15c.55 0 1 .45 1 1v7.25c0 .55-.45 1-1 1H2.75c-.55 0-1-.45-1-1z"/><rect class="f3" x="6" y="7" width="4.5" height="4" rx=".8"/>',
        'container' => '<rect class="c1" x="2" y="3" width="12" height="10.5" rx="1.5"/><path class="c2" d="M2 6h12"/>',
        'domain'    => '<circle class="d1" cx="8" cy="8" r="6.25"/><path class="d2" d="M1.75 8h12.5M8 1.75c1.8 1.7 2.7 3.8 2.7 6.25S9.8 12.55 8 14.25M8 1.75C6.2 3.45 5.3 5.55 5.3 8s.9 4.55 2.7 6.25"/>',
        'gpo'       => '<path class="g1" d="M3.5 1.75h6l3 3v9c0 .28-.22.5-.5.5H3.5a.5.5 0 0 1-.5-.5v-11.5c0-.28.22-.5.5-.5z"/><path class="g2" d="M5.25 8h5.5M5.25 10.5h5.5M5.25 5.5h2.5"/>',
        'check'     => '<circle class="k1" cx="8" cy="8" r="6.5"/><path class="k2" d="M5 8.2l2 2 4-4.2"/>',
        'zone'      => '<circle class="d1" cx="8" cy="8" r="6.25"/><path class="d2" d="M1.75 8h12.5M8 1.75c1.8 1.7 2.7 3.8 2.7 6.25S9.8 12.55 8 14.25M8 1.75C6.2 3.45 5.3 5.55 5.3 8s.9 4.55 2.7 6.25"/>',
        'reverse'   => '<circle class="r1" cx="8" cy="8" r="6.5"/><path class="r2" d="M5 6.5h6l-2-2M11 9.5H5l2 2"/>',
        'server'    => '<rect class="c1" x="2.5" y="2" width="11" height="5" rx="1.2"/><rect class="c1" x="2.5" y="9" width="11" height="5" rx="1.2"/><circle class="s3" cx="5" cy="4.5" r=".9"/><circle class="s3" cx="5" cy="11.5" r=".9"/>',
        'user'      => '<circle class="u1" cx="8" cy="5.2" r="3"/><path class="u1" d="M2.5 14c0-3 2.5-5 5.5-5s5.5 2 5.5 5z"/>',
        'group'     => '<circle class="u2" cx="11" cy="5.5" r="2.3"/><path class="u2" d="M8.2 13.5c.2-2.3 1.4-4 3.3-4 2 0 3.2 1.7 3.3 4z"/><circle class="u1" cx="6" cy="5.2" r="2.7"/><path class="u1" d="M1.2 14c0-2.8 2.1-4.6 4.8-4.6s4.8 1.8 4.8 4.6z"/>',
        'computer'  => '<rect class="m1" x="1.75" y="2.5" width="12.5" height="8.5" rx="1.2"/><rect class="m2" x="3" y="3.75" width="10" height="6" rx=".4"/><path class="m3" d="M5.5 14h5M8 11v3"/>',
        'contact'   => '<rect class="c1" x="2.5" y="1.75" width="11" height="12.5" rx="1.5"/><circle class="u1" cx="8" cy="6.5" r="2"/><path class="u1" d="M4.8 12c.3-1.8 1.6-2.8 3.2-2.8s2.9 1 3.2 2.8z"/>',
        'disabled'  => '<circle class="u3" cx="8" cy="5.2" r="3"/><path class="u3" d="M2.5 14c0-3 2.5-5 5.5-5s5.5 2 5.5 5z"/><circle class="x1" cx="12" cy="11.5" r="3.2"/><path class="x2" d="M10.6 10.1l2.8 2.8"/>',
        'gear'      => '<path class="gr" d="M6.9 1.5h2.2l.35 1.7c.4.15.78.37 1.12.64l1.65-.55 1.1 1.9-1.3 1.15c.07.43.07.87 0 1.3l1.3 1.15-1.1 1.9-1.65-.55c-.34.27-.72.49-1.12.64l-.35 1.7H6.9l-.35-1.7a4.6 4.6 0 0 1-1.12-.64l-1.65.55-1.1-1.9 1.3-1.15a4.2 4.2 0 0 1 0-1.3L2.68 5.2l1.1-1.9 1.65.55c.34-.27.72-.49 1.12-.64z"/><circle class="gc" cx="8" cy="8" r="1.9"/>',
        'setting'   => '<path class="g1" d="M3.5 1.75h6l3 3v9c0 .28-.22.5-.5.5H3.5a.5.5 0 0 1-.5-.5v-11.5c0-.28.22-.5.5-.5z"/><path class="g3" d="M5.25 8h5.5M5.25 10.5h3.5"/>',
    ];
    return '<svg class="ic ic-' . h($name) . '" viewBox="0 0 16 16" aria-hidden="true">' . ($P[$name] ?? $P['folder']) . '</svg>';
}

/**
 * $nodes : liste de ['label','href','icon','sel'=>bool,'open'=>bool,'children'=>[...],'badge'=>?string]
 */
function tree_html(array $nodes, bool $root = true): string
{
    $h = '<ul class="tv' . ($root ? ' tv-root' : '') . '">';
    foreach ($nodes as $n) {
        $kids = $n['children'] ?? [];
        $icon = $n['icon'] ?? 'folder';
        $iconHtml = $icon === 'folder' && $kids
            ? '<span class="ic-closed">' . svg_icon('folder') . '</span><span class="ic-open">' . svg_icon('folder-open') . '</span>'
            : svg_icon($icon);
        $link = '<a class="tv-link" draggable="false" href="' . h($n['href']) . '" title="' . h($n['label']) . '">' . $iconHtml
              . '<span class="tv-label">' . h($n['label']) . '</span>'
              . (isset($n['badge']) && $n['badge'] !== '' ? '<span class="tv-badge">' . h($n['badge']) . '</span>' : '') . '</a>';
        $cls = 'tv-row' . (!empty($n['sel']) ? ' sel' : '');
        $drop = isset($n['drop']) ? ' data-drop="' . h($n['drop']) . '" data-drop-name="' . h($n['label']) . '"' : '';
        foreach ($n['attrs'] ?? [] as $k => $v) $drop .= ' data-' . h($k) . '="' . h($v) . '"';
        if (!empty($n['drag'])) $drop .= ' draggable="true" data-dn="' . h($n['drop'] ?? '') . '" data-name="' . h($n['label']) . '" data-type="ou"';
        if ($kids) {
            $h .= '<li><details' . (!empty($n['open']) ? ' open' : '') . '><summary class="' . $cls . '"' . $drop . '><span class="tv-tw" aria-hidden="true"></span>' . $link . '</summary>'
                . tree_html($kids, false) . '</details></li>';
        } else {
            $h .= '<li><div class="' . $cls . ' leaf"' . $drop . '><span class="tv-tw" aria-hidden="true"></span>' . $link . '</div></li>';
        }
    }
    return $h . '</ul>';
}

/** Arbre des conteneurs (OU / conteneurs) */
function render_tree(array $containers, string $baseDn, string $current, string $page, string $param = 'dn', array $extra = []): string
{
    $kids = [];
    foreach ($containers as $c) $kids[strtolower(AD::parentDn($c['dn']))][] = $c;
    $cur = strtolower($current);
    $build = function (string $dn, string $label, string $type) use (&$build, $kids, $cur, $page, $param, $extra): array {
        $k = strtolower($dn);
        $children = [];
        foreach ($kids[$k] ?? [] as $c) $children[] = $build($c['dn'], $c['name'][0] ?? AD::rdnValue($c['dn']), AD::typeOf($c));
        return [
            'label' => $label, 'href' => url($page, [$param => $dn] + $extra),
            'icon' => match ($type) { 'domain' => 'domain', 'ou' => 'ou', 'container' => 'container', default => 'folder' },
            'drop' => $dn, 'drag' => $type === 'ou' && $page === 'aduc', 'sel' => $cur === $k, 'open' => $cur === $k || str_ends_with($cur, ',' . $k) || $type === 'domain',
            'children' => $children,
        ];
    };
    return tree_html([$build($baseDn, (string)cfg('realm'), 'domain')]);
}

/** Select des conteneurs pour déplacement / création */
function container_options(array $containers, string $baseDn, string $selected = ''): string
{
    $opts = [['dn' => $baseDn, 'label' => cfg('realm')]];
    foreach ($containers as $c) {
        $rel = substr($c['dn'], 0, -strlen($baseDn) - 1);
        $parts = array_reverse(array_map(fn($p) => AD::rdnValue($p), preg_split('/(?<!\\\\),/', $rel)));
        $opts[] = ['dn' => $c['dn'], 'label' => cfg('realm') . '/' . implode('/', $parts)];
    }
    usort($opts, fn($a, $b) => strcasecmp($a['label'], $b['label']));
    $h = '';
    foreach ($opts as $o) $h .= '<option value="' . h($o['dn']) . '"' . (strcasecmp($o['dn'], $selected) === 0 ? ' selected' : '') . '>' . h($o['label']) . '</option>';
    return $h;
}

function breadcrumb(string $dn, string $baseDn, string $page = 'aduc'): string
{
    $crumbs = [];
    $d = $dn;
    while ($d !== '' && strlen($d) >= strlen($baseDn)) {
        $label = strcasecmp($d, $baseDn) === 0 ? cfg('realm') : AD::rdnValue($d);
        array_unshift($crumbs, '<a href="' . h(url($page, ['dn' => $d])) . '">' . h($label) . '</a>');
        if (strcasecmp($d, $baseDn) === 0) break;
        $d = AD::parentDn($d);
    }
    return '<div class="crumbs">' . implode(' › ', $crumbs) . '</div>';
}

function objects_table(array $list, bool $showPath = false, bool $dnd = false): string
{
    if (!$list) return '<p class="muted">Aucun objet.</p>';
    $h = '<table class="grid' . ($dnd ? ' dnd' : '') . '"><thead><tr>'
       . ($dnd ? '<th class="cb"><input type="checkbox" class="sel-all" title="Tout sélectionner"></th>' : '')
       . '<th>Nom</th><th>Type</th><th>Description</th>' . ($showPath ? '<th>Emplacement</th>' : '') . '<th class="act"></th></tr></thead><tbody>';
    foreach ($list as $o) {
        $t = AD::typeOf($o);
        $name = $o['name'][0] ?? $o['cn'][0] ?? AD::rdnValue($o['dn']);
        $disabled = in_array($t, ['user', 'computer'], true) && ((int)($o['useraccountcontrol'][0] ?? 0) & AD::UAC_DISABLED);
        $target = AD::isContainerType($t) ? url('aduc', ['dn' => $o['dn']]) : url('object', ['dn' => $o['dn']]);
        $typeLabel = AD::typeLabel($t);
        if ($t === 'group' && isset($o['grouptype'][0])) $typeLabel .= ' (' . AD::groupTypeLabel((int)$o['grouptype'][0]) . ')';
        $attrs = '';
        if ($dnd) {
            $attrs = ' draggable="true" data-dn="' . h($o['dn']) . '" data-name="' . h($name) . '" data-type="' . h($t) . '"'
                   . ' data-sam="' . h($o['samaccountname'][0] ?? '') . '"' . ($disabled ? ' data-disabled="1"' : '') . ((int)($o['lockouttime'][0] ?? 0) > 0 ? ' data-locked="1"' : '');
            if (in_array($t, ['ou', 'container'], true)) $attrs .= ' data-drop="' . h($o['dn']) . '" data-drop-name="' . h($name) . '"';
            if ($t === 'group') $attrs .= ' data-group="' . h($o['dn']) . '" data-drop-name="' . h($name) . '"';
        }
        $h .= '<tr' . ($disabled ? ' class="disabled"' : '') . $attrs . '>'
            . ($dnd ? '<td class="cb"><input type="checkbox" class="sel-cb" aria-label="Sélectionner ' . h($name) . '"></td>' : '')
            . '<td><a draggable="false" href="' . h($target) . '">' . icon($disabled ? 'disabled' : $t) . h($name) . '</a></td>'
            . '<td>' . h($typeLabel) . '</td><td>' . h($o['description'][0] ?? '') . '</td>'
            . ($showPath ? '<td class="small">' . h(AD::parentDn($o['dn'])) . '</td>' : '')
            . '<td class="act">' . (AD::isContainerType($t)
                ? '<a class="icon-btn" draggable="false" href="' . h(url('object', ['dn' => $o['dn']])) . '" title="Propriétés de « ' . h($name) . ' »" aria-label="Propriétés de ' . h($name) . '">' . svg_icon('gear') . '</a>'
                : '') . '</td></tr>';
    }
    return $h . '</tbody></table>';
}

/** En-tête commun des pages d'une GPO */
/** Onglets d'une GPO selon sa cible (Windows / Linux / les deux) */
function gpo_tabs(string $guid): array
{
    $t = GpoTarget::effective($guid);
    $win = $t !== 'linux'; $lin = $t !== 'windows';
    $tabs = ['gpo_view' => 'Vue d\'ensemble', 'admx' => 'Modèles d\'administration'];
    if ($win) $tabs += ['gpo_drives' => 'Lecteurs', 'gpo_printers' => 'Imprimantes', 'gpo_localgroups' => 'Groupes locaux',
                        'gpo_scripts' => $lin ? 'Scripts Windows' : 'Scripts'];
    if ($lin) $tabs['gpo_linux'] = 'Linux';
    return $tabs + ['gpo_security' => 'Filtrage de sécurité', 'gpo_report' => 'Rapport'];
}

function gpo_header(string $guid, string $name, string $current): void
{
    $tabs = gpo_tabs($guid) + ['gpo_linux' => 'Linux', 'gpo_drives' => 'Lecteurs', 'gpo_printers' => 'Imprimantes',
                                'gpo_localgroups' => 'Groupes locaux', 'gpo_scripts' => 'Scripts'];
    echo '<div class="crumbs"><a href="' . h(url('gpo')) . '">Objets de stratégie de groupe</a> › <a href="' . h(url('gpo_view', ['guid' => $guid])) . '">' . h($name) . '</a>'
       . ($current !== 'gpo_view' ? ' › ' . h($tabs[$current] ?? '') : '') . '</div>';
    echo '<div class="toolbar"><h1>' . icon('gpo') . h($name) . ' ' . GpoTarget::badge(GpoTarget::get($guid)) . '</h1></div>';
    gpo_subnav($guid, $current);
}

function gpo_subnav(string $guid, string $current): void
{
    $tabs = gpo_tabs($guid);
    $t = GpoTarget::effective($guid);
    // Onglet ouvert alors qu'il ne concerne pas la cible : prévenir plutôt que masquer
    $offWin = ['gpo_drives', 'gpo_printers', 'gpo_localgroups', 'gpo_scripts'];
    echo '<nav class="subnav">';
    foreach ($tabs as $p => $l) {
        $cls = ($p === $current ? 'active ' : '') . ($p === 'gpo_linux' ? 'tab-lin' : (in_array($p, $offWin, true) ? 'tab-win' : ''));
        echo '<a href="' . h(url($p, ['guid' => $guid])) . '"' . (trim($cls) !== '' ? ' class="' . trim($cls) . '"' : '') . '>' . h($l) . '</a>';
    }
    echo '</nav>';
    if (!isset($tabs[$current])) {
        $msg = $current === 'gpo_linux'
            ? 'Cette GPO est classée « Windows » : les réglages Linux ci-dessous ne seront appliqués que si des postes Linux sont dans les OU où elle est liée.'
            : 'Cette GPO est classée « Linux » : les postes Linux ignorent ces réglages Windows.';
        echo '<div class="flash warn">' . h($msg) . ' <a href="' . h(url('gpo_view', ['guid' => $guid])) . '">Changer la cible</a></div>';
    }
}
