<?php
declare(strict_types=1);

/**
 * Rôles de l'outil (contrôle d'accès côté interface).
 * Rappel : chaque action est exécutée avec le compte de l'utilisateur ; l'annuaire applique en plus
 * ses propres droits. Un rôle « Support » a donc besoin d'une délégation AD sur les OU concernées.
 */
class Roles
{
    const ROLES = ['admin' => 'Administrateur', 'helpdesk' => 'Support', 'readonly' => 'Lecture seule'];
    const DESCRIPTIONS = [
        'admin'    => 'Accès complet à toutes les fonctions.',
        'helpdesk' => 'Annuaire uniquement : réinitialiser les mots de passe, déverrouiller, activer/désactiver les comptes, modifier les coordonnées. Pas de création, suppression ni déplacement ; pas de GPO, DNS ni maintenance.',
        'readonly' => 'Consultation de tout (annuaire, GPO, DNS, santé), sans aucune modification.',
    ];
    const CAPS = [
        'admin'    => ['*'],
        'helpdesk' => ['view.aduc', 'view.rsop', 'user.password', 'user.enable', 'user.edit'],
        'readonly' => ['view.aduc', 'view.rsop', 'view.gpo', 'view.dns', 'view.domain', 'view.health'],
    ];
    /** Droit nécessaire pour ouvrir une page (null = tout utilisateur connecté) */
    const PAGES = [
        'home' => null, 'login' => null, 'logout' => null, 'api' => 'view.aduc', 'api_dnd' => null,
        'aduc' => 'view.aduc', 'object' => 'view.aduc', 'search' => 'view.aduc', 'cleanup' => 'view.aduc',
        'create' => 'objects.manage', 'csv' => 'objects.manage',
        'dns' => 'view.dns',
        'gpo' => 'view.gpo', 'gpo_view' => 'view.gpo', 'admx' => 'view.gpo', 'gpo_drives' => 'view.gpo', 'gpo_security' => 'view.gpo',
        'gpo_localgroups' => 'view.gpo', 'gpo_printers' => 'view.gpo', 'gpo_scripts' => 'view.gpo', 'gpo_report' => 'view.gpo', 'gpo_linux' => 'view.gpo',
        'rsop' => 'view.rsop', 'domain' => 'view.domain', 'health' => 'view.health', 'dcs' => 'view.health',
        'audit' => 'audit', 'roles' => 'roles',
    ];
    /** Droit d'écriture par défaut de chaque page (formulaires POST) */
    const WRITE = [
        'dns' => 'dns.manage', 'gpo' => 'gpo.manage', 'gpo_view' => 'gpo.manage', 'admx' => 'gpo.manage', 'gpo_drives' => 'gpo.manage',
        'gpo_security' => 'gpo.manage', 'gpo_localgroups' => 'gpo.manage', 'gpo_printers' => 'gpo.manage', 'gpo_scripts' => 'gpo.manage', 'gpo_linux' => 'gpo.manage',
        'domain' => 'domain.manage', 'health' => 'health.manage', 'create' => 'objects.manage', 'csv' => 'objects.manage',
        'roles' => 'roles', 'dcs' => 'health.manage', 'object' => '',
    ];

    private static function file(): string { return rtrim((string)cfg('work_dir'), '/') . '/roles.json'; }

    public static function rules(): array
    {
        $d = is_file(self::file()) ? json_decode((string)file_get_contents(self::file()), true) : null;
        if (is_array($d) && !empty($d['rules'])) return $d['rules'];
        return [['group' => (string)(cfg('allowed_group') ?: 'Domain Admins'), 'role' => 'admin']];
    }

    public static function save(array $rules): void
    {
        $rules = array_values(array_filter($rules, fn($r) => $r['group'] !== '' && isset(self::ROLES[$r['role']])));
        if (!array_filter($rules, fn($r) => $r['role'] === 'admin')) throw new RuntimeException('Il faut au moins un groupe « Administrateur ».');
        file_put_contents(self::file(), json_encode(['rules' => $rules], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
        @chmod(self::file(), 0600);
    }

    /** Rôles d'un utilisateur selon ses groupes (récursif) */
    public static function resolve(AD $ad, string $user): array
    {
        $roles = [];
        foreach (self::rules() as $r) if (!in_array($r['role'], $roles, true) && $ad->userInGroup($user, $r['group'])) $roles[] = $r['role'];
        return $roles;
    }

    public static function capsOf(array $roles): array
    {
        $c = [];
        foreach ($roles as $r) $c = array_merge($c, self::CAPS[$r] ?? []);
        return array_values(array_unique($c));
    }

    public static function label(array $roles): string
    {
        foreach (['admin', 'helpdesk', 'readonly'] as $r) if (in_array($r, $roles, true)) return self::ROLES[$r];
        return '';
    }

    // -----------------------------------------------------------------------
    // Délégation AD (ACE héritées posées sur une OU)
    // -----------------------------------------------------------------------
    const CLASS_GROUP = 'bf967a9c-0de6-11d0-a285-00aa003049e2';
    const ATTR_MEMBER = 'bf9679c0-0de6-11d0-a285-00aa003049e2';

    public static function delegationTemplates(): array
    {
        $u = SecDesc::CLASS_USER; $rw = SecDesc::READ_PROP | SecDesc::WRITE_PROP;
        $f = SecDesc::CI | SecDesc::IO;
        return [
            'password' => ['label' => 'Réinitialiser les mots de passe et déverrouiller les comptes', 'aces' => [
                ['type' => 5, 'flags' => $f, 'mask' => SecDesc::CONTROL_ACCESS, 'obj' => SecDesc::RESET_PASSWORD, 'inh' => $u],
                ['type' => 5, 'flags' => $f, 'mask' => $rw, 'obj' => SecDesc::ATTR_PWDLAST, 'inh' => $u],
                ['type' => 5, 'flags' => $f, 'mask' => $rw, 'obj' => SecDesc::ATTR_LOCKOUT, 'inh' => $u]]],
            'enable' => ['label' => 'Activer / désactiver les comptes utilisateurs', 'aces' => [
                ['type' => 5, 'flags' => $f, 'mask' => $rw, 'obj' => SecDesc::ATTR_UAC, 'inh' => $u]]],
            'contact' => ['label' => 'Modifier les coordonnées (téléphone, bureau, adresse…)', 'aces' => [
                ['type' => 5, 'flags' => $f, 'mask' => $rw, 'obj' => SecDesc::PS_PERSONAL, 'inh' => $u]]],
            'members' => ['label' => 'Gérer les membres des groupes', 'aces' => [
                ['type' => 5, 'flags' => $f, 'mask' => $rw, 'obj' => self::ATTR_MEMBER, 'inh' => self::CLASS_GROUP]]],
        ];
    }

    public static function delegate(AD $ad, string $ouDn, string $sid, array $templates, bool $remove): int
    {
        $sd = $ad->readSD($ouDn);
        $n = 0;
        foreach (self::delegationTemplates() as $k => $t) {
            if (!in_array($k, $templates, true)) continue;
            foreach ($t['aces'] as $ace) {
                $ace['sid'] = $sid;
                if ($remove) $n += $sd->removeAces(fn($a) => $a['sid'] === $sid && $a['type'] === $ace['type'] && $a['obj'] === $ace['obj'] && $a['inh'] === $ace['inh']);
                else { $before = count($sd->aces); $sd->addAce($ace); $n += count($sd->aces) - $before; }
            }
        }
        if ($n) $ad->writeSD($ouDn, $sd, ($remove ? 'Délégation retirée : ' : 'Délégation accordée : ') . implode(', ', $templates) . " ($sid)");
        return $n;
    }

    /** Délégations existantes sur une OU : sid => [modèles] */
    public static function delegations(AD $ad, string $ouDn): array
    {
        $sd = $ad->readSD($ouDn);
        $out = [];
        foreach (self::delegationTemplates() as $k => $t) {
            $sids = null;
            foreach ($t['aces'] as $ace) {
                $has = [];
                foreach ($sd->aces as $a) if (!($a['flags'] & SecDesc::INHERITED) && $a['type'] === $ace['type'] && $a['obj'] === $ace['obj'] && $a['inh'] === $ace['inh']) $has[$a['sid']] = true;
                $sids = $sids === null ? $has : array_intersect_key($sids, $has);
            }
            foreach (array_keys($sids ?? []) as $sid) $out[$sid][] = $k;
        }
        return $out;
    }
}

function can(string $cap): bool
{
    $caps = $_SESSION['caps'] ?? [];
    return in_array('*', $caps, true) || in_array($cap, $caps, true);
}

function need(string $cap): void
{
    if (!can($cap)) throw new RuntimeException('Action non autorisée pour votre rôle (' . ($_SESSION['role'] ?? '?') . ').');
}
