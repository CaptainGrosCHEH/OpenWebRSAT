<?php
declare(strict_types=1);

/**
 * Import / export d'utilisateurs au format CSV (compatible Excel FR : séparateur « ; », UTF-8 avec BOM).
 */
class UserCsv
{
    /** Colonnes reconnues (en-têtes normalisés : minuscules, sans accents ni séparateurs) */
    const ALIASES = [
        'sam'             => ['identifiant', 'sam', 'samaccountname', 'login', 'username', 'utilisateur', 'compte', 'logon'],
        'givenName'       => ['prenom', 'givenname', 'firstname'],
        'sn'              => ['nom', 'sn', 'lastname', 'surname', 'nomdefamille'],
        'cn'              => ['nomcomplet', 'displayname', 'cn', 'fullname', 'nomaffiche'],
        'mail'            => ['email', 'mail', 'courriel', 'adressemail'],
        'ou'              => ['ou', 'uo', 'chemin', 'emplacement', 'path', 'conteneur'],
        'groups'          => ['groupes', 'groups', 'groupe', 'memberof'],
        'password'        => ['motdepasse', 'password', 'mdp', 'pwd'],
        'description'     => ['description'],
        'department'      => ['service', 'department', 'departement'],
        'title'           => ['fonction', 'title', 'poste'],
        'telephoneNumber' => ['telephone', 'tel', 'telephonenumber', 'phone'],
        'mobile'          => ['mobile', 'portable'],
        'company'         => ['societe', 'company', 'entreprise'],
        'enabled'         => ['actif', 'enabled', 'active', 'etat'],
    ];
    const EXTRA = ['mail', 'description', 'department', 'title', 'telephoneNumber', 'mobile', 'company'];
    const EXPORT_COLS = ['identifiant', 'prenom', 'nom', 'nom_complet', 'email', 'ou', 'groupes', 'actif',
                         'description', 'service', 'fonction', 'telephone', 'mobile', 'societe'];

    public function __construct(private AD $ad, private string $work) {}

    public static function norm(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = strtr($s, ['à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i',
                        'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ÿ' => 'y', 'œ' => 'oe', 'æ' => 'ae', 'ñ' => 'n']);
        return preg_replace('/[^a-z0-9]/', '', $s);
    }

    /** Ascii pour les identifiants : « Hélène D'Arcy » -> « heleneDarcy » */
    private static function ascii(string $s): string
    {
        $s = strtr(mb_strtolower(trim($s)), ['à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i',
                        'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ÿ' => 'y', 'œ' => 'oe', 'æ' => 'ae', 'ñ' => 'n']);
        return preg_replace('/[^a-z0-9-]/', '', $s);
    }

    // =======================================================================
    // Lecture du fichier
    // =======================================================================
    public static function parse(string $raw): array
    {
        if (str_starts_with($raw, "\xEF\xBB\xBF")) $raw = substr($raw, 3);
        elseif (str_starts_with($raw, "\xFF\xFE")) $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
        if (!mb_check_encoding($raw, 'UTF-8')) $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        $first = strtok($raw, "\r\n") ?: '';
        $counts = [';' => substr_count($first, ';'), ',' => substr_count($first, ','), "\t" => substr_count($first, "\t")];
        arsort($counts);
        $sep = (string)array_key_first($counts);

        $fh = fopen('php://temp', 'r+'); fwrite($fh, $raw); rewind($fh);
        $head = fgetcsv($fh, 0, $sep, '"', '');
        if (!$head) throw new RuntimeException('Fichier vide.');
        $map = []; $unknown = [];
        foreach ($head as $i => $h) {
            $n = self::norm((string)$h);
            $found = null;
            foreach (self::ALIASES as $key => $aliases) if (in_array($n, $aliases, true)) { $found = $key; break; }
            if ($found) $map[$i] = $found; elseif ($n !== '') $unknown[] = (string)$h;
        }
        if (!in_array('sam', $map, true) && !(in_array('givenName', $map, true) && in_array('sn', $map, true))) {
            throw new RuntimeException('Colonnes requises introuvables : il faut « identifiant », ou « prenom » et « nom ». En-têtes lus : ' . implode(', ', $head));
        }
        $rows = []; $line = 1;
        while (($r = fgetcsv($fh, 0, $sep, '"', '')) !== false) {
            $line++;
            if ($r === [null] || implode('', array_map('trim', array_map('strval', $r))) === '') continue;
            $row = ['_line' => $line];
            foreach ($map as $i => $key) {
                $v = trim((string)($r[$i] ?? ''));
                if (strlen($v) > 1 && $v[0] === "'" && strpbrk($v[1], "=+-@") !== false) $v = substr($v, 1);   // apostrophe ajoutée à l'export
                $row[$key] = $v;
            }
            $rows[] = $row;
            if (count($rows) > 5000) throw new RuntimeException('Fichier trop volumineux (5000 lignes maximum).');
        }
        fclose($fh);
        return ['rows' => $rows, 'columns' => array_values(array_unique($map)), 'unknown' => $unknown, 'sep' => $sep];
    }

    // =======================================================================
    // Préparation (aperçu)
    // =======================================================================
    public function plan(array $parsed, array $opt): array
    {
        $samCache = []; $ouCache = []; $grpCache = []; $seen = []; $cnSeen = [];
        $exists = function (string $sam) use (&$samCache): ?array {
            $k = strtolower($sam);
            if (!array_key_exists($k, $samCache)) $samCache[$k] = $this->ad->findBySam($sam);
            return $samCache[$k];
        };
        $plan = [];
        foreach ($parsed['rows'] as $r) {
            $p = ['line' => $r['_line'], 'msgs' => [], 'warn' => [], 'action' => 'create'];
            $given = $r['givenName'] ?? ''; $sn = $r['sn'] ?? '';
            $p['givenName'] = $given; $p['sn'] = $sn;
            $p['cn'] = ($r['cn'] ?? '') !== '' ? $r['cn'] : (trim("$given $sn") ?: ($r['sam'] ?? ''));
            foreach (self::EXTRA as $a) $p[$a] = $r[$a] ?? '';

            // Identifiant
            $sam = $r['sam'] ?? '';
            $generated = false;
            if ($sam === '') {
                $g = self::ascii($given); $n = self::ascii($sn);
                $sam = match ($opt['pattern']) {
                    'p.nom'      => ($g !== '' ? $g[0] . '.' : '') . $n,
                    'pnom'       => ($g !== '' ? $g[0] : '') . $n,
                    'nom.prenom' => trim("$n.$g", '.'),
                    'prenom'     => $g,
                    default      => trim("$g.$n", '.'),
                };
                $sam = substr($sam, 0, 20);
                $generated = true;
            }
            if ($sam === '' || !preg_match('/^[^"\/\\\\\[\]:;|=,+*?<>@ ]{1,20}$/', $sam)) {
                $p['action'] = 'error'; $p['msgs'][] = 'Identifiant invalide ou impossible à générer';
            } else {
                $base = $sam; $i = 2;
                while ($generated && (isset($seen[strtolower($sam)]) || ($opt['existing'] !== 'update' && $exists($sam)))) {
                    $sam = substr($base, 0, 20 - strlen((string)$i)) . $i++;
                }
                if (isset($seen[strtolower($sam)])) { $p['action'] = 'error'; $p['msgs'][] = 'Identifiant en double dans le fichier'; }
                $seen[strtolower($sam)] = true;
                if ($p['action'] !== 'error' && ($ex = $exists($sam))) {
                    if ($opt['existing'] === 'update') { $p['action'] = 'update'; $p['dn'] = $ex['dn']; }
                    else { $p['action'] = 'skip'; $p['msgs'][] = 'Existe déjà'; }
                }
                if ($generated && $base !== $sam) $p['warn'][] = "Identifiant « $base » déjà pris : « $sam » utilisé";
            }
            $p['sam'] = $sam;

            // Emplacement
            $ouIn = $r['ou'] ?? '';
            [$ouDn, $missing] = $ouIn === '' ? [$opt['defaultOu'], []] : $this->resolvePath($ouIn, $ouCache);
            $p['ouDn'] = $ouDn; $p['ouCreate'] = $missing;
            if ($ouDn === null) { $p['action'] = 'error'; $p['msgs'][] = "Emplacement invalide : « $ouIn »"; }
            elseif ($missing && !$opt['createOus'] && $p['action'] === 'create') { $p['action'] = 'error'; $p['msgs'][] = 'OU inexistante : ' . implode('/', $missing); }
            elseif ($missing && $p['action'] === 'create') $p['warn'][] = 'OU créée : ' . implode('/', $missing);

            // Nom (CN) unique dans l'OU de destination, comme l'exige AD
            if ($p['action'] === 'create' && $ouDn !== null) {
                $cnKey = fn($cn) => strtolower($cn . '|' . $ouDn);
                $taken = fn($cn) => isset($cnSeen[$cnKey($cn)]) || (!$missing && $this->ad->read('CN=' . AD::escDn($cn) . ',' . $ouDn, ['dn']));
                if ($taken($p['cn'])) {
                    $alt = $p['cn'] . ' (' . $p['sam'] . ')';
                    $p['warn'][] = "Nom « {$p['cn']} » déjà utilisé dans cette OU : « $alt »";
                    $p['cn'] = $alt;
                }
                $cnSeen[$cnKey($p['cn'])] = true;
            }

            // Groupes
            $p['groups'] = [];
            foreach (preg_split('/\s*[|;,]\s*/', $r['groups'] ?? '', -1, PREG_SPLIT_NO_EMPTY) as $gName) {
                $k = strtolower($gName);
                if (!array_key_exists($k, $grpCache)) {
                    $grpCache[$k] = $this->ad->findBySam($gName, '(objectClass=group)')
                        ?? ($this->ad->search($this->ad->baseDn, '(&(objectClass=group)(cn=' . ldap_escape($gName, '', LDAP_ESCAPE_FILTER) . '))', ['dn'], 'sub', 1)[0] ?? null);
                }
                if ($grpCache[$k]) $p['groups'][] = $grpCache[$k]['dn']; else $p['warn'][] = "Groupe introuvable : « $gName »";
            }

            // Mot de passe
            $p['password'] = '';
            if ($p['action'] === 'create') {
                $p['password'] = match ($opt['pwdMode']) {
                    'column' => $r['password'] ?? '',
                    'fixed'  => $opt['fixedPwd'],
                    default  => AD::generatePassword(),
                };
                if ($p['password'] === '') { $p['action'] = 'error'; $p['msgs'][] = 'Mot de passe manquant'; }
            } elseif ($p['action'] === 'update' && $opt['updatePwd'] && ($r['password'] ?? '') !== '') {
                $p['password'] = $r['password'];
            }

            $en = self::norm($r['enabled'] ?? '');
            $p['enabled'] = !in_array($en, ['non', 'no', 'false', '0', 'faux', 'desactive', 'inactif'], true);
            $plan[] = $p;
        }
        return $plan;
    }

    /** « Paris/Compta » ou DN -> [DN, niveaux manquants] */
    private function resolvePath(string $path, array &$cache): array
    {
        if (str_contains($path, '=')) {
            if (!str_ends_with(strtolower($path), strtolower($this->ad->baseDn))) return [null, []];
            return [$this->ad->read($path, ['dn']) ? $path : null, []];
        }
        $parts = preg_split('#\s*[/\\\\>]\s*#', trim($path, " /\\"), -1, PREG_SPLIT_NO_EMPTY);
        $dn = $this->ad->baseDn; $missing = [];
        foreach ($parts as $part) {
            if ($missing) { $missing[] = $part; $dn = 'OU=' . AD::escDn($part) . ',' . $dn; continue; }
            $ou = 'OU=' . AD::escDn($part) . ',' . $dn;
            $cn = 'CN=' . AD::escDn($part) . ',' . $dn;
            $key = strtolower($ou);
            if (!array_key_exists($key, $cache)) $cache[$key] = $this->ad->read($ou, ['dn']) ? $ou : ($this->ad->read($cn, ['dn']) ? $cn : null);
            if ($cache[$key]) { $dn = $cache[$key]; continue; }
            $missing[] = $part; $dn = $ou;
        }
        return [$dn, $missing];
    }

    // =======================================================================
    // Exécution
    // =======================================================================
    public function execute(array $plan, array $opt): array
    {
        $results = [];
        foreach ($plan as $p) {
            $res = ['line' => $p['line'], 'sam' => $p['sam'], 'cn' => $p['cn'], 'action' => $p['action'], 'ok' => false,
                    'password' => '', 'detail' => implode(' ; ', array_merge($p['msgs'], $p['warn']))];
            if (!in_array($p['action'], ['create', 'update'], true)) { $results[] = $res; continue; }
            try {
                if ($p['action'] === 'create') {
                    if ($p['ouCreate']) $this->createPath($p['ouDn'], count($p['ouCreate']));
                    $dn = $this->ad->createUser($p['ouDn'], [
                        'cn' => $p['cn'], 'sam' => $p['sam'], 'givenName' => $p['givenName'], 'sn' => $p['sn'],
                        'description' => $p['description'], 'mail' => $p['mail'], 'password' => $p['password'],
                        'mustChange' => $opt['mustChange'], 'disabled' => !$p['enabled'], 'neverExpires' => false,
                    ]);
                    $extra = array_filter(['department' => $p['department'], 'title' => $p['title'], 'telephoneNumber' => $p['telephoneNumber'],
                                           'mobile' => $p['mobile'], 'company' => $p['company']], fn($v) => $v !== '');
                    if ($extra) $this->ad->update($dn, $extra, []);
                    $res['password'] = $p['password'];
                } else {
                    $dn = $p['dn'];
                    $changes = array_filter(['givenName' => $p['givenName'], 'sn' => $p['sn'], 'displayName' => $p['cn']]
                        + array_combine(self::EXTRA, array_map(fn($a) => $p[$a], self::EXTRA)), fn($v) => $v !== '');
                    if ($changes) $this->ad->update($dn, $changes);
                    if ($p['password'] !== '') { $this->ad->setPassword($dn, $p['password'], $opt['mustChange']); $res['password'] = $p['password']; }
                }
                $gfail = [];
                foreach ($p['groups'] as $g) {
                    try { $this->ad->addValue($g, 'member', $dn); }
                    catch (Throwable $e) { if (!str_contains($e->getMessage(), 'xists')) $gfail[] = AD::rdnValue($g); }
                }
                $res['ok'] = true;
                if ($gfail) $res['detail'] = trim($res['detail'] . ' ; groupes non ajoutés : ' . implode(', ', $gfail), ' ;');
            } catch (Throwable $e) {
                $res['detail'] = trim($res['detail'] . ' ; ' . $e->getMessage(), ' ;');
            }
            $results[] = $res;
        }
        return $results;
    }

    /** Crée les $n derniers niveaux d'OU de $dn (du plus haut au plus bas) */
    private function createPath(string $dn, int $n): void
    {
        $levels = [];
        $d = $dn;
        for ($i = 0; $i < $n; $i++) { $levels[] = $d; $d = AD::parentDn($d); }
        foreach (array_reverse($levels) as $ou) {
            if ($this->ad->read($ou, ['dn'])) continue;
            $this->ad->createOU(AD::parentDn($ou), AD::rdnValue($ou));
        }
    }

    // =======================================================================
    // Export
    // =======================================================================
    public function export(string $base, bool $subtree, bool $withDisabled): string
    {
        $f = '(&(objectCategory=person)(objectClass=user)(!(objectClass=computer))' . ($withDisabled ? '' : '(!(userAccountControl:1.2.840.113556.1.4.803:=2))') . ')';
        $list = $this->ad->search($base, $f, ['dn', 'sAMAccountName', 'givenName', 'sn', 'displayName', 'cn', 'mail', 'memberOf',
            'userAccountControl', 'description', 'department', 'title', 'telephoneNumber', 'mobile', 'company'], $subtree ? 'sub' : 'one');
        usort($list, fn($a, $b) => strcasecmp($a['samaccountname'][0] ?? '', $b['samaccountname'][0] ?? ''));
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, self::EXPORT_COLS, ';', '"', '');
        foreach ($list as $u) {
            $v = fn($a) => $u[strtolower($a)][0] ?? '';
            fputcsv($fh, csv_safe([
                $v('sAMAccountName'), $v('givenName'), $v('sn'), $v('displayName') ?: $v('cn'), $v('mail'),
                $this->relPath(AD::parentDn($u['dn'])),
                implode('|', array_map(fn($g) => AD::rdnValue($g), $u['memberof'] ?? [])),
                ((int)$v('userAccountControl') & AD::UAC_DISABLED) ? 'non' : 'oui',
                $v('description'), $v('department'), $v('title'), $v('telephoneNumber'), $v('mobile'), $v('company'),
            ]), ';', '"', '');
        }
        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);
        return $csv;
    }

    public function relPath(string $dn): string
    {
        if (strcasecmp($dn, $this->ad->baseDn) === 0) return '';
        $rel = substr($dn, 0, -strlen($this->ad->baseDn) - 1);
        return implode('/', array_reverse(array_map(fn($p) => AD::rdnValue($p), preg_split('/(?<!\\\\),/', $rel))));
    }

    public static function template(): string
    {
        return "\xEF\xBB\xBF" . "prenom;nom;identifiant;email;ou;groupes;service;fonction;telephone;motdepasse\r\n"
             . "Marie;Curie;;marie.curie@exemple.fr;Paris/Recherche;Chercheurs|VPN-Utilisateurs;Recherche;Physicienne;01 23 45 67 89;\r\n"
             . "Jean;Dupont;jdupont;;Paris;Comptabilité;Finance;Comptable;;\r\n";
    }
}
