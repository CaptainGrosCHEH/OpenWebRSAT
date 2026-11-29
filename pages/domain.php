<?php
$s = samba();

$MAP = [
    'Password complexity'                  => ['complexity', 'Complexité du mot de passe', 'onoff'],
    'Password history length'              => ['history-length', 'Historique (nombre de mots de passe mémorisés)', 'int'],
    'Minimum password length'              => ['min-pwd-length', 'Longueur minimale', 'int'],
    'Minimum password age (days)'          => ['min-pwd-age', 'Durée de vie minimale (jours)', 'int'],
    'Maximum password age (days)'          => ['max-pwd-age', 'Durée de vie maximale (jours, 0 = jamais)', 'int'],
    'Account lockout duration (mins)'      => ['account-lockout-duration', 'Durée de verrouillage (min)', 'int'],
    'Account lockout threshold (attempts)' => ['account-lockout-threshold', 'Seuil de verrouillage (tentatives, 0 = jamais)', 'int'],
    'Reset account lockout after (mins)'   => ['reset-account-lockout-after', 'Réinitialiser le compteur après (min)', 'int'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    do_post(function () use ($s, $MAP) {
        if (post('action') !== 'pwdset') throw new RuntimeException('Action inconnue.');
        $args = ['domain', 'passwordsettings', 'set'];
        foreach ($MAP as [$opt, , $kind]) {
            $val = (string)post($opt);
            if ($val === '') continue;
            if ($kind === 'onoff' && !in_array($val, ['on', 'off'], true)) continue;
            if ($kind === 'int' && !ctype_digit($val)) throw new RuntimeException("Valeur numérique attendue pour $opt.");
            $args[] = "--$opt=$val";
        }
        $s->tool($args, true);
        Audit::log('domain.password', (string)cfg('realm'), implode(' ', array_slice($args, 3)));
        return 'Stratégie de mots de passe enregistrée.';
    });
}

$cur = [];
foreach (explode("\n", $s->tool(['domain', 'passwordsettings', 'show'], true)) as $l) {
    if (preg_match('/^(.+?):\s*(\S+)\s*$/', trim($l), $m) && isset($MAP[$m[1]])) $cur[$MAP[$m[1]][0]] = $m[2];
}
$safe = function (array $args) use ($s): string {
    try { return trim($s->tool($args, true)); } catch (Throwable $e) { return 'Indisponible : ' . $e->getMessage(); }
};
$fsmo = $safe(['fsmo', 'show']);
$level = $safe(['domain', 'level', 'show']);

page_start('Domaine', 'domain');
?>
<h1><?= icon('domain') ?><?= h(cfg('realm')) ?></h1>
<div class="cols">
  <section class="panel">
    <h2>Stratégie de mots de passe et de verrouillage</h2>
    <form method="post" class="form">
      <?= csrf_field() ?><input type="hidden" name="action" value="pwdset">
      <?php foreach ($MAP as [$opt, $label, $kind]): ?>
        <label><?= h($label) ?>
          <?php if ($kind === 'onoff'): ?>
            <select name="<?= h($opt) ?>"><option value="on"<?= ($cur[$opt] ?? '') === 'on' ? ' selected' : '' ?>>Activée</option><option value="off"<?= ($cur[$opt] ?? '') === 'off' ? ' selected' : '' ?>>Désactivée</option></select>
          <?php else: ?>
            <input name="<?= h($opt) ?>" value="<?= h($cur[$opt] ?? '') ?>" inputmode="numeric" pattern="\d*">
          <?php endif; ?>
        </label>
      <?php endforeach; ?>
      <button class="btn primary">Enregistrer</button>
      <p class="small muted">Sous Samba, ces réglages s'appliquent au domaine via samba-tool (et non via la « Default Domain Policy »).</p>
    </form>
  </section>
  <section class="panel">
    <h2>Rôles FSMO</h2>
    <pre class="small"><?= h($fsmo) ?></pre>
    <h2>Niveau fonctionnel</h2>
    <pre class="small"><?= h($level) ?></pre>
  </section>
</div>
<?php page_end();
