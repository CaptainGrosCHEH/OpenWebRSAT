<?php
declare(strict_types=1);

/**
 * Réglages GPO appliqués par les postes Linux (samba-gpupdate, joints avec winbind).
 *
 * - « Sudo Rights » : lignes sudoers brutes dans MACHINE/Registry.pol (extension gp_sudoers_ext) ;
 * - le reste (accès, OpenSSH, messages, fichiers, liens, scripts de démarrage) : fichiers VGP
 *   gérés exclusivement via « samba-tool gpo manage … », qui met aussi à jour GPT.INI.
 */
final class LinuxGpo
{
    const SUDO_KEY = 'Software\\Policies\\Samba\\Unix Settings\\Sudo Rights';

    public function __construct(private Samba $s, private Gpo $g, private string $guid) {}

    private function run(array $args, string $audit = '', string $detail = ''): string
    {
        $out = $this->s->tool(array_merge(['gpo', 'manage'], $args), true, 120);
        if ($audit !== '') Audit::log($audit, $this->name(), $detail);
        return $out;
    }

    private function name(): string
    {
        try { return (string)($this->g->get($this->guid)['displayname'][0] ?? $this->guid); } catch (Throwable) { return $this->guid; }
    }

    private static function lines(string $out): array
    {
        return array_values(array_filter(array_map('rtrim', explode("\n", $out)), fn($l) => trim($l) !== ''));
    }

    // ------------------------------------------------------------------ sudo
    /** Règles sudo : celles du Registry.pol (modifiables ici) */
    public function sudoRules(): array
    {
        $out = [];
        foreach ($this->g->readPol($this->guid, 'machine') as $e) {
            if (strcasecmp($e['key'], self::SUDO_KEY) === 0 && !str_starts_with($e['name'], '**')
                && in_array($e['type'], [RegPol::REG_SZ, RegPol::REG_EXPAND_SZ], true)) {
                $out[] = RegPol::display($e);
            }
        }
        return $out;
    }

    /** Règles créées par « samba-tool gpo manage sudoers » (format VGP) */
    public function sudoVgp(): array
    {
        $regs = $this->sudoRules();
        return array_values(array_filter(self::lines($this->run(['sudoers', 'list', $this->guid])), fn($l) => !in_array($l, $regs, true)));
    }

    public function sudoRemoveVgp(string $line): void
    {
        $this->run(['sudoers', 'remove', $this->guid, $line], 'gpo.linux', 'sudo retiré : ' . $line);
    }

    public function sudoSave(array $rules, string $summary): void
    {
        $entries = array_values(array_filter($this->g->readPol($this->guid, 'machine'), fn($e) => strcasecmp($e['key'], self::SUDO_KEY) !== 0));
        $i = 0;
        foreach ($rules as $r) $entries[] = ['key' => self::SUDO_KEY, 'name' => (string)++$i, 'type' => RegPol::REG_SZ, 'raw' => RegPol::encode(RegPol::REG_SZ, $r)];
        $this->g->writePol($this->guid, 'machine', $entries, 'Linux sudo : ' . $summary);
    }

    /** Nom AD -> forme sudoers (%groupe ou utilisateur), espaces échappés */
    public static function sudoPrincipal(string $name, bool $group): string
    {
        $n = AD::samOf(trim($name));
        if ($n === '' || preg_match('/[,:=()\\\\!#"\'\n]/', $n)) throw new RuntimeException('Nom de compte ou de groupe invalide pour sudo.');
        return ($group ? '%' : '') . str_replace(' ', '\\ ', $n);
    }

    public static function checkSudoLine(string $l): string
    {
        $l = trim($l);
        if ($l === '' || str_contains($l, "\n") || !preg_match('/^\S.*\s\S+\s*=\s*.+$/', $l)) {
            throw new RuntimeException('Règle sudo invalide (forme attendue : %groupe ALL=(ALL:ALL) ALL).');
        }
        return $l;
    }

    // ------------------------------------------------------------------ accès (pam_access)
    /** @return list<array{type:string,domain:string,name:string}> */
    public function access(): array
    {
        $out = [];
        foreach (self::lines($this->run(['access', 'list', $this->guid])) as $l) {
            if (preg_match('/^([+-]):(.*?)\\\\(.*):ALL$/', trim($l), $m)) $out[] = ['type' => $m[1] === '+' ? 'allow' : 'deny', 'domain' => $m[2], 'name' => $m[3]];
        }
        return $out;
    }

    public function accessAdd(string $type, string $cn, string $domain): void
    {
        if (!in_array($type, ['allow', 'deny'], true)) throw new RuntimeException('Type invalide.');
        $this->run(['access', 'add', $this->guid, $type, $cn, $domain], 'gpo.linux', ($type === 'allow' ? 'connexion autorisée : ' : 'connexion refusée : ') . $cn);
    }

    public function accessRemove(string $type, string $name, string $domain): void
    {
        if (!in_array($type, ['allow', 'deny'], true)) throw new RuntimeException('Type invalide.');
        $this->run(['access', 'remove', $this->guid, $type, $name, $domain], 'gpo.linux', 'règle d\'accès retirée : ' . $name);
    }

    // ------------------------------------------------------------------ OpenSSH
    /** @return array<string,string> option => valeur */
    public function ssh(): array
    {
        $out = [];
        foreach (self::lines($this->run(['openssh', 'list', $this->guid])) as $l) {
            $p = preg_split('/\s+/', trim($l), 2);
            if ($p[0] !== '') $out[$p[0]] = $p[1] ?? '';
        }
        return $out;
    }

    public function sshSet(string $opt, ?string $value): void
    {
        if (!preg_match('/^[A-Za-z][A-Za-z0-9]{1,40}$/', $opt)) throw new RuntimeException('Option sshd_config invalide.');
        if ($value !== null && ($value === '' || preg_match('/[\r\n]/', $value))) throw new RuntimeException('Valeur invalide.');
        $args = ['openssh', 'set', $this->guid, $opt];
        if ($value !== null) $args[] = $value;
        $this->run($args, 'gpo.linux', $value === null ? "SSH : $opt retiré" : "SSH : $opt $value");
    }

    // ------------------------------------------------------------------ Messages
    public function message(string $which): string
    {
        if (!in_array($which, ['motd', 'issue'], true)) throw new RuntimeException('Message inconnu.');
        return rtrim($this->run([$which, 'list', $this->guid]), "\n");
    }

    public function messageSet(string $which, string $text): void
    {
        if (!in_array($which, ['motd', 'issue'], true)) throw new RuntimeException('Message inconnu.');
        $text = str_replace("\r\n", "\n", $text);
        $args = [$which, 'set', $this->guid];
        if (trim($text) !== '') $args[] = $text;
        $this->run($args, 'gpo.linux', ($which === 'motd' ? 'message après connexion' : 'message avant connexion') . (trim($text) === '' ? ' supprimé' : ' modifié'));
    }

    // ------------------------------------------------------------------ Fichiers et liens
    /** @return list<array{mode:string,owner:string,target:string,source:string}> */
    public function files(): array
    {
        $out = [];
        foreach (self::lines($this->run(['files', 'list', $this->guid])) as $l) {
            $p = explode("\t", $l);
            if (count($p) >= 4 && str_contains($p[count($p) - 1], ' -> ')) {
                [$target, $source] = explode(' -> ', array_pop($p), 2);
                $out[] = ['mode' => trim($p[0]), 'owner' => trim($p[1] ?? '') . ' : ' . trim($p[2] ?? ''), 'target' => trim($target), 'source' => trim($source)];
            } elseif (preg_match('/^(\S{10})\s+(.+?)\s+(\/\S+) -> (.+)$/', trim($l), $m)) {
                $out[] = ['mode' => $m[1], 'owner' => $m[2], 'target' => $m[3], 'source' => $m[4]];
            }
        }
        return $out;
    }

    public static function checkTarget(string $p): string
    {
        $p = trim($p);
        if (!preg_match('#^/[^\0\n\r\\\\]+$#', $p) || preg_match('#(^|/)\.\.?(/|$)#', $p) || str_ends_with($p, '/')) throw new RuntimeException('Chemin absolu attendu, ex. /etc/exemple.conf');
        return $p;
    }

    public function fileAdd(string $localFile, string $target, string $user, string $group, string $mode): void
    {
        if (!preg_match('/^[0-7]{3}$/', $mode)) throw new RuntimeException('Droits attendus sur trois chiffres, ex. 644.');
        foreach ([$user, $group] as $x) if ($x === '' || preg_match('/[\n:]/', $x)) throw new RuntimeException('Propriétaire / groupe invalide.');
        $this->run(['files', 'add', $this->guid, $localFile, self::checkTarget($target), $user, $group, $mode], 'gpo.linux', 'fichier déposé : ' . $target);
    }

    public function fileRemove(string $target): void
    {
        $this->run(['files', 'remove', $this->guid, $target], 'gpo.linux', 'fichier retiré : ' . $target);
    }

    /** @return list<array{source:string,target:string}> */
    public function links(): array
    {
        $out = [];
        foreach (self::lines($this->run(['symlink', 'list', $this->guid])) as $l) {
            if (preg_match('/^ln -s (\S+) (\S+)$/', trim($l), $m)) $out[] = ['source' => $m[1], 'target' => $m[2]];
        }
        return $out;
    }

    public function linkAdd(string $source, string $target): void
    {
        $this->run(['symlink', 'add', $this->guid, self::checkTarget($source), self::checkTarget($target)], 'gpo.linux', "lien : $target -> $source");
    }

    public function linkRemove(string $source, string $target): void
    {
        $this->run(['symlink', 'remove', $this->guid, $source, $target], 'gpo.linux', "lien retiré : $target");
    }

    // ------------------------------------------------------------------ Scripts de démarrage
    /** @return list<array{run_as:string,script:string,args:string,path:string}> */
    public function startup(): array
    {
        $out = [];
        foreach (self::lines($this->run(['scripts', 'startup', 'list', $this->guid])) as $l) {
            if (preg_match('/^@reboot\s+(\S+)\s+(\S+)\s*(.*)$/', trim($l), $m)) {
                $out[] = ['run_as' => $m[1], 'path' => $m[2], 'script' => basename(str_replace('\\', '/', $m[2])), 'args' => trim($m[3])];
            }
        }
        return $out;
    }

    public function startupAdd(string $localFile, string $args, string $runAs, bool $once): void
    {
        $a = ['scripts', 'startup', 'add', $this->guid, $localFile];
        // samba-tool lit les arguments comme une seule valeur : les tirets doivent être échappés
        $esc = str_replace('-', '\\-', trim($args));
        if ($esc !== '' || $runAs !== '') $a[] = $esc;
        if ($runAs !== '') {
            if (!preg_match('/^[A-Za-z0-9._\\\\ -]{1,64}$/', $runAs)) throw new RuntimeException('Compte d\'exécution invalide.');
            $a[] = $runAs;
        }
        if ($once) $a[] = '--run-once';
        $this->run($a, 'gpo.linux', 'script de démarrage : ' . basename($localFile));
    }

    public function startupRemove(string $script): void
    {
        $this->run(['scripts', 'startup', 'remove', $this->guid, $script], 'gpo.linux', 'script de démarrage retiré : ' . $script);
    }

    /** Copie un fichier téléversé sous son vrai nom (samba-tool reprend ce nom dans SYSVOL). */
    public static function stageUpload(array $f, string $work): array
    {
        if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException('Choisissez un fichier.');
        if ($f['size'] > 10 * 1024 * 1024) throw new RuntimeException('Fichier trop volumineux (10 Mo maximum).');
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', basename((string)$f['name']));
        if ($name === '' || $name[0] === '.') $name = 'fichier' . $name;
        $dir = rtrim($work, '/') . '/upl-' . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0700)) throw new RuntimeException('Dossier temporaire impossible.');
        $dest = $dir . '/' . $name;
        if (!move_uploaded_file($f['tmp_name'], $dest)) { @rmdir($dir); throw new RuntimeException('Réception du fichier impossible.'); }
        return [$dest, $dir];
    }

    public static function unstage(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $x) @unlink($x);
        @rmdir($dir);
    }
}
