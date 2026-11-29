<?php
// Recherche pour l'autocomplétion et la fenêtre de sélection
//   index.php?p=api&kind=group|member&q=texte   (q vide autorisé : liste)
header('Content-Type: application/json; charset=utf-8');
$q = get('q');
if (in_array(get('kind'), ['admxsearch', 'gpos'], true) && !can('view.gpo')) {
    http_response_code(403); echo json_encode(['items' => [], 'msg' => 'Accès non autorisé pour votre rôle.']); exit;
}
if (get('kind') === 'admxsearch') {
    $idx = admx()->index();
    $out = [];
    if ($idx && $q !== '') {
        $sc = in_array(get('sc'), ['machine', 'user'], true) ? get('sc') : 'both';
        $words = Admx::words($q);
        foreach (Admx::search($idx, $q, 'both', null, '', 10) as $hit) {
            $p = $idx['pols'][$hit['id']];
            $out[] = ['id' => $hit['id'], 'html' => Admx::highlight($p['name'], $words),
                      'path' => implode(' › ', array_column(Admx::catPath($idx, $p['parent']), 'name')),
                      'scope' => $p['class'] === 'Machine' ? 'machine' : ($p['class'] === 'User' ? 'user' : $sc),
                      'cls' => $p['class'] === 'Both' ? 'Ord. + Util.' : ($p['class'] === 'Machine' ? 'Ordinateur' : 'Utilisateur')];
        }
    }
    echo json_encode(['items' => $out], JSON_UNESCAPED_UNICODE);
    exit;
}
if (get('kind') === 'gpos') {
    $out = [];
    foreach (gpo()->all() as $x) $out[] = ['guid' => $x['cn'][0], 'name' => $x['displayname'][0] ?? $x['cn'][0], 'flags' => (int)($x['flags'][0] ?? 0)];
    echo json_encode(['items' => $out], JSON_UNESCAPED_UNICODE);
    exit;
}
$kind = in_array(get('kind'), ['group', 'member', 'user', 'computer'], true) ? get('kind') : 'member';
$limit = $kind === 'group' ? 1000 : ($q === '' ? 150 : 300);
$list = ad()->find($q, $limit, $kind);
$out = [];
foreach ($list as $o) {
    $t = AD::typeOf($o);
    $gt = (int)($o['grouptype'][0] ?? 0) & 0xFFFFFFFF;
    $out[] = [
        'dn'       => $o['dn'],
        'sam'      => $o['samaccountname'][0] ?? '',
        'name'     => $o['name'][0] ?? $o['cn'][0] ?? '',
        'type'     => $t,
        'typeLabel'=> $t === 'group' ? AD::groupTypeLabel($gt) : AD::typeLabel($t),
        'security' => $t === 'group' ? (bool)($gt & AD::GT_SECURITY) : null,
        'desc'     => $o['description'][0] ?? '',
        'where'    => AD::parentDn($o['dn']),
        'disabled' => in_array($t, ['user', 'computer'], true) && ((int)($o['useraccountcontrol'][0] ?? 0) & AD::UAC_DISABLED),
    ];
}
usort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
echo json_encode(['items' => $out, 'truncated' => count($list) >= $limit], JSON_UNESCAPED_UNICODE);
exit;
