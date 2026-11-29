<?php
declare(strict_types=1);

/**
 * Simulation du jeu de stratégies résultant (RSoP / « Modélisation de stratégie de groupe »).
 *  Ordre de priorité (le premier l'emporte) :
 *    1. liens « Appliqué » (enforced), du domaine vers l'OU la plus proche ;
 *    2. liens normaux, de l'OU la plus proche vers le domaine, en s'arrêtant à un blocage d'héritage ;
 *    dans chaque conteneur, l'ordre de liaison 1 passe en premier.
 *  Les GPO sont appliquées dans l'ordre inverse : la dernière appliquée gagne.
 */
class Rsop
{
    const APPLY_GP = 'edacfd8f-ffb3-11d1-b41d-00a0c968f939';   // droit étendu « Appliquer la stratégie de groupe »
    const WELL_KNOWN = ['S-1-1-0' => 'Tout le monde', 'S-1-5-11' => 'Utilisateurs authentifiés'];

    private ?array $gpos = null;

    public function __construct(private AD $ad, private Gpo $g) {}

    /** Domaine puis OU du haut vers le bas */
    public function somChain(string $dn): array
    {
        $chain = []; $d = AD::parentDn($dn);
        while ($d !== '' && strlen($d) > strlen($this->ad->baseDn)) {
            if (stripos($d, 'OU=') === 0) $chain[] = $d;
            $d = AD::parentDn($d);
        }
        return array_merge([$this->ad->baseDn], array_reverse($chain));
    }

    /** SID du compte, de ses groupes (récursifs) et SID implicites */
    public function token(string $dn): array
    {
        $o = $this->ad->read($dn, ['objectSid', 'tokenGroups']);
        $sids = array_keys(self::WELL_KNOWN);
        if (isset($o['objectsid'][0])) $sids[] = AD::sidToString($o['objectsid'][0]);
        foreach ($o['tokengroups'] ?? [] as $b) $sids[] = AD::sidToString($b);
        return array_values(array_unique(array_filter($sids)));
    }

    private function gpos(): array
    {
        if ($this->gpos !== null) return $this->gpos;
        $this->gpos = [];
        foreach ($this->ad->search($this->g->policiesDn(), '(objectClass=groupPolicyContainer)',
                     ['cn', 'displayName', 'flags', 'versionNumber', 'gPCWQLFilter', 'nTSecurityDescriptor'], 'one') as $o) {
            $this->gpos[strtoupper($o['cn'][0])] = [
                'name' => $o['displayname'][0] ?? $o['cn'][0], 'flags' => (int)($o['flags'][0] ?? 0),
                'version' => (int)($o['versionnumber'][0] ?? 0), 'wmi' => $o['gpcwqlfilter'][0] ?? '',
                'sd' => $o['ntsecuritydescriptor'][0] ?? null,
            ];
        }
        return $this->gpos;
    }

    /**
     * Le descripteur de sécurité accorde-t-il « Appliquer la stratégie de groupe » à ce jeton ?
     * @return bool|null  null = descripteur indisponible (non évalué)
     */
    public static function sdApplies(?string $b, array $sids): ?bool
    {
        if ($b === null || strlen($b) < 20) return null;
        $set = array_flip(array_map('strtoupper', $sids));
        $offDacl = unpack('V', substr($b, 16, 4))[1];
        if ($offDacl === 0) return true;                                  // pas de DACL : accès total
        if ($offDacl + 8 > strlen($b)) return null;
        $count = unpack('v', substr($b, $offDacl + 4, 2))[1];
        $p = $offDacl + 8;
        $allow = false;
        for ($i = 0; $i < $count && $p + 8 <= strlen($b); $i++) {
            $type = ord($b[$p]); $flags = ord($b[$p + 1]); $size = unpack('v', substr($b, $p + 2, 2))[1];
            if ($size < 8) return null;
            $mask = unpack('V', substr($b, $p + 4, 4))[1];
            $objType = null; $sidBin = null;
            if ($type === 0 || $type === 1) {
                $sidBin = substr($b, $p + 8, $size - 8);
            } elseif ($type === 5 || $type === 6) {
                $of = unpack('V', substr($b, $p + 8, 4))[1];
                $q = $p + 12;
                if ($of & 1) { $objType = strtolower(AD::guidToString(substr($b, $q, 16))); $q += 16; }
                if ($of & 2) $q += 16;
                $sidBin = substr($b, $q, $p + $size - $q);
            }
            $p += $size;
            if ($sidBin === null || ($flags & 0x08)) continue;               // type non géré ou « héritage seulement »
            if (!isset($set[strtoupper(AD::sidToString($sidBin))])) continue;
            $grants = ($mask & 0x100) && ($objType === null || $objType === self::APPLY_GP);
            if (!$grants) continue;
            if ($type === 1 || $type === 6) return false;                   // refus explicite
            $allow = true;
        }
        return $allow;
    }

    /** @return array{chain:array, applied:array, denied:array, token:int} */
    public function evaluate(string $dn, string $side): array
    {
        $chain = $this->somChain($dn);
        $links = []; $blockIdx = -1;
        foreach ($chain as $i => $som) {
            $links[$i] = $this->g->linksOf($som);
            if ($i > 0 && $this->g->blocked($som)) $blockIdx = $i;
        }
        $prec = []; $denied = [];
        $push = function (array $l, int $i) use (&$prec, $chain) { $prec[] = ['guid' => $l['guid'], 'som' => $chain[$i], 'enforced' => (bool)($l['flags'] & Gpo::LINK_ENFORCED), 'order' => $l['order']]; };
        foreach ($chain as $i => $som) foreach ($links[$i] as $l) {
            if (!($l['flags'] & Gpo::LINK_ENFORCED)) continue;
            if ($l['flags'] & Gpo::LINK_DISABLED) $denied[] = ['guid' => $l['guid'], 'som' => $som, 'reason' => 'Lien désactivé'];
            else $push($l, $i);
        }
        for ($i = count($chain) - 1; $i >= 0; $i--) foreach ($links[$i] as $l) {
            if ($l['flags'] & Gpo::LINK_ENFORCED) continue;
            if ($l['flags'] & Gpo::LINK_DISABLED) $denied[] = ['guid' => $l['guid'], 'som' => $chain[$i], 'reason' => 'Lien désactivé'];
            elseif ($i < $blockIdx) $denied[] = ['guid' => $l['guid'], 'som' => $chain[$i], 'reason' => 'Héritage bloqué sur « ' . AD::rdnValue($chain[$blockIdx]) . ' »'];
            else $push($l, $i);
        }

        $token = $this->token($dn);
        $gpos = $this->gpos();
        $applied = []; $seen = [];
        foreach ($prec as $l) {
            if (isset($seen[$l['guid']])) continue;
            $seen[$l['guid']] = true;
            $gp = $gpos[$l['guid']] ?? null;
            $l['name'] = $gp['name'] ?? $l['guid'];
            if (!$gp) { $denied[] = $l + ['reason' => 'GPO introuvable (lien orphelin)']; continue; }
            if ($side === 'machine' && ($gp['flags'] & Gpo::FLAG_MACHINE_DISABLED)) { $denied[] = $l + ['reason' => 'Paramètres ordinateur désactivés']; continue; }
            if ($side === 'user' && ($gp['flags'] & Gpo::FLAG_USER_DISABLED)) { $denied[] = $l + ['reason' => 'Paramètres utilisateur désactivés']; continue; }
            $sec = self::sdApplies($gp['sd'], $token);
            if ($sec === false) { $denied[] = $l + ['reason' => 'Filtrage de sécurité (droit « Appliquer » absent)']; continue; }
            $ver = Gpo::versions($gp['version'])[$side];
            if ($ver === 0) { $denied[] = $l + ['reason' => 'Vide (aucun paramètre ' . ($side === 'machine' ? 'ordinateur' : 'utilisateur') . ')']; continue; }
            $notes = [];
            if ($sec === null) $notes[] = 'filtrage de sécurité non évalué';
            if ($gp['wmi'] !== '') $notes[] = 'filtre WMI non évalué';
            $applied[] = $l + ['notes' => $notes];
        }
        foreach ($denied as &$d) $d['name'] ??= $gpos[$d['guid']]['name'] ?? $d['guid'];
        unset($d);
        return ['chain' => $chain, 'blockIdx' => $blockIdx, 'applied' => $applied, 'denied' => $denied, 'token' => $token];
    }

    /** Paramètres résultants (Modèles d'administration + lecteurs) */
    public function resultant(array $applied, string $side, ?array $idx, array $token): array
    {
        $settings = []; $raw = []; $drives = []; $errors = [];
        foreach (array_reverse($applied) as $a) {                         // ordre d'application : le dernier gagne
            try { $entries = $this->g->readPol($a['guid'], $side); }
            catch (Throwable $e) { $errors[] = $a['name'] . ' : ' . $e->getMessage(); $entries = []; }
            $conf = $idx ? Admx::configured($idx, $entries, $side) : [];
            foreach ($conf as $pid => $state) {
                $prev = $settings[$pid] ?? null;
                $settings[$pid] = ['state' => $state, 'gpo' => $a['name'], 'guid' => $a['guid'],
                                   'over' => $prev ? array_merge($prev['over'], [$prev['gpo']]) : []];
            }
            foreach ($idx ? Admx::unmatched($idx, $entries, array_keys($conf)) : $entries as $e) {
                $k = strtolower($e['key'] . '\\' . $e['name']);
                $raw[$k] = ['key' => $e['key'], 'name' => $e['name'], 'value' => RegPol::display($e), 'gpo' => $a['name']];
            }
            if ($side === 'user') {
                try {
                    foreach ($this->g->readDrives($a['guid']) as $d) {
                        if ($d['disabled']) continue;
                        if (!Drives::filtersMatch($d['filters'], $token)) continue;
                        $drives[$d['letter']] = $d + ['gpo' => $a['name']];
                    }
                } catch (Throwable $e) { $errors[] = $a['name'] . ' (lecteurs) : ' . $e->getMessage(); }
            }
        }
        ksort($drives);
        return ['settings' => $settings, 'raw' => array_values($raw), 'drives' => $drives, 'errors' => $errors];
    }
}
