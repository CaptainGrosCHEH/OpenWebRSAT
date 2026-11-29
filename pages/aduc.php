<?php
$ad = ad();
if (isset($_GET['adv'])) $_SESSION['adv'] = get('adv') === '1';
$adv = (bool)($_SESSION['adv'] ?? false);

$dn = get('dn', $ad->baseDn);
if (!str_ends_with(strtolower($dn), strtolower($ad->baseDn))) $dn = $ad->baseDn;
$obj = $ad->read($dn, ['dn', 'objectClass', 'name']);
if (!$obj) { flash('err', 'Conteneur introuvable.'); redirect(url('aduc')); }
$type = strcasecmp($dn, $ad->baseDn) === 0 ? 'domain' : AD::typeOf($obj);

$containers = $ad->containers($adv);
$children = array_values(array_filter($ad->children($dn, $adv), fn($o) => !AD::isContainerType(AD::typeOf($o))));

page_start('Utilisateurs et ordinateurs', 'aduc');
?>
<div class="split">
  <aside class="side">
    <div class="side-head">
      <strong>Annuaire</strong>
      <a class="small" href="<?= h(url('aduc', ['dn' => $dn, 'adv' => $adv ? '0' : '1'])) ?>"><?= $adv ? 'Vue standard' : 'Fonctionnalités avancées' ?></a>
    </div>
    <?= render_tree($containers, $ad->baseDn, $dn, 'aduc') ?>
  </aside>
  <section class="content">
    <?= breadcrumb($dn, $ad->baseDn) ?>
    <div class="toolbar">
      <h1><?= icon($type) ?><?= h($type === 'domain' ? cfg('realm') : ($obj['name'][0] ?? '')) ?></h1>
      <div class="actions">
        <span class="actions" data-cap="objects.manage">
        <a class="btn" href="<?= h(url('create', ['type' => 'user', 'parent' => $dn])) ?>">+ Utilisateur</a>
        <a class="btn" href="<?= h(url('create', ['type' => 'group', 'parent' => $dn])) ?>">+ Groupe</a>
        <a class="btn" href="<?= h(url('create', ['type' => 'computer', 'parent' => $dn])) ?>">+ Ordinateur</a>
        <a class="btn" href="<?= h(url('create', ['type' => 'ou', 'parent' => $dn])) ?>">+ Unité d'organisation</a>
        <a class="btn" href="<?= h(url('csv')) ?>">Import / export CSV</a>
        </span>
        <a class="btn" href="<?= h(url('object', ['dn' => $dn])) ?>">Propriétés</a>
      </div>
    </div>
    <form class="searchbar" method="get" action="index.php">
      <input type="hidden" name="p" value="search">
      <input name="q" placeholder="Rechercher dans tout l'annuaire…" required>
      <button class="btn">Rechercher</button>
    </form>
    <div class="listbar">
      <span class="muted small"><?= count($children) ?> objet(s) · glissez des objets (ou un dossier de l'arborescence) sur un dossier pour les déplacer, ou sur un groupe pour les y ajouter</span>
      <div class="selbar" id="selbar" hidden>
        <strong><span id="selcount">0</span> sélectionné(s)</strong>
        <select id="seltarget" aria-label="Conteneur de destination"><?= container_options($containers, $ad->baseDn, $dn) ?></select>
        <button class="btn small primary" id="selmove" type="button">Déplacer</button>
        <button class="btn small" id="selclear" type="button">Désélectionner</button>
      </div>
    </div>
    <?php if ($children): ?>
      <?= objects_table($children, false, true) ?>
    <?php else: ?>
      <div class="empty-state">Aucun utilisateur, groupe ou ordinateur dans ce dossier.<br>
        <span class="small muted">Ses sous-dossiers sont dans l'arborescence à gauche. Clic droit sur un dossier pour y créer un objet.</span></div>
    <?php endif; ?>
  </section>
</div>
<?php page_end();
