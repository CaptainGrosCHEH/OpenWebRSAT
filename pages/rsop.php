<?php
// Simulation « qu'est-ce qui s'applique ? » (modélisation de stratégie de groupe)
$ad = ad();
$R = new Rsop($ad, gpo());
$userIn = get('user');
$compIn = get('computer');

$resolve = function (string $sam, string $kind) use ($ad): ?array {
    if ($sam === '') return null;
    $f = $kind === 'computer' ? '(objectClass=computer)' : '(&(objectCategory=person)(objectClass=user)(!(objectClass=computer)))';
    $o = $ad->findBySam($sam, $f) ?? ($kind === 'computer' ? $ad->findBySam(rtrim($sam, '$') . '$', $f) : null);
    if (!$o) throw new RuntimeException(($kind === 'computer' ? 'Ordinateur' : 'Utilisateur') . " « $sam » introuvable.");
    return $o;
};

$results = [];
$error = '';
if ($userIn !== '' || $compIn !== '') {
    try {
        @set_time_limit(300);
        $idx = admx()->index();
        foreach (['machine' => $resolve($compIn, 'computer'), 'user' => $resolve($userIn, 'user')] as $side => $obj) {
            if (!$obj) continue;
            $ev = $R->evaluate($obj['dn'], $side);
            $results[$side] = ['obj' => $obj, 'ev' => $ev, 'res' => $R->resultant($ev['applied'], $side, $idx, $ev['token'])];
        }
    } catch (Throwable $e) { $error = $e->getMessage(); }
}

page_start('Simulation des stratégies', 'gpo');
?>
<div class="crumbs"><a href="<?= h(url('gpo')) ?>">Stratégies de groupe</a> › Simulation</div>
<div class="toolbar"><h1><?= icon('check') ?>Qu'est-ce qui s'applique ?</h1></div>

<section class="panel">
  <form method="get" action="index.php" class="form rsop-form">
    <input type="hidden" name="p" value="rsop">
    <div class="row">
      <label><?= icon('user') ?> Utilisateur
        <input name="user" value="<?= h($userIn) ?>" list="dl-u" data-autocomplete="user" placeholder="ex. marie.curie" autocomplete="off">
        <datalist id="dl-u"></datalist></label>
      <label><?= icon('computer') ?> Ordinateur
        <input name="computer" value="<?= h($compIn) ?>" list="dl-c" data-autocomplete="computer" placeholder="ex. PC-COMPTA-01" autocomplete="off">
        <datalist id="dl-c"></datalist></label>
    </div>
    <div class="buttons"><button class="btn primary">Simuler</button><span class="small muted">Renseignez l'un, l'autre ou les deux.</span></div>
  </form>
</section>

<?php if ($error): ?><div class="flash err"><?= h($error) ?></div><?php endif; ?>

<?php foreach ($results as $side => $r):
    $ev = $r['ev']; $res = $r['res'];
    $title = $side === 'machine' ? 'Configuration ordinateur' : 'Configuration utilisateur'; ?>
<section class="panel">
  <div class="section-head">
    <h2><?= icon($side === 'machine' ? 'computer' : 'user') ?><?= h($title) ?> — <?= h($r['obj']['name'][0] ?? $r['obj']['cn'][0] ?? '') ?></h2>
    <span class="small muted"><?= count($ev['token']) ?> SID dans le jeton (groupes inclus)</span>
  </div>

  <div class="som-chain">
    <?php foreach ($ev['chain'] as $i => $som): ?>
      <?= $i ? '<span class="sep">›</span>' : '' ?>
      <a href="<?= h(url('gpo', ['som' => $som])) ?>" class="som<?= $i === $ev['blockIdx'] ? ' blocked' : '' ?>"><?= icon($i ? 'ou' : 'domain') ?><?= h($i ? AD::rdnValue($som) : cfg('realm')) ?><?= $i === $ev['blockIdx'] ? ' <span class="small">(héritage bloqué)</span>' : '' ?></a>
    <?php endforeach; ?>
  </div>

  <div class="cols mt8">
    <div>
      <h3>GPO appliquées <span class="count"><?= count($ev['applied']) ?></span></h3>
      <?php if (!$ev['applied']): ?><p class="muted small">Aucune.</p><?php else: ?>
      <table class="grid small"><thead><tr><th>Priorité</th><th>GPO</th><th>Liée à</th><th></th></tr></thead><tbody>
      <?php foreach ($ev['applied'] as $n => $a): ?>
        <tr><td><?= $n + 1 ?></td>
            <td><a href="<?= h(url('gpo_view', ['guid' => $a['guid']])) ?>"><?= icon('gpo') ?><?= h($a['name']) ?></a> <?= GpoTarget::badge(GpoTarget::get($a['guid'])) ?>
                <?php if ($a['notes']): ?><div class="muted"><?= h(implode(' · ', $a['notes'])) ?></div><?php endif; ?></td>
            <td><?= h(strcasecmp($a['som'], $ad->baseDn) === 0 ? cfg('realm') : AD::rdnValue($a['som'])) ?></td>
            <td><?= $a['enforced'] ? '<span class="st st-off">Appliqué</span>' : '' ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
      <p class="small muted">Priorité 1 = l'emporte en cas de conflit.</p>
      <?php endif; ?>
    </div>
    <div>
      <h3>GPO refusées <span class="count"><?= count($ev['denied']) ?></span></h3>
      <?php if (!$ev['denied']): ?><p class="muted small">Aucune.</p><?php else: ?>
      <table class="grid small"><thead><tr><th>GPO</th><th>Liée à</th><th>Raison</th></tr></thead><tbody>
      <?php foreach ($ev['denied'] as $d): ?>
        <tr><td><?= h($d['name']) ?></td><td><?= h(strcasecmp($d['som'], $ad->baseDn) === 0 ? cfg('realm') : AD::rdnValue($d['som'])) ?></td><td><?= h($d['reason']) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
      <?php endif; ?>
    </div>
  </div>

  <h3>Paramètres résultants — Modèles d'administration <span class="count"><?= count($res['settings']) ?></span></h3>
  <?php if (!$idx): ?><p class="small warn">Modèles ADMX non chargés : seules les valeurs de registre brutes sont listées.</p><?php endif; ?>
  <?php if ($res['settings']): ?>
  <table class="grid small"><thead><tr><th>Paramètre</th><th>Catégorie</th><th>État</th><th>GPO gagnante</th><th>Remplace</th></tr></thead><tbody>
  <?php foreach ($res['settings'] as $pid => $s): $p = $idx['pols'][$pid]; ?>
    <tr><td><a href="<?= h(url('admx', ['guid' => $s['guid'], 'scope' => $side, 'pol' => $pid])) ?>"><?= icon('setting') ?><?= h($p['name']) ?></a><?= GpoTarget::ofPolicy($p) === 'linux' ? ' <span class="os-badge os-lin">Linux</span>' : '' ?></td>
        <td class="muted"><?= h(implode(' › ', array_column(Admx::catPath($idx, $p['parent']), 'name'))) ?></td>
        <td><?= $s['state'] === 'enabled' ? '<span class="st st-on">Activé</span>' : '<span class="st st-off">Désactivé</span>' ?></td>
        <td><?= h($s['gpo']) ?></td><td class="muted"><?= h(implode(', ', array_unique($s['over']))) ?></td></tr>
  <?php endforeach; ?>
  </tbody></table>
  <?php elseif (!$res['raw']): ?><p class="muted small">Aucun paramètre.</p><?php endif; ?>
  <?php if ($res['raw']): ?>
    <details class="mt8"><summary class="small"><strong>Valeurs de registre hors modèles (<?= count($res['raw']) ?>)</strong></summary>
    <table class="grid small"><tbody>
    <?php foreach ($res['raw'] as $x): ?><tr><td><code><?= h($x['key']) ?></code></td><td><code><?= h($x['name']) ?></code></td><td><code><?= h($x['value']) ?></code></td><td><?= h($x['gpo']) ?></td></tr><?php endforeach; ?>
    </tbody></table></details>
  <?php endif; ?>

  <?php if ($side === 'user'): ?>
    <h3>Lecteurs réseau résultants <span class="count"><?= count($res['drives']) ?></span></h3>
    <?php if (!$res['drives']): ?><p class="muted small">Aucun lecteur mappé pour cet utilisateur.</p><?php else: ?>
    <table class="grid small"><thead><tr><th>Lecteur</th><th>Chemin</th><th>Action</th><th>Origine</th></tr></thead><tbody>
    <?php foreach ($res['drives'] as $d): ?>
      <tr><td><strong class="drive-letter"><?= h($d['letter']) ?>:</strong> <?= h($d['label']) ?></td><td><code><?= h($d['path']) ?></code></td>
          <td><?= h(Drives::ACTIONS[$d['action']] ?? $d['action']) ?></td><td><?= h($d['gpo']) ?><?= $d['filters'] ? ' <span class="muted">(ciblé)</span>' : '' ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
  <?php endif; ?>
  <?php if ($res['errors']): ?><div class="flash warn mt8"><?= h(implode(' · ', $res['errors'])) ?></div><?php endif; ?>
</section>
<?php endforeach; ?>

<?php if ($results): ?>
<p class="small muted">Simulation calculée depuis l'annuaire : héritage, liens appliqués, blocage, liens et GPO désactivés, filtrage de sécurité.
Non pris en compte : traitement en boucle (loopback), filtres WMI, stratégies de site et stratégie locale du poste.
Sur un poste, <code>gpresult /r</code> donne le résultat réel.</p>
<?php endif; ?>
<?php page_end();
