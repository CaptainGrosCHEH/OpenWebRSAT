<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
$GLOBALS['CFG'] = require APP_ROOT . '/config.php';

// Fuseau horaire : celui du serveur (PHP utilise UTC par défaut)
(function () {
    $tz = (string)($GLOBALS['CFG']['timezone'] ?? '');
    if ($tz === '') $tz = trim((string)@file_get_contents('/etc/timezone'));
    if ($tz === '' && preg_match('#zoneinfo/(.+)$#', (string)@readlink('/etc/localtime'), $m)) $tz = $m[1];
    if ($tz === '' || !@date_default_timezone_set($tz)) date_default_timezone_set('UTC');
})();

require_once __DIR__ . '/Audit.php';
require_once __DIR__ . '/SecDesc.php';
require_once __DIR__ . '/AD.php';
require_once __DIR__ . '/Samba.php';
require_once __DIR__ . '/Dns.php';
require_once __DIR__ . '/RegPol.php';
require_once __DIR__ . '/Drives.php';
require_once __DIR__ . '/Prefs.php';
require_once __DIR__ . '/Gpo.php';
require_once __DIR__ . '/GpoTarget.php';
require_once __DIR__ . '/LinuxGpo.php';
require_once __DIR__ . '/Admx.php';
require_once __DIR__ . '/Health.php';
require_once __DIR__ . '/UserCsv.php';
require_once __DIR__ . '/Rsop.php';
require_once __DIR__ . '/Roles.php';
require_once __DIR__ . '/view.php';

// ---------------------------------------------------------------------------
// Session sécurisée
// ---------------------------------------------------------------------------
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
// Préfixe « __Host- » en HTTPS : le navigateur refuse alors tout cookie de même nom posé
// par un sous-domaine ou en HTTP (protection contre l'injection de cookie).
session_name($https ? '__Host-OWRSESSID' : 'OWRSESSID');
session_set_cookie_params([
    'lifetime' => 0, 'path' => '/', 'secure' => $https,
    'httponly' => true, 'samesite' => 'Strict',
]);
session_start();

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; img-src 'self' data:; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
header('Cache-Control: no-store');                  // pages d'administration : pas de copie dans le cache du navigateur
header('Cross-Origin-Opener-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');

// ---------------------------------------------------------------------------
// Helpers généraux
// ---------------------------------------------------------------------------
function cfg(string $k, $default = null) { return $GLOBALS['CFG'][$k] ?? $default; }
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function post(string $k, $d = '') { return isset($_POST[$k]) ? (is_string($_POST[$k]) ? trim($_POST[$k]) : $_POST[$k]) : $d; }
function get(string $k, $d = '')  { return isset($_GET[$k]) && is_string($_GET[$k]) ? trim($_GET[$k]) : $d; }
function url(string $page, array $params = []): string {
    return 'index.php?' . http_build_query(['p' => $page] + $params);
}
/** IPv4 du DC auquel l'outil est connecté (évite les adresses de bouclage de /etc/hosts) */
function dc_ip(): string {
    $sa = (string)($_SERVER['SERVER_ADDR'] ?? '');
    if (filter_var($sa, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && !str_starts_with($sa, '127.')) return $sa;
    foreach (gethostbynamel((string)cfg('dc_host')) ?: [] as $ip) if (!str_starts_with($ip, '127.')) return $ip;
    return (string)(gethostbynamel((string)cfg('dc_host'))[0] ?? '');
}
function redirect(string $u): never { header('Location: ' . $u); exit; }
function back(string $fallback = 'index.php'): never {
    $ref = $_SERVER['HTTP_REFERER'] ?? '';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($ref !== '' && parse_url($ref, PHP_URL_HOST) === parse_url('//' . $host, PHP_URL_HOST)) redirect($ref);
    redirect($fallback);
}

/**
 * Cellules CSV sûres pour Excel/LibreOffice : une valeur commençant par = + - @ (ou tabulation)
 * serait exécutée comme une formule à l'ouverture. On la préfixe d'une apostrophe (retirée à l'import).
 */
function csv_safe(array $row): array {
    return array_map(fn($v) => is_string($v) && $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false ? "'" . $v : $v, $row);
}
function flash(string $type, string $msg): void { $_SESSION['flash'][] = [$type, $msg]; }
function flashes(): array { $f = $_SESSION['flash'] ?? []; unset($_SESSION['flash']); return $f; }

// ---------------------------------------------------------------------------
// CSRF
// ---------------------------------------------------------------------------
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="_csrf" value="' . h(csrf_token()) . '">'; }
function csrf_check(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['_csrf'] ?? ''))) {
        http_response_code(400);
        exit('Jeton CSRF invalide. Rechargez la page.');
    }
}

// ---------------------------------------------------------------------------
// Authentification
//   Le mot de passe est chiffré dans la session (AES-256-GCM) ; la clé est
//   conservée uniquement dans un cookie du navigateur. Un vol des fichiers
//   de session côté serveur ne suffit donc pas à récupérer le mot de passe.
// ---------------------------------------------------------------------------
function key_cookie_name(): string { return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? '__Host-OWRKEY' : 'OWRKEY'; }

function store_credentials(string $user, string $pass): void {
    $key = random_bytes(32);
    $iv  = random_bytes(12);
    $tag = '';
    $ct  = openssl_encrypt($pass, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    $_SESSION['auth'] = ['user' => $user, 'ct' => base64_encode($ct), 'iv' => base64_encode($iv), 'tag' => base64_encode($tag)];
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    setcookie(key_cookie_name(), base64_encode($key), [
        'expires' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict',
    ]);
    $_COOKIE[key_cookie_name()] = base64_encode($key);
}

function credentials(): ?array {
    $a = $_SESSION['auth'] ?? null;
    $k = $_COOKIE[key_cookie_name()] ?? '';
    if (!$a || $k === '') return null;
    $pass = openssl_decrypt(base64_decode($a['ct']), 'aes-256-gcm', base64_decode($k),
        OPENSSL_RAW_DATA, base64_decode($a['iv']), base64_decode($a['tag']));
    if ($pass === false) return null;
    return [$a['user'], $pass];
}

function is_logged(): bool {
    if (empty($_SESSION['auth'])) return false;
    $last = $_SESSION['last'] ?? 0;
    if (time() - $last > (int)cfg('session_timeout', 1800)) { logout(); flash('warn', 'Session expirée.'); return false; }
    // durée maximale d'une session, même active (les droits et rôles sont relus à la connexion suivante)
    if (time() - (int)($_SESSION['since'] ?? 0) > (int)cfg('session_max', 36000)) { logout(); flash('warn', 'Session expirée (durée maximale atteinte) : reconnectez-vous.'); return false; }
    $_SESSION['last'] = time();
    return credentials() !== null;
}

function login(string $user, string $pass): void {
    if ($user === '' || $pass === '') throw new RuntimeException('Identifiant et mot de passe requis.');
    if (!preg_match('/^[\p{L}\p{N}._@\\\\ -]{1,256}$/u', $user)) throw new RuntimeException('Identifiant invalide.');
    $ad = new AD($GLOBALS['CFG'], $user, $pass);      // lève une exception si échec
    $roles = Roles::resolve($ad, $user);
    if (!$roles) throw new RuntimeException('Accès refusé : votre compte n\'appartient à aucun groupe autorisé à utiliser cet outil.');
    session_regenerate_id(true);
    $_SESSION['roles'] = $roles;
    $_SESSION['caps'] = Roles::capsOf($roles);
    $_SESSION['role'] = Roles::label($roles);
    store_credentials($user, $pass);
    $_SESSION['last'] = $_SESSION['since'] = time();
    $_SESSION['display'] = $ad->displayNameOf($user);
}

/**
 * Limitation des tentatives de connexion, indépendante de la session (un attaquant peut jeter ses cookies) :
 * par adresse IP (20 échecs / 15 min) et par identifiant (8 échecs / 15 min, pour ne pas verrouiller
 * le compte AD à la place de l'attaquant). Retourne le nombre de secondes d'attente restant.
 */
function login_throttle(string $user, bool $failed = false, bool $reset = false): int {
    $f = rtrim((string)cfg('work_dir'), '/') . '/login-throttle.json';
    $fh = @fopen($f, 'c+');
    if (!$fh) return 0;
    flock($fh, LOCK_EX);
    $d = json_decode((string)stream_get_contents($fh), true) ?: [];
    $now = time(); $win = 900;
    foreach ($d as $k => $v) $d[$k] = array_values(array_filter((array)$v, fn($t) => $now - (int)$t < $win));
    $d = array_filter($d);
    $kIp = 'ip:' . ($_SERVER['REMOTE_ADDR'] ?? '?');
    $kUser = 'user:' . mb_strtolower(AD::samOf($user));
    if ($failed) { $d[$kIp][] = $now; $d[$kUser][] = $now; }
    if ($reset) unset($d[$kUser]);
    $wait = 0;
    foreach ([[$kIp, 20], [$kUser, 8]] as [$k, $max]) {
        if (count($d[$k] ?? []) >= $max) $wait = max($wait, $win - ($now - min($d[$k])));
    }
    ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($d));
    flock($fh, LOCK_UN); fclose($fh);
    @chmod($f, 0600);
    return $wait;
}

function logout(): void {
    $_SESSION = [];
    setcookie(key_cookie_name(), '', ['expires' => 1, 'path' => '/', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'httponly' => true, 'samesite' => 'Strict']);
    if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
}

function ad(): AD {
    static $ad = null;
    if ($ad === null) { [$u, $p] = credentials(); $ad = new AD($GLOBALS['CFG'], $u, $p); }
    return $ad;
}
function samba(): Samba {
    static $s = null;
    if ($s === null) { [$u, $p] = credentials(); $s = new Samba($GLOBALS['CFG'], $u, $p); }
    return $s;
}
function dns(): Dns { static $d = null; return $d ??= new Dns(samba(), (string)cfg('dc_host')); }
function gpo(): Gpo { static $g = null; return $g ??= new Gpo(ad(), samba(), $GLOBALS['CFG']); }
function admx(): Admx { static $a = null; return $a ??= new Admx(samba(), (string)cfg('realm'), (string)cfg('admx_lang', 'fr-FR')); }

/** Exécute une action POST protégée ; message de succès en flash, exception => flash d'erreur. */
function do_post(callable $fn, ?string $redirect = null): never {
    csrf_check();
    try {
        $page = (string)($GLOBALS['page'] ?? '');
        // Refus par défaut : une page absente de Roles::WRITE n'accepte d'écriture que d'un administrateur.
        // '' = la page vérifie elle-même le droit de chaque action (object.php).
        $cap = Roles::WRITE[$page] ?? 'roles';
        if ($cap !== '') need($cap);
        $msg = $fn();
        if (is_array($msg)) { [$msg, $redirect] = $msg; }   // [message, url de redirection]
        if (is_string($msg) && $msg !== '') flash('ok', $msg);
    } catch (Throwable $e) {
        flash('err', $e->getMessage());
    }
    $redirect ? redirect($redirect) : back();
}
