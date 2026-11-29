<?php
declare(strict_types=1);

/**
 * Gestion du DNS interne de Samba via « samba-tool dns ».
 */
class Dns
{
    const TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'PTR', 'SRV', 'NS'];

    public function __construct(private Samba $s, private string $server) {}

    public function zones(): array
    {
        return self::parseZones($this->s->tool(['dns', 'zonelist', $this->server]));
    }

    public static function parseZones(string $out): array
    {
        $zones = []; $cur = null;
        foreach (explode("\n", $out) as $l) {
            if (preg_match('/^\s*pszZoneName\s*:\s*(\S+)/', $l, $m)) { $cur = $m[1]; $zones[$cur] = ['name' => $cur, 'type' => '', 'flags' => '']; }
            elseif ($cur && preg_match('/^\s*ZoneType\s*:\s*(\S+)/', $l, $m)) $zones[$cur]['type'] = $m[1];
            elseif ($cur && preg_match('/^\s*Flags\s*:\s*(.*)$/', $l, $m)) $zones[$cur]['flags'] = trim($m[1]);
        }
        ksort($zones);
        return array_values($zones);
    }

    /** Nœuds sous $name (@ = racine de zone). */
    public function query(string $zone, string $name = '@'): array
    {
        self::checkName($zone); self::checkName($name);
        return self::parseQuery($this->s->tool(['dns', 'query', $this->server, $zone, $name, 'ALL']), $name);
    }

    public static function parseQuery(string $out, string $base = '@'): array
    {
        $nodes = []; $i = -1;
        foreach (explode("\n", $out) as $l) {
            if (preg_match('/^\s*Name=([^,]*), Records=(\d+), Children=(\d+)/', $l, $m)) {
                $rel = $m[1];
                $full = $rel === '' ? $base : ($base === '@' ? $rel : $rel . '.' . $base);
                $nodes[++$i] = ['name' => $full, 'label' => $rel === '' ? ($base === '@' ? '(identique au parent)' : $base) : $rel,
                                'self' => $rel === '', 'children' => (int)$m[3], 'records' => []];
            } elseif ($i >= 0 && preg_match('/^\s+([A-Z0-9]+): (.*?)\s*\(flags=([0-9a-fA-F]+), serial=(\d+), ttl=(\d+)\)\s*$/', $l, $m)) {
                $nodes[$i]['records'][] = ['type' => $m[1], 'value' => $m[2], 'ttl' => (int)$m[5], 'data' => self::toData($m[1], $m[2])];
            }
        }
        // le nœud « lui-même » en premier, puis tri alphabétique
        usort($nodes, fn($a, $b) => ($b['self'] <=> $a['self']) ?: strcasecmp($a['label'], $b['label']));
        return $nodes;
    }

    /** Convertit l'affichage samba-tool en données acceptées par add/delete. */
    public static function toData(string $type, string $value): string
    {
        switch ($type) {
            case 'MX':   // "mail.corp.lan. (10)"
                if (preg_match('/^(\S+)\s+\((\d+)\)$/', $value, $m)) return "$m[1] $m[2]";
                break;
            case 'SRV':  // "dc1.corp.lan. (389, 0, 100)"  => cible port priorité poids
                if (preg_match('/^(\S+)\s+\((\d+),\s*(\d+),\s*(\d+)\)$/', $value, $m)) return "$m[1] $m[2] $m[3] $m[4]";
                break;
        }
        return $value;
    }

    public static function checkName(string $n): void
    {
        if ($n !== '@' && !preg_match('/^[A-Za-z0-9_*]([A-Za-z0-9_.*-]{0,252})$/', $n)) {
            throw new RuntimeException("Nom DNS invalide : « $n »");
        }
    }

    public static function normalizeData(string $type, string $data): string
    {
        $data = trim($data);
        if ($data === '') throw new RuntimeException('Valeur de l\'enregistrement vide.');
        switch ($type) {
            case 'A':
                if (!filter_var($data, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) throw new RuntimeException('Adresse IPv4 invalide.');
                break;
            case 'AAAA':
                if (!filter_var($data, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) throw new RuntimeException('Adresse IPv6 invalide.');
                break;
            case 'MX':
                if (!preg_match('/^\S+\s+\d+$/', $data)) throw new RuntimeException('Format MX : « serveur.domaine priorité » (ex: mail.corp.lan 10).');
                break;
            case 'SRV':
                if (!preg_match('/^\S+\s+\d+\s+\d+\s+\d+$/', $data)) throw new RuntimeException('Format SRV : « cible port priorité poids » (ex: dc1.corp.lan 389 0 100).');
                break;
            case 'TXT':
                if ($data[0] !== '"') $data = '"' . str_replace('"', '\\"', $data) . '"';
                break;
            default:
                if (preg_match('/\s/', $data)) throw new RuntimeException('La valeur ne doit pas contenir d\'espace.');
        }
        return $data;
    }

    public function add(string $zone, string $name, string $type, string $data): void
    {
        self::checkName($zone); self::checkName($name);
        if (!in_array($type, self::TYPES, true)) throw new RuntimeException('Type non supporté.');
        $this->s->tool(['dns', 'add', $this->server, $zone, $name, $type, self::normalizeData($type, $data)]);
        Audit::log('dns.add', "$name.$zone", "$type " . self::normalizeData($type, $data));
    }

    public function delete(string $zone, string $name, string $type, string $data): void
    {
        self::checkName($zone); self::checkName($name);
        if (!in_array($type, self::TYPES, true)) throw new RuntimeException('Type non supporté.');
        $this->s->tool(['dns', 'delete', $this->server, $zone, $name, $type, $data]);
        Audit::log('dns.delete', "$name.$zone", "$type $data");
    }

    public function update(string $zone, string $name, string $type, string $old, string $new): void
    {
        self::checkName($zone); self::checkName($name);
        if (!in_array($type, self::TYPES, true)) throw new RuntimeException('Type non supporté.');
        $this->s->tool(['dns', 'update', $this->server, $zone, $name, $type, $old, self::normalizeData($type, $new)]);
        Audit::log('dns.update', "$name.$zone", "$type $old → " . self::normalizeData($type, $new));
    }

    public function zoneCreate(string $zone): void
    {
        self::checkName($zone);
        $this->s->tool(['dns', 'zonecreate', $this->server, $zone]);
        Audit::log('dns.zone.create', $zone);
    }

    public function zoneDelete(string $zone): void
    {
        self::checkName($zone);
        $this->s->tool(['dns', 'zonedelete', $this->server, $zone]);
        Audit::log('dns.zone.delete', $zone);
    }

    /** 192.168.1.0/24 -> 1.168.192.in-addr.arpa */
    public static function reverseZoneFor(string $ip, int $prefix = 24): string
    {
        $o = explode('.', $ip);
        $n = max(1, min(3, intdiv($prefix, 8)));
        return implode('.', array_reverse(array_slice($o, 0, $n))) . '.in-addr.arpa';
    }
}
