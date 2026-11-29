<?php
declare(strict_types=1);

/**
 * Préférences de stratégie de groupe — Mappages de lecteurs (User\Preferences\Drives\Drives.xml)
 */
class Drives
{
    const CLSID_DRIVES = '{8FDDCC1A-0C3C-43cd-A6B4-71A6DF20DA8C}';
    const CLSID_DRIVE  = '{935D1B74-9CB8-4e3c-9914-7DD559B7A417}';
    const CSE  = '{5794DAFD-BE60-433F-88A2-1A31939AC01F}';   // extension « Drive Maps »
    const TOOL = '{2EA1A81B-48E5-45E9-8BB7-A6E3AC170006}';   // outil d'édition « Préférences »
    const CORE = '{00000000-0000-0000-0000-000000000000}';
    const ACTIONS = ['U' => 'Mettre à jour', 'C' => 'Créer', 'R' => 'Remplacer', 'D' => 'Supprimer'];
    const IMAGE = ['C' => 0, 'R' => 1, 'U' => 2, 'D' => 3];

    /** @return list<array> */
    public static function parse(?string $xml): array
    {
        if ($xml === null || trim($xml) === '') return [];
        if (str_starts_with($xml, "\xEF\xBB\xBF")) $xml = substr($xml, 3);
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors(); libxml_use_internal_errors($prev);
        if (!$ok) throw new RuntimeException('Drives.xml illisible.');
        $out = [];
        foreach ($doc->getElementsByTagName('Drive') as $d) {
            /** @var DOMElement $d */
            $pr = $d->getElementsByTagName('Properties')->item(0);
            if (!$pr) continue;
            $filters = []; $advanced = false;
            $fs = $d->getElementsByTagName('Filters')->item(0);
            if ($fs) foreach ($fs->childNodes as $f) {
                if (!$f instanceof DOMElement) continue;
                if ($f->tagName === 'FilterGroup') {
                    $filters[] = ['name' => $f->getAttribute('name'), 'sid' => $f->getAttribute('sid'),
                                  'not' => $f->getAttribute('not') === '1', 'bool' => $f->getAttribute('bool') ?: 'AND'];
                } else $advanced = true;
            }
            $letter = strtoupper($pr->getAttribute('letter') ?: substr($d->getAttribute('name'), 0, 1));
            $out[] = [
                'uid'        => $d->getAttribute('uid'),
                'letter'     => $letter,
                'useLetter'  => $pr->getAttribute('useLetter') !== '0',
                'action'     => $pr->getAttribute('action') ?: 'U',
                'path'       => $pr->getAttribute('path'),
                'label'      => $pr->getAttribute('label'),
                'persistent' => $pr->getAttribute('persistent') === '1',
                'disabled'   => $d->getAttribute('disabled') === '1',
                'filters'    => $filters,
                'advanced'   => $advanced,
                'raw'        => $doc->saveXML($d),
            ];
        }
        return $out;
    }

    public static function build(array $items): string
    {
        $x = '<?xml version="1.0" encoding="utf-8"?>' . "\r\n" . '<Drives clsid="' . self::CLSID_DRIVES . '">';
        foreach ($items as $it) {
            if (!empty($it['raw']) && empty($it['dirty'])) { $x .= $it['raw']; continue; }     // élément non modifié : conservé tel quel
            $a = $it['action'];
            $name = $it['letter'] . ':';
            $e = fn($v) => htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $x .= '<Drive clsid="' . self::CLSID_DRIVE . '" name="' . $e($name) . '" status="' . $e($name) . '" image="' . self::IMAGE[$a] . '"'
                . ' changed="' . date('Y-m-d H:i:s') . '" uid="' . $e($it['uid']) . '" bypassErrors="1"' . (!empty($it['disabled']) ? ' disabled="1"' : '') . '>'
                . '<Properties action="' . $a . '" thisDrive="NOCHANGE" allDrives="NOCHANGE" userName="" path="' . $e($it['path']) . '"'
                . ' label="' . $e($it['label']) . '" persistent="' . ($it['persistent'] ? '1' : '0') . '" useLetter="1" letter="' . $e($it['letter']) . '"/>';
            if ($it['filters']) {
                $x .= '<Filters>';
                foreach ($it['filters'] as $f) {
                    $x .= '<FilterGroup bool="' . ($f['bool'] === 'OR' ? 'OR' : 'AND') . '" not="' . ($f['not'] ? '1' : '0') . '" name="' . $e($f['name'])
                        . '" sid="' . $e($f['sid']) . '" userContext="1" primaryGroup="0" localGroup="0"/>';
                }
                $x .= '</Filters>';
            }
            $x .= '</Drive>';
        }
        return $x . '</Drives>' . "\r\n";
    }

    public static function newUid(): string
    {
        $h = bin2hex(random_bytes(16));
        return strtoupper(sprintf('{%s-%s-4%s-%s-%s}', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), substr($h, 16, 4), substr($h, 20, 12)));
    }

    /** Évalue le ciblage par groupe pour un jeton de SID (RSoP) */
    public static function filtersMatch(array $filters, array $sids): bool
    {
        if (!$filters) return true;
        $set = array_flip(array_map('strtoupper', $sids));
        $result = null;
        foreach ($filters as $f) {
            $m = isset($set[strtoupper($f['sid'])]);
            if ($f['not']) $m = !$m;
            $result = $result === null ? $m : ($f['bool'] === 'OR' ? ($result || $m) : ($result && $m));
        }
        return (bool)$result;
    }
}
