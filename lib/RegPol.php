<?php
declare(strict_types=1);

/**
 * Lecture / écriture du format Registry.pol (PReg v1) utilisé par les GPO
 * « Modèles d'administration ».
 *   en-tête : "PReg" + uint32 LE 1
 *   entrée  : [clé;valeur;type;taille;données]  (délimiteurs et chaînes en UTF-16LE)
 */
class RegPol
{
    const REG_SZ = 1, REG_EXPAND_SZ = 2, REG_BINARY = 3, REG_DWORD = 4, REG_MULTI_SZ = 7, REG_QWORD = 11;
    const TYPES = [1 => 'REG_SZ', 2 => 'REG_EXPAND_SZ', 3 => 'REG_BINARY', 4 => 'REG_DWORD', 7 => 'REG_MULTI_SZ', 11 => 'REG_QWORD'];

    private static function u16(string $s): string { return mb_convert_encoding($s, 'UTF-16LE', 'UTF-8'); }
    private static function u8(string $s): string  { return mb_convert_encoding($s, 'UTF-8', 'UTF-16LE'); }

    /** @return list<array{key:string,name:string,type:int,raw:string}> */
    public static function parse(?string $bin): array
    {
        if ($bin === null || $bin === '') return [];
        if (strlen($bin) < 8 || substr($bin, 0, 4) !== 'PReg') throw new RuntimeException('Fichier Registry.pol invalide (en-tête).');
        $pos = 8; $len = strlen($bin); $out = [];
        $readStr = function () use ($bin, &$pos, $len): string {
            $start = $pos;
            while ($pos + 1 < $len && !($bin[$pos] === "\0" && $bin[$pos + 1] === "\0")) $pos += 2;
            $s = substr($bin, $start, $pos - $start);
            $pos += 2;                                     // terminateur nul
            return self::u8($s);
        };
        $expect = function (string $ch) use ($bin, &$pos): void {
            if (substr($bin, $pos, 2) !== $ch . "\0") throw new RuntimeException("Registry.pol corrompu (attendu « $ch » à l'octet $pos).");
            $pos += 2;
        };
        while ($pos < $len) {
            $expect('[');
            $key = $readStr();  $expect(';');
            $name = $readStr(); $expect(';');
            $type = unpack('V', substr($bin, $pos, 4))[1]; $pos += 4; $expect(';');
            $size = unpack('V', substr($bin, $pos, 4))[1]; $pos += 4; $expect(';');
            $raw = substr($bin, $pos, $size); $pos += $size;
            $expect(']');
            $out[] = ['key' => $key, 'name' => $name, 'type' => (int)$type, 'raw' => $raw];
        }
        return $out;
    }

    public static function build(array $entries): string
    {
        $b = "PReg" . pack('V', 1);
        foreach ($entries as $e) {
            $b .= self::u16('[') . self::u16($e['key']) . "\0\0" . self::u16(';')
                . self::u16($e['name']) . "\0\0" . self::u16(';')
                . pack('V', $e['type']) . self::u16(';')
                . pack('V', strlen($e['raw'])) . self::u16(';')
                . $e['raw'] . self::u16(']');
        }
        return $b;
    }

    /** Valeur lisible */
    public static function display(array $e): string
    {
        $r = $e['raw'];
        return match ($e['type']) {
            self::REG_SZ, self::REG_EXPAND_SZ => rtrim(self::u8($r), "\0"),
            self::REG_DWORD   => strlen($r) >= 4 ? (string)unpack('V', $r)[1] : '',
            self::REG_QWORD   => strlen($r) >= 8 ? (string)unpack('P', $r)[1] : '',
            self::REG_MULTI_SZ=> implode(' | ', array_filter(explode("\0", self::u8($r)), fn($x) => $x !== '')),
            default           => bin2hex($r),
        };
    }

    /** Encode une saisie utilisateur selon le type */
    public static function encode(int $type, string $value): string
    {
        switch ($type) {
            case self::REG_SZ:
            case self::REG_EXPAND_SZ:
                return self::u16($value) . "\0\0";
            case self::REG_DWORD:
                if (!preg_match('/^(0x[0-9a-f]+|\d+)$/i', trim($value))) throw new RuntimeException('DWORD : nombre attendu (décimal ou 0x…).');
                $v = str_starts_with(strtolower(trim($value)), '0x') ? hexdec(substr(trim($value), 2)) : (int)$value;
                if ($v < 0 || $v > 0xFFFFFFFF) throw new RuntimeException('DWORD hors limites.');
                return pack('V', $v);
            case self::REG_QWORD:
                if (!preg_match('/^\d+$/', trim($value))) throw new RuntimeException('QWORD : nombre décimal attendu.');
                return pack('P', (int)$value);
            case self::REG_MULTI_SZ:
                $parts = array_filter(array_map('trim', preg_split('/\r?\n|\|/', $value)), fn($x) => $x !== '');
                $s = '';
                foreach ($parts as $p) $s .= self::u16($p) . "\0\0";
                return $s . "\0\0";
            case self::REG_BINARY:
                $hex = preg_replace('/[^0-9a-f]/i', '', $value);
                if (strlen($hex) % 2) throw new RuntimeException('Binaire : hexadécimal pair attendu.');
                return (string)hex2bin($hex);
        }
        throw new RuntimeException('Type de registre non supporté.');
    }

    /** Ajoute ou remplace (même clé + même nom de valeur, insensible à la casse) */
    public static function upsert(array $entries, string $key, string $name, int $type, string $raw): array
    {
        foreach ($entries as $i => $e) {
            if (strcasecmp($e['key'], $key) === 0 && strcasecmp($e['name'], $name) === 0) {
                $entries[$i] = ['key' => $key, 'name' => $name, 'type' => $type, 'raw' => $raw];
                return $entries;
            }
        }
        $entries[] = ['key' => $key, 'name' => $name, 'type' => $type, 'raw' => $raw];
        usort($entries, fn($a, $b) => strcasecmp($a['key'], $b['key']) ?: strcasecmp($a['name'], $b['name']));
        return $entries;
    }
}
