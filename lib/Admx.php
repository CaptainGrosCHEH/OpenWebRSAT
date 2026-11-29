<?php
declare(strict_types=1);

/**
 * Modèles d'administration (ADMX/ADML).
 *  - Récupère le magasin central \\dc\SYSVOL\<domaine>\Policies\PolicyDefinitions
 *  - Analyse les .admx et les .adml de la langue choisie, met l'index en cache
 *  - Calcule l'état d'une stratégie et la traduit en entrées Registry.pol (MS-GPREG)
 */
class Admx
{
    const DEL_DATA = " \0\0\0";            // donnée d'une entrée **del. / **delvals. (" " en UTF-16LE + nul)

    private string $cacheFile;

    public function __construct(private Samba $s, private string $realm, private string $lang = 'fr-FR')
    {
        $this->cacheFile = $s->workDir() . '/admx-index.ser';
    }

    public function storeDir(): string { return $this->realm . '/Policies/PolicyDefinitions'; }

    // =======================================================================
    // Cache / récupération
    // =======================================================================
    public function index(): ?array
    {
        if (!is_file($this->cacheFile)) return null;
        $d = @unserialize((string)file_get_contents($this->cacheFile), ['allowed_classes' => false]);
        return is_array($d) ? $d : null;
    }

    public function clearCache(): void { @unlink($this->cacheFile); }

    /** Langues (dossiers xx-XX) présentes dans le magasin central */
    public function availableLangs(): array
    {
        $ls = $this->s->smb('sysvol', $this->storeDir(), 'ls');
        $langs = [];
        foreach (explode("\n", $ls) as $l) {
            // ex. « fr-FR    D    0  … » ; attributs possibles : D, DA, DR, DH…
            if (preg_match('/^\s+([a-z]{2,3}-[a-z]{2,4})\s+D[A-Z]*\s/i', $l, $m)) $langs[] = $m[1];
        }
        sort($langs);
        return $langs;
    }

    /** Télécharge le magasin central, l'analyse et écrit le cache. Retourne l'index. */
    public function refresh(?string $want = null): array
    {
        @set_time_limit(600);
        @ini_set('memory_limit', '768M');
        $dir = $this->s->workDir() . '/admx-src';
        self::rrmdir($dir);
        mkdir($dir, 0700, true);

        $langs = $this->availableLangs();
        $pick = function (string $l) use ($langs): ?string {
            foreach ($langs as $x) if (strcasecmp($x, $l) === 0) return $x;
            return null;
        };
        $lang = ($want ? $pick($want) : null) ?? $pick($this->lang) ?? $pick('en-US') ?? ($langs[0] ?? '');

        $cmd = 'prompt OFF; lcd "' . $dir . '"; mget *.admx';
        if ($lang !== '') {
            mkdir("$dir/$lang", 0700);
            $cmd .= '; cd "' . $lang . '"; lcd "' . $dir . '/' . $lang . '"; mget *.adml';
        }
        $this->s->smb('sysvol', $this->storeDir(), $cmd);

        $idx = self::parseDir($dir, $lang);
        $idx['fetched'] = time();
        $idx['langs'] = $langs;
        file_put_contents($this->cacheFile, serialize($idx), LOCK_EX);
        self::rrmdir($dir);
        return $idx;
    }

    /** Charge les modèles fournis par Samba dans le magasin central. */
    public function loadSambaTemplates(): string
    {
        return $this->s->tool(['gpo', 'admxload'], true);
    }

    private static function rrmdir(string $d): void
    {
        if (!is_dir($d)) return;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        rmdir($d);
    }

    // =======================================================================
    // Analyse
    // =======================================================================
    private static function load(string $file): ?SimpleXMLElement
    {
        $raw = (string)file_get_contents($file);
        if (str_starts_with($raw, "\xFF\xFE")) $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
        elseif (str_starts_with($raw, "\xEF\xBB\xBF")) $raw = substr($raw, 3);
        // le XML déclare parfois encoding="utf-16" alors que le contenu a été converti
        $raw = preg_replace('/^<\?xml[^>]*\?>/', '<?xml version="1.0" encoding="utf-8"?>', ltrim($raw), 1);
        $prev = libxml_use_internal_errors(true);
        $x = simplexml_load_string($raw, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        return $x ?: null;
    }

    /** Enfants (quel que soit l'espace de noms par défaut) */
    private static function kids(?SimpleXMLElement $n, string $name = ''): array
    {
        if ($n === null) return [];
        $out = [];
        foreach ($n->children($n->getNamespaces()[''] ?? null) as $c) {
            if ($name === '' || $c->getName() === $name) $out[] = $c;
        }
        if (!$out && $name !== '') {         // repli sans espace de noms
            foreach ($n->children() as $c) if ($c->getName() === $name) $out[] = $c;
        }
        return $out;
    }
    private static function kid(?SimpleXMLElement $n, string $name): ?SimpleXMLElement { return self::kids($n, $name)[0] ?? null; }
    // attributes() sans espace de noms : après children($ns), $n['x'] chercherait l'attribut dans $ns
    private static function attr(?SimpleXMLElement $n, string $a, string $d = ''): string
    {
        if ($n === null) return $d;
        $at = $n->attributes();
        return isset($at[$a]) ? (string)$at[$a] : $d;
    }
    private static function hasAttr(?SimpleXMLElement $n, string $a): bool { return $n !== null && isset($n->attributes()[$a]); }
    private static function bool(?SimpleXMLElement $n, string $a): bool { return strtolower(self::attr($n, $a)) === 'true'; }

    public static function parseDir(string $dir, string $lang): array
    {
        $files = glob($dir . '/*.admx') ?: [];
        $idx = ['lang' => $lang, 'files' => count($files), 'cats' => [], 'pols' => [], 'supported' => [], 'errors' => []];
        $rawCats = []; $rawPols = [];

        foreach ($files as $f) {
            $base = basename($f, '.admx');
            $x = self::load($f);
            if (!$x) { $idx['errors'][] = basename($f) . ' : XML invalide'; continue; }

            // ADML associé (recherche insensible à la casse)
            $strings = []; $pres = [];
            $adml = null;
            foreach (glob("$dir/$lang/*.adml") ?: [] as $cand) if (strcasecmp(basename($cand, '.adml'), $base) === 0) { $adml = $cand; break; }
            if ($adml && ($y = self::load($adml))) {
                $res = self::kid($y, 'resources');
                foreach (self::kids(self::kid($res, 'stringTable'), 'string') as $s) $strings[self::attr($s, 'id')] = (string)$s;
                foreach (self::kids(self::kid($res, 'presentationTable'), 'presentation') as $p) $pres[self::attr($p, 'id')] = self::parsePresentation($p);
            }
            $str = function (string $ref) use ($strings): string {
                return preg_replace_callback('/\$\(string\.([^)]+)\)/', fn($m) => $strings[$m[1]] ?? $m[1], $ref);
            };

            // Espaces de noms
            $nsEl = self::kid($x, 'policyNamespaces');
            $target = self::attr(self::kid($nsEl, 'target'), 'namespace', $base);
            $prefixes = [self::attr(self::kid($nsEl, 'target'), 'prefix') => $target];
            foreach (self::kids($nsEl, 'using') as $u) $prefixes[self::attr($u, 'prefix')] = self::attr($u, 'namespace');
            $ref = function (string $r) use ($prefixes, $target): string {
                if ($r === '') return '';
                if (str_contains($r, ':')) { [$p, $n] = explode(':', $r, 2); return ($prefixes[$p] ?? $p) . ':' . $n; }
                return $target . ':' . $r;
            };

            foreach (self::kids(self::kid(self::kid($x, 'supportedOn'), 'definitions'), 'definition') as $d) {
                $idx['supported'][$target . ':' . self::attr($d, 'name')] = $str(self::attr($d, 'displayName'));
            }

            foreach (self::kids(self::kid($x, 'categories'), 'category') as $c) {
                $id = $target . ':' . self::attr($c, 'name');
                $rawCats[$id] = [
                    'name'   => $str(self::attr($c, 'displayName', self::attr($c, 'name'))),
                    'parent' => $ref(self::attr(self::kid($c, 'parentCategory'), 'ref')),
                ];
            }

            foreach (self::kids(self::kid($x, 'policies'), 'policy') as $p) {
                $id = $target . ':' . self::attr($p, 'name');
                $key = self::attr($p, 'key');
                $presRef = self::attr($p, 'presentation');
                $presId = preg_match('/\$\(presentation\.([^)]+)\)/', $presRef, $m) ? $m[1] : '';
                $pol = [
                    'id'        => $id,
                    'name'      => $str(self::attr($p, 'displayName', self::attr($p, 'name'))),
                    'explain'   => $str(self::attr($p, 'explainText')),
                    'class'     => self::attr($p, 'class', 'Both'),
                    'key'       => $key,
                    'valueName' => self::attr($p, 'valueName'),
                    'parent'    => $ref(self::attr(self::kid($p, 'parentCategory'), 'ref')),
                    'supported' => $ref(self::attr(self::kid($p, 'supportedOn'), 'ref')),
                    'enabledValue'  => self::vspec(self::kid($p, 'enabledValue')),
                    'disabledValue' => self::vspec(self::kid($p, 'disabledValue')),
                    'enabledList'   => self::vlist(self::kid($p, 'enabledList'), $key),
                    'disabledList'  => self::vlist(self::kid($p, 'disabledList'), $key),
                    'elements'  => [],
                    'presentation' => $presId !== '' ? ($pres[$presId] ?? []) : [],
                    'file'      => basename($f),
                ];
                foreach (self::kids(self::kid($p, 'elements')) as $el) {
                    $e = self::parseElement($el, $key, $str);
                    if ($e) $pol['elements'][$e['id']] = $e;
                }
                $rawPols[$id] = $pol;
            }
        }

        // Catégories : celles sans parent connu deviennent des racines
        foreach ($rawCats as $id => $c) {
            if ($c['parent'] !== '' && !isset($rawCats[$c['parent']])) $c['parent'] = '';
            $idx['cats'][$id] = $c;
        }
        foreach ($rawPols as $id => $p) {
            if ($p['parent'] === '' || !isset($idx['cats'][$p['parent']])) {
                $idx['cats']['_other'] ??= ['name' => 'Autres paramètres', 'parent' => ''];
                $p['parent'] = '_other';
            }
            $p['supportedText'] = $idx['supported'][$p['supported']] ?? '';
            $idx['pols'][$id] = $p;
        }
        uasort($idx['cats'], fn($a, $b) => strcasecmp($a['name'], $b['name']));
        uasort($idx['pols'], fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return $idx;
    }

    /** <decimal value=".."/> | <longDecimal/> | <string>..</string> | <delete/> */
    private static function vspec(?SimpleXMLElement $n): ?array
    {
        foreach (self::kids($n) as $c) {
            switch ($c->getName()) {
                case 'decimal':     return ['decimal', self::attr($c, 'value', '0')];
                case 'longDecimal': return ['longDecimal', self::attr($c, 'value', '0')];
                case 'string':      return ['string', (string)$c];
                case 'delete':      return ['delete'];
            }
        }
        return null;
    }

    private static function vlist(?SimpleXMLElement $n, string $defKey): array
    {
        if ($n === null) return [];
        $dk = self::attr($n, 'defaultKey') ?: $defKey;
        $out = [];
        foreach (self::kids($n, 'item') as $it) {
            $v = self::vspec(self::kid($it, 'value'));
            if ($v) $out[] = ['key' => self::attr($it, 'key') ?: $dk, 'name' => self::attr($it, 'valueName'), 'value' => $v];
        }
        return $out;
    }

    private static function parseElement(SimpleXMLElement $el, string $polKey, callable $str): ?array
    {
        $t = $el->getName();
        $e = ['id' => self::attr($el, 'id'), 'type' => $t, 'key' => self::attr($el, 'key') ?: $polKey,
              'name' => self::attr($el, 'valueName'), 'required' => self::bool($el, 'required')];
        switch ($t) {
            case 'boolean':
                $e['true']  = self::vspec(self::kid($el, 'trueValue'));
                $e['false'] = self::vspec(self::kid($el, 'falseValue'));
                $e['trueList']  = self::vlist(self::kid($el, 'trueList'), $e['key']);
                $e['falseList'] = self::vlist(self::kid($el, 'falseList'), $e['key']);
                break;
            case 'decimal':
            case 'longDecimal':
                $e['min'] = (int)self::attr($el, 'minValue', '0');
                $e['max'] = (int)self::attr($el, 'maxValue', $t === 'decimal' ? '9999' : '9999');
                $e['storeAsText'] = self::bool($el, 'storeAsText');
                break;
            case 'text':
                $e['maxLength'] = (int)self::attr($el, 'maxLength', '1023');
                $e['expandable'] = self::bool($el, 'expandable');
                break;
            case 'multiText':
                $e['maxLength'] = (int)self::attr($el, 'maxLength', '1023');
                break;
            case 'enum':
                $e['items'] = [];
                foreach (self::kids($el, 'item') as $it) {
                    $e['items'][] = ['label' => $str(self::attr($it, 'displayName')), 'value' => self::vspec(self::kid($it, 'value')),
                                     'valueList' => self::vlist(self::kid($it, 'valueList'), $e['key'])];
                }
                break;
            case 'list':
                $e['valuePrefix'] = self::hasAttr($el, 'valuePrefix') ? self::attr($el, 'valuePrefix') : null;   // absent ≠ vide
                $e['additive'] = self::bool($el, 'additive');
                $e['expandable'] = self::bool($el, 'expandable');
                $e['explicitValue'] = self::bool($el, 'explicitValue');
                break;
            default:
                return null;
        }
        return $e;
    }

    private static function parsePresentation(SimpleXMLElement $p): array
    {
        $out = [];
        foreach (self::kids($p) as $c) {
            $t = $c->getName();
            $label = trim((string)$c);
            if (($l = self::kid($c, 'label')) !== null) $label = trim((string)$l);
            $ctl = ['type' => $t, 'ref' => self::attr($c, 'refId'), 'label' => $label];
            switch ($t) {
                case 'checkBox':        $ctl['default'] = self::bool($c, 'defaultChecked'); break;
                case 'decimalTextBox':
                case 'longDecimalTextBox': $ctl['default'] = self::attr($c, 'defaultValue'); break;
                case 'dropdownList':    $ctl['default'] = self::attr($c, 'defaultItem'); break;
                case 'textBox':         $ctl['default'] = trim((string)self::kid($c, 'defaultValue')); break;
                case 'comboBox':
                    $ctl['default'] = trim((string)self::kid($c, 'default'));
                    $ctl['suggestions'] = array_map(fn($s) => trim((string)$s), self::kids($c, 'suggestion'));
                    break;
                case 'multiTextBox':
                case 'listBox':
                case 'text':
                    break;
                default:
                    continue 2;
            }
            $out[] = $ctl;
        }
        return $out;
    }

    // =======================================================================
    // Arbre / recherche
    // =======================================================================
    public static function appliesTo(array $p, string $scope): bool
    {
        return $p['class'] === 'Both' || ($scope === 'machine' ? $p['class'] === 'Machine' : $p['class'] === 'User');
    }

    /** Catégories contenant (directement ou non) des stratégies pour cette portée */
    public static function visibleCats(array $idx, string $scope): array
    {
        $vis = [];
        foreach ($idx['pols'] as $p) {
            if (!self::appliesTo($p, $scope)) continue;
            $c = $p['parent'];
            $guard = 0;
            while ($c !== '' && !isset($vis[$c]) && $guard++ < 50) { $vis[$c] = true; $c = $idx['cats'][$c]['parent'] ?? ''; }
        }
        return $vis;
    }

    public static function policiesIn(array $idx, string $cat, string $scope): array
    {
        return array_filter($idx['pols'], fn($p) => $p['parent'] === $cat && self::appliesTo($p, $scope));
    }

    public static function catPath(array $idx, string $cat): array
    {
        $path = []; $guard = 0;
        while ($cat !== '' && isset($idx['cats'][$cat]) && $guard++ < 50) {
            array_unshift($path, ['id' => $cat, 'name' => $idx['cats'][$cat]['name']]);
            $cat = $idx['cats'][$cat]['parent'];
        }
        return $path;
    }

    // =======================================================================
    // Recherche
    // =======================================================================
    const ACCENTS = ['à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'í' => 'i',
                     'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u', 'ç' => 'c', 'ÿ' => 'y', 'ñ' => 'n',
                     'œ' => 'oe', 'æ' => 'ae', '’' => "'", '«' => '"', '»' => '"', "\u{a0}" => ' ', "\u{202f}" => ' '];

    public static function fold(string $s): string { return strtr(mb_strtolower($s), self::ACCENTS); }

    /** Expression régulière insensible aux accents pour surligner un mot */
    private static function accentPattern(string $word): string
    {
        $map = ['a' => '[aàâäá]', 'e' => '[eéèêë]', 'i' => '[iîïí]', 'o' => '[oôöó]', 'u' => '[uùûüú]', 'c' => '[cç]', 'y' => '[yÿ]', 'n' => '[nñ]'];
        $out = '';
        foreach (mb_str_split($word) as $ch) $out .= $map[$ch] ?? preg_quote($ch, '/');
        return $out;
    }

    /** Texte échappé avec les mots recherchés entourés de <mark> */
    public static function highlight(string $text, array $words): string
    {
        if (!$words) return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        usort($words, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $re = '/(' . implode('|', array_map([self::class, 'accentPattern'], $words)) . ')/iu';
        $parts = preg_split($re, $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $h = '';
        foreach ($parts as $i => $p) $h .= $i % 2 ? '<mark>' . htmlspecialchars($p, ENT_QUOTES, 'UTF-8') . '</mark>' : htmlspecialchars($p, ENT_QUOTES, 'UTF-8');
        return $h;
    }

    /** Extrait de l'aide autour de la première occurrence */
    public static function snippet(string $text, array $words, int $len = 220): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        if ($text === '') return '';
        $folded = self::fold($text);
        $pos = null;
        foreach ($words as $w) { $p = mb_strpos($folded, $w); if ($p !== false && ($pos === null || $p < $pos)) $pos = $p; }
        if ($pos === null) return self::highlight(mb_strimwidth($text, 0, $len, '…'), $words);
        $start = max(0, $pos - 70);
        $cut = mb_substr($text, $start, $len);
        return ($start > 0 ? '…' : '') . self::highlight($cut, $words) . ($start + $len < mb_strlen($text) ? '…' : '');
    }

    /** Mots significatifs d'une requête (normalisés) */
    public static function words(string $q): array
    {
        $q = self::fold(trim($q));
        $w = preg_split('/[\s,;]+/u', $q, -1, PREG_SPLIT_NO_EMPTY);
        $stop = ['de', 'du', 'des', 'la', 'le', 'les', 'un', 'une', 'et', 'ou', 'a', 'l', 'd', 'en', 'pour', 'the', 'of', 'to'];
        $w = array_values(array_unique(array_filter($w, fn($x) => !in_array($x, $stop, true) && mb_strlen($x) >= 2 || str_contains($x, '\\'))));
        return $w ?: (mb_strlen($q) ? [$q] : []);
    }

    /** Toutes les clés / valeurs de registre d'une stratégie (pour la recherche) */
    private static function regText(array $p): string
    {
        $t = [$p['key'], $p['valueName']];
        foreach ($p['elements'] as $e) { $t[] = $e['key']; $t[] = $e['name']; }
        foreach (array_merge($p['enabledList'], $p['disabledList']) as $it) { $t[] = $it['key']; $t[] = $it['name']; }
        return self::fold(implode(' ', array_unique(array_filter($t))));
    }

    /**
     * Recherche classée.
     * @param string $scope machine | user | both
     * @return list<array{id:string,score:int,matchReg:bool}>
     */
    public static function search(array $idx, string $q, string $scope = 'both', ?array $onlyIds = null, string $underCat = '', int $limit = 300): array
    {
        $words = self::words($q);
        if (!$words) return [];
        $phrase = self::fold(trim($q));
        $catPathCache = [];
        $catText = function (string $cat) use ($idx, &$catPathCache): string {
            return $catPathCache[$cat] ??= self::fold(implode(' ', array_column(self::catPath($idx, $cat), 'name')));
        };
        $inCat = function (string $cat) use ($idx, $underCat): bool {
            if ($underCat === '') return true;
            return in_array($underCat, array_column(self::catPath($idx, $cat), 'id'), true);
        };
        $out = [];
        foreach ($idx['pols'] as $id => $p) {
            if ($scope !== 'both' && !self::appliesTo($p, $scope)) continue;
            if ($onlyIds !== null && !isset($onlyIds[$id])) continue;
            if ($underCat !== '' && !$inCat($p['parent'])) continue;
            $name = self::fold($p['name']);
            $reg = self::regText($p);
            $cat = $catText($p['parent']);
            $exp = self::fold($p['explain']);
            $score = 0; $matchReg = false;
            foreach ($words as $w) {
                $s = 0;
                if (($pos = mb_strpos($name, $w)) !== false) {
                    $s += 20;
                    if ($pos === 0 || preg_match('/[\s(\-«"\'’]/u', mb_substr($name, $pos - 1, 1))) $s += 10;   // début de mot
                }
                if (str_contains($reg, $w)) { $s += 14; $matchReg = true; }
                if (str_contains($cat, $w)) $s += 6;
                if (str_contains($exp, $w)) $s += 3 + min(3, substr_count($exp, $w) - 1);
                if ($s === 0) continue 2;                                   // tous les mots doivent correspondre
                $score += $s;
            }
            if (count($words) > 1 && str_contains($name, $phrase)) $score += 40;   // expression exacte dans le nom
            if ($name === $phrase) $score += 60;
            $score -= intdiv(mb_strlen($name), 40);                        // à pertinence égale, les noms courts d'abord
            $out[] = ['id' => $id, 'score' => $score, 'matchReg' => $matchReg];
        }
        usort($out, fn($a, $b) => $b['score'] <=> $a['score'] ?: strcmp($idx['pols'][$a['id']]['name'], $idx['pols'][$b['id']]['name']));
        return array_slice($out, 0, $limit);
    }

    // =======================================================================
    // Moteur Registry.pol
    // =======================================================================
    private static function u16(string $s): string { return mb_convert_encoding($s, 'UTF-16LE', 'UTF-8'); }

    private static function find(array $entries, string $key, string $name): ?array
    {
        foreach ($entries as $e) if (strcasecmp($e['key'], $key) === 0 && strcasecmp($e['name'], $name) === 0) return $e;
        return null;
    }

    private static function delEntry(string $key, string $name): array
    {
        return ['key' => $key, 'name' => '**del.' . $name, 'type' => RegPol::REG_SZ, 'raw' => self::DEL_DATA];
    }

    /** Convertit une spécification de valeur ADMX en entrée Registry.pol */
    private static function entry(string $key, string $name, array $spec, bool $asText = false): array
    {
        return match ($spec[0]) {
            'delete'      => self::delEntry($key, $name),
            'decimal'     => $asText
                ? ['key' => $key, 'name' => $name, 'type' => RegPol::REG_SZ, 'raw' => self::u16((string)$spec[1]) . "\0\0"]
                : ['key' => $key, 'name' => $name, 'type' => RegPol::REG_DWORD, 'raw' => pack('V', (int)$spec[1] & 0xFFFFFFFF)],
            'longDecimal' => ['key' => $key, 'name' => $name, 'type' => RegPol::REG_QWORD, 'raw' => pack('P', (int)$spec[1])],
            'string'      => ['key' => $key, 'name' => $name, 'type' => RegPol::REG_SZ, 'raw' => self::u16((string)$spec[1]) . "\0\0"],
        };
    }

    /** L'entrée existante correspond-elle à la spécification ? */
    private static function matches(array $entries, string $key, string $name, array $spec): bool
    {
        if ($spec[0] === 'delete') return self::find($entries, $key, '**del.' . $name) !== null;
        $e = self::find($entries, $key, $name);
        if (!$e) return false;
        return match ($spec[0]) {
            'decimal'     => in_array($e['type'], [RegPol::REG_DWORD, RegPol::REG_SZ], true) && RegPol::display($e) === (string)(int)$spec[1],
            'longDecimal' => RegPol::display($e) === (string)(int)$spec[1],
            'string'      => RegPol::display($e) === (string)$spec[1],
        };
    }

    private static function listMatches(array $entries, array $list): bool
    {
        if (!$list) return false;
        foreach ($list as $it) if (!self::matches($entries, $it['key'], $it['name'], $it['value'])) return false;
        return true;
    }

    /** Couples (clé, valeur) et clés de liste écrits par une stratégie */
    private static function footprint(array $p): array
    {
        $pairs = []; $listKeys = [];
        if ($p['valueName'] !== '') $pairs[] = [$p['key'], $p['valueName']];
        foreach (array_merge($p['enabledList'], $p['disabledList']) as $it) $pairs[] = [$it['key'], $it['name']];
        foreach ($p['elements'] as $e) {
            if ($e['type'] === 'list') { $listKeys[] = strtolower($e['key']); continue; }
            if ($e['name'] !== '') $pairs[] = [$e['key'], $e['name']];
            foreach (array_merge($e['trueList'] ?? [], $e['falseList'] ?? []) as $it) $pairs[] = [$it['key'], $it['name']];
            foreach ($e['items'] ?? [] as $item) foreach ($item['valueList'] as $it) $pairs[] = [$it['key'], $it['name']];
        }
        return [$pairs, $listKeys];
    }

    /** Clés de registre touchées (pour le pré-filtrage du résumé) */
    public static function keysOf(array $p): array
    {
        [$pairs, $listKeys] = self::footprint($p);
        return array_values(array_unique(array_merge(array_map(fn($x) => strtolower($x[0]), $pairs), $listKeys)));
    }

    public static function removePolicy(array $entries, array $p): array
    {
        [$pairs, $listKeys] = self::footprint($p);
        $set = [];
        foreach ($pairs as [$k, $n]) { $set[strtolower("$k\0$n")] = true; $set[strtolower("$k\0**del.$n")] = true; }
        return array_values(array_filter($entries, function ($e) use ($set, $listKeys) {
            if (in_array(strtolower($e['key']), $listKeys, true)) return false;
            return !isset($set[strtolower($e['key'] . "\0" . $e['name'])]);
        }));
    }

    /** @return 'enabled'|'disabled'|'notconfigured' */
    public static function state(array $entries, array $p): string
    {
        if ($p['valueName'] !== '') {
            $en = $p['enabledValue'] ?? ['decimal', '1'];
            $dis = $p['disabledValue'] ?? ['delete'];
            if (self::matches($entries, $p['key'], $p['valueName'], $en)) return 'enabled';
            if (self::matches($entries, $p['key'], $p['valueName'], $dis)) return 'disabled';
            if (self::find($entries, $p['key'], $p['valueName'])) return 'enabled';      // valeur personnalisée
        }
        if (self::listMatches($entries, $p['enabledList'])) return 'enabled';
        if (self::listMatches($entries, $p['disabledList'])) return 'disabled';

        $anyDel = false;
        foreach ($p['elements'] as $e) {
            if ($e['type'] === 'list') {
                foreach ($entries as $x) if (strcasecmp($x['key'], $e['key']) === 0) {
                    if ($x['name'] === '**delvals.') { $anyDel = true; continue; }
                    return 'enabled';
                }
                continue;
            }
            if ($e['name'] === '') continue;
            if (self::find($entries, $e['key'], $e['name'])) return 'enabled';
            if (self::find($entries, $e['key'], '**del.' . $e['name'])) $anyDel = true;
        }
        if ($anyDel && $p['valueName'] === '' && !$p['enabledList']) return 'disabled';
        return 'notconfigured';
    }

    /** Valeurs actuelles des éléments (pour pré-remplir le formulaire) */
    public static function elementValues(array $entries, array $p): array
    {
        $vals = [];
        foreach ($p['elements'] as $id => $e) {
            switch ($e['type']) {
                case 'boolean':
                    if ($e['name'] !== '') {
                        $f = self::find($entries, $e['key'], $e['name']);
                        if ($f) $vals[$id] = self::matches($entries, $e['key'], $e['name'], $e['true'] ?? ['decimal', '1']);
                    } elseif ($e['trueList']) {
                        if (self::listMatches($entries, $e['trueList'])) $vals[$id] = true;
                        elseif (self::listMatches($entries, $e['falseList'])) $vals[$id] = false;
                    }
                    break;
                case 'decimal': case 'longDecimal': case 'text':
                    if ($f = self::find($entries, $e['key'], $e['name'])) $vals[$id] = RegPol::display($f);
                    break;
                case 'multiText':
                    if ($f = self::find($entries, $e['key'], $e['name'])) $vals[$id] = str_replace(' | ', "\n", RegPol::display($f));
                    break;
                case 'enum':
                    foreach ($e['items'] as $i => $it) {
                        if ($it['value'] && self::matches($entries, $e['key'], $e['name'], $it['value'])) { $vals[$id] = $i; break; }
                    }
                    break;
                case 'list':
                    $lines = [];
                    foreach ($entries as $x) {
                        if (strcasecmp($x['key'], $e['key']) !== 0 || str_starts_with($x['name'], '**')) continue;
                        $lines[] = $e['explicitValue'] ? $x['name'] . '=' . RegPol::display($x) : RegPol::display($x);
                    }
                    if ($lines) $vals[$id] = implode("\n", $lines);
                    break;
            }
        }
        return $vals;
    }

    /**
     * Applique un état à une stratégie.
     * $input : valeurs du formulaire indexées par id d'élément.
     */
    public static function apply(array $entries, array $p, string $state, array $input = []): array
    {
        $entries = self::removePolicy($entries, $p);
        if ($state === 'notconfigured') return $entries;
        $add = [];

        if ($state === 'disabled') {
            if ($p['valueName'] !== '') $add[] = self::entry($p['key'], $p['valueName'], $p['disabledValue'] ?? ['delete']);
            foreach ($p['disabledList'] as $it) $add[] = self::entry($it['key'], $it['name'], $it['value']);
            foreach ($p['elements'] as $e) {
                if ($e['type'] === 'list') $add[] = ['key' => $e['key'], 'name' => '**delvals.', 'type' => RegPol::REG_SZ, 'raw' => self::DEL_DATA];
                elseif ($e['name'] !== '') $add[] = self::delEntry($e['key'], $e['name']);
            }
        } else {
            if ($p['valueName'] !== '') $add[] = self::entry($p['key'], $p['valueName'], $p['enabledValue'] ?? ['decimal', '1']);
            foreach ($p['enabledList'] as $it) $add[] = self::entry($it['key'], $it['name'], $it['value']);
            $labels = [];
            foreach ($p['presentation'] as $c) if ($c['ref'] !== '') $labels[$c['ref']] = rtrim($c['label'], ' :');
            foreach ($p['elements'] as $id => $e) {
                $v = $input[$id] ?? null;
                foreach (self::elementEntries($e, $v, $labels[$id] ?? $id) as $x) $add[] = $x;
            }
        }
        foreach ($add as $x) $entries = RegPol::upsert($entries, $x['key'], $x['name'], $x['type'], $x['raw']);
        return $entries;
    }

    private static function elementEntries(array $e, $v, string $label): array
    {
        $out = [];
        switch ($e['type']) {
            case 'boolean':
                $on = (bool)$v;
                if ($e['name'] !== '') $out[] = self::entry($e['key'], $e['name'], $on ? ($e['true'] ?? ['decimal', '1']) : ($e['false'] ?? ['decimal', '0']));
                foreach ($on ? $e['trueList'] : $e['falseList'] as $it) $out[] = self::entry($it['key'], $it['name'], $it['value']);
                break;
            case 'decimal':
            case 'longDecimal':
                $v = trim((string)$v);
                if ($v === '') { if ($e['required']) throw new RuntimeException("« $label » : valeur requise."); break; }
                if (!preg_match('/^\d+$/', $v)) throw new RuntimeException("« $label » : nombre entier attendu.");
                if ((int)$v < $e['min'] || (int)$v > $e['max']) throw new RuntimeException("« $label » : valeur entre {$e['min']} et {$e['max']}.");
                $out[] = self::entry($e['key'], $e['name'], [$e['type'], $v], $e['storeAsText']);
                break;
            case 'text':
                $v = (string)$v;
                if ($v === '' && $e['required']) throw new RuntimeException("« $label » : texte requis.");
                if (mb_strlen($v) > $e['maxLength']) throw new RuntimeException("« $label » : {$e['maxLength']} caractères maximum.");
                $out[] = ['key' => $e['key'], 'name' => $e['name'], 'type' => $e['expandable'] ? RegPol::REG_EXPAND_SZ : RegPol::REG_SZ,
                          'raw' => self::u16($v) . "\0\0"];
                break;
            case 'multiText':
                $lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string)$v)), fn($x) => $x !== ''));
                if (!$lines && $e['required']) throw new RuntimeException("« $label » : au moins une ligne requise.");
                $raw = ''; foreach ($lines as $l) $raw .= self::u16($l) . "\0\0";
                $out[] = ['key' => $e['key'], 'name' => $e['name'], 'type' => RegPol::REG_MULTI_SZ, 'raw' => $raw . "\0\0"];
                break;
            case 'enum':
                if ($v === null || $v === '') { if ($e['required']) throw new RuntimeException("« $label » : choix requis."); break; }
                $it = $e['items'][(int)$v] ?? null;
                if (!$it) throw new RuntimeException("« $label » : choix invalide.");
                if ($it['value'] && $e['name'] !== '') $out[] = self::entry($e['key'], $e['name'], $it['value']);
                foreach ($it['valueList'] as $x) $out[] = self::entry($x['key'], $x['name'], $x['value']);
                break;
            case 'list':
                $lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string)$v)), fn($x) => $x !== ''));
                if (!$lines && $e['required']) throw new RuntimeException("« $label » : au moins une entrée requise.");
                if (!$e['additive']) $out[] = ['key' => $e['key'], 'name' => '**delvals.', 'type' => RegPol::REG_SZ, 'raw' => self::DEL_DATA];
                $type = $e['expandable'] ? RegPol::REG_EXPAND_SZ : RegPol::REG_SZ;
                foreach ($lines as $i => $l) {
                    if ($e['explicitValue']) {
                        if (!str_contains($l, '=')) throw new RuntimeException("« $label » : format « nom=valeur » attendu (ligne " . ($i + 1) . ').');
                        [$n, $val] = array_map('trim', explode('=', $l, 2));
                    } elseif ($e['valuePrefix'] !== null) {
                        $n = $e['valuePrefix'] . ($i + 1); $val = $l;
                    } else {
                        $n = $l; $val = $l;
                    }
                    $out[] = ['key' => $e['key'], 'name' => $n, 'type' => $type, 'raw' => self::u16($val) . "\0\0"];
                }
                break;
        }
        return $out;
    }

    /** Stratégies configurées dans un Registry.pol (résumé) */
    public static function configured(array $idx, array $entries, string $scope): array
    {
        if (!$entries) return [];
        $keys = [];
        foreach ($entries as $e) $keys[strtolower($e['key'])] = true;
        $out = [];
        foreach ($idx['pols'] as $id => $p) {
            if (!self::appliesTo($p, $scope)) continue;
            $hit = false;
            foreach (self::keysOf($p) as $k) if (isset($keys[$k])) { $hit = true; break; }
            if (!$hit) continue;
            $st = self::state($entries, $p);
            if ($st !== 'notconfigured') $out[$id] = $st;
        }
        return $out;
    }

    /** Entrées du Registry.pol qui ne correspondent à aucune stratégie connue */
    public static function unmatched(array $idx, array $entries, array $configuredIds): array
    {
        foreach ($configuredIds as $id) $entries = self::removePolicy($entries, $idx['pols'][$id]);
        return $entries;
    }
}
