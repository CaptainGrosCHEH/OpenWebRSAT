<?php
// Administration > Journal d'audit
$f = ['q' => get('q'), 'user' => get('user'), 'cat' => get('cat'), 'from' => get('from'), 'to' => get('to')];
if (!array_key_exists($f['cat'], Audit::LABELS)) $f['cat'] = '';

if (get('export') === '1') {
    $rows = Audit::read($f, 100000);
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="audit-' . date('Ymd-His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['date', 'utilisateur', 'adresse_ip', 'action', 'cible', 'details', 'resultat'], ';', '"', '');
    foreach ($rows as $r) {
        fputcsv($out, csv_safe([date('Y-m-d H:i:s', strtotime($r['ts'])), $r['user'], $r['ip'], Audit::describe($r), $r['target'],
            is_array($r['details']) ? json_encode($r['details'], JSON_UNESCAPED_UNICODE) : (string)$r['details'], $r['ok'] ? 'OK' : 'ECHEC']), ';', '"', '');
    }
    exit;
}

$rows = Audit::read($f, 500);
$fmtDetails = function ($d): string {
    if (is_string($d)) return h($d);
    if (!$d) return '';
    $h = '<dl class="audit-kv">';
    foreach ($d as $k => $v) {
        if (is_array($v) && count($v) === 2 && array_is_list($v)) $v = ($v[0] === '' ? '∅' : $v[0]) . ' → ' . ($v[1] === '' ? '∅' : $v[1]);
        elseif (is_array($v)) $v = json_encode($v, JSON_UNESCAPED_UNICODE);
        $h .= '<dt>' . h($k) . '</dt><dd>' . h((string)$v) . '</dd>';
    }
    return $h . '</dl>';
};
$targetLabel = function (string $t): string {
    if (preg_match('/^(CN|OU|DC)=/i', $t)) return AD::rdnValue($t);
    return $t;
};

page_start('Journal d\'audit', 'admin');
?>
<div class="toolbar">
  <h1><?= icon('setting') ?>Administration</h1>
  <div class="tabs">
    <a class="active" href="<?= h(url('audit')) ?>">Journal d'audit</a>
    <?php if (can('roles')): ?><a href="<?= h(url('roles')) ?>">Rôles et délégation</a><?php endif; ?>
  </div>
</div>

<section class="panel">
  <form method="get" action="index.php" class="audit-filters">
    <input type="hidden" name="p" value="audit">
    <input name="q" value="<?= h($f['q']) ?>" placeholder="Rechercher (cible, détail…)">
    <input name="user" value="<?= h($f['user']) ?>" placeholder="Utilisateur">
    <select name="cat"><option value="">Toutes les catégories</option>
      <?php foreach (Audit::LABELS as $k => $l) echo '<option value="' . $k . '"' . ($f['cat'] === $k ? ' selected' : '') . '>' . h($l) . '</option>'; ?></select>
    <label class="small">Du <input type="date" name="from" value="<?= h($f['from']) ?>"></label>
    <label class="small">au <input type="date" name="to" value="<?= h($f['to']) ?>"></label>
    <button class="btn primary">Filtrer</button>
    <a class="btn" href="<?= h(url('audit')) ?>">Réinitialiser</a>
    <a class="btn" href="<?= h(url('audit', array_filter($f) + ['export' => '1'])) ?>">Exporter (CSV)</a>
  </form>
</section>

<?php if (!$rows): ?>
  <div class="empty-state">Aucune entrée<?= array_filter($f) ? ' pour ces filtres' : '' ?>.<br><span class="small muted">Chaque modification faite dans l'outil (et chaque connexion) est enregistrée ici.</span></div>
<?php else: ?>
  <p class="small muted"><?= count($rows) ?><?= count($rows) >= 500 ? '+ (500 plus récentes affichées — affinez ou exportez)' : '' ?> entrée(s)</p>
  <div class="table-scroll">
  <table class="grid small audit"><thead><tr><th>Date</th><th>Utilisateur</th><th>Action</th><th>Cible</th><th>Détails</th></tr></thead><tbody>
  <?php foreach ($rows as $r): $cat = explode('.', $r['action'])[0]; ?>
    <tr<?= $r['ok'] ? '' : ' class="row-err"' ?>>
      <td class="nowrap"><?= h(date('d/m/Y H:i:s', strtotime($r['ts']))) ?></td>
      <td class="nowrap"><?= h($r['user']) ?><div class="muted"><?= h($r['ip']) ?></div></td>
      <td><span class="tag tag-<?= h($cat) ?>"><?= h(Audit::LABELS[$cat] ?? $cat) ?></span><div><?= h(Audit::describe($r)) ?></div></td>
      <td title="<?= h($r['target']) ?>"><?= h($targetLabel((string)$r['target'])) ?><?php if (preg_match('/^(CN|OU)=/i', (string)$r['target'])): ?><div class="muted"><?= h(AD::parentDn((string)$r['target'])) ?></div><?php endif; ?></td>
      <td><?= $fmtDetails($r['details']) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table>
  </div>
<?php endif; ?>
<?php page_end();
