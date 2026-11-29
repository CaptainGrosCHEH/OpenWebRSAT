<?php
$dns = dns();
$zone = get('zone');
$name = get('name', '@');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    do_post(function () use ($dns) {
        $z = (string)post('zone');
        switch ((string)post('action')) {
            case 'zone_create':
                $nz = strtolower((string)post('newzone'));
                if (post('reverse_ip') !== '') {
                    $ip = (string)post('reverse_ip');
                    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) throw new RuntimeException('Réseau IPv4 invalide.');
                    $nz = Dns::reverseZoneFor($ip, (int)post('reverse_prefix', 24));
                }
                $dns->zoneCreate($nz);
                return ["Zone « $nz » créée.", url('dns', ['zone' => $nz])];
            case 'zone_delete':
                if (strcasecmp($z, (string)cfg('realm')) === 0 || strcasecmp($z, '_msdcs.' . cfg('realm')) === 0) {
                    throw new RuntimeException('Les zones principales du domaine ne peuvent pas être supprimées ici.');
                }
                $dns->zoneDelete($z);
                return ["Zone « $z » supprimée.", url('dns')];
            case 'add':
                $n = (string)post('rname') === '' ? '@' : (string)post('rname');
                $base = (string)post('base', '@');
                if ($base !== '@' && $n !== '@') $n .= '.' . $base;
                elseif ($base !== '@') $n = $base;
                $t = (string)post('rtype');
                $dns->add($z, $n, $t, (string)post('rdata'));
                return "Enregistrement $t ajouté sur « $n ».";
            case 'delete':
                $t = (string)post('rtype');
                if ($t === 'SOA') throw new RuntimeException('Le SOA ne peut pas être supprimé.');
                $dns->delete($z, (string)post('rname'), $t, (string)post('rdata'));
                return "Enregistrement $t supprimé.";
        }
        throw new RuntimeException('Action inconnue.');
    });
}

$zones = $dns->zones();
$nodes = $zone !== '' ? $dns->query($zone, $name) : [];
page_start('DNS', 'dns');
?>
<div class="split">
  <aside class="side">
    <?= tree_html([['label' => (string)cfg('dc_host'), 'href' => url('dns'), 'icon' => 'server', 'sel' => $zone === '', 'open' => true,
          'attrs' => ['dnsroot' => '1'],
          'children' => array_map(fn($zz) => ['label' => $zz['name'], 'href' => url('dns', ['zone' => $zz['name']]),
              'icon' => str_ends_with($zz['name'], '.arpa') ? 'reverse' : 'zone', 'sel' => strcasecmp($zz['name'], $zone) === 0,
              'attrs' => ['zone' => $zz['name'], 'main' => (strcasecmp($zz['name'], (string)cfg('realm')) === 0 || strcasecmp($zz['name'], '_msdcs.' . cfg('realm')) === 0) ? '1' : '0']], $zones)]]) ?>
    <details class="side-form">
      <summary>+ Nouvelle zone</summary>
      <form method="post" class="form">
        <?= csrf_field() ?><input type="hidden" name="action" value="zone_create">
        <label>Zone directe<input name="newzone" placeholder="exemple.lan"></label>
        <p class="small muted">— ou zone inverse —</p>
        <div class="row">
          <label>Réseau<input name="reverse_ip" placeholder="192.168.1.0"></label>
          <label>Préfixe<select name="reverse_prefix"><option>24</option><option>16</option><option>8</option></select></label>
        </div>
        <button class="btn primary">Créer</button>
      </form>
    </details>
  </aside>

  <section class="content">
<?php if ($zone === ''): ?>
    <h1>Gestionnaire DNS</h1>
    <table class="grid"><thead><tr><th>Zone</th><th>Type</th><th>Options</th></tr></thead><tbody>
    <?php foreach ($zones as $zz): ?>
      <tr><td><a href="<?= h(url('dns', ['zone' => $zz['name']])) ?>"><?= h($zz['name']) ?></a></td>
          <td><?= h(str_replace('DNS_ZONE_TYPE_', '', $zz['type'])) ?></td>
          <td class="small"><?= h(str_replace('DNS_RPC_ZONE_', '', $zz['flags'])) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
<?php else:
    // fil d'Ariane
    $crumbs = ['<a href="' . h(url('dns', ['zone' => $zone])) . '">' . h($zone) . '</a>'];
    if ($name !== '@') {
        $parts = explode('.', $name); $acc = [];
        for ($i = count($parts) - 1; $i >= 0; $i--) {
            array_unshift($acc, $parts[$i]);
            $crumbs[] = '<a href="' . h(url('dns', ['zone' => $zone, 'name' => implode('.', $acc)])) . '">' . h($parts[$i]) . '</a>';
        }
    } ?>
    <div class="crumbs"><?= implode(' › ', $crumbs) ?></div>
    <div class="toolbar">
      <h1><?= icon('zone') ?><?= h($name === '@' ? $zone : $name . '.' . $zone) ?></h1>
      <?php if ($name === '@'): ?>
        <?= post_button('zone_delete', 'Supprimer la zone', ['zone' => $zone], "Supprimer la zone $zone et TOUS ses enregistrements ?", 'danger') ?>
      <?php endif; ?>
    </div>

    <section class="panel">
      <h2>Nouvel enregistrement</h2>
      <form method="post" class="form dnsadd">
        <?= csrf_field() ?><input type="hidden" name="action" value="add">
        <input type="hidden" name="zone" value="<?= h($zone) ?>"><input type="hidden" name="base" value="<?= h($name) ?>">
        <div class="row">
          <label>Nom<span class="inputgroup"><input name="rname" id="rname" placeholder="(vide = parent)"><span>.<?= h($name === '@' ? $zone : $name . '.' . $zone) ?></span></span></label>
          <label>Type<select name="rtype" id="rtype"><?php foreach (Dns::TYPES as $t) echo '<option>' . $t . '</option>'; ?></select></label>
          <label>Valeur<input name="rdata" id="rdata" required placeholder="192.168.1.20"></label>
        </div>
        <p class="small muted" id="rhint">A : adresse IPv4.</p>
        <button class="btn primary">Ajouter</button>
      </form>
    </section>

    <table class="grid"><thead><tr><th>Nom</th><th>Type</th><th>Données</th><th>TTL</th><th></th></tr></thead><tbody>
    <?php foreach ($nodes as $n):
        $label = $n['self'] ? '(identique au dossier parent)' : $n['label'];
        $link = (!$n['self'] && $n['children'] > 0) ? '<a href="' . h(url('dns', ['zone' => $zone, 'name' => $n['name']])) . '">' . svg_icon('folder') . h($label) . '</a>' : h($label);
        if (!$n['records']) { echo '<tr' . ($n['children'] ? ' data-dns-folder="' . h(url('dns', ['zone' => $zone, 'name' => $n['name']])) . '" data-name="' . h($n['name']) . '"' : '') . '><td>' . $link . '</td><td colspan="4" class="muted small">' . ($n['children'] ? $n['children'] . ' sous-élément(s)' : '') . '</td></tr>'; continue; }
        foreach ($n['records'] as $r): ?>
        <tr data-dns-zone="<?= h($zone) ?>" data-dns-name="<?= h($n['name']) ?>" data-dns-type="<?= h($r['type']) ?>" data-dns-data="<?= h($r['data']) ?>"
            data-dns-label="<?= h($n['self'] ? ($name === '@' ? $zone : $name) : $n['name']) ?>" data-dns-folder="<?= $n['children'] && !$n['self'] ? h(url('dns', ['zone' => $zone, 'name' => $n['name']])) : '' ?>">
            <td><?= $link ?></td><td><span class="tag"><?= h($r['type']) ?></span></td><td><code><?= h($r['value']) ?></code></td><td><?= (int)$r['ttl'] ?></td>
            <td class="right"><?= in_array($r['type'], ['SOA'], true) ? '' : post_button('delete', 'Supprimer',
                ['zone' => $zone, 'rname' => $n['name'], 'rtype' => $r['type'], 'rdata' => $r['data']],
                "Supprimer l'enregistrement {$r['type']} {$r['value']} ?", 'small') ?></td></tr>
    <?php endforeach; endforeach; ?>
    </tbody></table>
<?php endif; ?>
  </section>
</div>
<?php page_end();
