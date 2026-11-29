<?php
// Éditeur « Modèles d'administration » d'une GPO (équivalent de l'éditeur de gestion des stratégies de groupe)
$g = gpo();
$A = admx();
$guid  = Gpo::checkGuid(get('guid'));
$scope = get('scope') === 'user' ? 'user' : 'machine';
$cat   = get('cat');
$polId = get('pol');
$q     = get('q');
$view  = get('view');                          // 'configured' = toutes les stratégies configurées
$self  = fn(array $extra = []) => url('admx', ['guid' => $guid, 'scope' => $scope] + (get('all') === '1' ? ['all' => '1'] : []) + $extra);

// ---------------------------------------------------------------------------
// Actions
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    do_post(function () use ($g, $A, $guid, $scope, $self) {
        switch ((string)post('action')) {
            case 'refresh':
                $want = (string)post('lang');
                $idx = $A->refresh($want !== '' ? $want : null);
                return sprintf('Modèles chargés : %d fichiers, %d stratégies (langue %s).', $idx['files'], count($idx['pols']), $idx['lang'] ?: 'aucune');
            case 'admxload':
                $A->loadSambaTemplates();
                $A->refresh();
                return 'Modèles Samba installés dans le magasin central et chargés.';
            case 'save':
                $idx = $A->index() ?? throw new RuntimeException('Modèles non chargés.');
                $id = (string)post('pol');
                $p = $idx['pols'][$id] ?? throw new RuntimeException('Stratégie inconnue.');
                $state = (string)post('state');
                if (!in_array($state, ['notconfigured', 'enabled', 'disabled'], true)) throw new RuntimeException('État invalide.');
                $input = is_array($_POST['el'] ?? null) ? $_POST['el'] : [];
                $entries = Admx::apply($g->readPol($guid, $scope), $p, $state, $input);
                $label = ['notconfigured' => 'Non configuré', 'enabled' => 'Activé', 'disabled' => 'Désactivé'][$state];
                $g->writePol($guid, $scope, $entries, $p['name'] . ' : ' . $label);
                return ["« {$p['name']} » : $label.", $self(['pol' => $id, 'cat' => $p['parent']])];
        }
        throw new RuntimeException('Action inconnue.');
    });
}

// ---------------------------------------------------------------------------
// Données
// ---------------------------------------------------------------------------
$gpoObj = $g->get($guid);
$gpoName = $gpoObj['displayname'][0] ?? $guid;
$idx = $A->index();
// N'afficher que les modèles qui ont un effet sur les postes visés par la GPO (Windows / Linux)
$target = GpoTarget::effective($guid);
$showAll = get('all') === '1';
$idxFull = $idx;
$hidden = 0;
if ($idx && $target !== 'both' && !$showAll) {
    $before = count($idx['pols']);
    $idx['pols'] = array_filter($idx['pols'], fn($p) => GpoTarget::policyFits($p, $target));
    $hidden = $before - count($idx['pols']);
}
$entries = $idx ? $g->readPol($guid, $scope) : [];
$scopeLabel = $scope === 'machine' ? 'Configuration ordinateur' : 'Configuration utilisateur';
$stateLabel = ['notconfigured' => 'Non configuré', 'enabled' => 'Activé', 'disabled' => 'Désactivé'];

$pol = $idx && $polId !== '' ? ($idxFull['pols'][$polId] ?? null) : null;
if ($pol && $cat === '') $cat = $pol['parent'];

/** Arbre des catégories */
function admx_tree(array $idx, array $visible, string $current, callable $link): array
{
    $kids = [];
    foreach ($idx['cats'] as $id => $c) if (isset($visible[$id])) $kids[$c['parent']][] = $id;
    $openPath = array_column(Admx::catPath($idx, $current), 'id');
    $build = function (string $parent) use (&$build, $kids, $idx, $current, $openPath, $link): array {
        $out = [];
        foreach ($kids[$parent] ?? [] as $id) {
            $out[] = ['label' => $idx['cats'][$id]['name'], 'href' => $link($id), 'icon' => 'folder',
                      'sel' => $id === $current, 'open' => in_array($id, $openPath, true), 'children' => $build($id)];
        }
        return $out;
    };
    return $build('');
}

function state_badge(string $st): string
{
    $cls = ['enabled' => 'st-on', 'disabled' => 'st-off', 'notconfigured' => 'st-nc'][$st];
    $txt = ['enabled' => 'Activé', 'disabled' => 'Désactivé', 'notconfigured' => 'Non configuré'][$st];
    return '<span class="st ' . $cls . '">' . $txt . '</span>';
}

function policy_rows(array $pols, array $entries, callable $link, bool $showCat = false, array $idx = []): string
{
    if (!$pols) return '<p class="muted">Aucune stratégie.</p>';
    $h = '<table class="grid"><thead><tr><th>Paramètre</th>' . ($showCat ? '<th>Catégorie</th>' : '') . '<th>État</th></tr></thead><tbody>';
    foreach ($pols as $id => $p) {
        $st = Admx::state($entries, $p);
        $pf = GpoTarget::ofPolicy($p);
        $os = $pf === 'linux' ? ' <span class="os-badge os-lin">Linux</span>' : ($showCat && $pf === 'windows' ? ' <span class="os-badge os-win">Windows</span>' : '');
        $h .= '<tr><td><a href="' . h($link($id)) . '">' . icon('setting') . h($p['name']) . '</a>' . $os . '</td>'
            . ($showCat ? '<td class="small muted">' . h(implode(' › ', array_column(Admx::catPath($idx, $p['parent']), 'name'))) . '</td>' : '')
            . '<td>' . state_badge($st) . '</td></tr>';
    }
    return $h . '</tbody></table>';
}

/** Contrôle de formulaire pour un élément de présentation */
function admx_control(array $c, ?array $el, $value, bool $hasValue): string
{
    $id = $c['ref'];
    $name = 'el[' . h($id) . ']';
    $label = h($c['label']);
    switch ($c['type']) {
        case 'text':
            return '<p class="admx-text">' . nl2br($label) . '</p>';
        case 'checkBox':
            $checked = $hasValue ? (bool)$value : (bool)($c['default'] ?? false);
            return '<label class="check"><input type="hidden" name="' . $name . '" value="0"><input type="checkbox" name="' . $name . '" value="1"' . ($checked ? ' checked' : '') . '> ' . $label . '</label>';
        case 'decimalTextBox':
        case 'longDecimalTextBox':
            $v = $hasValue ? (string)$value : (string)($c['default'] ?? '');
            $mm = $el ? ' min="' . (int)$el['min'] . '" max="' . (int)$el['max'] . '"' : '';
            return '<label>' . $label . '<input type="number" name="' . $name . '" value="' . h($v) . '"' . $mm . ' step="1"></label>';
        case 'textBox':
            $v = $hasValue ? (string)$value : (string)($c['default'] ?? '');
            $ml = $el ? ' maxlength="' . (int)$el['maxLength'] . '"' : '';
            return '<label>' . $label . '<input name="' . $name . '" value="' . h($v) . '"' . $ml . '></label>';
        case 'comboBox':
            $v = $hasValue ? (string)$value : (string)($c['default'] ?? '');
            $dl = 'dl-' . preg_replace('/[^A-Za-z0-9_-]/', '', $id);
            $h = '<label>' . $label . '<input name="' . $name . '" value="' . h($v) . '" list="' . $dl . '"></label><datalist id="' . $dl . '">';
            foreach ($c['suggestions'] ?? [] as $s) $h .= '<option value="' . h($s) . '">';
            return $h . '</datalist>';
        case 'dropdownList':
            $sel = $hasValue ? (int)$value : (int)($c['default'] ?? 0);
            $h = '<label>' . $label . '<select name="' . $name . '">';
            foreach ($el['items'] ?? [] as $i => $it) $h .= '<option value="' . $i . '"' . ($i === $sel ? ' selected' : '') . '>' . h($it['label']) . '</option>';
            return $h . '</select></label>';
        case 'listBox':
            $hint = ($el['explicitValue'] ?? false) ? 'Une entrée par ligne, au format nom=valeur' : 'Une valeur par ligne';
            return '<label>' . $label . '<textarea name="' . $name . '" rows="5" placeholder="' . h($hint) . '">' . h($hasValue ? (string)$value : '') . '</textarea>'
                 . '<span class="small muted">' . h($hint) . '</span></label>';
        case 'multiTextBox':
            return '<label>' . $label . '<textarea name="' . $name . '" rows="4">' . h($hasValue ? (string)$value : '') . '</textarea></label>';
    }
    return '';
}

page_start($gpoName . ' — Modèles d\'administration', 'gpo');
?>
<div class="crumbs">
  <a href="<?= h(url('gpo')) ?>">Objets de stratégie de groupe</a> ›
  <a href="<?= h(url('gpo_view', ['guid' => $guid])) ?>"><?= h($gpoName) ?></a> ›
  <?= h($scopeLabel) ?> › <a href="<?= h($self()) ?>">Modèles d'administration</a>
  <?php if ($idx) foreach (Admx::catPath($idx, $cat) as $c) echo ' › <a href="' . h($self(['cat' => $c['id']])) . '">' . h($c['name']) . '</a>'; ?>
</div>
<div class="toolbar">
  <h1><?= icon('gpo') ?><?= h($gpoName) ?></h1>
  <div class="tabs">
    <a class="<?= $scope === 'machine' ? 'active' : '' ?>" href="<?= h(url('admx', ['guid' => $guid, 'scope' => 'machine'])) ?>"><?= icon('computer') ?> Configuration ordinateur</a>
    <a class="<?= $scope === 'user' ? 'active' : '' ?>" href="<?= h(url('admx', ['guid' => $guid, 'scope' => 'user'])) ?>"><?= icon('user') ?> Configuration utilisateur</a>
  </div>
</div>
<?php gpo_subnav($guid, 'admx'); ?>

<?php if (!$idx): ?>
<section class="panel">
  <h2>Modèles d'administration non chargés</h2>
  <p>L'éditeur lit les fichiers <code>.admx</code> / <code>.adml</code> du <strong>magasin central</strong> :
     <code>\\<?= h(cfg('dc_host')) ?>\SYSVOL\<?= h(cfg('realm')) ?>\Policies\PolicyDefinitions</code></p>
  <div class="buttons">
    <?= post_button('refresh', 'Charger le magasin central', [], '', 'primary') ?>
    <?= post_button('admxload', 'Installer les modèles Samba (Linux)', [], 'Copier les modèles ADMX fournis par Samba dans le magasin central ?') ?>
  </div>
  <h3>Ajouter les modèles Windows</h3>
  <ol class="small">
    <li>Téléchargez « Administrative Templates (.admx) for Windows 11 » sur le site de Microsoft et installez-le sur un poste Windows.</li>
    <li>Copiez le dossier <code>C:\Program Files (x86)\Microsoft Group Policy\Windows 11 …\PolicyDefinitions</code>
        vers <code>\\<?= h(cfg('dc_host')) ?>\SYSVOL\<?= h(cfg('realm')) ?>\Policies\</code> (avec un compte Domain Admins).</li>
    <li>Revenez ici et cliquez sur « Charger le magasin central ».</li>
  </ol>
</section>
<?php page_end(); return; endif;

$visible = Admx::visibleCats($idx, $scope);
$link = fn(string $pid) => $self(['pol' => $pid]);
?>
<div class="split">
  <aside class="side side-wide">
    <form method="get" action="index.php" class="side-search">
      <input type="hidden" name="p" value="admx"><input type="hidden" name="guid" value="<?= h($guid) ?>"><input type="hidden" name="scope" value="<?= h($scope) ?>">
      <input name="q" value="<?= h($q) ?>" placeholder="Rechercher un paramètre, une clé…" autocomplete="off" data-admx-search>
      <?php if ($cat !== '' && $q === ''): ?><input type="hidden" name="cat" value="<?= h($cat) ?>"><?php endif; ?>
    </form>
    <?= tree_html([
          ['label' => 'Paramètres configurés', 'href' => $self(['view' => 'configured']), 'icon' => 'check', 'sel' => $view === 'configured',
           'badge' => (string)count(Admx::configured($idxFull, $entries, $scope))],
          ['label' => "Modèles d'administration", 'href' => $self(), 'icon' => 'gpo', 'open' => true,
           'sel' => $cat === '' && $view === '' && $q === '' && !$pol,
           'children' => admx_tree($idx, $visible, $cat, fn($id) => $self(['cat' => $id]))],
       ]) ?>
    <?php if ($target !== 'both'): ?>
    <div class="side-form small os-scope">
      <?php if (!$showAll): ?>
        <?= GpoTarget::badge($target) ?> Seuls les modèles utiles aux postes <?= $target === 'linux' ? 'Linux' : 'Windows' ?> sont affichés
        (<?= $hidden ?> masqués). <a href="<?= h(url('admx', ['guid' => $guid, 'scope' => $scope, 'all' => '1'])) ?>">Tout afficher</a>
        <?php if ($target === 'linux' && !count($idx['pols'])): ?>
          <div class="flash warn mt8">Aucun modèle Linux dans le magasin central.<br><?= post_button('admxload', 'Installer les modèles Samba (Linux)', [], 'Copier les modèles ADMX fournis par Samba dans le magasin central ?', 'small primary') ?></div>
        <?php endif; ?>
      <?php else: ?>
        Tous les modèles sont affichés. <a href="<?= h(url('admx', ['guid' => $guid, 'scope' => $scope])) ?>">Seulement ceux pour <?= $target === 'linux' ? 'Linux' : 'Windows' ?></a>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <div class="side-form small muted">
      <?= (int)$idx['files'] ?> fichiers · <?= count($idx['pols']) ?> stratégies · <?= h($idx['lang'] ?: '—') ?><br>
      Chargés le <?= h(date('d/m/Y H:i', (int)$idx['fetched'])) ?>
      <form method="post" class="lang-form">
        <?= csrf_field() ?><input type="hidden" name="action" value="refresh">
        <select name="lang" title="Langue des modèles">
          <?php foreach (($idx['langs'] ?? [$idx['lang']]) as $l) echo '<option' . ($l === $idx['lang'] ? ' selected' : '') . '>' . h($l) . '</option>'; ?>
        </select>
        <button class="btn small">Recharger</button>
      </form>
      <?php if (!empty($idx['langs']) && !in_array('fr-fr', array_map('strtolower', $idx['langs']), true)): ?>
        <span class="warn">Dossier fr-FR absent du magasin central.</span>
      <?php endif; ?>
    </div>
  </aside>

  <section class="content">
<?php if ($pol):
    $st = Admx::state($entries, $pol);
    $vals = Admx::elementValues($entries, $pol);
    $applies = Admx::appliesTo($pol, $scope); ?>
    <form method="post" class="panel admx-editor">
      <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="pol" value="<?= h($polId) ?>">
      <h2><?= icon('setting') ?><?= h($pol['name']) ?></h2>
      <?php $pf = GpoTarget::ofPolicy($pol); if ($pf !== 'both' && $target !== 'both' && $pf !== $target): ?>
        <div class="flash warn">Ce paramètre concerne les postes <?= $pf === 'linux' ? 'Linux' : 'Windows' ?>, alors que cette GPO vise les postes <?= $target === 'linux' ? 'Linux' : 'Windows' ?>.</div>
      <?php endif; ?>
      <?php if (!$applies): ?><div class="flash warn">Ce paramètre ne s'applique pas à la <?= h(mb_strtolower($scopeLabel)) ?>.</div><?php endif; ?>
      <div class="admx-grid">
        <div>
          <fieldset class="states">
            <?php foreach ($stateLabel as $k => $l): ?>
              <label class="check"><input type="radio" name="state" value="<?= $k ?>"<?= $st === $k ? ' checked' : '' ?>> <?= h($l) ?></label>
            <?php endforeach; ?>
          </fieldset>
          <p class="small"><strong>Pris en charge sur :</strong> <?= h($pol['supportedText'] ?: '—') ?></p>
          <?php if ($pol['presentation']): ?>
          <fieldset class="options" id="admx-options"<?= $st === 'enabled' ? '' : ' disabled' ?>>
            <legend>Options</legend>
            <?php foreach ($pol['presentation'] as $c) {
                $el = $pol['elements'][$c['ref']] ?? null;
                echo admx_control($c, $el, $vals[$c['ref']] ?? null, $st === 'enabled' && array_key_exists($c['ref'], $vals));
            } ?>
          </fieldset>
          <?php endif; ?>
        </div>
        <div class="admx-help">
          <strong>Aide</strong>
          <div><?= nl2br(h($pol['explain'] ?: '—')) ?></div>
          <details class="small"><summary>Détails techniques</summary>
            <p>Fichier : <code><?= h($pol['file']) ?></code><br>Clé : <code><?= $scope === 'machine' ? 'HKLM' : 'HKCU' ?>\<?= h($pol['key']) ?></code>
            <?= $pol['valueName'] !== '' ? '<br>Valeur : <code>' . h($pol['valueName']) . '</code>' : '' ?></p>
          </details>
        </div>
      </div>
      <div class="buttons">
        <button class="btn primary">Enregistrer</button>
        <a class="btn" href="<?= h($self(['cat' => $pol['parent']])) ?>">Retour à la liste</a>
      </div>
    </form>

<?php elseif ($q !== ''):
    $sc = in_array(get('sc'), ['machine', 'user', 'both'], true) ? get('sc') : 'both';
    $onlyConf = get('conf') === '1';
    $inCat = get('incat') === '1' && $cat !== '' ? $cat : '';
    $words = Admx::words($q);
    // états des deux configurations
    $ent = ['machine' => $scope === 'machine' ? $entries : null, 'user' => $scope === 'user' ? $entries : null];
    foreach ($ent as $k => $v) if ($v === null) { try { $ent[$k] = $g->readPol($guid, $k); } catch (Throwable $e) { $ent[$k] = []; } }
    $confIds = null;
    if ($onlyConf) {
        $confIds = [];
        foreach (['machine', 'user'] as $k) if ($sc === 'both' || $sc === $k) $confIds += Admx::configured($idx, $ent[$k], $k);
    }
    $hits = Admx::search($idx, $q, $sc, $confIds, $inCat, 300);
    $fl = fn(array $over) => $self(['q' => $q, 'sc' => $sc, 'conf' => $onlyConf ? '1' : '', 'incat' => $inCat !== '' ? '1' : '', 'cat' => $cat] + $over);
    $scLabel = ['both' => 'Les deux', 'machine' => 'Ordinateur', 'user' => 'Utilisateur']; ?>
    <div class="search-head">
      <h2>« <?= h($q) ?> » <span class="count"><?= count($hits) ?><?= count($hits) >= 300 ? '+' : '' ?></span></h2>
      <div class="search-filters">
        <div class="seg"><?php foreach ($scLabel as $k => $l): ?><a class="<?= $sc === $k ? 'on' : '' ?>" href="<?= h($fl(['sc' => $k])) ?>"><?= h($l) ?></a><?php endforeach; ?></div>
        <a class="chip-toggle<?= $onlyConf ? ' on' : '' ?>" href="<?= h($fl(['conf' => $onlyConf ? '' : '1'])) ?>">✓ Configurés seulement</a>
        <?php if ($cat !== ''): ?><a class="chip-toggle<?= $inCat !== '' ? ' on' : '' ?>" href="<?= h($fl(['incat' => $inCat !== '' ? '' : '1'])) ?>">Dans « <?= h($idx['cats'][$cat]['name'] ?? '') ?> »</a><?php endif; ?>
      </div>
    </div>
    <?php if (!$hits): ?>
      <div class="empty-state">Aucun paramètre ne correspond.<br><span class="small muted">Essayez moins de mots, un synonyme, ou le nom d'une clé de registre (ex. <code>NoAutoUpdate</code>).</span></div>
    <?php else: ?>
    <ul class="search-results">
    <?php foreach ($hits as $hit):
        $p = $idx['pols'][$hit['id']];
        $pScope = $p['class'] === 'Machine' ? 'machine' : ($p['class'] === 'User' ? 'user' : ($sc === 'both' ? $scope : $sc));
        $st = Admx::state($ent[$pScope], $p);
        $reg = ($pScope === 'machine' ? 'HKLM' : 'HKCU') . '\\' . $p['key'] . ($p['valueName'] !== '' ? ' → ' . $p['valueName'] : ''); ?>
      <li>
        <div class="sr-main">
          <a class="sr-title" href="<?= h(url('admx', ['guid' => $guid, 'scope' => $pScope, 'pol' => $hit['id']])) ?>"><?= icon('setting') ?><span><?= Admx::highlight($p['name'], $words) ?></span></a>
          <div class="sr-path"><?= Admx::highlight(implode(' › ', array_column(Admx::catPath($idx, $p['parent']), 'name')), $words) ?></div>
          <?php if (($sn = Admx::snippet($p['explain'], $words)) !== ''): ?><div class="sr-snip"><?= $sn ?></div><?php endif; ?>
          <?php if ($hit['matchReg']): ?><div class="sr-reg"><code><?= Admx::highlight($reg, $words) ?></code></div><?php endif; ?>
        </div>
        <div class="sr-side">
          <span class="sr-scope"><?= $p['class'] === 'Both' ? 'Ordinateur + Utilisateur' : ($p['class'] === 'Machine' ? 'Ordinateur' : 'Utilisateur') ?></span>
          <?= state_badge($st) ?>
        </div>
      </li>
    <?php endforeach; ?>
    </ul>
    <?php endif; ?>

<?php elseif ($view === 'configured'):
    $conf = Admx::configured($idxFull, $entries, $scope);
    $pols = array_intersect_key($idxFull['pols'], $conf);
    $other = Admx::unmatched($idx, $entries, array_keys($conf)); ?>
    <h2>Paramètres configurés — <?= h($scopeLabel) ?> <span class="muted small">(<?= count($pols) ?>)</span></h2>
    <?= policy_rows($pols, $entries, $link, true, $idx) ?>
    <?php if ($other): ?>
      <h3>Valeurs de registre hors modèles (<?= count($other) ?>)</h3>
      <p class="small muted">Valeurs présentes dans Registry.pol mais décrites par aucun modèle chargé (modifiables dans l'éditeur brut de la GPO).</p>
      <table class="grid small"><tbody>
      <?php foreach ($other as $e): ?><tr><td><code><?= h($e['key']) ?></code></td><td><code><?= h($e['name']) ?></code></td><td><code><?= h(RegPol::display($e)) ?></code></td></tr><?php endforeach; ?>
      </tbody></table>
    <?php endif; ?>

<?php else:
    $subcats = array_filter($idx['cats'], fn($c, $id) => $c['parent'] === $cat && isset($visible[$id]), ARRAY_FILTER_USE_BOTH);
    $pols = $cat !== '' ? Admx::policiesIn($idx, $cat, $scope) : []; ?>
    <h2><?= h($cat !== '' ? ($idx['cats'][$cat]['name'] ?? '') : 'Modèles d\'administration') ?></h2>
    <?php if ($pols): ?>
      <?= policy_rows($pols, $entries, $link) ?>
    <?php elseif ($cat === ''): ?>
      <p class="muted">Choisissez une catégorie dans l'arborescence, ou recherchez un paramètre par son nom.</p>
    <?php elseif ($subcats): ?>
      <p class="muted">Cette catégorie ne contient que des sous-dossiers : dépliez-la dans l'arborescence.</p>
    <?php else: ?>
      <p class="muted">Aucun paramètre dans cette catégorie pour la <?= h(mb_strtolower($scopeLabel)) ?>.</p>
    <?php endif; ?>
<?php endif; ?>
  </section>
</div>
<?php page_end();
