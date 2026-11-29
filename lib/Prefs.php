<?php
declare(strict_types=1);

/** Outils communs aux fichiers XML de préférences */
abstract class PrefXml
{
    protected static function load(?string $xml): ?DOMDocument
    {
        if ($xml === null || trim($xml) === '') return null;
        if (str_starts_with($xml, "\xEF\xBB\xBF")) $xml = substr($xml, 3);
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors(); libxml_use_internal_errors($prev);
        if (!$ok) throw new RuntimeException('Fichier de préférences illisible.');
        return $doc;
    }
    protected static function e($v): string { return htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8'); }
    protected static function filtersXml(array $filters): string
    {
        if (!$filters) return '';
        $x = '<Filters>';
        foreach ($filters as $f) {
            $x .= '<FilterGroup bool="' . ($f['bool'] === 'OR' ? 'OR' : 'AND') . '" not="' . ($f['not'] ? '1' : '0') . '" name="' . self::e($f['name'])
                . '" sid="' . self::e($f['sid']) . '" userContext="1" primaryGroup="0" localGroup="0"/>';
        }
        return $x . '</Filters>';
    }
    protected static function filtersOf(DOMElement $el, bool &$advanced): array
    {
        $out = [];
        $fs = $el->getElementsByTagName('Filters')->item(0);
        if ($fs) foreach ($fs->childNodes as $f) {
            if (!$f instanceof DOMElement) continue;
            if ($f->tagName === 'FilterGroup') $out[] = ['name' => $f->getAttribute('name'), 'sid' => $f->getAttribute('sid'), 'not' => $f->getAttribute('not') === '1', 'bool' => $f->getAttribute('bool') ?: 'AND'];
            else $advanced = true;
        }
        return $out;
    }
}

/**
 * Préférences > Utilisateurs et groupes locaux (Machine\Preferences\Groups\Groups.xml)
 * Utilisé ici pour gérer les membres des groupes locaux intégrés des postes.
 */
class LocalGroups extends PrefXml
{
    const CLSID_GROUPS = '{3125E937-EB16-4b4c-9934-544FC6D24D26}';
    const CLSID_GROUP  = '{6D4A79E4-529C-4481-ABD0-F5BD7EA93BA7}';
    const CSE  = '{17D89FEC-5C44-4972-B12D-241CAEF74509}';
    const TOOL = '{79F92669-4224-476c-9C5C-6EFB4D87DF4A}';
    const BUILTIN = [
        'S-1-5-32-544' => ['Administrators (built-in)', 'Administrateurs'],
        'S-1-5-32-555' => ['Remote Desktop Users (built-in)', 'Utilisateurs du Bureau à distance'],
        'S-1-5-32-545' => ['Users (built-in)', 'Utilisateurs'],
        'S-1-5-32-562' => ['Distributed COM Users (built-in)', 'Utilisateurs du modèle COM distribué'],
        'S-1-5-32-578' => ['Hyper-V Administrators (built-in)', 'Administrateurs Hyper-V'],
    ];

    /** @return array<string,array{uid:string,sid:string,deleteAll:bool,members:list<array{name:string,sid:string,action:string}>,raw:?string}> indexé par SID du groupe local */
    public static function parse(?string $xml): array
    {
        $doc = self::load($xml);
        if (!$doc) return [];
        $out = [];
        foreach ($doc->getElementsByTagName('Group') as $g) {
            $pr = $g->getElementsByTagName('Properties')->item(0);
            if (!$pr) continue;
            $sid = strtoupper($pr->getAttribute('groupSid'));
            if (!isset(self::BUILTIN[$sid])) { $out['raw:' . $g->getAttribute('uid')] = ['raw' => $doc->saveXML($g)]; continue; }
            $members = [];
            foreach ($pr->getElementsByTagName('Member') as $m) {
                $members[] = ['name' => $m->getAttribute('name'), 'sid' => $m->getAttribute('sid'), 'action' => strtoupper($m->getAttribute('action')) === 'REMOVE' ? 'REMOVE' : 'ADD'];
            }
            $out[$sid] = ['uid' => $g->getAttribute('uid'), 'sid' => $sid, 'members' => $members,
                          'deleteAll' => $pr->getAttribute('deleteAllUsers') === '1' || $pr->getAttribute('deleteAllGroups') === '1', 'raw' => null];
        }
        return $out;
    }

    public static function build(array $groups): string
    {
        $x = '<?xml version="1.0" encoding="utf-8"?>' . "\r\n" . '<Groups clsid="' . self::CLSID_GROUPS . '">';
        foreach ($groups as $g) {
            if (!empty($g['raw'])) { $x .= $g['raw']; continue; }
            if (!$g['members'] && !$g['deleteAll']) continue;
            [$name] = self::BUILTIN[$g['sid']];
            $x .= '<Group clsid="' . self::CLSID_GROUP . '" name="' . self::e($name) . '" image="2" changed="' . date('Y-m-d H:i:s') . '" uid="' . self::e($g['uid']) . '">'
                . '<Properties action="U" newName="" description="" deleteAllUsers="' . ($g['deleteAll'] ? '1' : '0') . '" deleteAllGroups="' . ($g['deleteAll'] ? '1' : '0')
                . '" removeAccounts="0" groupSid="' . self::e($g['sid']) . '" groupName="' . self::e($name) . '"><Members>';
            foreach ($g['members'] as $m) $x .= '<Member name="' . self::e($m['name']) . '" action="' . $m['action'] . '" sid="' . self::e($m['sid']) . '"/>';
            $x .= '</Members></Properties></Group>';
        }
        return $x . '</Groups>' . "\r\n";
    }
}

/** Préférences > Imprimantes (User\Preferences\Printers\Printers.xml), imprimantes partagées */
class Printers extends PrefXml
{
    const CLSID_PRINTERS = '{1F577D12-3D1B-471e-A1B7-060317597B9C}';
    const CLSID_SHARED   = '{9A5E9697-9095-436d-A0EE-4D128FDFBCE5}';
    const CSE  = '{BC75B1ED-5833-4858-9BB8-CBF0B166DF9D}';
    const TOOL = '{A8C42CEA-CDB8-4388-97F4-5831F933DA84}';

    public static function parse(?string $xml): array
    {
        $doc = self::load($xml);
        if (!$doc) return [];
        $out = [];
        foreach ($doc->documentElement->childNodes as $p) {
            if (!$p instanceof DOMElement) continue;
            if ($p->tagName !== 'SharedPrinter') { $out[] = ['raw' => $doc->saveXML($p), 'other' => $p->tagName, 'uid' => $p->getAttribute('uid'), 'name' => $p->getAttribute('name')]; continue; }
            $pr = $p->getElementsByTagName('Properties')->item(0);
            $adv = false;
            $out[] = ['uid' => $p->getAttribute('uid'), 'name' => $p->getAttribute('name'), 'action' => $pr?->getAttribute('action') ?: 'U',
                      'path' => $pr?->getAttribute('path') ?? '', 'default' => $pr?->getAttribute('default') === '1', 'location' => $pr?->getAttribute('location') ?? '',
                      'filters' => self::filtersOf($p, $adv), 'advanced' => $adv, 'disabled' => $p->getAttribute('disabled') === '1', 'raw' => $doc->saveXML($p)];
        }
        return $out;
    }

    public static function build(array $items): string
    {
        $x = '<?xml version="1.0" encoding="utf-8"?>' . "\r\n" . '<Printers clsid="' . self::CLSID_PRINTERS . '">';
        foreach ($items as $it) {
            if (!empty($it['raw']) && empty($it['dirty'])) { $x .= $it['raw']; continue; }
            $name = basename(str_replace('\\', '/', $it['path'])) ?: 'Imprimante';
            $x .= '<SharedPrinter clsid="' . self::CLSID_SHARED . '" name="' . self::e($name) . '" status="' . self::e($name) . '" image="' . Drives::IMAGE[$it['action']] . '"'
                . ' changed="' . date('Y-m-d H:i:s') . '" uid="' . self::e($it['uid']) . '" bypassErrors="1"' . (!empty($it['disabled']) ? ' disabled="1"' : '') . '>'
                . '<Properties action="' . $it['action'] . '" comment="" path="' . self::e($it['path']) . '" location="' . self::e($it['location'] ?? '') . '"'
                . ' default="' . ($it['default'] ? '1' : '0') . '" skipLocal="0" deleteAll="0" persistent="0" deleteMaps="0" port=""/>'
                . self::filtersXml($it['filters']) . '</SharedPrinter>';
        }
        return $x . '</Printers>' . "\r\n";
    }
}

/** Scripts (scripts.ini / psscripts.ini, en UTF-16LE) */
class GpoScripts
{
    const CSE = '{42B5FAAE-6536-11D2-AE5A-0000F87571E3}';
    const TOOL_USER = '{40B66650-4972-11D1-A7CA-0000F87571E3}';
    const TOOL_MACHINE = '{40B6664F-4972-11D1-A7CA-0000F87571E3}';
    const TYPES = ['user' => ['Logon' => 'Ouverture de session', 'Logoff' => 'Fermeture de session'],
                   'machine' => ['Startup' => 'Démarrage', 'Shutdown' => 'Arrêt']];

    /** @return array<string, list<array{cmd:string,params:string}>> */
    public static function parseIni(?string $raw): array
    {
        if ($raw === null || $raw === '') return [];
        if (str_starts_with($raw, "\xFF\xFE")) $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
        elseif (str_contains(substr($raw, 0, 20), "\0")) $raw = mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE');
        $sec = ''; $out = [];
        foreach (preg_split('/\R/', $raw) as $l) {
            $l = trim($l);
            if (preg_match('/^\[(.+)\]$/', $l, $m)) { $sec = $m[1]; continue; }
            if ($sec === '' || !preg_match('/^(\d+)(CmdLine|Parameters)=(.*)$/i', $l, $m)) continue;
            $out[$sec][(int)$m[1]][strtolower($m[2]) === 'cmdline' ? 'cmd' : 'params'] = $m[3];
        }
        foreach ($out as $k => $list) { ksort($list); $out[$k] = array_values(array_map(fn($x) => $x + ['cmd' => '', 'params' => ''], $list)); }
        return $out;
    }

    public static function buildIni(array $sections): string
    {
        $t = '';
        foreach ($sections as $sec => $list) {
            if (!$list) continue;
            $t .= "\r\n[$sec]\r\n";
            // une valeur ne doit jamais ajouter de ligne au fichier (retours à la ligne et contrôles retirés)
            $clean = fn($v) => preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string)$v);
            foreach (array_values($list) as $i => $s) $t .= "{$i}CmdLine={$clean($s['cmd'])}\r\n{$i}Parameters={$clean($s['params'])}\r\n";
        }
        return "\xFF\xFE" . mb_convert_encoding($t, 'UTF-16LE', 'UTF-8');
    }

    public static function iniFor(string $file): string { return strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'ps1' ? 'psscripts.ini' : 'scripts.ini'; }
}
