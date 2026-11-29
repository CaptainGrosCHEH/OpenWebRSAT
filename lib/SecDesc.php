<?php
declare(strict_types=1);

/**
 * Descripteur de sécurité NT (format binaire auto-relatif) : lecture, modification de la DACL, réécriture.
 */
class SecDesc
{
    const ALLOWED = 0, DENIED = 1, ALLOWED_OBJECT = 5, DENIED_OBJECT = 6;
    const CI = 0x02, IO = 0x08, INHERITED = 0x10;
    const CONTROL_ACCESS = 0x100, READ_PROP = 0x10, WRITE_PROP = 0x20;
    const READ = 0x20094;                         // Lire (LIST_CONTENTS | READ_PROPERTY | LIST_OBJECT | READ_CONTROL)

    // GUID utiles
    const APPLY_GP       = 'edacfd8f-ffb3-11d1-b41d-00a0c968f939';
    const RESET_PASSWORD = '00299570-246d-11d0-a768-00aa006e0529';
    const ATTR_LOCKOUT   = '28630ebf-41d5-11d1-a9c1-0000f80367c1';
    const ATTR_PWDLAST   = 'bf967a0a-0de6-11d0-a285-00aa003049e2';
    const ATTR_UAC       = 'bf967a68-0de6-11d0-a285-00aa003049e2';
    const PS_PERSONAL    = '77b5b886-944a-11d1-aebd-0000f80367c1';   // jeu de propriétés « Informations personnelles »
    const PS_GENERAL     = '59ba2f42-79a2-11d0-9020-00c04fc2d3cf';   // « Informations générales »
    const CLASS_USER     = 'bf967aba-0de6-11d0-a285-00aa003049e2';

    public int $control = 0x8004;
    public ?string $owner = null;
    public ?string $group = null;
    public ?string $sacl = null;                  // ACL brute (conservée telle quelle)
    public int $daclRev = 4;
    /** @var list<array{type:int,flags:int,mask:int,obj:?string,inh:?string,sid:string}> */
    public array $aces = [];
    public bool $hasDacl = false;

    public static function sidBin(string $sid): string
    {
        $p = explode('-', $sid);
        if (count($p) < 3 || $p[0] !== 'S') throw new InvalidArgumentException("SID invalide : $sid");
        $sub = array_slice($p, 3);
        $b = chr((int)$p[1]) . chr(count($sub)) . substr(pack('J', (int)$p[2]), 2);
        foreach ($sub as $x) $b .= pack('V', (int)$x);
        return $b;
    }

    public static function guidBin(string $g): string
    {
        $h = str_replace(['-', '{', '}'], '', strtolower($g));
        $r = fn($x) => implode('', array_reverse(str_split($x, 2)));
        return hex2bin($r(substr($h, 0, 8)) . $r(substr($h, 8, 4)) . $r(substr($h, 12, 4)) . substr($h, 16));
    }

    public static function parse(string $b): self
    {
        $sd = new self();
        if (strlen($b) < 20) throw new RuntimeException('Descripteur de sécurité invalide.');
        $sd->control = unpack('v', substr($b, 2, 2))[1];
        [$oO, $oG, $oS, $oD] = array_values(unpack('V4', substr($b, 4, 16)));
        $sidAt = function (int $o) use ($b): ?string {
            if ($o === 0) return null;
            $n = ord($b[$o + 1]);
            return substr($b, $o, 8 + 4 * $n);
        };
        $sd->owner = $sidAt($oO);
        $sd->group = $sidAt($oG);
        if ($oS) { $size = unpack('v', substr($b, $oS + 2, 2))[1]; $sd->sacl = substr($b, $oS, $size); }
        if ($oD) {
            $sd->hasDacl = true;
            $sd->daclRev = ord($b[$oD]);
            $count = unpack('v', substr($b, $oD + 4, 2))[1];
            $p = $oD + 8;
            for ($i = 0; $i < $count; $i++) {
                $type = ord($b[$p]); $flags = ord($b[$p + 1]); $size = unpack('v', substr($b, $p + 2, 2))[1];
                $mask = unpack('V', substr($b, $p + 4, 4))[1];
                $obj = $inh = null;
                if ($type === self::ALLOWED_OBJECT || $type === self::DENIED_OBJECT) {
                    $of = unpack('V', substr($b, $p + 8, 4))[1]; $q = $p + 12;
                    if ($of & 1) { $obj = strtolower(AD::guidToString(substr($b, $q, 16))); $q += 16; }
                    if ($of & 2) { $inh = strtolower(AD::guidToString(substr($b, $q, 16))); $q += 16; }
                    $sid = AD::sidToString(substr($b, $q, $p + $size - $q));
                } elseif ($type === self::ALLOWED || $type === self::DENIED) {
                    $sid = AD::sidToString(substr($b, $p + 8, $size - 8));
                } else {
                    $sid = ''; $obj = 'raw:' . bin2hex(substr($b, $p, $size));       // type non géré : conservé brut
                }
                $sd->aces[] = ['type' => $type, 'flags' => $flags, 'mask' => $mask, 'obj' => $obj, 'inh' => $inh, 'sid' => $sid];
                $p += $size;
            }
        }
        return $sd;
    }

    private static function aceBin(array $a): string
    {
        if (is_string($a['obj']) && str_starts_with($a['obj'], 'raw:')) return hex2bin(substr($a['obj'], 4));
        $body = pack('V', $a['mask']);
        if ($a['type'] === self::ALLOWED_OBJECT || $a['type'] === self::DENIED_OBJECT) {
            $of = ($a['obj'] ? 1 : 0) | ($a['inh'] ? 2 : 0);
            $body .= pack('V', $of) . ($a['obj'] ? self::guidBin($a['obj']) : '') . ($a['inh'] ? self::guidBin($a['inh']) : '');
        }
        $body .= self::sidBin($a['sid']);
        return chr($a['type']) . chr($a['flags']) . pack('v', 4 + strlen($body)) . $body;
    }

    public function build(): string
    {
        $acl = '';
        foreach ($this->aces as $a) $acl .= self::aceBin($a);
        $dacl = chr($this->daclRev) . chr(0) . pack('v', 8 + strlen($acl)) . pack('v', count($this->aces)) . pack('v', 0) . $acl;
        $body = ''; $off = 20; $o = ['owner' => 0, 'group' => 0, 'sacl' => 0, 'dacl' => 0];
        foreach (['owner' => $this->owner, 'group' => $this->group, 'sacl' => $this->sacl, 'dacl' => $dacl] as $k => $part) {
            if ($part === null) continue;
            $o[$k] = $off + strlen($body);
            $body .= $part;
        }
        $control = ($this->control | 0x8004) & ($this->sacl === null ? ~0x0010 : 0xFFFF);
        return chr(1) . chr(0) . pack('v', $control) . pack('V4', $o['owner'], $o['group'], $o['sacl'], $o['dacl']) . $body;
    }

    /** Ajoute une ACE explicite à la bonne place (refus explicites, puis autorisations explicites, puis héritées) */
    public function addAce(array $ace): void
    {
        $ace += ['flags' => 0, 'obj' => null, 'inh' => null];
        foreach ($this->aces as $a) if ($a == $ace) return;         // déjà présente
        $isDeny = in_array($ace['type'], [self::DENIED, self::DENIED_OBJECT], true);
        $pos = count($this->aces);
        foreach ($this->aces as $i => $a) {
            $inherited = ($a['flags'] & self::INHERITED) !== 0;
            $aDeny = in_array($a['type'], [self::DENIED, self::DENIED_OBJECT], true);
            if ($inherited || ($isDeny && !$aDeny)) { $pos = $i; break; }
        }
        array_splice($this->aces, $pos, 0, [$ace]);
    }

    /** Retire les ACE explicites qui satisfont le prédicat ; retourne le nombre retiré */
    public function removeAces(callable $match): int
    {
        $n = count($this->aces);
        $this->aces = array_values(array_filter($this->aces, fn($a) => ($a['flags'] & self::INHERITED) || !$match($a)));
        return $n - count($this->aces);
    }

    /** ACE accordant « Appliquer la stratégie de groupe » */
    public static function isApply(array $a): bool
    {
        if ($a['flags'] & self::IO) return false;
        if ($a['type'] === self::ALLOWED_OBJECT) return ($a['mask'] & self::CONTROL_ACCESS) && ($a['obj'] === null || $a['obj'] === self::APPLY_GP);
        if ($a['type'] === self::ALLOWED) return ($a['mask'] & self::CONTROL_ACCESS) !== 0;
        return false;
    }
}
