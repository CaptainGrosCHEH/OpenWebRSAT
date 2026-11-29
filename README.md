# OpenWebRSAT

[![CI](https://github.com/CaptainGrosCHEH/OpenWebRSAT/actions/workflows/ci.yml/badge.svg)](https://github.com/CaptainGrosCHEH/OpenWebRSAT/actions/workflows/ci.yml)
[![Licence : MIT](https://img.shields.io/badge/licence-MIT-blue.svg)](LICENSE)

**Console web pour administrer un domaine Samba AD** : l'équivalent web des outils RSAT de Windows
(*Utilisateurs et ordinateurs Active Directory*, *Gestionnaire DNS*, *Gestion des stratégies de groupe*),
installée directement sur le contrôleur de domaine. Interface en français.

*A French web console (PHP) to manage a Samba Active Directory domain: users & computers, DNS, Group Policy
(Windows and Linux clients), backups and domain controller health.*

> ⚠️ Outil d'administration : n'exposez jamais l'interface sur Internet. Voir [SECURITY.md](SECURITY.md).

## Ce que fait OpenWebRSAT

| Module | Fonctions |
|---|---|
| **Utilisateurs et ordinateurs** | Arborescence des OU, recherche, création (utilisateurs, groupes, ordinateurs, OU), copie d'un utilisateur, propriétés, mots de passe, activation, déverrouillage, membres de groupes, glisser-déposer avec « Annuler », menus clic droit, import et export CSV |
| **DNS** | Zones directes et inverses, enregistrements A, AAAA, CNAME, MX, TXT, PTR, SRV, NS |
| **Stratégies de groupe** | Création, liens (ordre, appliqué, blocage d'héritage), filtrage de sécurité, sauvegarde, copie, restauration, rapport imprimable |
| **Modèles d'administration** | Éditeur ADMX/ADML du magasin central (langue au choix), recherche, écriture conforme de `Registry.pol` |
| **Préférences Windows** | Lecteurs réseau, imprimantes, groupes locaux, scripts d'ouverture de session et de démarrage |
| **GPO Linux** | Chaque GPO est classée Windows, Linux ou les deux. Onglet Linux (`samba-gpupdate`) : sudo, ouverture de session, SSH, messages, fichiers, scripts de démarrage |
| **Simulation (RSoP)** | Quelles GPO s'appliquent à un utilisateur ou un ordinateur, et pourquoi |
| **Ménage** | Comptes inactifs, mots de passe sans expiration, ordinateurs obsolètes, groupes vides… avec actions groupées |
| **Santé et contrôleurs** | Services, DNS, heure, réplication, FSMO, cohérence SYSVOL entre DC, sauvegardes planifiées, assistant d'ajout d'un second DC |
| **Sécurité** | Rôles (Administrateur, Support, Lecture seule) liés à des groupes AD, délégation AD sur les OU, journal d'audit (copié dans journald) |

## Installation rapide

Prérequis : un contrôleur de domaine Samba AD sous **Debian 12/13** ou **Ubuntu 22.04/24.04** (PHP 8.1 ou plus).
Pas encore de DC ? Le script [`tools/install-samba-ad.sh`](tools/install-samba-ad.sh) en installe un.

```bash
# 1. Contrôleur de domaine (si besoin)
sudo bash tools/install-samba-ad.sh -r corp.lan -n dc1 -i 192.168.1.10 -f 192.168.1.1

# 2. OpenWebRSAT, sur ce DC
git clone https://github.com/CaptainGrosCHEH/OpenWebRSAT.git
cd OpenWebRSAT
sudo bash install.sh -a "192.168.1.0/24" -g "Domain Admins"
```

Ouvrez ensuite `https://<nom-du-dc>/` et connectez-vous avec un compte du groupe indiqué.

| Option d'`install.sh` | Rôle |
|---|---|
| `-a "réseaux"` | Réseaux autorisés à ouvrir l'interface (défaut : réseau local du DC) |
| `-g "groupe"` | Groupe AD administrateur de l'outil au premier démarrage (défaut : Domain Admins) |
| `-c cert.pem -k cle.key` | Certificat HTTPS à utiliser (défaut : celui déjà configuré, sinon auto-signé) |
| `-d dossier` | Dossier d'installation (défaut : `/opt/openwebrsat`) |
| `-y` | Pas de confirmation |

**Mise à jour** : `git pull` puis `sudo bash install.sh -y`. Les rôles, le journal d'audit, le certificat et les
réglages de sauvegarde sont conservés. Une installation sous l'ancien nom *SambaWebAdmin* est migrée automatiquement.

## Scripts fournis

| Script | Usage |
|---|---|
| [`install.sh`](install.sh) | Installe ou met à jour OpenWebRSAT sur un DC |
| [`tools/install-samba-ad.sh`](tools/install-samba-ad.sh) | Installe un premier DC Samba AD, ou joint un second DC (`-J`) avec synchronisation de SYSVOL |
| [`tools/join-linux-client.sh`](tools/join-linux-client.sh) | Joint un poste Debian/Ubuntu au domaine (winbind) et active les GPO Linux |

## Documentation

- [Mise en service](docs/mise-en-service.md) : premier DC, outil web, second DC, postes, recette
- [Entretien et dépannage](docs/entretien.md) : calendrier, mises à jour, sauvegardes, restauration
- [Audit de sécurité](docs/audit-securite.md) : constats et corrections
- [Architecture](docs/architecture.md) : composants, fichiers, services, ports

## Principe de sécurité

- Chaque action s'exécute **avec le compte de la personne connectée** (LDAPS, `samba-tool`, `smbclient`) : les droits AD
  s'appliquent, il n'y a ni compte de service ni `sudo`.
- Le mot de passe est chiffré en session (AES-256-GCM), la clé n'existe que dans un cookie `__Host-`, `HttpOnly`, `SameSite=Strict`.
- HTTPS, accès limité par adresse IP, jeton CSRF, CSP stricte, limitation des tentatives de connexion, sessions limitées dans le temps.
- Seul le service de maintenance (sauvegardes, contrôles) tourne en root, confiné par systemd ; l'interface ne fait que le déclencher.

## Limites

- Paramètres de sécurité (`GptTmpl.inf`), déploiement de logiciels et filtres WMI : à faire avec GPMC.
- Samba ne réplique pas SYSVOL : avec plusieurs DC, modifiez les GPO sur le DC de référence (recopié toutes les 5 minutes).
- Pas de gestion des sites et services.

## Contribuer

Les signalements et propositions sont bienvenus : voir [CONTRIBUTING.md](CONTRIBUTING.md).
Pour une faille de sécurité, suivez [SECURITY.md](SECURITY.md) (pas d'issue publique).

## Licence

[MIT](LICENSE). OpenWebRSAT n'est affilié ni à Microsoft ni au projet Samba.
