<?php
// =============================================================================
//  OpenWebRSAT — configuration
//  (ce fichier est rempli automatiquement par install.sh)
// =============================================================================
return [
    'app_name'         => 'OpenWebRSAT',

    // Contrôleur de domaine (FQDN) et domaine
    'dc_host'          => '__DC_FQDN__',          // ex: dc1.corp.lan
    'realm'            => '__REALM__',            // ex: corp.lan
    'netbios'          => '__NETBIOS__',          // ex: CORP

    // LDAP (LDAPS obligatoire : Samba refuse les binds simples en clair)
    'ldap_uri'         => 'ldaps://__DC_FQDN__',
    'ldap_ca_file'     => '/etc/openwebrsat/ca.pem', // CA Samba ; si absent => certificat non vérifié
    'base_dn'          => '',                     // vide = détection automatique

    // Outils Samba
    'samba_tool'       => '/usr/bin/samba-tool',
    'smbclient'        => '/usr/bin/smbclient',
    'work_dir'         => '/var/lib/openwebrsat', // doit être accessible en écriture par www-data

    // Modèles d'administration : langue des .adml (repli : en-US)
    'admx_lang'        => 'fr-FR',

    // Sécurité
    'session_timeout'  => 1800,                   // secondes d'inactivité avant déconnexion
    'session_max'      => 36000,                  // durée maximale d'une session (10 h), même active
    // Groupe AD qui reçoit le rôle « Administrateur » tant qu'aucune règle n'a été enregistrée
    // dans Administration › Rôles (ensuite, ce sont ces règles qui comptent).
    'allowed_group'    => 'Domain Admins',
];
