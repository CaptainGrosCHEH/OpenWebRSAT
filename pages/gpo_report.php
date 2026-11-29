<?php
// GPO > Rapport (lisible et imprimable)
$g = gpo(); $ad = ad();
$guid = Gpo::checkGuid(get('guid'));
$o = $g->get($guid);
$name = $o['displayname'][0] ?? $guid;
$ver = Gpo::versions((int)($o['versionnumber'][0] ?? 0));
$idx = admx()->index();
$safe = function (callable $fn, $default = []) { try { return $fn(); } catch (Throwable $e) { return $default; } };

$links = $g->whereLinked($guid);
$filter = $safe(fn() => $g->securityFilter($guid));
$pol = ['machine' => $safe(fn() => $g->readPol($guid, 'machine')), 'user' => $safe(fn() => $g->readPol($guid, 'user'))];
$drives = $safe(fn() => $g->readDrives($guid));
$printers = $safe(fn() => Printers::parse($g->readFile($guid, 'User/Preferences/Printers', 'Printers.xml')));
$lgroups = $safe(fn() => LocalGroups::parse($g->readFile($guid, 'Machine/Preferences/Groups', 'Groups.xml')));
$scripts = [];
foreach (['user' => 'User/Scripts', 'machine' => 'Machine/Scripts'] as $sc => $root) {
    foreach (['scripts.ini', 'psscripts.ini'] as $ini) foreach ($safe(fn() => GpoScripts::parseIni($g->readFile($guid, $root, $ini))) as $type => $list)
        foreach ($list as $x) $scripts[$sc][] = ['type' => GpoScripts::TYPES[$sc][$type] ?? $type, 'cmd' => $x['cmd'], 'params' => $x['params']];
}
$valText = function (array $p, array $vals): string {
    $out = [];
    foreach ($p['presentation'] as $c) {
        if ($c['type'] === 'text' || !array_key_exists($c['ref'], $vals)) continue;
        $el = $p['elements'][$c['ref']] ?? null;
        $v = $vals[$c['ref']];
        if ($el && $el['type'] === 'enum') $v = $el['items'][$v]['label'] ?? $v;
        if ($el && $el['type'] === 'boolean') $v = $v ? 'Oui' : 'Non';
        $out[] = rtrim($c['label'], ' :') . ' : ' . str_replace("\n", ', ', (string)$v);
    }
    return implode(' · ', $out);
};

page_start('Rapport — ' . $name, 'gpo');
gpo_header($guid, $name, 'gpo_report');
?>
<div class="report">
  <div class="report-actions"><button type="button" class="btn primary" data-print>Imprimer / enregistrer en PDF</button>
    <span class="small muted">Rapport généré le <?= h(date('d/m/Y à H:i')) ?> par <?= h($_SESSION['display'] ?? '') ?></span></div>

  <h2>Détails</h2>
  <dl class="kv">
    <dt>Nom</dt><dd><strong><?= h($name) ?></strong></dd>
    <dt>GUID</dt><dd><code><?= h($guid) ?></code></dd>
    <dt>État</dt><dd><?= h(Gpo::statusLabel((int)($o['flags'][0] ?? 0))) ?></dd>
    <dt>Versions</dt><dd>Ordinateur <?= $ver['machine'] ?> · Utilisateur <?= $ver['user'] ?></dd>
    <dt>Créée / modifiée</dt><dd><?= h(AD::genTime($o['whencreated'][0] ?? '') ?: '—') ?> / <?= h(AD::genTime($o['whenchanged'][0] ?? '') ?: '—') ?></dd>
  </dl>

  <h2>Liens</h2>
  <?php if (!$links): ?><p class="muted">Non liée.</p><?php else: ?>
  <table class="grid small"><thead><tr><th>Emplacement</th><th>Appliqué</th><th>Lien activé</th></tr></thead><tbody>
    <?php foreach ($links as $l): ?><tr><td><?= h(strcasecmp($l['som'], $ad->baseDn) === 0 ? cfg('realm') : $l['som']) ?></td><td><?= ($l['flags'] & 2) ? 'Oui' : 'Non' ?></td><td><?= ($l['flags'] & 1) ? 'Non' : 'Oui' ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>

  <h2>Filtrage de sécurité</h2>
  <p><?= h(implode(', ', array_column(array_filter($filter, fn($t) => $t['apply']), 'name')) ?: '—') ?></p>

<?php foreach (['machine' => 'Configuration ordinateur', 'user' => 'Configuration utilisateur'] as $sc => $title): ?>
  <h2><?= h($title) ?></h2>
  <?php
    $conf = $idx ? Admx::configured($idx, $pol[$sc], $sc) : [];
    $raw = $idx ? Admx::unmatched($idx, $pol[$sc], array_keys($conf)) : $pol[$sc];
    $any = false; ?>
  <?php if ($conf): $any = true; ?>
    <h3>Modèles d'administration</h3>
    <table class="grid small"><thead><tr><th>Paramètre</th><th>État</th><th>Valeurs</th></tr></thead><tbody>
    <?php foreach ($conf as $pid => $st): $p = $idx['pols'][$pid]; ?>
      <tr><td><?= h($p['name']) ?><div class="muted"><?= h(implode(' › ', array_column(Admx::catPath($idx, $p['parent']), 'name'))) ?></div></td>
          <td><?= $st === 'enabled' ? 'Activé' : 'Désactivé' ?></td><td><?= h($st === 'enabled' ? $valText($p, Admx::elementValues($pol[$sc], $p)) : '') ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
  <?php if ($raw): $any = true; ?>
    <h3>Valeurs de registre</h3>
    <table class="grid small"><tbody><?php foreach ($raw as $e) echo '<tr><td><code>' . h($e['key']) . '</code></td><td><code>' . h($e['name']) . '</code></td><td><code>' . h(RegPol::display($e)) . '</code></td></tr>'; ?></tbody></table>
  <?php endif; ?>
  <?php if ($sc === 'user' && $drives): $any = true; ?>
    <h3>Lecteurs réseau</h3>
    <table class="grid small"><tbody><?php foreach ($drives as $d) echo '<tr><td><strong>' . h($d['letter']) . ':</strong></td><td><code>' . h($d['path']) . '</code></td><td>' . h(Drives::ACTIONS[$d['action']] ?? '') . '</td><td>' . h($d['filters'] ? implode(', ', array_map(fn($f) => ($f['not'] ? 'sauf ' : '') . $f['name'], $d['filters'])) : 'Tous') . '</td></tr>'; ?></tbody></table>
  <?php endif; ?>
  <?php if ($sc === 'user' && array_filter($printers, fn($p) => empty($p['other']))): $any = true; ?>
    <h3>Imprimantes</h3>
    <table class="grid small"><tbody><?php foreach ($printers as $p) if (empty($p['other'])) echo '<tr><td><code>' . h($p['path']) . '</code>' . ($p['default'] ? ' (par défaut)' : '') . '</td><td>' . h(Drives::ACTIONS[$p['action']] ?? '') . '</td><td>' . h($p['filters'] ? implode(', ', array_map(fn($f) => ($f['not'] ? 'sauf ' : '') . $f['name'], $p['filters'])) : 'Tous') . '</td></tr>'; ?></tbody></table>
  <?php endif; ?>
  <?php if ($sc === 'machine' && array_filter($lgroups, fn($x) => empty($x['raw']))): $any = true; ?>
    <h3>Groupes locaux</h3>
    <table class="grid small"><tbody><?php foreach ($lgroups as $lg) if (empty($lg['raw'])) foreach ($lg['members'] as $m) echo '<tr><td>' . h(LocalGroups::BUILTIN[$lg['sid']][1]) . '</td><td>' . ($m['action'] === 'ADD' ? 'Ajouter' : 'Retirer') . '</td><td>' . h($m['name']) . '</td></tr>'; ?></tbody></table>
  <?php endif; ?>
  <?php if (!empty($scripts[$sc])): $any = true; ?>
    <h3>Scripts</h3>
    <table class="grid small"><tbody><?php foreach ($scripts[$sc] as $x) echo '<tr><td>' . h($x['type']) . '</td><td><code>' . h($x['cmd']) . '</code></td><td>' . h($x['params']) . '</td></tr>'; ?></tbody></table>
  <?php endif; ?>
  <?php if (!$any): ?><p class="muted">Aucun paramètre défini.</p><?php endif; ?>
<?php endforeach; ?>
</div>
<?php page_end();
