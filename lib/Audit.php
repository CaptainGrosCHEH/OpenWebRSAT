<?php
declare(strict_types=1);

/**
 * Journal d'audit : une ligne JSON par action d'écriture (jamais de mot de passe).
 *   { ts, user, ip, action, target, details, ok }
 */
class Audit
{
    const MAX_SIZE = 20 * 1024 * 1024;           // rotation à 20 Mo (5 fichiers conservés)
    private static bool $enabled = true;

    public static function file(): string
    {
        return rtrim((string)($GLOBALS['CFG']['work_dir'] ?? '/var/lib/openwebrsat'), '/') . '/audit.log';
    }

    public static function pause(bool $off = true): void { self::$enabled = !$off; }

    public static function log(string $action, string $target = '', array|string $details = [], bool $ok = true): void
    {
        if (!self::$enabled) return;
        $f = self::file();
        if (!is_dir(dirname($f))) return;
        if (is_file($f) && filesize($f) > self::MAX_SIZE) {
            for ($i = 4; $i >= 1; $i--) if (is_file("$f.$i")) @rename("$f.$i", "$f." . ($i + 1));
            @rename($f, "$f.1");
        }
        $rec = [
            'ts'      => date('c'),
            'user'    => (string)($_SESSION['auth']['user'] ?? '-'),
            'ip'      => (string)($_SERVER['REMOTE_ADDR'] ?? 'cli'),
            'action'  => $action,
            'target'  => $target,
            'details' => $details,
            'ok'      => $ok,
        ];
        $line = json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        @file_put_contents($f, $line . "\n", FILE_APPEND | LOCK_EX);
        @chmod($f, 0600);
        // Copie dans le journal système (journald / syslog) : hors de portée du compte du serveur web,
        // elle reste exploitable même si audit.log était altéré.
        if (function_exists('openlog') && openlog('openwebrsat', LOG_PID, LOG_AUTHPRIV)) {
            syslog($ok ? LOG_INFO : LOG_WARNING, 'audit ' . $line);
            closelog();
        }
    }

    /** Lecture filtrée, du plus récent au plus ancien */
    public static function read(array $f = [], int $limit = 500): array
    {
        $files = array_filter([self::file(), self::file() . '.1', self::file() . '.2', self::file() . '.3', self::file() . '.4', self::file() . '.5'], 'is_file');
        $out = [];
        $q = mb_strtolower(trim((string)($f['q'] ?? '')));
        $user = mb_strtolower(trim((string)($f['user'] ?? '')));
        $cat = (string)($f['cat'] ?? '');
        $from = !empty($f['from']) ? strtotime($f['from'] . ' 00:00:00') : null;
        $to = !empty($f['to']) ? strtotime($f['to'] . ' 23:59:59') : null;
        foreach ($files as $file) {
            $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            for ($i = count($lines) - 1; $i >= 0; $i--) {
                $r = json_decode($lines[$i], true);
                if (!is_array($r)) continue;
                $ts = strtotime($r['ts']);
                if ($from && $ts < $from) continue;
                if ($to && $ts > $to) continue;
                if ($user !== '' && !str_contains(mb_strtolower($r['user']), $user)) continue;
                if ($cat !== '' && !str_starts_with($r['action'], $cat . '.')) continue;
                if ($q !== '' && !str_contains(mb_strtolower($lines[$i]), $q)) continue;
                $out[] = $r;
                if (count($out) >= $limit) return $out;
            }
        }
        return $out;
    }

    const LABELS = [
        'auth'   => 'Connexion', 'ad' => 'Annuaire', 'gpo' => 'Stratégies de groupe', 'dns' => 'DNS',
        'domain' => 'Domaine', 'maint' => 'Maintenance', 'roles' => 'Rôles et délégation',
    ];

    public static function describe(array $r): string
    {
        $map = [
            'auth.login' => 'Connexion', 'auth.fail' => 'Échec de connexion', 'auth.logout' => 'Déconnexion',
            'ad.add' => 'Création', 'ad.modify' => 'Modification', 'ad.delete' => 'Suppression', 'ad.move' => 'Déplacement / renommage',
            'ad.password' => 'Réinitialisation du mot de passe', 'ad.member.add' => 'Ajout de membre', 'ad.member.remove' => 'Retrait de membre',
            'ad.acl' => 'Modification des droits',
            'gpo.create' => 'Création de GPO', 'gpo.delete' => 'Suppression de GPO', 'gpo.registry' => 'Paramètres (registre)',
            'gpo.prefs' => 'Préférences', 'gpo.scripts' => 'Scripts', 'gpo.restore' => 'Restauration / copie de GPO', 'gpo.backup' => 'Sauvegarde de GPO', 'gpo.target' => 'Cible Windows / Linux', 'gpo.linux' => 'Réglage Linux',
            'dns.add' => 'Ajout d\'enregistrement', 'dns.delete' => 'Suppression d\'enregistrement', 'dns.update' => 'Modification d\'enregistrement',
            'dns.zone.create' => 'Création de zone', 'dns.zone.delete' => 'Suppression de zone',
            'domain.password' => 'Stratégie de mots de passe', 'domain.installer' => 'Script d\'installation téléchargé', 'maint.conf' => 'Planification des sauvegardes', 'maint.request' => 'Maintenance demandée', 'maint.download' => 'Sauvegarde téléchargée',
            'roles.save' => 'Rôles modifiés',
        ];
        return $map[$r['action']] ?? $r['action'];
    }
}
