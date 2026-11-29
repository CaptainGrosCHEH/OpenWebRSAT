<?php
$H = new Health(samba(), $GLOBALS['CFG']);
$conf = $H->conf();

// Téléchargement d'une sauvegarde
if (get('download') !== '') {
    if (!can('health.manage')) { flash('err', 'Téléchargement réservé aux administrateurs.'); redirect(url('health')); }
    $name = basename(get('download'));
    $file = rtrim($conf['DIR'], '/') . '/' . $name;
    if (!preg_match('/^samba-backup-[A-Za-z0-9._-]+\.tar\.bz2$/', $name) || !is_file($file) || !is_readable($file)) {
        flash('err', 'Sauvegarde introuvable ou illisible.');
        redirect(url('health'));
    }
    Audit::log('maint.download', $name, 'Téléchargement d\'une sauvegarde complète du domaine');
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/x-bzip2');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    do_post(function () use ($H) {
        switch ((string)post('action')) {
            case 'save':
                $H->saveConf(['enabled' => isset($_POST['enabled']), 'hour' => post('hour'), 'keep' => post('keep'),
                              'dir' => post('dir'), 'days' => $_POST['days'] ?? []]);
                return 'Planification enregistrée.';
            case 'backup': $H->request('backup'); return 'Sauvegarde lancée : la page se mettra à jour automatiquement.';
            case 'check':  $H->request('check');  return 'Contrôles lancés : la page se mettra à jour automatiquement.';
        }
        throw new RuntimeException('Action inconnue.');
    }, url('health'));
}

$st = $H->status();
$pending = $H->pending();
$sections = ['Sauvegardes et contrôles approfondis' => $H->maintenanceItems($st)] + $H->checks();
$backups = $H->backups($conf['DIR']);
$count = ['ok' => 0, 'warn' => 0, 'err' => 0, 'info' => 0];
foreach ($sections as $items) foreach ($items as $i) $count[$i['state']]++;
$global = $count['err'] ? 'err' : ($count['warn'] ? 'warn' : 'ok');
$dayNames = [1 => 'Lun', 2 => 'Mar', 3 => 'Mer', 4 => 'Jeu', 5 => 'Ven', 6 => 'Sam', 7 => 'Dim'];
$days = $conf['DAYS'] === '*' ? array_keys($dayNames) : array_map('intval', explode(',', $conf['DAYS']));

page_start('Santé du DC', 'health');
?>
<div class="toolbar">
  <h1><?= icon('server') ?>Santé du contrôleur de domaine</h1>
  <div class="actions">
    <a class="btn" href="<?= h(url('dcs')) ?>">Tous les contrôleurs</a>
    <?= post_button('check', 'Lancer les contrôles', [], '', '') ?>
    <?= post_button('backup', 'Sauvegarder maintenant', [], '', 'primary') ?>
  </div>
</div>

<?php if ($pending): ?>
  <div class="flash warn" data-autorefresh="5">⏳ Opération de maintenance en cours… la page se rafraîchit automatiquement.</div>
<?php endif; ?>

<div class="health-banner hb-<?= $global ?>">
  <strong><?= ['ok' => 'Tout est en ordre', 'warn' => 'Quelques points à surveiller', 'err' => 'Des problèmes demandent votre attention'][$global] ?></strong>
  <span><?= $count['ok'] ?> OK · <?= $count['warn'] ?> avertissement(s) · <?= $count['err'] ?> problème(s)</span>
</div>

<div class="health-grid">
<?php foreach ($sections as $title => $items): ?>
  <section class="panel">
    <h2><?= h($title) ?></h2>
    <ul class="checks">
    <?php foreach ($items as $i): ?>
      <li class="ck ck-<?= h($i['state']) ?>">
        <span class="ck-dot" aria-hidden="true"></span>
        <div><strong><?= h($i['label']) ?></strong><div class="small pre-line"><?= h($i['detail']) ?></div>
          <?php if ($i['hint'] !== ''): ?><div class="small muted"><?= h($i['hint']) ?></div><?php endif; ?></div>
      </li>
    <?php endforeach; ?>
    </ul>
  </section>
<?php endforeach; ?>
</div>

<div class="cols">
  <section class="panel">
    <h2>Planification des sauvegardes</h2>
    <form method="post" class="form">
      <?= csrf_field() ?><input type="hidden" name="action" value="save">
      <label class="check"><input type="checkbox" name="enabled" <?= $conf['ENABLED'] === '1' ? 'checked' : '' ?>> Sauvegarde automatique activée</label>
      <div class="row">
        <label>Heure<select name="hour"><?php for ($i = 0; $i < 24; $i++) echo '<option value="' . $i . '"' . ((int)$conf['HOUR'] === $i ? ' selected' : '') . '>' . sprintf('%02d:05', $i) . '</option>'; ?></select></label>
        <label>Conserver<select name="keep"><?php foreach ([3, 5, 7, 10, 14, 30, 60] as $k) echo '<option value="' . $k . '"' . ((int)$conf['KEEP'] === $k ? ' selected' : '') . '>' . $k . ' sauvegardes</option>'; ?></select></label>
      </div>
      <fieldset><legend>Jours</legend><div class="days">
        <?php foreach ($dayNames as $n => $d): ?><label class="check"><input type="checkbox" name="days[]" value="<?= $n ?>" <?= in_array($n, $days, true) ? 'checked' : '' ?>> <?= $d ?></label><?php endforeach; ?>
      </div></fieldset>
      <label>Dossier de destination<input name="dir" value="<?= h($conf['DIR']) ?>" required pattern="/(var/backups|srv|mnt|media|backup)(/[A-Za-z0-9._\-]+)*"></label>
      <p class="small muted">Sous /var/backups, /srv, /mnt, /media ou /backup. Pour une copie hors du serveur, montez un partage NAS dans /mnt (ex. /mnt/nas/samba).</p>
      <button class="btn primary">Enregistrer</button>
    </form>
  </section>

  <section class="panel">
    <h2>Sauvegardes disponibles <span class="count"><?= count($backups) ?></span></h2>
    <?php if (!$backups): ?>
      <p class="muted">Aucune sauvegarde dans <code><?= h($conf['DIR']) ?></code>.</p>
    <?php else: ?>
      <table class="grid"><thead><tr><th>Date</th><th>Taille</th><th></th></tr></thead><tbody>
      <?php foreach ($backups as $b): ?>
        <tr><td><?= h(date('d/m/Y H:i', $b['mtime'])) ?><div class="small muted"><?= h($b['name']) ?></div></td>
            <td><?= h(Health::size($b['size'])) ?></td>
            <td class="right"><a class="btn small" href="<?= h(url('health', ['download' => $b['name']])) ?>">Télécharger</a></td></tr>
      <?php endforeach; ?>
      </tbody></table>
    <?php endif; ?>
    <p class="small muted">⚠️ Une sauvegarde contient les empreintes de tous les mots de passe du domaine : stockez-la en lieu sûr.</p>
    <details>
      <summary><strong>Comment restaurer ?</strong></summary>
      <ol class="small">
        <li>Sur une machine neuve (même nom d'hôte et même IP de préférence), installez Samba sans provisionner le domaine.</li>
        <li>Copiez l'archive puis lancez :<br><code>samba-tool domain backup restore --backup-file=samba-backup-….tar.bz2 --newservername=<?= h(explode('.', (string)cfg('dc_host'))[0]) ?> --targetdir=/var/lib/samba-restore</code></li>
        <li>Démarrez Samba avec la configuration restaurée :<br><code>samba -s /var/lib/samba-restore/etc/smb.conf</code> (ou copiez le contenu dans les dossiers standards).</li>
        <li>Vérifiez avec <code>samba-tool dbcheck --cross-ncs</code> et <code>samba-tool ntacl sysvolreset</code>.</li>
      </ol>
    </details>
  </section>
</div>

<?php if ($st): ?>
<details class="panel">
  <summary><strong>Journaux de la dernière maintenance</strong> <span class="muted small">(<?= h(date('d/m/Y H:i', strtotime((string)$st['updated']))) ?>)</span></summary>
  <?php if (!empty($st['backup']['log'])): ?><h3>Sauvegarde</h3><pre class="small"><?= h($st['backup']['log']) ?></pre><?php endif; ?>
  <?php if (!empty($st['checks']['dbcheck']['log'])): ?><h3>dbcheck</h3><pre class="small"><?= h($st['checks']['dbcheck']['log']) ?></pre><?php endif; ?>
  <?php if (!empty($st['checks']['sysvol']['log'])): ?><h3>sysvolcheck</h3><pre class="small"><?= h($st['checks']['sysvol']['log']) ?></pre><?php endif; ?>
</details>
<?php endif; ?>
<?php page_end();
