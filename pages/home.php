<?php
$ad = ad();
$b = $ad->baseDn;
$count = fn(string $f) => count($ad->search($b, $f, ['dn']));
$stats = [
    ['user', 'Utilisateurs', $count('(&(objectCategory=person)(objectClass=user))')],
    ['group', 'Groupes', $count('(objectClass=group)')],
    ['computer', 'Ordinateurs', $count('(objectClass=computer)')],
    ['ou', 'Unités d\'organisation', $count('(objectClass=organizationalUnit)')],
    ['gpo', 'GPO', count(gpo()->all())],
];
$disabled = $ad->search($b, '(&(objectCategory=person)(objectClass=user)(userAccountControl:1.2.840.113556.1.4.803:=2))', ['dn', 'name', 'objectClass', 'description', 'userAccountControl'], 'sub', 50);
$locked = $ad->search($b, '(&(objectCategory=person)(objectClass=user)(lockoutTime>=1))', ['dn', 'name', 'objectClass', 'description', 'userAccountControl'], 'sub', 50);

page_start('Tableau de bord');
?>
<h1>Tableau de bord</h1>
<div class="cards">
<?php foreach ($stats as [$t, $label, $n]): ?>
  <div class="card"><div class="num"><?= icon($t) ?><?= (int)$n ?></div><div class="muted"><?= h($label) ?></div></div>
<?php endforeach; ?>
</div>

<form class="searchbar" method="get" action="index.php">
  <input type="hidden" name="p" value="search">
  <input name="q" placeholder="Rechercher un utilisateur, groupe, ordinateur…" required>
  <button class="btn primary">Rechercher</button>
</form>

<div class="cols">
  <section class="panel"><h2>Comptes verrouillés</h2><?= objects_table($locked) ?></section>
  <section class="panel"><h2>Comptes désactivés</h2><?= objects_table($disabled) ?></section>
</div>
<?php page_end();
