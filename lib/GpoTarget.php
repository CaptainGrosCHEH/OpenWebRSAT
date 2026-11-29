<?php
declare(strict_types=1);

/**
 * Cible d'une GPO : postes Windows, postes Linux, ou les deux.
 *
 * Active Directory n'a pas de notion de « GPO Linux » : la distinction est propre à l'outil.
 * Elle est enregistrée dans work_dir/gpo-targets.json et sert à n'afficher que les onglets
 * et les modèles qui ont un effet sur les postes visés.
 */
final class GpoTarget
{
    const LABELS = ['windows' => 'Windows', 'linux' => 'Linux', 'both' => 'Windows + Linux'];
    const HELP = [
        'windows' => 'Appliquée par les postes Windows (lecteurs, imprimantes, groupes locaux, modèles Windows…).',
        'linux'   => 'Appliquée par les postes Linux joints avec winbind (samba-gpupdate) : sudo, accès, SSH, fichiers, scripts…',
        'both'    => 'Contient des réglages pour les deux (ex. Firefox ou Chrome, qui existent sur les deux systèmes).',
    ];
    /** Extensions côté client qui n'existent que sous Windows (préférences et scripts Windows) */
    const WINDOWS_CSES = [
        '{5794DAFD-BE60-433F-88A2-1A31939AC01F}', // Lecteurs
        '{BC75B1ED-5833-4858-9BB8-CBF0B166DF9D}', // Imprimantes
        '{17D89FEC-5C44-4972-B12D-241CAEF74509}', // Groupes locaux
        '{42B5FAAE-6536-11D2-AE5A-0000F87571E3}', // Scripts
        '{827D319E-6EAC-11D2-A4EA-00C04F79F83A}', // Paramètres de sécurité
        '{C6DC5466-785A-11D2-84D0-00C04FB169F7}', // Installation de logiciels
    ];

    private static ?array $map = null;

    private static function file(): string { return rtrim((string)cfg('work_dir'), '/') . '/gpo-targets.json'; }

    private static function load(): array
    {
        if (self::$map === null) {
            $raw = @file_get_contents(self::file());
            $m = $raw ? json_decode($raw, true) : [];
            self::$map = is_array($m) ? $m : [];
        }
        return self::$map;
    }

    public static function get(string $guid): ?string
    {
        $t = self::load()[strtoupper($guid)] ?? null;
        return isset(self::LABELS[$t]) ? $t : null;
    }

    public static function set(string $guid, ?string $target, bool $audit = true): void
    {
        if ($target !== null && !isset(self::LABELS[$target])) throw new RuntimeException('Cible invalide.');
        $m = self::load();
        $old = $m[strtoupper($guid)] ?? null;
        if ($target === null) unset($m[strtoupper($guid)]); else $m[strtoupper($guid)] = $target;
        $tmp = self::file() . '.tmp';
        if (file_put_contents($tmp, json_encode($m, JSON_PRETTY_PRINT)) === false || !rename($tmp, self::file())) {
            throw new RuntimeException('Impossible d\'enregistrer la cible de la GPO (dossier de travail).');
        }
        @chmod(self::file(), 0600);
        self::$map = $m;
        if ($audit && $old !== $target) {
            Audit::log('gpo.target', $guid, (self::LABELS[$old] ?? 'non classée') . ' → ' . (self::LABELS[$target] ?? 'non classée'));
        }
    }

    /** Effective : une GPO non classée est traitée comme « les deux » (rien n'est masqué). */
    public static function effective(string $guid): string { return self::get($guid) ?? 'both'; }

    public static function showsWindows(string $guid): bool { return self::effective($guid) !== 'linux'; }
    public static function showsLinux(string $guid): bool { return self::effective($guid) !== 'windows'; }

    public static function badge(?string $t): string
    {
        if ($t === null) return '<span class="os-badge os-none" title="Choisissez sur la vue d\'ensemble si elle vise Windows ou Linux">À classer</span>';
        $out = '';
        if ($t !== 'linux') $out .= '<span class="os-badge os-win" title="Postes Windows">Windows</span>';
        if ($t !== 'windows') $out .= '<span class="os-badge os-lin" title="Postes Linux">Linux</span>';
        return $out;
    }

    // ------------------------------------------------------------------
    // Classement d'un réglage de registre / d'une stratégie ADMX
    // ------------------------------------------------------------------
    /** 'linux' | 'both' | 'windows' pour une clé de registre de stratégie */
    public static function ofKey(string $key): string
    {
        $k = strtolower(str_replace('/', '\\', $key));
        if (str_starts_with($k, 'software\\policies\\samba') || str_contains($k, 'gnome')) return 'linux';
        foreach (['software\\policies\\mozilla', 'software\\policies\\google', 'software\\policies\\chromium'] as $p) {
            if (str_starts_with($k, $p)) return 'both';
        }
        return 'windows';
    }

    /** Plateforme d'une stratégie ADMX (fichier d'origine puis clé de registre) */
    public static function ofPolicy(array $p): string
    {
        $f = strtolower((string)($p['file'] ?? ''));
        if (preg_match('/^(samba|gnome)/', $f)) return 'linux';
        if (preg_match('/^(firefox|mozilla|chrome|google|chromium)/', $f)) return 'both';
        return self::ofKey((string)($p['key'] ?? ''));
    }

    /** Une stratégie ADMX a-t-elle un effet sur les postes visés par cette cible ? */
    public static function policyFits(array $p, string $target): bool
    {
        $pf = self::ofPolicy($p);
        return $target === 'both' || $pf === 'both' || $pf === $target;
    }

    /** Contenu présent : ['win' => réglages propres à Windows, 'lin' => propres à Linux, 'both' => communs (navigateurs)] */
    public static function content(array $polEntries, array $cseNames, bool $hasVgp): array
    {
        $c = ['win' => false, 'lin' => $hasVgp, 'both' => false];
        foreach ($polEntries as $e) {
            $k = self::ofKey((string)($e['key'] ?? ''));
            $c[$k === 'windows' ? 'win' : ($k === 'linux' ? 'lin' : 'both')] = true;
        }
        $cses = strtoupper(implode('', $cseNames));
        foreach (self::WINDOWS_CSES as $x) if (str_contains($cses, $x)) $c['win'] = true;
        return $c;
    }

    /** Cible déduite du contenu ; null si la GPO est vide. */
    public static function detect(array $c): ?string
    {
        if ($c['win'] && $c['lin']) return 'both';
        if ($c['win']) return 'windows';
        if ($c['lin']) return 'linux';
        return $c['both'] ? 'both' : null;
    }
}
