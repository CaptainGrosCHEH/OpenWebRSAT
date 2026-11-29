# Architecture

L'outil web tourne sur un contrôleur de domaine, sous le compte `www-data`, **sans aucun droit propre sur le domaine** :
chaque action passe par le compte de la personne connectée. Seul le service de maintenance tourne en root, et
uniquement pour les sauvegardes et les contrôles.

```
                      HTTPS (réseaux autorisés)
 Poste d'admin ─────────────────────────────────┐
                                                ▼
┌──────────────── dc1 (DC de référence) ─────────────────┐      ┌──────── dc2 (second DC) ────────┐
│  OpenWebRSAT (Apache + PHP, www-data)                  │      │                                  │
│    agit avec le compte connecté ; rôles, CSRF, audit   │      │                                  │
│        │ LDAPS, samba-tool, smbclient                  │      │                                  │
│        ▼                                               │ DRS  │                                  │
│  Samba AD DC : annuaire, DNS, Kerberos, SYSVOL ◄───────┼──────┼──► Samba AD DC (annuaire répliqué)│
│        ▲                                    SYSVOL ────┼─SSH──┼──► copie toutes les 5 min        │
│        │ (demande déposée : maint.request)             │      │    (lecture seule, rrsync)       │
│  openwebrsat-maint (root, confiné par systemd)         │      └──────────────────────────────────┘
│    sauvegarde nocturne, sysvolcheck, dbcheck           │
│        ▼                                               │
│  /var/backups/samba-ad                                 │
└────────────────────────────────────────────────────────┘
        ▲ DNS, Kerberos, LDAP, SMB                 ▲
   Postes Windows (gpupdate)          Postes Linux (winbind, samba-gpupdate)
```

L'annuaire se réplique dans les deux sens entre les DC. SYSVOL (les fichiers des GPO) n'est pas répliqué par Samba :
il est recopié du DC de référence vers les autres. Les GPO se modifient donc toujours sur le DC de référence, celui où
OpenWebRSAT est installé.

## Fichiers et dossiers

| Emplacement | Contenu | Propriétaire, droits |
|---|---|---|
| `/opt/openwebrsat/` | Application (`lib`, `pages`, `public`, `tools`) | root, 755/644 |
| `/opt/openwebrsat/config.php` | Configuration (DC, domaine, délais de session, groupe administrateur de départ) | root:www-data, 640 |
| `/var/lib/openwebrsat/` | Sessions, `audit.log` (+ 5 rotations de 20 Mo), `roles.json`, `gpo-targets.json`, cache des modèles, limitation des connexions | www-data, 700 |
| `/var/lib/openwebrsat-maint/status.json` | Résultat de la dernière sauvegarde et des contrôles | root:www-data, 750 |
| `/etc/openwebrsat/backup.conf` | Planification des sauvegardes (lue ligne à ligne par root) | root:www-data, 664 |
| `/etc/openwebrsat/ca.pem` | CA Samba, pour vérifier le certificat LDAPS | root, 644 |
| `/var/backups/samba-ad/` | Sauvegardes `samba-backup-*.tar.bz2` | root:www-data, 750/640 |
| `/usr/local/sbin/openwebrsat-maint` | Service de maintenance | root, 755 |
| `/etc/apache2/sites-available/openwebrsat.conf` | Site HTTPS, réseaux autorisés, certificat | root |
| `/root/openwebrsat-backup/` | Copies de `config.php` avant chaque mise à jour | root |
| `/usr/local/sbin/samba-sysvol-sync`, `/etc/default/samba-sysvol-sync` | Second DC : synchronisation SYSVOL et clé utilisée | root |

## Services systemd

| Unité | Rôle |
|---|---|
| `samba-ad-dc.service` | Contrôleur de domaine Samba |
| `apache2.service` | Interface OpenWebRSAT |
| `openwebrsat-maint.timer` | Chaque heure à :05 ; sauvegarde et contrôles à l'heure prévue |
| `openwebrsat-maint.path` | Lance la maintenance demandée depuis l'interface |
| `samba-sysvol-sync.timer` | Second DC : copie de SYSVOL toutes les 5 minutes |

## Ports à ouvrir entre postes et DC

| Port | Protocole | Usage |
|---|---|---|
| 53 | TCP/UDP | DNS |
| 88, 464 | TCP/UDP | Kerberos, changement de mot de passe |
| 135, 49152-65535 | TCP | RPC (jonction, réplication) |
| 389, 636 | TCP/UDP | LDAP, LDAPS |
| 445 | TCP | SMB (SYSVOL, NETLOGON) |
| 123 | UDP | Heure (NTP) |
| 443 | TCP | OpenWebRSAT, depuis le réseau d'administration seulement |
| 22 | TCP | SSH du second DC vers le premier (synchronisation SYSVOL) |

## Rôles de l'outil

| Rôle | Peut | Ne peut pas |
|---|---|---|
| Administrateur | Tout | — |
| Support | Voir l'annuaire, réinitialiser un mot de passe, déverrouiller, activer ou désactiver un compte, modifier les coordonnées, simuler les GPO | Créer, déplacer, supprimer ; profil, script, UPN, « n'expire jamais » ; GPO, DNS, domaine, santé, audit |
| Lecture seule | Tout consulter (annuaire, GPO, DNS, domaine, santé, simulation) | Toute modification ; audit et rôles |

Un rôle de l'outil s'ajoute aux droits AD, il ne les remplace pas : un compte Support a aussi besoin de la délégation AD
sur ses OU (*Administration › Rôles › Délégation*).

## Organisation du code

```
install.sh              installation / mise à jour / migration depuis SambaWebAdmin
config.php              modèle de configuration (complété par install.sh)
lib/                    bibliothèques : AD (LDAP), Samba (samba-tool, smbclient), Gpo, Admx, RegPol, Dns,
                        Roles, Audit, Health, LinuxGpo, Prefs (lecteurs, imprimantes, groupes, scripts)…
pages/                  une page par écran (aduc, object, gpo, gpo_view, admx, dns, health, dcs, roles…)
public/                 racine web : index.php (routeur) et assets (CSS, JavaScript sans dépendance)
system/                 service de maintenance root et unités systemd
tools/                  install-samba-ad.sh (DC), join-linux-client.sh (postes Linux)
docs/                   documentation
```
