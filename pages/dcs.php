<?php
/**
 * Contrôleurs de domaine : état de chaque DC, rôles FSMO, réplication,
 * cohérence SYSVOL et assistant d'ajout d'un second DC.
 */
$installer = dirname(__DIR__) . '/tools/install-samba-ad.sh';

if (get('download') === 'installer') {
    if (!can('health.manage')) { flash('err', 'Téléchargement réservé aux administrateurs.'); redirect(url('dcs')); }
    if (!is_file($installer)) { flash('err', 'Script d\'installation absent de tools/.'); redirect(url('dcs')); }
    Audit::log('domain.installer', 'install-samba-ad.sh', 'Téléchargement du script d\'installation');
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: text/x-shellscript; charset=utf-8');
    header('Content-Disposition: attachment; filename="install-samba-ad.sh"');
    header('Content-Length: ' . filesize($installer));
    readfile($installer);
    exit;
}

$ad = ad(); $s = samba();
$realm = (string)cfg('realm');
$realmLc = strtolower($realm);

// ---------- Liste des DC (UF_SERVER_TRUST_ACCOUNT = 8192) ----------
$dcs = [];
foreach ($ad->search($ad->baseDn, '(userAccountControl:1.2.840.113556.1.4.803:=8192)',
        ['cn', 'dNSHostName', 'operatingSystem', 'operatingSystemVersion', 'whenCreated', 'distinguishedName']) as $o) {
    $host = strtolower($o['dnshostname'][0] ?? ($o['cn'][0] . '.' . $realmLc));
    $ip = gethostbyname($host);
    $dcs[$host] = [
        'cn' => $o['cn'][0] ?? $host, 'host' => $host, 'dn' => $o['dn'] ?? '',
        'ip' => $ip !== $host ? $ip : '', 'os' => trim(($o['operatingsystem'][0] ?? '') . ' ' . ($o['operatingsystemversion'][0] ?? '')),
        'created' => $o['whencreated'][0] ?? '', 'roles' => [], 'ports' => [], 'repl' => null, 'sysvol' => null,
    ];
}
ksort($dcs);
$self = strtolower((string)cfg('dc_host'));

// ---------- Rôles FSMO ----------
$fsmoErr = '';
$ROLE_LABELS = ['SchemaMasterRole' => 'Schéma', 'InfrastructureMasterRole' => 'Infrastructure', 'RidAllocationMasterRole' => 'RID',
                'PdcEmulationMasterRole' => 'Émulateur PDC', 'DomainNamingMasterRole' => 'Attribution des noms',
                'DomainDnsZonesMasterRole' => 'Zones DNS du domaine', 'ForestDnsZonesMasterRole' => 'Zones DNS de la forêt'];
try {
    foreach (explode("\n", $s->tool(['fsmo', 'show'], true, 30)) as $l) {
        if (preg_match('/^(\w+Role) owner:\s*CN=NTDS Settings,CN=([^,]+),/i', trim($l), $m)) {
            foreach ($dcs as &$d) if (strcasecmp($d['cn'], $m[2]) === 0) $d['roles'][] = $ROLE_LABELS[$m[1]] ?? $m[1];
            unset($d);
        }
    }
} catch (Throwable $e) { $fsmoErr = $e->getMessage(); }

// ---------- Ports et réplication ----------
$PORTS = [53 => 'DNS', 88 => 'Kerberos', 389 => 'LDAP', 445 => 'SMB', 636 => 'LDAPS'];
foreach ($dcs as &$d) {
    $target = $d['ip'] ?: $d['host'];
    foreach ($PORTS as $port => $label) {
        $fp = @fsockopen($target, $port, $errno, $errstr, 1.0);
        $d['ports'][$port] = (bool)$fp;
        if ($fp) fclose($fp);
    }
    if (count($dcs) > 1) {
        try {
            $out = $s->tool(['drs', 'showrepl', $d['host']], false, 40);
            $okN = preg_match_all('/was successful/i', $out);
            $koN = preg_match_all('/\bfailed, result\b/i', $out);
            $last = '';
            if (preg_match_all('/failed, result \d+ \(([A-Z_]+)\)/', $out, $mm)) $last = implode(', ', array_unique($mm[1]));
            $d['repl'] = ['ok' => $okN, 'ko' => $koN, 'err' => $last, 'raw' => $out];
        } catch (Throwable $e) { $d['repl'] = ['ok' => 0, 'ko' => -1, 'err' => $e->getMessage(), 'raw' => '']; }
    }
}
unset($d);

// ---------- Cohérence SYSVOL (à la demande : une connexion SMB par DC) ----------
$sysvolChecked = get('sysvol') === '1';
$gpos = [];
if ($sysvolChecked) {
    foreach (gpo()->all() as $g) {
        if (!preg_match('/^\{[0-9A-F]{8}(-[0-9A-F]{4}){3}-[0-9A-F]{12}\}$/', strtoupper((string)$g['cn'][0]))) continue;
        $gpos[strtoupper($g['cn'][0])] = ['name' => $g['displayname'][0] ?? $g['cn'][0], 'ver' => (int)($g['versionnumber'][0] ?? 0)];
    }
    foreach ($dcs as &$d) {
        $tmp = $s->workDir() . '/sv-' . bin2hex(random_bytes(6));
        @mkdir($tmp, 0700);
        try {
            // 1) liste des dossiers de GPO présents, 2) récupération des GPT.INI existants (une seule connexion chacun)
            [$code, $out] = $s->smbOn($d['host'], 'sysvol', $realmLc . '/Policies', 'ls', 30);
            preg_match_all('/^\s+(\{[0-9A-F-]{36}\})\s+D/mi', $out, $mm);
            $dirs = array_map('strtoupper', $mm[1]);
            if (!$dirs && preg_match('/NT_STATUS_[A-Z_]+/', $out, $m)) {
                $d['sysvol'] = ['error' => $m[0]];
            } else {
                $want = array_values(array_intersect(array_keys($gpos), $dirs));
                if ($want) {
                    $cmds = array_map(fn($g) => 'get ' . Samba::q($g . '/GPT.INI') . ' ' . Samba::q($tmp . '/' . $g . '.ini'), $want);
                    $s->smbOn($d['host'], 'sysvol', $realmLc . '/Policies', implode('; ', $cmds), 90);
                }
                $rows = [];
                foreach ($gpos as $guid => $g) {
                    $f = $tmp . '/' . $guid . '.ini';
                    $v = null;
                    if (is_file($f)) {
                        $txt = (string)file_get_contents($f);
                        if (str_starts_with($txt, "\xFF\xFE")) $txt = mb_convert_encoding(substr($txt, 2), 'UTF-8', 'UTF-16LE');
                        if (preg_match('/^\s*Version\s*=\s*(\d+)/mi', $txt, $vm)) $v = (int)$vm[1];
                    }
                    $rows[$guid] = !in_array($guid, $dirs, true) ? 'missing' : ($v === null ? 'noini' : ($v === $g['ver'] ? 'ok' : 'diff:' . $v));
                }
                $orphans = array_values(array_diff($dirs, array_keys($gpos)));
                $d['sysvol'] = ['rows' => $rows, 'orphans' => $orphans];
            }
        } catch (Throwable $e) {
            $d['sysvol'] = ['error' => $e->getMessage()];
        } finally {
            foreach (glob($tmp . '/*') ?: [] as $f) @unlink($f);
            @rmdir($tmp);
        }
    }
    unset($d);
}

// ---------- Assistant « nouveau DC » ----------
$fwd = '';
if (is_readable('/etc/samba/smb.conf') && preg_match('/^\s*dns forwarder\s*=\s*([^\s#;]+)/mi', (string)file_get_contents('/etc/samba/smb.conf'), $m)) $fwd = $m[1];
$refIp = dc_ip();
$w = ['s' => get('s') ?: $refIp, 'n' => strtolower(get('n') ?: 'dc' . (count($dcs) + 1)), 'i' => get('i'), 'f' => get('f') ?: $fwd];
$wErr = [];
if (get('wiz') === '1') {
    if (!filter_var($w['s'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $wErr[] = 'IP du DC de référence invalide.';
    if (!preg_match('/^[a-z][a-z0-9-]{0,14}$/', $w['n'])) $wErr[] = 'Nom du nouveau serveur invalide (lettres, chiffres, tirets ; 15 caractères max).';
    elseif (isset($dcs[$w['n'] . '.' . $realmLc])) $wErr[] = 'Un contrôleur nommé ' . $w['n'] . ' existe déjà.';
    if ($w['i'] !== '' && !filter_var($w['i'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $wErr[] = 'IP du nouveau serveur invalide.';
    foreach ($dcs as $d) if ($w['i'] !== '' && $d['ip'] === $w['i']) $wErr[] = 'L\'IP ' . $w['i'] . ' est déjà celle de ' . $d['host'] . '.';
    if ($w['f'] !== '' && !filter_var($w['f'], FILTER_VALIDATE_IP)) $wErr[] = 'Redirecteur DNS invalide.';
}
$cmd = 'sudo bash install-samba-ad.sh -J -s ' . $w['s'] . ' -r ' . $realmLc . ' -n ' . $w['n']
     . ($w['i'] !== '' ? ' -i ' . $w['i'] : '') . ($w['f'] !== '' ? ' -f ' . $w['f'] : '');

$portsOk = fn($d) => !in_array(false, $d['ports'], true);
$state = function ($d) use ($portsOk) {
    if (!$portsOk($d)) return in_array(true, $d['ports'], true) ? 'warn' : 'err';
    if ($d['repl'] && $d['repl']['ko'] !== 0) return 'err';
    if (!empty($d['sysvol']['error'])) return 'warn';
    if (!empty($d['sysvol']['rows']) && array_filter($d['sysvol']['rows'], fn($r) => $r !== 'ok')) return 'warn';
    return 'ok';
};

page_start('Contrôleurs de domaine', 'health');
?>
<div class="toolbar">
  <h1><?= icon('server') ?>Contrôleurs de domaine <span class="muted small"><?= count($dcs) ?> dans <?= h($realmLc) ?></span></h1>
  <div class="actions">
    <a class="btn" href="<?= h(url('health')) ?>">Santé de ce DC</a>
    <a class="btn<?= $sysvolChecked ? '' : ' primary' ?>" href="<?= h(url('dcs', ['sysvol' => '1'])) ?>"><?= $sysvolChecked ? 'Revérifier' : 'Vérifier' ?> la cohérence SYSVOL</a>
  </div>
</div>

<?php if (count($dcs) === 1): ?>
  <div class="flash warn">Un seul contrôleur de domaine : s'il tombe, plus personne ne peut ouvrir de session ni appliquer les GPO.
    Utilisez l'assistant ci-dessous pour en ajouter un second.</div>
<?php endif; ?>
<?php if ($fsmoErr): ?><div class="flash err">Rôles FSMO illisibles : <?= h($fsmoErr) ?></div><?php endif; ?>

<div class="dc-grid">
<?php foreach ($dcs as $d): $st = $state($d); ?>
  <section class="panel dc-card dc-<?= $st ?>">
    <h2><span class="dot dot-<?= $st ?>"></span><?= h($d['cn']) ?>
      <?php if ($d['host'] === $self): ?><span class="tag">ce serveur</span><?php endif; ?></h2>
    <p class="small muted"><?= h($d['host']) ?><?= $d['ip'] ? ' — ' . h($d['ip']) : ' — <b>non résolu en DNS</b>' ?><br><?= h($d['os'] ?: 'Système inconnu') ?></p>
    <div class="dc-ports">
      <?php foreach ($PORTS as $port => $label): ?>
        <span class="port <?= $d['ports'][$port] ? 'ok' : 'ko' ?>" title="Port <?= $port ?>"><?= h($label) ?></span>
      <?php endforeach; ?>
    </div>
    <dl class="kv small">
      <dt>Rôles FSMO</dt><dd><?= $d['roles'] ? h(implode(', ', $d['roles'])) : '<span class="muted">aucun</span>' ?></dd>
      <dt>Réplication</dt><dd>
        <?php if ($d['repl'] === null): ?><span class="muted">sans objet (un seul DC)</span>
        <?php elseif ($d['repl']['ko'] < 0): ?><span class="bad">illisible</span> — <?= h($d['repl']['err']) ?>
        <?php elseif ($d['repl']['ko'] === 0): ?><span class="good"><?= (int)$d['repl']['ok'] ?> liaison(s) réussie(s)</span>
        <?php else: ?><span class="bad"><?= (int)$d['repl']['ko'] ?> en échec</span><?= $d['repl']['err'] ? ' (' . h($d['repl']['err']) . ')' : '' ?>, <?= (int)$d['repl']['ok'] ?> réussie(s)
        <?php endif; ?></dd>
      <dt>SYSVOL</dt><dd>
        <?php if (!$sysvolChecked): ?><span class="muted">non vérifié</span>
        <?php elseif (!empty($d['sysvol']['error'])): ?><span class="bad">inaccessible</span> — <?= h($d['sysvol']['error']) ?>
        <?php else: $bad = array_filter($d['sysvol']['rows'], fn($r) => $r !== 'ok'); ?>
          <?= $bad ? '<span class="bad">' . count($bad) . ' GPO incohérente(s)</span>' : '<span class="good">' . count($d['sysvol']['rows']) . ' GPO à jour</span>' ?>
          <?= $d['sysvol']['orphans'] ? ', ' . count($d['sysvol']['orphans']) . ' dossier(s) orphelin(s)' : '' ?>
        <?php endif; ?></dd>
    </dl>
    <?php if (!empty($d['repl']['raw']) && $d['repl']['ko'] !== 0): ?>
      <details><summary class="small">Détail de la réplication</summary><pre class="small"><?= h($d['repl']['raw']) ?></pre></details>
    <?php endif; ?>
  </section>
<?php endforeach; ?>
</div>

<?php if ($sysvolChecked && count($dcs) > 0 && $gpos): ?>
<section class="panel">
  <h2>Versions des GPO par contrôleur</h2>
  <p class="small muted">Version AD (annuaire, répliqué automatiquement) comparée au fichier GPT.INI présent dans le SYSVOL de chaque DC.
    Samba ne réplique pas SYSVOL : sur un second DC installé par le script, la copie se fait toutes les 5 minutes depuis le DC de référence.</p>
  <table class="grid small">
    <thead><tr><th>GPO</th><th>Version AD</th><?php foreach ($dcs as $d): ?><th><?= h($d['cn']) ?></th><?php endforeach; ?></tr></thead>
    <tbody>
    <?php foreach ($gpos as $guid => $g): $v = Gpo::versions($g['ver']); ?>
      <tr><td><a href="<?= h(url('gpo_view', ['guid' => $guid])) ?>"><?= h($g['name']) ?></a></td>
        <td class="small">U <?= $v['user'] ?> / O <?= $v['machine'] ?></td>
        <?php foreach ($dcs as $d): $r = $d['sysvol']['rows'][$guid] ?? null; ?>
          <td class="small"><?php
            if (!empty($d['sysvol']['error'])) echo '<span class="muted">—</span>';
            elseif ($r === 'ok') echo '<span class="good">✓ à jour</span>';
            elseif ($r === 'missing') echo '<span class="bad">dossier absent</span>';
            elseif ($r === 'noini') echo '<span class="bad">GPT.INI absent</span>';
            elseif ($r !== null) { $dv = Gpo::versions((int)substr($r, 5)); echo '<span class="warn">U ' . $dv['user'] . ' / O ' . $dv['machine'] . '</span>'; }
          ?></td>
        <?php endforeach; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php foreach ($dcs as $d): if (!empty($d['sysvol']['orphans'])): ?>
    <p class="small">Dossiers sans GPO dans l'annuaire sur <b><?= h($d['cn']) ?></b> : <?= h(implode(', ', $d['sysvol']['orphans'])) ?></p>
  <?php endif; endforeach; ?>
</section>
<?php endif; ?>

<section class="panel">
  <h2><?= icon('server') ?>Ajouter un contrôleur de domaine</h2>
  <ol class="wizard-steps small">
    <li>Créez une VM ou un conteneur LXC <b>Debian 12/13 ou Ubuntu 22.04/24.04</b> vierge, avec une IP fixe sur le même réseau.</li>
    <li>Sur le DC de référence (<?= h($dcs[$self]['cn'] ?? 'celui-ci') ?>), le serveur SSH doit accepter root le temps de l'installation :
      <code>apt install openssh-server</code> ; le script installe ensuite une clé dédiée pour la synchronisation de SYSVOL.</li>
    <li>Copiez le script sur le nouveau serveur
      <?php if (can('health.manage') && is_file($installer)): ?>(<a href="<?= h(url('dcs', ['download' => 'installer'])) ?>">télécharger install-samba-ad.sh</a>)<?php endif; ?>
      puis lancez la commande générée ci-dessous ; il demande le mot de passe d'Administrator et, une fois, celui de root sur le DC de référence.</li>
    <li>Revenez sur cette page : le nouveau DC doit apparaître avec une réplication réussie et un SYSVOL à jour. Ajoutez son IP comme second DNS dans votre DHCP.</li>
  </ol>
  <form method="get" class="dc-wiz">
    <input type="hidden" name="p" value="dcs"><input type="hidden" name="wiz" value="1">
    <label>DC de référence (IP)<input name="s" value="<?= h($w['s']) ?>" required></label>
    <label>Nom du nouveau DC<input name="n" value="<?= h($w['n']) ?>" required maxlength="15"></label>
    <label>IP du nouveau DC<input name="i" value="<?= h($w['i']) ?>" placeholder="détectée si vide"></label>
    <label>Redirecteur DNS<input name="f" value="<?= h($w['f']) ?>" placeholder="ex : 192.168.0.254"></label>
    <button class="btn primary">Générer la commande</button>
  </form>
  <?php foreach ($wErr as $e): ?><div class="flash err"><?= h($e) ?></div><?php endforeach; ?>
  <?php if (!$wErr): ?>
    <div class="cmd-box"><pre id="joincmd"><?= h($cmd) ?></pre><button type="button" class="btn small" data-copy="#joincmd">Copier</button></div>
    <p class="small muted">Le nouveau DC sera <b><?= h($w['n'] . '.' . $realmLc) ?></b>. Modifiez ensuite les GPO uniquement sur le DC de référence
      (cet outil s'y connecte déjà : <?= h($self) ?>) ; les modifications faites directement sur le second seraient écrasées par la synchronisation.</p>
  <?php endif; ?>
</section>
<?php
page_end();
