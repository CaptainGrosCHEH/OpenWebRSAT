<?php
declare(strict_types=1);

/**
 * Exécution de samba-tool / smbclient avec les identifiants de l'utilisateur connecté.
 * - Aucun shell : les arguments sont passés en tableau à proc_open.
 * - Le mot de passe est transmis par la variable d'environnement PASSWD
 *   (lue par la bibliothèque d'identifiants Samba), jamais sur la ligne de commande.
 */
class Samba
{
    private string $user;
    private string $pass;
    private array $cfg;
    private string $work;

    public function __construct(array $cfg, string $user, string $pass)
    {
        $this->cfg = $cfg;
        $this->pass = $pass;
        $this->user = str_contains($user, '\\') || str_contains($user, '@') ? $user : strtoupper($cfg['netbios']) . '\\' . $user;
        $this->work = rtrim((string)$cfg['work_dir'], '/');
        if (!is_dir($this->work)) @mkdir($this->work, 0700, true);
        if (!is_dir($this->work) || !is_writable($this->work)) {
            throw new RuntimeException("Le dossier de travail {$this->work} n'est pas accessible en écriture par le serveur web.");
        }
    }

    public function workDir(): string { return $this->work; }

    private function clientOptions(): array
    {
        $w = $this->work;
        return ["--option=cache directory=$w", "--option=lock directory=$w", "--option=state directory=$w"];
    }

    /** @return array{0:int,1:string,2:string} */
    public function exec(array $cmd, bool $withPassword = true, int $timeout = 120): array
    {
        $env = [
            'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'LANG' => 'C.UTF-8', 'LC_ALL' => 'C.UTF-8',
            'HOME' => $this->work, 'TMPDIR' => $this->work,
        ];
        if ($withPassword) $env['PASSWD'] = $this->pass;

        $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->work, $env);
        if (!is_resource($p)) throw new RuntimeException('Impossible de lancer ' . basename($cmd[0]));
        fclose($pipes[0]);                                       // pas d'invite de mot de passe possible
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = $err = '';
        $start = time();
        while (true) {
            $r = [$pipes[1], $pipes[2]]; $w = $x = null;
            if (@stream_select($r, $w, $x, 1) > 0) {
                foreach ($r as $s) { $chunk = fread($s, 65536); if ($s === $pipes[1]) $out .= $chunk; else $err .= $chunk; }
            }
            $st = proc_get_status($p);
            if (!$st['running']) {
                $out .= stream_get_contents($pipes[1]); $err .= stream_get_contents($pipes[2]);
                $code = $st['exitcode'];
                break;
            }
            if (time() - $start > $timeout) { proc_terminate($p); $code = 124; $err .= "\nDélai dépassé."; break; }
        }
        fclose($pipes[1]); fclose($pipes[2]);
        proc_close($p);
        return [(int)$code, $out, $err];
    }

    private static function cleanError(string $err, string $out): string
    {
        $txt = trim($err) !== '' ? $err : $out;
        $lines = array_filter(array_map('trim', explode("\n", $txt)), function ($l) {
            return $l !== '' && !preg_match('/^(WARNING: The "|lpcfg_|Can\'t load|Unknown parameter|Ignoring unknown|Processing section|Using binding)/', $l);
        });
        // Les lignes « ERROR(...) » de samba-tool sont les plus parlantes
        foreach ($lines as $l) if (str_starts_with($l, 'ERROR')) return $l;
        return implode(' — ', array_slice(array_values($lines), -3)) ?: 'erreur inconnue';
    }

    /** Options que l'outil passe lui-même à samba-tool ; toute autre valeur commençant par « - » est refusée. */
    const SAFE_FLAGS = '/^(--tmpdir=\/[A-Za-z0-9._\/-]+|--run-once)$/';

    /**
     * Refuse les valeurs qui seraient lues comme des options (ex. un nom « -H ldap://autre-serveur »
     * enverrait les identifiants de l'utilisateur à un autre serveur) ou qui contiennent des caractères de contrôle.
     */
    public static function checkArgs(array $args): void
    {
        foreach ($args as $a) {
            $a = (string)$a;
            if (preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $a)) throw new RuntimeException('Valeur refusée : caractère de contrôle.');
            if ($a !== '' && $a[0] === '-' && !preg_match(self::SAFE_FLAGS, $a)) {
                throw new RuntimeException('Valeur refusée : « ' . mb_strimwidth($a, 0, 40, '…') . ' » ne doit pas commencer par un tiret.');
            }
        }
    }

    /**
     * Nom de fichier ou de dossier inséré entre guillemets dans une commande smbclient :
     * guillemets, « ; » et retours à la ligne permettraient d'enchaîner d'autres commandes
     * (dont « ! », qui exécute une commande locale).
     */
    public static function q(string $name): string
    {
        if ($name === '' || preg_match('/["\x00-\x1F;]/', $name) || str_starts_with(ltrim($name), '!')) {
            throw new RuntimeException('Nom de fichier refusé : « ' . mb_strimwidth($name, 0, 60, '…') . ' ».');
        }
        return '"' . $name . '"';
    }

    /** Dernier rempart : aucune commande smbclient ne doit exécuter de commande locale ni tenir sur plusieurs lignes. */
    private static function checkSmbCommands(string $commands): void
    {
        if (preg_match('/[\r\n\x00]/', $commands)) throw new RuntimeException('Commande SMB refusée.');
        foreach (explode(';', $commands) as $c) if (str_starts_with(ltrim($c), '!')) throw new RuntimeException('Commande SMB refusée.');
    }

    /** samba-tool <args> -U user ; $ldap = true ajoute -H ldap://dc */
    public function tool(array $args, bool $ldap = false, int $timeout = 120): string
    {
        self::checkArgs($args);
        $cmd = array_merge([$this->cfg['samba_tool']], $args, ['-U', $this->user], $this->clientOptions());
        if ($ldap) { $cmd[] = '-H'; $cmd[] = 'ldap://' . $this->cfg['dc_host']; }
        [$code, $out, $err] = $this->exec($cmd, true, $timeout);
        if ($code !== 0) throw new RuntimeException('samba-tool : ' . self::cleanError($err, $out));
        return $out;
    }

    /** smbclient //dc/<share> -D <dir> -c "<commands>" */
    public function smb(string $share, string $dir, string $commands): string
    {
        self::checkSmbCommands($commands);
        $cmd = array_merge([$this->cfg['smbclient'], '//' . $this->cfg['dc_host'] . '/' . $share, '-U', $this->user],
            $this->clientOptions(), ['-D', $dir, '-c', $commands]);
        [$code, $out, $err] = $this->exec($cmd);
        if ($code !== 0 || preg_match('/NT_STATUS_[A-Z_]+/', $out . $err, $m)) {
            throw new RuntimeException('SMB : ' . ($m[0] ?? self::cleanError($err, $out)));
        }
        return $out;
    }

    /**
     * Exécute plusieurs commandes smbclient sur un autre serveur sans lever d'exception
     * (les fichiers absents sont normaux) ; retourne [code, sortie].
     */
    public function smbOn(string $host, string $share, string $dir, string $commands, int $timeout = 60): array
    {
        if (!preg_match('/^[A-Za-z0-9.-]+$/', $host)) throw new RuntimeException('Nom de serveur invalide.');
        self::checkSmbCommands($commands);
        $cmd = array_merge([$this->cfg['smbclient'], '//' . $host . '/' . $share, '-U', $this->user],
            $this->clientOptions(), ['-D', $dir, '-c', $commands]);
        [$code, $out, $err] = $this->exec($cmd, true, $timeout);
        return [$code, $out . $err];
    }

    /** Télécharge un fichier depuis un partage ; retourne null s'il n'existe pas. */
    public function smbGet(string $share, string $dir, string $file): ?string
    {
        $tmp = tempnam($this->work, 'get');
        try {
            try {
                $this->smb($share, $dir, 'get ' . self::q($file) . ' ' . self::q($tmp));
            } catch (RuntimeException $e) {
                if (str_contains($e->getMessage(), 'OBJECT_NAME_NOT_FOUND') || str_contains($e->getMessage(), 'NO_SUCH_FILE')
                    || str_contains($e->getMessage(), 'OBJECT_PATH_NOT_FOUND')) return null;
                throw $e;
            }
            return (string)file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    public function smbPut(string $share, string $dir, string $file, string $content): void
    {
        $tmp = tempnam($this->work, 'put');
        file_put_contents($tmp, $content);
        try {
            $this->smb($share, $dir, 'put ' . self::q($tmp) . ' ' . self::q($file));
        } finally {
            @unlink($tmp);
        }
    }

    public function smbMkdir(string $share, string $dir, string $sub): void
    {
        try { $this->smb($share, $dir, 'mkdir ' . self::q($sub)); }
        catch (RuntimeException $e) { if (!str_contains($e->getMessage(), 'COLLISION')) throw $e; }
    }
}
