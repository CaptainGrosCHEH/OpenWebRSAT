# Journal des versions

Format inspiré de [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/), versions [SemVer](https://semver.org/lang/fr/).

## [1.0.0] — 2026-11-29

Première version publique, sous le nom **OpenWebRSAT** (anciennement SambaWebAdmin).

### Modifié
- Nouveau nom : chemins `/opt/openwebrsat`, `/var/lib/openwebrsat`, `/etc/openwebrsat`, services `openwebrsat-maint`,
  site Apache `openwebrsat`, journal système `openwebrsat`.
- `install.sh` migre automatiquement une installation SambaWebAdmin (données, certificat, réseaux autorisés) et
  retire ses anciens services.
- `install.sh` : options `-c` / `-k` pour le certificat HTTPS, conservé d'une mise à jour à l'autre ; copie propre de
  l'application à chaque mise à jour.

### Sécurité
- Second audit complet (voir [docs/audit-securite.md](docs/audit-securite.md)) : refus d'écriture par défaut,
  déconnexion par formulaire uniquement, cookies `__Host-`, service root confiné par systemd, validation des options
  d'installation, nettoyage des paramètres de scripts de GPO.
- Corrections du premier audit (22/11/2026) incluses : injections `smbclient` et `samba-tool`, archives de GPO piégées,
  écriture root dans un dossier du serveur web, limitation des connexions, exports CSV, droits du rôle Support.

### Fonctions (reprises de SambaWebAdmin)
- Utilisateurs et ordinateurs, DNS, stratégies de groupe, éditeur de modèles ADMX, préférences Windows,
  GPO Linux, simulation RSoP, ménage, santé et contrôleurs de domaine, rôles, journal d'audit.
- Scripts `tools/install-samba-ad.sh` (premier DC, second DC `-J`) et `tools/join-linux-client.sh`.
