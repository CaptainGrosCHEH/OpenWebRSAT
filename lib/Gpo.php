<?php
declare(strict_types=1);

/**
 * Gestion des objets de stratégie de groupe (équivalent GPMC).
 *  - Lecture / liens / statut : LDAP
 *  - Création / suppression / sauvegarde : samba-tool gpo
 *  - Paramètres registre : Registry.pol dans SYSVOL via SMB
 */
class Gpo
{
    // Extension côté client « Registre » + outil d'administration (Modèles d'administration)
    const CSE_REGISTRY = '{35378EAC-683F-11D2-A89A-00C04FBBCFA2}';
    const TOOL_MACHINE = '{D02B1F72-3407-48AE-BA88-E8213C6761F1}';
    const TOOL_USER    = '{D02B1F73-3407-48AE-BA88-E8213C6761F1}';

    const FLAG_USER_DISABLED = 1;
    const FLAG_MACHINE_DISABLED = 2;

    const LINK_DISABLED = 1;
    const LINK_ENFORCED = 2;

    public function __construct(private AD $ad, private Samba $s, private array $cfg) {}

    public function policiesDn(): string { return 'CN=Policies,CN=System,' . $this->ad->baseDn; }

    public static function checkGuid(string $g): string
    {
        if (!preg_match('/^\{?([0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12})\}?$/', $g, $m)) {
            throw new RuntimeException('GUID de GPO invalide.');
        }
        return '{' . strtoupper($m[1]) . '}';
    }

    public function all(): array
    {
        $list = $this->ad->search($this->policiesDn(), '(objectClass=groupPolicyContainer)',
            ['cn', 'displayName', 'gPCFileSysPath', 'versionNumber', 'flags', 'whenChanged', 'whenCreated',
             'gPCMachineExtensionNames', 'gPCUserExtensionNames'], 'one');
        usort($list, fn($a, $b) => strcasecmp($a['displayname'][0] ?? '', $b['displayname'][0] ?? ''));
        return $list;
    }

    public function get(string $guid): array
    {
        $guid = self::checkGuid($guid);
        $o = $this->ad->read('CN=' . $guid . ',' . $this->policiesDn(), ['*']);
        if (!$o) throw new RuntimeException('GPO introuvable.');
        return $o;
    }

    public static function statusLabel(int $flags): string
    {
        return match ($flags & 3) {
            0 => 'Activé', 1 => 'Paramètres utilisateur désactivés',
            2 => 'Paramètres ordinateur désactivés', 3 => 'Tous les paramètres désactivés',
        };
    }

    public static function versions(int $v): array { return ['user' => ($v >> 16) & 0xFFFF, 'machine' => $v & 0xFFFF]; }

    // -----------------------------------------------------------------------
    // Liens (gPLink)
    // -----------------------------------------------------------------------
    /** @return list<array{dn:string,guid:string,flags:int}>  dans l'ordre du gPLink */
    public static function parseGpLink(string $s): array
    {
        preg_match_all('/\[LDAP:\/\/([^;\]]+);(\d+)\]/i', $s, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $x) {
            $guid = preg_match('/cn=(\{[0-9a-f-]+\})/i', $x[1], $g) ? strtoupper($g[1]) : '';
            $out[] = ['dn' => $x[1], 'guid' => $guid, 'flags' => (int)$x[2]];
        }
        return $out;
    }
    public static function buildGpLink(array $links): string
    {
        return implode('', array_map(fn($l) => '[LDAP://' . $l['dn'] . ';' . $l['flags'] . ']', $links));
    }

    /**
     * Liens d'un conteneur dans l'ordre GPMC (ordre de liaison 1 = priorité la plus haute).
     * Dans gPLink, la dernière entrée a la priorité la plus haute.
     */
    public function linksOf(string $somDn): array
    {
        $o = $this->ad->read($somDn, ['gPLink', 'gPOptions']);
        $links = array_reverse(self::parseGpLink($o['gplink'][0] ?? ''));
        foreach ($links as $i => &$l) $l['order'] = $i + 1;
        return $links;
    }

    public function blocked(string $somDn): bool
    {
        $o = $this->ad->read($somDn, ['gPOptions']);
        return ((int)($o['gpoptions'][0] ?? 0) & 1) === 1;
    }

    /** Tous les conteneurs ayant un lien vers cette GPO */
    public function whereLinked(string $guid): array
    {
        $guid = self::checkGuid($guid);
        $e = ldap_escape($guid, '', LDAP_ESCAPE_FILTER);
        $res = $this->ad->search($this->ad->baseDn, "(gPLink=*$e*)", ['dn', 'gPLink', 'name']);
        $out = [];
        foreach ($res as $r) {
            foreach (self::parseGpLink($r['gplink'][0] ?? '') as $l) {
                if ($l['guid'] === $guid) $out[] = ['som' => $r['dn'], 'flags' => $l['flags']];
            }
        }
        return $out;
    }

    private function writeLinks(string $somDn, array $gplinkOrder): void
    {
        $this->ad->update($somDn, ['gPLink' => self::buildGpLink($gplinkOrder)]);
    }

    public function link(string $somDn, string $guid, int $flags = 0): void
    {
        $guid = self::checkGuid($guid);
        $this->get($guid);
        $o = $this->ad->read($somDn, ['gPLink']);
        $links = self::parseGpLink($o['gplink'][0] ?? '');
        foreach ($links as $l) if ($l['guid'] === $guid) throw new RuntimeException('Cette GPO est déjà liée à ce conteneur.');
        // Comme GPMC : un nouveau lien prend la priorité la plus basse (début du gPLink)
        array_unshift($links, ['dn' => 'cn=' . $guid . ',' . $this->policiesDn(), 'guid' => $guid, 'flags' => $flags & 3]);
        $this->writeLinks($somDn, $links);
    }

    /** Déplace un lien d'un conteneur vers un autre en conservant ses options (appliqué / désactivé) */
    public function moveLinkTo(string $fromDn, string $toDn, string $guid): void
    {
        $guid = self::checkGuid($guid);
        if (strcasecmp($fromDn, $toDn) === 0) return;
        $flags = 0;
        foreach (self::parseGpLink($this->ad->read($fromDn, ['gPLink'])['gplink'][0] ?? '') as $l) if ($l['guid'] === $guid) $flags = $l['flags'];
        $this->link($toDn, $guid, $flags);
        $this->unlink($fromDn, $guid);
    }

    public function unlink(string $somDn, string $guid): void
    {
        $guid = self::checkGuid($guid);
        $o = $this->ad->read($somDn, ['gPLink']);
        $links = array_values(array_filter(self::parseGpLink($o['gplink'][0] ?? ''), fn($l) => $l['guid'] !== $guid));
        $this->writeLinks($somDn, $links);
    }

    public function setLinkFlag(string $somDn, string $guid, int $flag, bool $on): void
    {
        $guid = self::checkGuid($guid);
        $o = $this->ad->read($somDn, ['gPLink']);
        $links = self::parseGpLink($o['gplink'][0] ?? '');
        foreach ($links as &$l) if ($l['guid'] === $guid) $l['flags'] = $on ? ($l['flags'] | $flag) : ($l['flags'] & ~$flag);
        $this->writeLinks($somDn, $links);
    }

    /** $dir = -1 : monter (priorité plus haute), +1 : descendre */
    public function moveLink(string $somDn, string $guid, int $dir): void
    {
        $guid = self::checkGuid($guid);
        $o = $this->ad->read($somDn, ['gPLink']);
        $links = array_reverse(self::parseGpLink($o['gplink'][0] ?? ''));   // ordre GPMC
        foreach ($links as $i => $l) {
            if ($l['guid'] !== $guid) continue;
            $j = $i + $dir;
            if ($j < 0 || $j >= count($links)) return;
            [$links[$i], $links[$j]] = [$links[$j], $links[$i]];
            break;
        }
        $this->writeLinks($somDn, array_reverse($links));
    }

    public function setBlockInheritance(string $somDn, bool $on): void
    {
        $this->ad->update($somDn, ['gPOptions' => $on ? '1' : '0']);
    }

    // -----------------------------------------------------------------------
    // Cycle de vie
    // -----------------------------------------------------------------------
    public function create(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 200) throw new RuntimeException('Nom de GPO invalide.');
        $out = $this->s->tool(['gpo', 'create', $name], true);
        if (!preg_match('/(\{[0-9A-Fa-f-]{36}\})/', $out, $m)) throw new RuntimeException('GPO créée mais GUID introuvable : ' . trim($out));
        Audit::log('gpo.create', strtoupper($m[1]), ['nom' => $name]);
        return strtoupper($m[1]);
    }

    public function delete(string $guid): void
    {
        $guid = self::checkGuid($guid);
        $name = $this->get($guid)['displayname'][0] ?? $guid;
        foreach ($this->whereLinked($guid) as $w) $this->unlink($w['som'], $guid);
        $this->s->tool(['gpo', 'del', $guid], true);
        Audit::log('gpo.delete', $guid, ['nom' => $name]);
    }

    public function rename(string $guid, string $name): void
    {
        $name = trim($name);
        if ($name === '') throw new RuntimeException('Nom vide.');
        $this->ad->update('CN=' . self::checkGuid($guid) . ',' . $this->policiesDn(), ['displayName' => $name]);
    }

    public function setStatus(string $guid, int $flags): void
    {
        $this->ad->update('CN=' . self::checkGuid($guid) . ',' . $this->policiesDn(), ['flags' => (string)($flags & 3)]);
    }

    /** Sauvegarde : retourne le chemin d'une archive .tar.gz à envoyer puis supprimer */
    public function backup(string $guid): string
    {
        $guid = self::checkGuid($guid);
        $dir = $this->s->workDir() . '/backup-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        $this->s->tool(['gpo', 'backup', $guid, '--tmpdir=' . $dir], true);
        $tar = $dir . '.tar.gz';
        [$code, , $err] = $this->s->exec(['tar', '-czf', $tar, '-C', $dir, '.'], false);
        self::rrmdir($dir);
        if ($code !== 0) throw new RuntimeException('Archive impossible : ' . $err);
        return $tar;
    }

    private static function rrmdir(string $d): void
    {
        if (!is_dir($d)) return;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        rmdir($d);
    }

    // -----------------------------------------------------------------------
    // SYSVOL / Registry.pol
    // -----------------------------------------------------------------------
    /** \\corp.lan\SysVol\corp.lan\Policies\{GUID} -> ['sysvol', 'corp.lan/Policies/{GUID}'] */
    public function sysvolPath(array $gpo): array
    {
        $p = $gpo['gpcfilesyspath'][0] ?? '';
        if (!preg_match('#^\\\\\\\\[^\\\\]+\\\\([^\\\\]+)\\\\(.+)$#', $p, $m)) {
            return ['sysvol', $this->ad->realm . '/Policies/' . ($gpo['cn'][0] ?? '')];
        }
        return [strtolower($m[1]), str_replace('\\', '/', $m[2])];
    }

    private static function scopeDir(string $scope): string
    {
        return match ($scope) { 'machine' => 'Machine', 'user' => 'User', default => throw new RuntimeException('Portée invalide.') };
    }

    public function readPol(string $guid, string $scope): array
    {
        $g = $this->get($guid);
        [$share, $dir] = $this->sysvolPath($g);
        return RegPol::parse($this->s->smbGet($share, $dir . '/' . self::scopeDir($scope), 'Registry.pol'));
    }

    public function writePol(string $guid, string $scope, array $entries, string $summary = ''): void
    {
        $g = $this->get($guid);
        [$share, $dir] = $this->sysvolPath($g);
        $this->s->smbMkdir($share, $dir, self::scopeDir($scope));
        $this->s->smbPut($share, $dir . '/' . self::scopeDir($scope), 'Registry.pol', RegPol::build($entries));
        $this->ensureCse($g, $scope);
        $this->bumpVersion($g, $scope);
        Audit::log('gpo.registry', ($g['displayname'][0] ?? $guid), ['config' => $scope === 'machine' ? 'ordinateur' : 'utilisateur', 'détail' => $summary ?: count($entries) . ' valeur(s)']);
    }

    private function ensureCse(array $g, string $scope, string $cse = self::CSE_REGISTRY, ?string $tool = null): void
    {
        $attr = $scope === 'machine' ? 'gPCMachineExtensionNames' : 'gPCUserExtensionNames';
        $tool ??= $scope === 'machine' ? self::TOOL_MACHINE : self::TOOL_USER;
        $cur = $g[strtolower($attr)][0] ?? '';
        $new = self::addCse($cur, $cse, $tool);
        if ($new !== $cur) $this->ad->update($g['dn'], [$attr => $new]);
    }

    // -----------------------------------------------------------------------
    // Fichiers SYSVOL génériques (préférences, scripts)
    // -----------------------------------------------------------------------
    public function gpoDn(string $guid): string { return 'CN=' . self::checkGuid($guid) . ',' . $this->policiesDn(); }

    /** Lit <GPO>/<rel>/<file> ; null s'il n'existe pas */
    public function readFile(string $guid, string $rel, string $file): ?string
    {
        [$share, $dir] = $this->sysvolPath($this->get($guid));
        return $this->s->smbGet($share, $dir . '/' . trim($rel, '/'), $file);
    }

    /** Écrit <GPO>/<rel>/<file> (dossiers créés), déclare les extensions côté client et incrémente la version */
    public function writeFile(string $guid, string $scope, string $rel, string $file, string $content, array $cses, string $audit, string $summary): void
    {
        $g = $this->get($guid);
        [$share, $dir] = $this->sysvolPath($g);
        $cur = $dir;
        foreach (explode('/', trim($rel, '/')) as $part) { if ($part === '') continue; $this->s->smbMkdir($share, $cur, $part); $cur .= '/' . $part; }
        $this->s->smbPut($share, $cur, $file, $content);
        foreach ($cses as [$cse, $tool]) { $this->ensureCse($g, $scope, $cse, $tool); $g = $this->get($guid); }
        $this->bumpVersion($g, $scope);
        Audit::log($audit, $g['displayname'][0] ?? $guid, $summary);
    }

    public function deleteFile(string $guid, string $rel, string $file): void
    {
        [$share, $dir] = $this->sysvolPath($this->get($guid));
        $cmd = 'del ' . Samba::q($file);               // lève une exception si le nom est dangereux
        try { $this->s->smb($share, $dir . '/' . trim($rel, '/'), $cmd); } catch (RuntimeException $e) { /* déjà absent */ }
    }

    // -----------------------------------------------------------------------
    // Filtrage de sécurité (droit « Appliquer la stratégie de groupe »)
    // -----------------------------------------------------------------------
    /** @return list<array{sid:string,name:string,type:string,apply:bool,read:bool,inherited:bool}> */
    public function securityFilter(string $guid): array
    {
        $sd = $this->ad->readSD($this->gpoDn($guid));
        $by = [];
        foreach ($sd->aces as $a) {
            if ($a['sid'] === '' || in_array($a['type'], [SecDesc::DENIED, SecDesc::DENIED_OBJECT], true)) continue;
            $apply = SecDesc::isApply($a);
            $read = $a['type'] === SecDesc::ALLOWED && ($a['mask'] & SecDesc::READ) === SecDesc::READ && !($a['flags'] & SecDesc::IO);
            if (!$apply && !$read) continue;
            $by[$a['sid']] ??= ['sid' => $a['sid'], 'apply' => false, 'read' => false, 'inherited' => false];
            $by[$a['sid']]['apply'] = $by[$a['sid']]['apply'] || $apply;
            $by[$a['sid']]['read'] = $by[$a['sid']]['read'] || $read;
            if ($a['flags'] & SecDesc::INHERITED) $by[$a['sid']]['inherited'] = true;
        }
        foreach ($by as &$t) [$t['name'], $t['type']] = $this->ad->sidName($t['sid']);
        unset($t);
        return array_values($by);
    }

    public function addFilter(string $guid, string $sid, string $label): void
    {
        $dn = $this->gpoDn($guid);
        $sd = $this->ad->readSD($dn);
        $sd->addAce(['type' => SecDesc::ALLOWED, 'mask' => SecDesc::READ, 'sid' => $sid]);
        $sd->addAce(['type' => SecDesc::ALLOWED_OBJECT, 'mask' => SecDesc::CONTROL_ACCESS, 'obj' => SecDesc::APPLY_GP, 'sid' => $sid]);
        $this->ad->writeSD($dn, $sd, "Filtrage de sécurité : « $label » ajouté");
    }

    public function removeFilter(string $guid, string $sid, string $label): void
    {
        $dn = $this->gpoDn($guid);
        $sd = $this->ad->readSD($dn);
        $n = $sd->removeAces(fn($a) => $a['sid'] === $sid && SecDesc::isApply($a)
            && !(($a['mask'] & 0xF01FF) === 0xF01FF));                            // ne jamais retirer un contrôle total
        // MS16-072 : les ordinateurs doivent pouvoir lire la GPO -> on garde « Lire » pour Utilisateurs authentifiés
        if ($sid !== 'S-1-5-11') $n += $sd->removeAces(fn($a) => $a['sid'] === $sid && $a['type'] === SecDesc::ALLOWED && $a['mask'] === SecDesc::READ);
        else $sd->addAce(['type' => SecDesc::ALLOWED, 'mask' => SecDesc::READ, 'sid' => $sid]);
        if (!$n) throw new RuntimeException('Rien à retirer (droit hérité ou accordé par un contrôle total).');
        $this->ad->writeSD($dn, $sd, "Filtrage de sécurité : « $label » retiré");
    }

    // -----------------------------------------------------------------------
    // Copie / restauration
    // -----------------------------------------------------------------------
    /** Dossier de stratégie dans une sauvegarde samba-tool (celui qui contient GPT.INI) */
    private static function findPolicyDir(string $root): ?string
    {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) if ($f->isFile() && preg_match('/^gpt\.ini/i', $f->getFilename())) return $f->getPath();
        return null;
    }

    private function restoreFrom(string $policyDir, string $name): string
    {
        $tmp = $this->s->workDir() . '/restore-' . bin2hex(random_bytes(6));
        mkdir($tmp, 0700);
        try {
            $out = $this->s->tool(['gpo', 'restore', $name, $policyDir, '--tmpdir=' . $tmp], true, 300);
        } finally { self::rrmdir($tmp); }
        if (preg_match('/(\{[0-9A-Fa-f-]{36}\})/', $out, $m)) $guid = strtoupper($m[1]);
        else {
            $r = $this->ad->search($this->policiesDn(), '(&(objectClass=groupPolicyContainer)(displayName=' . ldap_escape($name, '', LDAP_ESCAPE_FILTER) . '))', ['cn'], 'one', 1);
            if (!$r) throw new RuntimeException('Restauration terminée mais GPO introuvable : ' . trim($out));
            $guid = strtoupper($r[0]['cn'][0]);
        }
        return $guid;
    }

    public function copy(string $guid, string $newName): string
    {
        $newName = trim($newName);
        if ($newName === '') throw new RuntimeException('Nom de la copie requis.');
        $src = $this->get($guid)['displayname'][0] ?? $guid;
        $dir = $this->s->workDir() . '/copy-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        try {
            $this->s->tool(['gpo', 'backup', self::checkGuid($guid), '--tmpdir=' . $dir], true, 300);
            $pd = self::findPolicyDir($dir) ?? throw new RuntimeException('Sauvegarde intermédiaire introuvable.');
            $new = $this->restoreFrom($pd, $newName);
        } finally { self::rrmdir($dir); }
        Audit::log('gpo.restore', $new, ['copie de' => $src, 'nom' => $newName]);
        return $new;
    }

    /**
     * Refuse une archive qui pourrait écrire hors de son dossier : liens symboliques ou physiques,
     * périphériques, chemins absolus ou contenant « .. », trop de fichiers.
     */
    private static function checkArchive(Samba $s, string $tarFile): void
    {
        [$c1, $names, $e1] = $s->exec(['tar', '-tzf', $tarFile], false, 60);
        [$c2, $long] = $s->exec(['tar', '-tvzf', $tarFile], false, 60);
        if ($c1 !== 0 || $c2 !== 0) throw new RuntimeException('Archive illisible : ' . trim($e1));
        $names = array_values(array_filter(explode("\n", $names), 'strlen'));
        $types = array_values(array_filter(explode("\n", $long), 'strlen'));
        if (count($names) > 5000) throw new RuntimeException('Archive refusée : trop de fichiers.');
        foreach ($types as $t) if (!in_array($t[0], ['-', 'd'], true)) throw new RuntimeException('Archive refusée : elle contient des liens ou des fichiers spéciaux.');
        foreach ($names as $n) {
            if (str_starts_with($n, '/') || preg_match('#(^|/)\.\.(/|$)#', $n)) throw new RuntimeException('Archive refusée : chemin « ' . $n . ' » hors de l\'archive.');
        }
    }

    /** Restaure une archive .tar.gz produite par « Sauvegarder » */
    public function restoreArchive(string $tarFile, string $name): string
    {
        $dir = $this->s->workDir() . '/import-gpo-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        try {
            self::checkArchive($this->s, $tarFile);
            [$code, , $err] = $this->s->exec(['tar', '-xzf', $tarFile, '-C', $dir, '--no-same-owner', '--no-same-permissions'], false, 120);
            if ($code !== 0) throw new RuntimeException('Archive illisible : ' . trim($err));
            $pd = self::findPolicyDir($dir) ?? throw new RuntimeException('Aucune GPO trouvée dans l\'archive (fichier GPT.INI absent).');
            $new = $this->restoreFrom($pd, $name);
        } finally { self::rrmdir($dir); }
        Audit::log('gpo.restore', $new, ['archive' => basename($tarFile), 'nom' => $name]);
        return $new;
    }

    // -----------------------------------------------------------------------
    // Préférences : mappages de lecteurs (Configuration utilisateur)
    // -----------------------------------------------------------------------
    public function readDrives(string $guid): array
    {
        $g = $this->get($guid);
        [$share, $dir] = $this->sysvolPath($g);
        return Drives::parse($this->s->smbGet($share, $dir . '/User/Preferences/Drives', 'Drives.xml'));
    }

    public function writeDrives(string $guid, array $items, string $summary = ''): void
    {
        $g = $this->get($guid);
        [$share, $dir] = $this->sysvolPath($g);
        $this->s->smbMkdir($share, $dir, 'User');
        $this->s->smbMkdir($share, $dir . '/User', 'Preferences');
        $this->s->smbMkdir($share, $dir . '/User/Preferences', 'Drives');
        $this->s->smbPut($share, $dir . '/User/Preferences/Drives', 'Drives.xml', Drives::build($items));
        $this->ensureCse($g, 'user', Drives::CORE, Drives::TOOL);
        $g = $this->get($guid);
        $this->ensureCse($g, 'user', Drives::CSE, Drives::TOOL);
        $this->bumpVersion($this->get($guid), 'user');
        Audit::log('gpo.prefs', ($g['displayname'][0] ?? $guid), ['type' => 'lecteurs', 'détail' => $summary ?: count($items) . ' lecteur(s)']);
    }

    /** "[{CSE}{TOOL}...][...]" : ajoute la paire si absente, trie comme Windows */
    public static function addCse(string $value, string $cse, string $tool): string
    {
        preg_match_all('/\[([^\]]*)\]/', $value, $m);
        $groups = [];
        foreach ($m[1] as $grp) {
            preg_match_all('/\{[0-9A-Fa-f-]{36}\}/', $grp, $ids);
            $ids = array_map('strtoupper', $ids[0]);
            if ($ids) $groups[$ids[0]] = array_slice($ids, 1);
        }
        $groups[$cse] = array_values(array_unique(array_merge($groups[$cse] ?? [], [$tool])));
        ksort($groups);
        $s = '';
        foreach ($groups as $c => $tools) { sort($tools); $s .= '[' . $c . implode('', $tools) . ']'; }
        return $s;
    }

    private function bumpVersion(array $g, string $scope): void
    {
        $v = (int)($g['versionnumber'][0] ?? 0);
        $ver = self::versions($v);
        $scope === 'machine' ? $ver['machine']++ : $ver['user']++;
        $new = (($ver['user'] & 0xFFFF) << 16) | ($ver['machine'] & 0xFFFF);

        [$share, $dir] = $this->sysvolPath($g);
        $ini = $this->s->smbGet($share, $dir, 'GPT.INI') ?? "[General]\r\nVersion=0\r\n";
        if (str_starts_with($ini, "\xFF\xFE")) $ini = mb_convert_encoding(substr($ini, 2), 'UTF-8', 'UTF-16LE');
        if (preg_match('/^Version=\d+/mi', $ini)) $ini = preg_replace('/^Version=\d+/mi', 'Version=' . $new, $ini);
        else $ini = preg_replace('/^\[General\]\s*$/mi', "[General]\r\nVersion=$new", $ini, 1);
        $this->s->smbPut($share, $dir, 'GPT.INI', $ini);
        $this->ad->update($g['dn'], ['versionNumber' => (string)$new]);
    }
}
