<?php
declare(strict_types=1);

/**
 * Accès LDAP à l'annuaire Samba AD, authentifié avec le compte de l'utilisateur.
 */
class AD
{
    // userAccountControl
    const UAC_DISABLED          = 0x0002;
    const UAC_LOCKOUT           = 0x0010;
    const UAC_PASSWD_NOTREQD    = 0x0020;
    const UAC_NORMAL_ACCOUNT    = 0x0200;
    const UAC_WORKSTATION       = 0x1000;
    const UAC_SERVER_TRUST      = 0x2000;
    const UAC_DONT_EXPIRE_PWD   = 0x10000;

    // groupType
    const GT_GLOBAL      = 0x00000002;
    const GT_DOMAINLOCAL = 0x00000004;
    const GT_UNIVERSAL   = 0x00000008;
    const GT_SECURITY    = 0x80000000;

    const IN_CHAIN = '1.2.840.113556.1.4.1941';
    const TREE_DELETE_OID = '1.2.840.113556.1.4.805';

    /** @var \LDAP\Connection|resource */
    private $link;
    public string $baseDn;
    public string $realm;
    public string $netbios;

    public function __construct(array $cfg, string $user, string $pass)
    {
        if (!function_exists('ldap_connect')) throw new RuntimeException("Extension PHP « ldap » absente (apt install php-ldap).");
        if ($pass === '') throw new RuntimeException('Mot de passe vide refusé.');   // évite un bind anonyme
        $this->realm = strtolower((string)$cfg['realm']);
        $this->netbios = strtoupper((string)$cfg['netbios']);

        $ca = (string)($cfg['ldap_ca_file'] ?? '');
        if ($ca !== '' && is_readable($ca)) {
            ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, $ca);
            ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_DEMAND);
        } else {
            ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_NEVER);
        }

        $link = ldap_connect((string)$cfg['ldap_uri']);
        if (!$link) throw new RuntimeException('URI LDAP invalide.');
        $this->link = $link;
        ldap_set_option($link, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($link, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($link, LDAP_OPT_NETWORK_TIMEOUT, 5);

        if (!@ldap_bind($link, $this->bindName($user), $pass)) {
            $err = ldap_errno($link);
            if ($err === 49) throw new RuntimeException('Identifiant ou mot de passe incorrect.');
            throw new RuntimeException('Connexion LDAP impossible : ' . $this->lastError());
        }

        $base = (string)($cfg['base_dn'] ?? '');
        if ($base === '') {
            $r = @ldap_read($link, '', '(objectClass=*)', ['defaultNamingContext']);
            $e = $r ? ldap_get_entries($link, $r) : null;
            $base = $e[0]['defaultnamingcontext'][0] ?? '';
            if ($base === '') throw new RuntimeException('Impossible de lire le rootDSE.');
        }
        $this->baseDn = $base;
    }

    public function bindName(string $user): string
    {
        if (str_contains($user, '@') || str_contains($user, '\\') || str_contains($user, '=')) return $user;
        return $user . '@' . $this->realm;
    }

    public static function samOf(string $user): string
    {
        if (str_contains($user, '\\')) return substr($user, strpos($user, '\\') + 1);
        if (str_contains($user, '@'))  return substr($user, 0, strpos($user, '@'));
        return $user;
    }

    public function lastError(): string
    {
        $msg = ldap_error($this->link);
        $diag = '';
        @ldap_get_option($this->link, LDAP_OPT_DIAGNOSTIC_MESSAGE, $diag);
        return $msg . ($diag ? " ($diag)" : '');
    }

    private function fail(string $what): never
    {
        throw new RuntimeException("$what : " . $this->lastError());
    }

    // -----------------------------------------------------------------------
    // Lecture
    // -----------------------------------------------------------------------
    private static function normalize(array $entries): array
    {
        $out = [];
        for ($i = 0; $i < ($entries['count'] ?? 0); $i++) {
            $e = $entries[$i];
            $o = ['dn' => $e['dn']];
            for ($j = 0; $j < $e['count']; $j++) {
                $name = $e[$j];
                $vals = $e[$name];
                unset($vals['count']);
                $o[strtolower($name)] = array_values($vals);
            }
            $out[] = $o;
        }
        return $out;
    }

    /**
     * Recherche paginée. $scope : base | one | sub. $limit > 0 : pas de pagination.
     */
    public function search(string $base, string $filter, array $attrs = ['*'], string $scope = 'sub', int $limit = 0): array
    {
        $fn = ['base' => 'ldap_read', 'one' => 'ldap_list', 'sub' => 'ldap_search'][$scope];
        if ($limit > 0 || $scope === 'base') {
            $r = @$fn($this->link, $base, $filter, $attrs, 0, $limit);
            if ($r === false) {
                if (ldap_errno($this->link) === 32) return [];      // noSuchObject
                $this->fail('Recherche LDAP');
            }
            return self::normalize(ldap_get_entries($this->link, $r));
        }
        $all = [];
        $cookie = '';
        do {
            $ctrl = [['oid' => LDAP_CONTROL_PAGEDRESULTS, 'value' => ['size' => 500, 'cookie' => $cookie]]];
            $r = @$fn($this->link, $base, $filter, $attrs, 0, 0, 0, LDAP_DEREF_NEVER, $ctrl);
            if ($r === false) {
                if (ldap_errno($this->link) === 32) return [];
                $this->fail('Recherche LDAP');
            }
            $errcode = $matched = $errmsg = $refs = null; $ctrlOut = [];
            ldap_parse_result($this->link, $r, $errcode, $matched, $errmsg, $refs, $ctrlOut);
            $all = array_merge($all, self::normalize(ldap_get_entries($this->link, $r)));
            $cookie = $ctrlOut[LDAP_CONTROL_PAGEDRESULTS]['value']['cookie'] ?? '';
        } while ($cookie !== '' && $cookie !== null);
        return $all;
    }

    public function read(string $dn, array $attrs = ['*']): ?array
    {
        $r = $this->search($dn, '(objectClass=*)', $attrs, 'base');
        return $r[0] ?? null;
    }

    public function findBySam(string $sam, string $extraFilter = ''): ?array
    {
        $f = '(&(sAMAccountName=' . ldap_escape($sam, '', LDAP_ESCAPE_FILTER) . ')' . $extraFilter . ')';
        $r = $this->search($this->baseDn, $f, ['dn', 'cn', 'objectClass', 'displayName'], 'sub', 2);
        return $r[0] ?? null;
    }

    public function userInGroup(string $user, string $groupSam): bool
    {
        $g = $this->findBySam($groupSam, '(objectClass=group)');
        if (!$g) return false;
        $gdn = ldap_escape($g['dn'], '', LDAP_ESCAPE_FILTER);
        $sam = ldap_escape(self::samOf($user), '', LDAP_ESCAPE_FILTER);
        $r = $this->search($this->baseDn, "(&(sAMAccountName=$sam)(memberOf:" . self::IN_CHAIN . ":=$gdn))", ['dn'], 'sub', 1);
        if ($r) return true;
        // repli : appartenance directe
        $r = $this->search($this->baseDn, "(&(sAMAccountName=$sam)(memberOf=$gdn))", ['dn'], 'sub', 1);
        return (bool)$r;
    }

    public function displayNameOf(string $user): string
    {
        $u = $this->findBySam(self::samOf($user));
        return $u['displayname'][0] ?? $u['cn'][0] ?? $user;
    }

    /** Conteneurs affichés dans l'arbre (comme ADUC, sans/avec « fonctionnalités avancées »). */
    public function containers(bool $advanced = false, bool $ouOnly = false): array
    {
        $cls = $ouOnly ? '(objectClass=organizationalUnit)'
            : '(|(objectClass=organizationalUnit)(objectClass=container)(objectClass=builtinDomain))';
        $f = $advanced ? $cls : "(&$cls(!(showInAdvancedViewOnly=TRUE)))";
        $list = $this->search($this->baseDn, $f, ['dn', 'name', 'objectClass', 'description', 'gPLink', 'gPOptions']);
        usort($list, fn($a, $b) => strcasecmp($a['name'][0] ?? '', $b['name'][0] ?? ''));
        return $list;
    }

    public function children(string $dn, bool $advanced = false): array
    {
        $cls = '(|(objectClass=user)(objectClass=group)(objectClass=organizationalUnit)(objectClass=container)'
             . '(objectClass=contact)(objectClass=builtinDomain)(objectClass=inetOrgPerson))';
        $f = $advanced ? $cls : "(&$cls(!(showInAdvancedViewOnly=TRUE)))";
        $list = $this->search($dn, $f, ['dn', 'name', 'cn', 'objectClass', 'description', 'userAccountControl', 'sAMAccountName', 'groupType', 'lockoutTime'], 'one');
        usort($list, function ($a, $b) {
            $wa = self::isContainerType(self::typeOf($a)) ? 0 : 1;
            $wb = self::isContainerType(self::typeOf($b)) ? 0 : 1;
            return $wa <=> $wb ?: strcasecmp($a['name'][0] ?? '', $b['name'][0] ?? '');
        });
        return $list;
    }

    public function find(string $q, int $limit = 200, string $kind = 'all'): array
    {
        $e = ldap_escape($q, '', LDAP_ESCAPE_FILTER);
        $txt = $q === '' ? '' : "(|(cn=*$e*)(sAMAccountName=*$e*)(displayName=*$e*)(mail=*$e*)(userPrincipalName=*$e*))";
        $cls = match ($kind) {
            'group'  => '(objectClass=group)',
            'member' => '(|(objectClass=user)(objectClass=group)(objectClass=computer))',
            'user'   => '(&(objectCategory=person)(objectClass=user)(!(objectClass=computer)))',
            'computer' => '(objectClass=computer)',
            default  => '(|(objectClass=user)(objectClass=group)(objectClass=organizationalUnit)(objectClass=contact))',
        };
        return $this->search($this->baseDn, "(&$cls$txt)", ['dn', 'name', 'cn', 'objectClass', 'description', 'userAccountControl', 'sAMAccountName', 'groupType'], 'sub', $limit);
    }

    /** Lecture groupée d'objets par DN (nom, classe, description) */
    public function readMany(array $dns, array $attrs = ['dn', 'name', 'objectClass', 'description', 'userAccountControl', 'groupType']): array
    {
        $out = [];
        foreach (array_chunk($dns, 40) as $chunk) {
            $f = '(|' . implode('', array_map(fn($d) => '(distinguishedName=' . ldap_escape($d, '', LDAP_ESCAPE_FILTER) . ')', $chunk)) . ')';
            foreach ($this->search($this->baseDn, $f, $attrs) as $o) $out[strtolower($o['dn'])] = $o;
        }
        return $out;
    }

    /** Contrôle LDAP_SERVER_SD_FLAGS : 7 = propriétaire + groupe + DACL (sans SACL) */
    private static function sdControl(int $flags): array
    {
        return [['oid' => '1.2.840.113556.1.4.801', 'iscritical' => true, 'value' => "\x30\x03\x02\x01" . chr($flags)]];
    }

    public function readSD(string $dn): SecDesc
    {
        $r = @ldap_read($this->link, $dn, '(objectClass=*)', ['nTSecurityDescriptor'], 0, -1, -1, LDAP_DEREF_NEVER, self::sdControl(7));
        if ($r === false) $this->fail('Lecture des droits');
        $e = ldap_get_entries($this->link, $r);
        $bin = $e[0]['ntsecuritydescriptor'][0] ?? null;
        if ($bin === null) throw new RuntimeException('Descripteur de sécurité illisible (droits insuffisants ?).');
        return SecDesc::parse($bin);
    }

    /** Réécrit uniquement la DACL */
    public function writeSD(string $dn, SecDesc $sd, string $summary): void
    {
        if (!@ldap_mod_replace($this->link, $dn, ['nTSecurityDescriptor' => [$sd->build()]], self::sdControl(4))) $this->fail('Écriture des droits');
        Audit::log('ad.acl', $dn, $summary);
    }

    /** SID -> [nom, type, dn] */
    public function sidName(string $sid): array
    {
        $wk = ['S-1-1-0' => 'Tout le monde', 'S-1-5-11' => 'Utilisateurs authentifiés', 'S-1-5-9' => 'Contrôleurs de domaine d\'entreprise',
               'S-1-5-18' => 'Système', 'S-1-3-0' => 'Propriétaire créateur', 'S-1-5-10' => 'Soi-même', 'S-1-5-32-544' => 'Administrateurs (BUILTIN)'];
        if (isset($wk[$sid])) return [$wk[$sid], 'wellknown', ''];
        if (!preg_match('/^S-1-\d+(-\d+)+$/', $sid)) return [$sid, 'unknown', ''];
        static $cache = [];
        if (!isset($cache[$sid])) {
            $r = $this->search($this->baseDn, '(objectSid=' . $sid . ')', ['dn', 'name', 'sAMAccountName', 'objectClass'], 'sub', 1);
            $cache[$sid] = $r ? [$r[0]['samaccountname'][0] ?? $r[0]['name'][0] ?? $sid, self::typeOf($r[0]), $r[0]['dn']] : [$sid, 'unknown', ''];
        }
        return $cache[$sid];
    }

    /** Compte ou groupe par identifiant -> [sid, « DOMAINE\nom », dn, type] ; accepte aussi « Utilisateurs authentifiés » */
    public function principal(string $sam): array
    {
        $sam = trim($sam);
        $wk = ['utilisateurs authentifiés' => 'S-1-5-11', 'authenticated users' => 'S-1-5-11', 'tout le monde' => 'S-1-1-0', 'everyone' => 'S-1-1-0'];
        if (isset($wk[mb_strtolower($sam)])) return [$wk[mb_strtolower($sam)], $this->sidName($wk[mb_strtolower($sam)])[0], '', 'wellknown'];
        $sam = self::samOf($sam);
        if ($sam === '') throw new RuntimeException('Nom de compte vide.');
        $o = $this->findBySam($sam) ?? $this->findBySam($sam . '$');
        if (!$o) throw new RuntimeException("« $sam » introuvable dans l'annuaire.");
        $full = $this->read($o['dn'], ['objectSid', 'sAMAccountName']);
        return [self::sidToString($full['objectsid'][0] ?? ''), $this->netbios . '\\' . ($full['samaccountname'][0] ?? $sam), $o['dn'], self::typeOf($o)];
    }

    /** Groupe principal (primaryGroupID) d'un compte */
    public function primaryGroup(array $o): ?array
    {
        $rid = (int)($o['primarygroupid'][0] ?? 0);
        if ($rid === 0) return null;
        $sid = isset($o['objectsid'][0]) ? self::sidToString($o['objectsid'][0]) : '';
        if ($sid !== '') {
            $gsid = preg_replace('/-\d+$/', '-' . $rid, $sid);
            $r = $this->search($this->baseDn, '(objectSid=' . $gsid . ')', ['dn', 'name', 'description', 'groupType'], 'sub', 1);
            if ($r) return $r[0];
        }
        $known = [513 => 'Domain Users', 514 => 'Domain Guests', 515 => 'Domain Computers', 516 => 'Domain Controllers'];
        return isset($known[$rid]) ? $this->findBySam($known[$rid], '(objectClass=group)') : null;
    }

    // -----------------------------------------------------------------------
    // Types / utilitaires
    // -----------------------------------------------------------------------
    public static function typeOf(array $o): string
    {
        $oc = array_map('strtolower', $o['objectclass'] ?? []);
        return match (true) {
            in_array('computer', $oc, true)           => 'computer',
            in_array('user', $oc, true)               => 'user',
            in_array('group', $oc, true)              => 'group',
            in_array('organizationalunit', $oc, true) => 'ou',
            in_array('builtindomain', $oc, true)      => 'container',
            in_array('domaindns', $oc, true)          => 'domain',
            in_array('container', $oc, true)          => 'container',
            in_array('contact', $oc, true)            => 'contact',
            default                                   => 'other',
        };
    }
    public static function isContainerType(string $t): bool { return in_array($t, ['ou', 'container', 'domain'], true); }

    public static function typeLabel(string $t): string
    {
        return ['user' => 'Utilisateur', 'computer' => 'Ordinateur', 'group' => 'Groupe', 'ou' => 'Unité d\'organisation',
                'container' => 'Conteneur', 'domain' => 'Domaine', 'contact' => 'Contact', 'other' => 'Objet'][$t] ?? $t;
    }

    public static function groupTypeLabel(int $gt): string
    {
        $gt &= 0xFFFFFFFF;
        $scope = ($gt & self::GT_DOMAINLOCAL) ? 'Domaine local' : (($gt & self::GT_UNIVERSAL) ? 'Universel' : (($gt & self::GT_GLOBAL) ? 'Global' : 'Local (Builtin)'));
        return $scope . ' — ' . (($gt & self::GT_SECURITY) ? 'Sécurité' : 'Distribution');
    }

    public static function groupTypeValue(string $scope, bool $security): int
    {
        $v = ['global' => self::GT_GLOBAL, 'domainlocal' => self::GT_DOMAINLOCAL, 'universal' => self::GT_UNIVERSAL][$scope] ?? self::GT_GLOBAL;
        if ($security) $v |= self::GT_SECURITY;
        return $v > 0x7FFFFFFF ? $v - 0x100000000 : $v;   // entier signé 32 bits
    }

    public static function parentDn(string $dn): string
    {
        $p = preg_split('/(?<!\\\\),/', $dn, 2);
        return $p[1] ?? '';
    }
    public static function rdnValue(string $dn): string
    {
        $first = preg_split('/(?<!\\\\),/', $dn, 2)[0];
        $v = substr($first, strpos($first, '=') + 1);
        return preg_replace_callback('/\\\\([0-9a-fA-F]{2}|.)/', fn($m) => strlen($m[1]) === 2 && ctype_xdigit($m[1]) ? chr(hexdec($m[1])) : $m[1], $v);
    }
    public static function escDn(string $v): string { return ldap_escape($v, '', LDAP_ESCAPE_DN); }

    /** FILETIME (100ns depuis 1601) -> texte */
    public static function fileTime($v): string
    {
        $v = (string)$v;
        if ($v === '' || $v === '0') return 'Jamais';
        if ($v === '9223372036854775807') return 'Jamais';
        if ((int)$v < 0) return '—';
        $ts = (int)(intdiv((int)$v, 10000000) - 11644473600);
        return date('d/m/Y H:i', $ts);
    }
    /** Generalized time 20241120143000.0Z -> texte */
    public static function genTime($v): string
    {
        $d = DateTime::createFromFormat('YmdHis', substr((string)$v, 0, 14), new DateTimeZone('UTC'));
        if (!$d) return (string)$v;
        $d->setTimezone(new DateTimeZone(date_default_timezone_get()));
        return $d->format('d/m/Y H:i');
    }
    public static function sidToString(string $bin): string
    {
        if (strlen($bin) < 8) return '';
        $rev = ord($bin[0]); $cnt = ord($bin[1]);
        $auth = hexdec(bin2hex(substr($bin, 2, 6)));
        $s = "S-$rev-$auth";
        for ($i = 0; $i < $cnt; $i++) $s .= '-' . unpack('V', substr($bin, 8 + 4 * $i, 4))[1];
        return $s;
    }
    public static function guidToString(string $bin): string
    {
        if (strlen($bin) !== 16) return bin2hex($bin);
        $h = bin2hex($bin);
        $p = fn($s) => implode('', array_reverse(str_split($s, 2)));
        return sprintf('%s-%s-%s-%s-%s', $p(substr($h, 0, 8)), $p(substr($h, 8, 4)), $p(substr($h, 12, 4)), substr($h, 16, 4), substr($h, 20));
    }

    // -----------------------------------------------------------------------
    // Écriture
    // -----------------------------------------------------------------------
    /** Valeurs journalisables (jamais de mot de passe ni de binaire) */
    private static function auditVal($v): string
    {
        $v = is_array($v) ? implode(' | ', $v) : (string)$v;
        if (!mb_check_encoding($v, 'UTF-8')) return '(binaire)';
        return mb_strimwidth($v, 0, 200, '…');
    }
    private static function auditAttrs(array $entry): array
    {
        $out = [];
        foreach ($entry as $k => $v) {
            if (in_array(strtolower($k), ['unicodepwd', 'userpassword', 'ntsecuritydescriptor'], true)) { $out[$k] = '(masqué)'; continue; }
            $out[$k] = self::auditVal($v);
        }
        return $out;
    }

    public function add(string $dn, array $entry): void
    {
        $entry = array_filter($entry, fn($v) => $v !== '' && $v !== null && $v !== []);
        if (!@ldap_add($this->link, $dn, $entry)) $this->fail("Création de « " . self::rdnValue($dn) . " »");
        Audit::log('ad.add', $dn, self::auditAttrs($entry));
    }

    /** $changes : attr => valeur (string|array) ; valeur vide => suppression de l'attribut. */
    public function update(string $dn, array $changes, ?array $current = null): int
    {
        $current ??= $this->read($dn, array_keys($changes)) ?? [];
        $mods = [];
        foreach ($changes as $attr => $val) {
            $old = $current[strtolower($attr)] ?? [];
            $new = is_array($val) ? array_values(array_filter($val, fn($x) => $x !== '')) : ($val === '' ? [] : [(string)$val]);
            if ($new === $old) continue;
            if ($new === []) {
                if ($old !== []) $mods[] = ['attrib' => $attr, 'modtype' => LDAP_MODIFY_BATCH_REMOVE_ALL];
            } else {
                $mods[] = ['attrib' => $attr, 'modtype' => LDAP_MODIFY_BATCH_REPLACE, 'values' => $new];
            }
        }
        if ($mods && !@ldap_modify_batch($this->link, $dn, $mods)) $this->fail('Modification');
        if ($mods) {
            $d = [];
            foreach ($mods as $m) $d[$m['attrib']] = [self::auditVal($current[strtolower($m['attrib'])] ?? ''), self::auditVal($m['values'] ?? '')];
            Audit::log('ad.modify', $dn, $d);
        }
        return count($mods);
    }

    public function replace(string $dn, array $attrs): void
    {
        if (!@ldap_mod_replace($this->link, $dn, $attrs)) $this->fail('Modification');
        Audit::log('ad.modify', $dn, self::auditAttrs($attrs));
    }

    public function addValue(string $dn, string $attr, string $value): void
    {
        if (!@ldap_mod_add($this->link, $dn, [$attr => [$value]])) $this->fail('Ajout');
        Audit::log(strtolower($attr) === 'member' ? 'ad.member.add' : 'ad.modify', $dn, [$attr => '+ ' . $value]);
    }
    public function removeValue(string $dn, string $attr, string $value): void
    {
        if (!@ldap_mod_del($this->link, $dn, [$attr => [$value]])) $this->fail('Retrait');
        Audit::log(strtolower($attr) === 'member' ? 'ad.member.remove' : 'ad.modify', $dn, [$attr => '- ' . $value]);
    }

    public function delete(string $dn, bool $recursive = false): void
    {
        if ($recursive) {
            // Suppression manuelle des descendants, du plus profond au moins profond
            $kids = $this->search($dn, '(objectClass=*)', ['dn'], 'sub');
            $dns = array_filter(array_column($kids, 'dn'), fn($d) => strcasecmp($d, $dn) !== 0);
            usort($dns, fn($a, $b) => substr_count($b, ',') <=> substr_count($a, ','));
            foreach ($dns as $d) {
                if (!@ldap_delete($this->link, $d)) $this->fail('Suppression de ' . self::rdnValue($d));
            }
        }
        if (!@ldap_delete($this->link, $dn)) {
            if (ldap_errno($this->link) === 66) throw new RuntimeException("Le conteneur n'est pas vide (cochez « supprimer le contenu »).");
            $this->fail('Suppression');
        }
        Audit::log('ad.delete', $dn, $recursive ? ['contenu' => 'supprimé aussi'] : []);
    }

    public function move(string $dn, string $newParent, ?string $newRdn = null): string
    {
        $rdn = $newRdn ?? preg_split('/(?<!\\\\),/', $dn, 2)[0];
        if (!@ldap_rename($this->link, $dn, $rdn, $newParent, true)) $this->fail('Déplacement / renommage');
        Audit::log('ad.move', $dn, ['vers' => $rdn . ',' . $newParent]);
        return $rdn . ',' . $newParent;
    }

    public function rename(string $dn, string $newName): string
    {
        $first = preg_split('/(?<!\\\\),/', $dn, 2)[0];
        $attr = substr($first, 0, strpos($first, '='));
        return $this->move($dn, self::parentDn($dn), $attr . '=' . self::escDn($newName));
    }

    /** Mot de passe aléatoire respectant la complexité AD (sans caractères ambigus) */
    public static function generatePassword(int $len = 14): string
    {
        $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!#$%*+-=?@_'];
        $all = implode('', $sets);
        $p = [];
        foreach ($sets as $set) $p[] = $set[random_int(0, strlen($set) - 1)];
        while (count($p) < $len) $p[] = $all[random_int(0, strlen($all) - 1)];
        for ($i = count($p) - 1; $i > 0; $i--) { $j = random_int(0, $i); [$p[$i], $p[$j]] = [$p[$j], $p[$i]]; }
        // Jamais de symbole en tête : un tableur prendrait « =… », « +… », « -… » ou « @… » pour une formule
        if (!ctype_alnum($p[0])) foreach ($p as $i => $c) if (ctype_alnum($c)) { [$p[0], $p[$i]] = [$p[$i], $p[0]]; break; }
        return implode('', $p);
    }

    public static function encodePwd(string $pwd): string
    {
        return mb_convert_encoding('"' . $pwd . '"', 'UTF-16LE', 'UTF-8');
    }

    public function setPassword(string $dn, string $pwd, bool $mustChange): void
    {
        if (!@ldap_mod_replace($this->link, $dn, ['unicodePwd' => [self::encodePwd($pwd)]])) {
            $this->fail('Mot de passe refusé (complexité/longueur/historique ?)');
        }
        Audit::pause();
        try { $this->replace($dn, ['pwdLastSet' => [$mustChange ? '0' : '-1']]); } finally { Audit::pause(false); }
        Audit::log('ad.password', $dn, ['doit le changer' => $mustChange ? 'oui' : 'non']);
    }

    public function setUacFlag(string $dn, int $flag, bool $on): void
    {
        $o = $this->read($dn, ['userAccountControl']);
        $uac = (int)($o['useraccountcontrol'][0] ?? 512);
        $new = $on ? ($uac | $flag) : ($uac & ~$flag);
        if ($new !== $uac) $this->replace($dn, ['userAccountControl' => [(string)$new]]);
    }

    public function unlock(string $dn): void { $this->replace($dn, ['lockoutTime' => ['0']]); }

    public function createUser(string $parent, array $d): string
    {
        $cn = $d['cn'];
        $dn = 'CN=' . self::escDn($cn) . ',' . $parent;
        $uac = self::UAC_NORMAL_ACCOUNT | ($d['disabled'] ? self::UAC_DISABLED : 0) | ($d['neverExpires'] ? self::UAC_DONT_EXPIRE_PWD : 0);
        $this->add($dn, [
            'objectClass'       => ['top', 'person', 'organizationalPerson', 'user'],
            'cn'                => $cn,
            'sAMAccountName'    => $d['sam'],
            'userPrincipalName' => $d['sam'] . '@' . $this->realm,
            'givenName'         => $d['givenName'] ?? '',
            'sn'                => $d['sn'] ?? '',
            'displayName'       => $cn,
            'description'       => $d['description'] ?? '',
            'mail'              => $d['mail'] ?? '',
            'unicodePwd'        => self::encodePwd($d['password']),
            'userAccountControl'=> (string)$uac,
        ]);
        if ($d['mustChange']) { Audit::pause(); try { $this->replace($dn, ['pwdLastSet' => ['0']]); } finally { Audit::pause(false); } }
        return $dn;
    }

    public function createComputer(string $parent, string $name, string $description = ''): string
    {
        $name = strtoupper($name);
        $dn = 'CN=' . self::escDn($name) . ',' . $parent;
        $this->add($dn, [
            'objectClass'        => ['top', 'person', 'organizationalPerson', 'user', 'computer'],
            'cn'                 => $name,
            'sAMAccountName'     => $name . '$',
            'userAccountControl' => (string)(self::UAC_WORKSTATION | self::UAC_PASSWD_NOTREQD),
            'description'        => $description,
        ]);
        return $dn;
    }

    public function createGroup(string $parent, string $name, string $sam, int $groupType, string $description = ''): string
    {
        $dn = 'CN=' . self::escDn($name) . ',' . $parent;
        $this->add($dn, [
            'objectClass'    => ['top', 'group'],
            'cn'             => $name,
            'sAMAccountName' => $sam,
            'groupType'      => (string)$groupType,
            'description'    => $description,
        ]);
        return $dn;
    }

    public function createOU(string $parent, string $name, string $description = ''): string
    {
        $dn = 'OU=' . self::escDn($name) . ',' . $parent;
        $this->add($dn, ['objectClass' => ['top', 'organizationalUnit'], 'ou' => $name, 'description' => $description]);
        return $dn;
    }
}
