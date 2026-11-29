<?php
declare(strict_types=1);

require dirname(__DIR__) . '/lib/bootstrap.php';

$page = get('p', 'home');
$pages = ['login', 'logout', 'home', 'aduc', 'object', 'create', 'search', 'api', 'api_dnd', 'dns', 'gpo', 'gpo_view', 'admx', 'domain', 'health', 'csv', 'gpo_drives', 'rsop', 'audit', 'roles', 'cleanup', 'gpo_security', 'gpo_localgroups', 'gpo_printers', 'gpo_scripts', 'gpo_report', 'dcs', 'gpo_linux'];
if (!in_array($page, $pages, true)) { http_response_code(404); $page = 'home'; }

if ($page !== 'login' && !is_logged()) redirect(url('login'));
$GLOBALS['page'] = $page;
if ($page !== 'login' && array_key_exists($page, Roles::PAGES) && Roles::PAGES[$page] !== null && !can(Roles::PAGES[$page])) {
    http_response_code(403);
    if (in_array($page, ['api', 'api_dnd'], true)) { header('Content-Type: application/json'); echo json_encode(['ok' => false, 'msg' => 'Accès non autorisé pour votre rôle.']); exit; }
    page_start('Accès refusé');
    echo '<div class="empty-state"><strong>Accès non autorisé</strong><br><span class="small muted">Votre rôle (' . h($_SESSION['role'] ?? '') . ') ne permet pas d\'ouvrir cette page.</span></div>';
    page_end();
    exit;
}

ob_start();
try {
    require APP_ROOT . '/pages/' . $page . '.php';
    ob_end_flush();
} catch (Throwable $e) {
    while (ob_get_level() > 0) ob_end_clean();      // jette une page à moitié rendue
    if (!headers_sent()) http_response_code(500);
    error_log('[openwebrsat] ' . $e);
    page_start('Erreur');
    echo '<div class="flash err">' . h($e->getMessage()) . '</div><p><a href="javascript:history.back()">← Retour</a></p>';
    page_end();
}
