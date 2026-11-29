<?php
// GPO > Scripts (ouverture/fermeture de session, démarrage/arrêt)
$g = gpo();
$guid = Gpo::checkGuid(get('guid'));
$scope = get('scope') === 'machine' ? 'machine' : 'user';
$root = $scope === 'machine' ? 'Machine/Scripts' : 'User/Scripts';
$tool = $scope === 'machine' ? GpoScripts::TOOL_MACHINE : GpoScripts::TOOL_USER;

$loadIni = fn(string $ini) => GpoScripts::parseIni($g->readFile($guid, $root, $ini));
$saveIni = function (string $ini, array $sections, string $summary) use ($g, $guid, $scope, $root, $tool) {
    $g->writeFile($guid, $scope, $root, $ini, GpoScripts::buildIni($sections), [[GpoScripts::CSE, $tool]], 'gpo.scripts', $summary);
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    do_post(function () use ($g, $guid, $scope, $root, $loadIni, $saveIni) {
        $type = (string)post('type');
        if (!isset(GpoScripts::TYPES[$scope][$type])) throw new RuntimeException('Type de script invalide.');
        $label = GpoScripts::TYPES[$scope][$type];
        switch ((string)post('action')) {
            case 'upload':
                $f = $_FILES['script'] ?? null;
                if (!$f || $f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Choisissez un fichier.');
                $file = preg_replace('/[^A-Za-z0-9._ -]/', '_', basename((string)$f['name']));
                $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                if (!in_array($ext, ['bat', 'cmd', 'vbs', 'ps1', 'js'], true)) throw new RuntimeException('Formats acceptés : .bat, .cmd, .vbs, .js, .ps1');
                if ($f['size'] > 1024 * 1024) throw new RuntimeException('Script trop volumineux (1 Mo max).');
                [$share, $dir] = $g->sysvolPath($g->get($guid));
                $s = samba();
                foreach (explode('/', $root . '/' . $type) as $i => $part) {
                    $parent = $dir . '/' . implode('/', array_slice(explode('/', $root . '/' . $type), 0, $i));
                    $s->smbMkdir($share, rtrim($parent, '/'), $part);
                }
                $s->smbPut($share, $dir . '/' . $root . '/' . $type, $file, (string)file_get_contents($f['tmp_name']));
                $ini = GpoScripts::iniFor($file);
                $sec = $loadIni($ini);
                $sec[$type] = array_values(array_filter($sec[$type] ?? [], fn($x) => strcasecmp($x['cmd'], $file) !== 0));
                $sec[$type][] = ['cmd' => $file, 'params' => trim((string)post('params'))];
                $saveIni($ini, $sec, "$label : $file ajouté");
                return "Script « $file » ajouté ($label).";
            case 'delete':
                $file = (string)post('file');
                $ini = GpoScripts::iniFor($file);
                $sec = $loadIni($ini);
                $sec[$type] = array_values(array_filter($sec[$type] ?? [], fn($x) => strcasecmp($x['cmd'], $file) !== 0));
                $saveIni($ini, $sec, "$label : $file retiré");
                if (!str_contains($file, '\\') && !str_contains($file, '/')) $g->deleteFile($guid, $root . '/' . $type, $file);
                return "Script « $file » retiré.";
            case 'params':
                $file = (string)post('file');
                $ini = GpoScripts::iniFor($file);
                $sec = $loadIni($ini);
                foreach ($sec[$type] ?? [] as $i => $x) if (strcasecmp($x['cmd'], $file) === 0) $sec[$type][$i]['params'] = trim((string)post('params'));
                $saveIni($ini, $sec, "$label : paramètres de $file");
                return 'Paramètres enregistrés.';
        }
        throw new RuntimeException('Action inconnue.');
    });
}

$o = $g->get($guid);
$name = $o['displayname'][0] ?? $guid;
$err = '';
try { $bat = $loadIni('scripts.ini'); $ps = $loadIni('psscripts.ini'); } catch (Throwable $e) { $bat = $ps = []; $err = $e->getMessage(); }

page_start($name . ' — Scripts', 'gpo');
gpo_header($guid, $name, 'gpo_scripts');
?>
<div class="toolbar">
  <div class="tabs">
    <a class="<?= $scope === 'user' ? 'active' : '' ?>" href="<?= h(url('gpo_scripts', ['guid' => $guid, 'scope' => 'user'])) ?>"><?= icon('user') ?> Utilisateur (session)</a>
    <a class="<?= $scope === 'machine' ? 'active' : '' ?>" href="<?= h(url('gpo_scripts', ['guid' => $guid, 'scope' => 'machine'])) ?>"><?= icon('computer') ?> Ordinateur (démarrage)</a>
  </div>
</div>
<?php if ($err): ?><div class="flash err"><?= h($err) ?></div><?php endif; ?>
<div class="cols">
<?php foreach (GpoScripts::TYPES[$scope] as $type => $label):
    $list = array_merge(array_map(fn($x) => $x + ['ps' => false], $bat[$type] ?? []), array_map(fn($x) => $x + ['ps' => true], $ps[$type] ?? [])); ?>
  <section class="panel">
    <h2><?= h($label) ?> <span class="count"><?= count($list) ?></span></h2>
    <?php if ($list): ?>
      <ul class="member-list">
      <?php foreach ($list as $x): ?>
        <li><?= icon('setting') ?><span><code><?= h($x['cmd']) ?></code><?= $x['ps'] ? ' <span class="tag">PowerShell</span>' : '' ?></span>
          <form method="post" class="inline params-form"><?= csrf_field() ?><input type="hidden" name="action" value="params"><input type="hidden" name="type" value="<?= h($type) ?>">
            <input type="hidden" name="file" value="<?= h($x['cmd']) ?>"><input name="params" value="<?= h($x['params']) ?>" placeholder="paramètres" class="small"><button class="btn small">✓</button></form>
          <?= post_button('delete', '×', ['type' => $type, 'file' => $x['cmd']], 'Retirer ce script ?', 'small') ?></li>
      <?php endforeach; ?>
      </ul>
    <?php else: ?><p class="muted small">Aucun script.</p><?php endif; ?>
    <form method="post" class="form mt8" enctype="multipart/form-data">
      <?= csrf_field() ?><input type="hidden" name="action" value="upload"><input type="hidden" name="type" value="<?= h($type) ?>">
      <div class="row"><label>Fichier<input type="file" name="script" accept=".bat,.cmd,.vbs,.js,.ps1" required></label>
        <label>Paramètres<input name="params" placeholder="facultatif"></label></div>
      <button class="btn primary">Ajouter le script</button>
    </form>
  </section>
<?php endforeach; ?>
</div>
<p class="small muted">Les scripts sont copiés dans SYSVOL (dossier <code><?= h($root) ?></code> de la GPO). Les scripts PowerShell (.ps1) sont déclarés séparément, comme le fait GPMC.
<?= $scope === 'user' ? 'Astuce : pour mapper des lecteurs, préférez l\'onglet « Lecteurs », plus fiable qu\'un script.' : 'Les scripts de démarrage s\'exécutent avec le compte Système du poste.' ?></p>
<?php page_end();
