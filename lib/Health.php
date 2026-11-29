<?php
declare(strict_types=1);

/**
 * Santé du DC et sauvegardes.
 * Les opérations root (sauvegarde, sysvolcheck, dbcheck) sont faites par la tâche systemd
 * openwebrsat-maint : l'interface se contente de la configurer, de la déclencher et de lire son statut.
 */
class Health
{
    const CONF = '/etc/openwebrsat/backup.conf';

    public function __construct(private Samba $s, private array $cfg) {}

    private function work(): string { return rtrim((string)$this->cfg['work_dir'], '/'); }

    // -----------------------------------------------------------------------
    // Configuration des sauvegardes
    // -----------------------------------------------------------------------
    public static function defaults(): array
    {
        return ['ENABLED' => '1', 'HOUR' => '2', 'DAYS' => '*', 'KEEP' => '7', 'DIR' => '/var/backups/samba-ad'];
    }

    public function conf(): array
    {
        $c = self::defaults();
        foreach (@file(self::CONF, FILE_IGNORE_NEW_LINES) ?: [] as $l) {
            if (preg_match('/^([A-Z]+)=(.*)$/', trim($l), $m) && isset($c[$m[1]])) $c[$m[1]] = trim($m[2], "\"' ");
        }
        return $c;
    }

    public function saveConf(array $in): void
    {
        $hour = (int)($in['hour'] ?? 2);
        $keep = (int)($in['keep'] ?? 7);
        $dir  = rtrim((string)($in['dir'] ?? ''), '/');
        $days = array_values(array_intersect(array_map('strval', (array)($in['days'] ?? [])), ['1', '2', '3', '4', '5', '6', '7']));
        if ($hour < 0 || $hour > 23) throw new RuntimeException('Heure invalide.');
        if ($keep < 1 || $keep > 99) throw new RuntimeException('Nombre de sauvegardes à conserver : entre 1 et 99.');
        if (!preg_match('#^/(var/backups|srv|mnt|media|backup)(/[A-Za-z0-9._-]+)+$#', $dir) || str_contains($dir, '..') || is_link($dir)) {
            throw new RuntimeException('Dossier refusé : un sous-dossier de /var/backups, /srv, /mnt, /media ou /backup (ex. /srv/sauvegardes-ad), sans lien symbolique.');
        }
        if (!$days) throw new RuntimeException('Choisissez au moins un jour.');
        $txt = "# Géré par OpenWebRSAT\n"
             . 'ENABLED=' . (!empty($in['enabled']) ? '1' : '0') . "\n"
             . "HOUR=$hour\n"
             . 'DAYS=' . (count($days) === 7 ? '*' : implode(',', $days)) . "\n"
             . "KEEP=$keep\nDIR=$dir\n";
        if (@file_put_contents(self::CONF, $txt) === false) {
            throw new RuntimeException('Impossible d\'écrire ' . self::CONF . ' (relancez install.sh pour corriger les droits).');
        }
        Audit::log('maint.conf', 'sauvegardes', trim(str_replace("\n", ' ; ', preg_replace('/^#.*\n/', '', $txt))));
    }

    // -----------------------------------------------------------------------
    // Statut et demandes
    // -----------------------------------------------------------------------
    public function status(): ?array
    {
        $f = '/var/lib/openwebrsat-maint/status.json';             // écrit par root (voir openwebrsat-maint)
        if (!is_file($f)) $f = $this->work() . '/maint-status.json';  // emplacement des versions précédentes
        if (!is_file($f)) return null;
        $d = json_decode((string)file_get_contents($f), true);
        return is_array($d) ? $d : null;
    }

    public function pending(): bool { return is_file($this->work() . '/maint.request'); }

    public function request(string $what): void
    {
        if (!in_array($what, ['backup', 'check', 'all'], true)) throw new RuntimeException('Demande invalide.');
        if (!$this->installed()) throw new RuntimeException('La tâche de maintenance n\'est pas installée : relancez install.sh.');
        file_put_contents($this->work() . '/maint.request', $what);
        Audit::log('maint.request', $what);
    }

    public function installed(): bool
    {
        [$code, $out] = $this->s->exec(['systemctl', 'is-active', 'openwebrsat-maint.path'], false, 5);
        return trim($out) === 'active';
    }

    public function backups(string $dir): array
    {
        $out = [];
        foreach (glob(rtrim($dir, '/') . '/samba-backup-*.tar.bz2') ?: [] as $f) {
            $out[] = ['name' => basename($f), 'size' => (int)@filesize($f), 'mtime' => (int)@filemtime($f), 'path' => $f];
        }
        usort($out, fn($a, $b) => $b['mtime'] <=> $a['mtime']);
        return $out;
    }

    // -----------------------------------------------------------------------
    // Contrôles en direct
    // -----------------------------------------------------------------------
    private static function item(string $label, string $state, string $detail, string $hint = ''): array
    {
        return compact('label', 'state', 'detail', 'hint');   // state : ok | warn | err | info
    }

    public function checks(): array
    {
        $dc = (string)$this->cfg['dc_host'];
        $realm = strtolower((string)$this->cfg['realm']);
        $sections = [];

        // --- Services
        $svc = [];
        foreach (['samba-ad-dc' => 'Samba AD (samba-ad-dc)', 'chrony' => 'Synchronisation horaire (chrony)', 'apache2' => 'Serveur web (apache2)'] as $unit => $label) {
            [, $o] = $this->s->exec(['systemctl', 'is-active', $unit], false, 5);
            $o = trim($o);
            $state = $o === 'active' ? 'ok' : ($unit === 'chrony' ? 'warn' : 'err');
            if ($unit === 'chrony' && in_array($o, ['inactive', 'unknown', ''], true)) $state = 'info';
            $svc[] = self::item($label, $state, $o ?: 'inconnu',
                $unit === 'chrony' && $state !== 'ok' ? 'Normal en conteneur LXC : l\'heure vient de l\'hôte Proxmox.' : '');
        }
        [, $o] = $this->s->exec(['systemctl', 'is-active', 'openwebrsat-maint.timer'], false, 5);
        $svc[] = self::item('Tâche de maintenance planifiée', trim($o) === 'active' ? 'ok' : 'warn', trim($o) ?: 'absente',
            trim($o) === 'active' ? '' : 'Relancez install.sh pour installer le minuteur systemd.');
        $sections['Services'] = $svc;

        // --- Réseau / ports
        $ports = [53 => 'DNS', 88 => 'Kerberos', 135 => 'RPC', 389 => 'LDAP', 445 => 'SMB', 464 => 'Kpasswd', 636 => 'LDAPS', 3268 => 'Catalogue global'];
        $closed = [];
        foreach ($ports as $p => $n) {
            $fp = @fsockopen($dc, $p, $errno, $errstr, 1.5);
            if ($fp) fclose($fp); else $closed[] = "$p ($n)";
        }
        $net = [self::item('Ports du contrôleur de domaine', $closed ? 'err' : 'ok',
            $closed ? 'Injoignables : ' . implode(', ', $closed) : count($ports) . ' ports joignables (DNS, Kerberos, LDAP, SMB…)')];

        // --- DNS
        $srv = @dns_get_record("_ldap._tcp.$realm", DNS_SRV) ?: [];
        $krb = @dns_get_record("_kerberos._udp.$realm", DNS_SRV) ?: [];
        $a = @dns_get_record($dc, DNS_A) ?: [];
        $net[] = self::item('Enregistrements DNS du domaine', ($srv && $krb && $a) ? 'ok' : 'err',
            sprintf('SRV LDAP : %d · SRV Kerberos : %d · A %s : %s', count($srv), count($krb), $dc, $a ? implode(', ', array_column($a, 'ip')) : 'absent'),
            ($srv && $krb && $a) ? '' : 'Lancez « samba_dnsupdate --verbose » sur le DC.');
        $ext = @dns_get_record('debian.org', DNS_A);
        $net[] = self::item('Résolution des noms Internet (redirecteur)', $ext ? 'ok' : 'warn', $ext ? 'debian.org résolu' : 'échec',
            $ext ? '' : 'Vérifiez « dns forwarder » dans smb.conf.');

        // --- Certificat LDAPS
        $ctx = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false]]);
        $fp = @stream_socket_client("ssl://$dc:636", $en, $es, 3, STREAM_CLIENT_CONNECT, $ctx);
        if ($fp) {
            $cert = stream_context_get_params($fp)['options']['ssl']['peer_certificate'] ?? null;
            fclose($fp);
            $info = $cert ? openssl_x509_parse($cert) : null;
            $days = $info ? (int)floor(($info['validTo_time_t'] - time()) / 86400) : null;
            $net[] = self::item('Certificat LDAPS', $days === null ? 'warn' : ($days < 0 ? 'err' : ($days < 30 ? 'warn' : 'ok')),
                $days === null ? 'illisible' : 'Expire le ' . date('d/m/Y', $info['validTo_time_t']) . " (dans $days jours)");
        } else {
            $net[] = self::item('Certificat LDAPS', 'err', 'Connexion TLS impossible sur le port 636');
        }
        $sections['Réseau et DNS'] = $net;

        // --- Système
        $sys = [];
        [, $o] = $this->s->exec(['timedatectl', 'show', '-p', 'NTPSynchronized', '--value'], false, 5);
        $o = trim($o);
        $sys[] = self::item('Heure synchronisée (NTP)', $o === 'yes' ? 'ok' : ($o === 'no' ? 'warn' : 'info'),
            $o === 'yes' ? 'Oui — ' . date('d/m/Y H:i:s') : ($o === 'no' ? 'Non synchronisée' : 'Non disponible (conteneur ?)'),
            $o === 'yes' ? '' : 'Kerberos refuse un décalage de plus de 5 minutes : vérifiez NTP sur le DC ou sur l\'hôte Proxmox.');
        [, $o] = $this->s->exec(['df', '-P', '/var/lib/samba'], false, 5);
        if (preg_match('/\s(\d+)%\s/', $o, $m)) {
            $pct = (int)$m[1];
            $free = @disk_free_space('/var/lib/samba');
            $sys[] = self::item('Espace disque (/var/lib/samba)', $pct >= 90 ? 'err' : ($pct >= 80 ? 'warn' : 'ok'),
                "$pct % utilisé" . ($free ? ' · ' . self::size((int)$free) . ' libres' : ''));
        }
        $load = sys_getloadavg();
        $up = (float)explode(' ', (string)@file_get_contents('/proc/uptime'))[0];
        $sys[] = self::item('Charge et disponibilité', 'info',
            sprintf('Charge : %.2f / %.2f / %.2f · en marche depuis %s', $load[0], $load[1], $load[2], self::duration((int)$up)));
        [, $o] = $this->s->exec([$this->cfg['samba_tool'], '--version'], false, 10);
        $sys[] = self::item('Version de Samba', 'info', trim($o) ?: 'inconnue');
        $sections['Système'] = $sys;

        // --- Annuaire
        $dir = [];
        try {
            $out = $this->s->tool(['drs', 'showrepl', $dc], false, 30);
            $okN = substr_count($out, 'was successful');
            $koN = preg_match_all('/failed|WERR_|NT_STATUS_/i', $out);
            $dir[] = self::item('Réplication entre contrôleurs', $koN ? 'err' : ($okN ? 'ok' : 'info'),
                $okN || $koN ? "$okN réussie(s), $koN échec(s)" : 'Un seul contrôleur de domaine : rien à répliquer');
        } catch (Throwable $e) {
            $dir[] = self::item('Réplication entre contrôleurs', 'warn', $e->getMessage());
        }
        try {
            $out = $this->s->tool(['fsmo', 'show'], true, 20);
            preg_match_all('/^(\w+)\s+owner:\s+CN=NTDS Settings,CN=([^,]+)/m', $out, $m, PREG_SET_ORDER);
            $owners = array_unique(array_map(fn($x) => $x[2], $m));
            $dir[] = self::item('Rôles FSMO', $m ? 'ok' : 'warn', $m ? count($m) . ' rôles détenus par ' . implode(', ', $owners) : 'Lecture impossible');
        } catch (Throwable $e) {
            $dir[] = self::item('Rôles FSMO', 'warn', $e->getMessage());
        }
        $sections['Annuaire'] = $dir;

        return $sections;
    }

    /** Contrôles issus de la tâche root (sauvegarde, sysvol, dbcheck) */
    public function maintenanceItems(?array $st): array
    {
        $items = [];
        $b = $st['backup'] ?? null;
        if (!$b) {
            $items[] = self::item('Dernière sauvegarde', 'err', 'Aucune sauvegarde réalisée', 'Cliquez sur « Sauvegarder maintenant ».');
        } else {
            $age = time() - strtotime((string)$b['at']);
            $state = !$b['ok'] ? 'err' : ($age > 8 * 86400 ? 'err' : ($age > 26 * 3600 ? 'warn' : 'ok'));
            $items[] = self::item('Dernière sauvegarde', $state,
                ($b['ok'] ? 'Réussie' : 'ÉCHEC') . ' le ' . date('d/m/Y à H:i', strtotime((string)$b['at'])) . ' (il y a ' . self::duration($age) . ')'
                . (!empty($b['size']) ? ' · ' . self::size((int)$b['size']) : ''),
                $b['ok'] ? '' : 'Voir le journal ci-dessous.');
        }
        $c = $st['checks'] ?? null;
        $firstErr = function (string $log): string {
            foreach (preg_split('/\R/', $log) as $l) {
                $l = trim($l);
                if ($l !== '' && preg_match('/error|mismatch|does not match|not match|failed|ERROR/i', $l)) return mb_strimwidth($l, 0, 220, '…');
            }
            return '';
        };
        $stale = $c && time() - strtotime((string)$c['at']) > 86400;
        $again = ' puis cliquez sur « Lancer les contrôles » pour vérifier.';
        if (!$c) {
            $items[] = self::item('Droits SYSVOL et cohérence de la base', 'warn', 'Jamais vérifiés', 'Cliquez sur « Lancer les contrôles ».');
        } else {
            $when = ' — vérifié le ' . date('d/m/Y à H:i', strtotime((string)$c['at'])) . ($stale ? ' (résultat ancien)' : '');
            $sv = $c['sysvol'];
            $items[] = self::item('Droits SYSVOL (sysvolcheck)', $sv['ok'] ? 'ok' : 'err',
                ($sv['ok'] ? 'Conformes' : 'Problèmes détectés') . $when . (!$sv['ok'] && ($e = $firstErr((string)$sv['log'])) !== '' ? "\n$e" : ''),
                $sv['ok'] ? '' : 'Corrigez sur le DC avec « samba-tool ntacl sysvolreset »,' . $again);
            $db = $c['dbcheck'];
            $items[] = self::item('Cohérence de la base (dbcheck)', $db['ok'] ? 'ok' : 'err',
                ($db['summary'] ?: ($db['ok'] ? 'Aucune erreur' : 'Erreurs détectées')) . $when,
                $db['ok'] ? '' : 'Examinez le journal, corrigez avec « samba-tool dbcheck --cross-ncs --fix »,' . $again);
        }
        return $items;
    }

    public static function size(int $b): string
    {
        foreach (['o', 'Ko', 'Mo', 'Go', 'To'] as $i => $u) { if ($b < 1024 || $u === 'To') return ($i ? number_format($b, 1, ',', ' ') : $b) . " $u"; $b /= 1024; }
        return '';
    }

    public static function duration(int $s): string
    {
        if ($s < 3600) return max(1, intdiv($s, 60)) . ' min';
        if ($s < 86400) return intdiv($s, 3600) . ' h';
        return intdiv($s, 86400) . ' j';
    }
}
