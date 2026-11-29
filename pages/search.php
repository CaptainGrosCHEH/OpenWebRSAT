<?php
$q = get('q');
$res = $q !== '' ? ad()->find($q, 500) : [];
page_start('Recherche', 'aduc');
?>
<h1>Recherche</h1>
<form class="searchbar" method="get" action="index.php">
  <input type="hidden" name="p" value="search">
  <input name="q" value="<?= h($q) ?>" placeholder="Nom, identifiant, e-mail…" required autofocus>
  <button class="btn primary">Rechercher</button>
</form>
<?php if ($q !== ''): ?>
  <p class="muted small"><?= count($res) ?> résultat(s)<?= count($res) >= 500 ? ' (limité à 500)' : '' ?></p>
  <?= objects_table($res, true) ?>
<?php endif; page_end();
