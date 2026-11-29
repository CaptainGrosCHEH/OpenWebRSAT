# Audit de sécurité

Deux audits complets du code ont été menés : le 22/11/2026 (sous le nom SambaWebAdmin) et le 29/11/2026, après le
renommage en OpenWebRSAT (version 1.0.0). **Aucune faille connue ne reste ouverte.** Les quatre risques restants
tiennent à la conception et sont acceptés ci-dessous.

**Périmètre** : 48 fichiers PHP, 4 scripts JavaScript, `install.sh`, le service root `openwebrsat-maint` et ses unités
systemd, `tools/install-samba-ad.sh` et `tools/join-linux-client.sh`.

**Méthode** : relecture de tout le code, puis tests dans un navigateur (Chrome, Playwright) sur un annuaire et des
commandes Samba simulés : rôles, CSRF, tentatives d'injection, archives piégées, export CSV, limitation des connexions.
Le comportement réel de Samba (`samba-tool`, `smbclient`, jonctions) se valide avec la recette de
[mise-en-service.md](mise-en-service.md).

## Bilan

| Gravité | Trouvés | Corrigés | Restants |
|---|---|---|---|
| Importante | 2 | 2 | 0 |
| Moyenne | 8 | 8 | 0 |
| Faible | 18 | 14 | 4 (acceptés) |
| Information | 1 | 1 | 0 |

## Second audit — 29/11/2026 (OpenWebRSAT 1.0.0)

| # | Gravité | Constat | Correction |
|---|---|---|---|
| B1 | Moyenne | Une page absente de la table des droits d'écriture acceptait les formulaires de tout utilisateur connecté (aucune page concernée aujourd'hui, mais une page ajoutée plus tard l'aurait été). | Refus par défaut : sans déclaration, seuls les administrateurs peuvent écrire. |
| B2 | Moyenne | Une mise à jour recopiait l'application par-dessus l'ancienne : un fichier supprimé d'une version restait installé et accessible. | Les dossiers de l'application sont vidés avant la copie. |
| B3 | Faible | Un retour à la ligne dans les paramètres d'un script de GPO ajoutait des lignes au fichier `scripts.ini`. | Caractères de contrôle remplacés par une espace. |
| B4 | Faible | Chaque mise à jour remettait le certificat auto-signé et effaçait le certificat configuré. | Certificat et réseaux autorisés repris de l'installation existante ; options `-c` et `-k`. |
| B5 | Faible | Les options d'`install.sh` (`-a`, `-g`, `-d`) étaient écrites telles quelles dans la configuration Apache et PHP. | Formats vérifiés (réseaux, nom de groupe sans `\` ni caractère de contrôle, chemin absolu). |
| B6 | Faible | Une simple URL (lien, image sur une autre page) pouvait déconnecter l'utilisateur. | Déconnexion uniquement par formulaire avec jeton CSRF. |
| B7 | Faible | Cookies de session sans préfixe `__Host-` : un sous-domaine aurait pu en imposer un. | Préfixe `__Host-` en HTTPS. |
| B8 | Faible | Le service de maintenance root n'était pas confiné. | `NoNewPrivileges`, `ProtectSystem=full`, `ProtectHome`, `PrivateTmp`, `RestrictSUIDSGID`, `UMask=0027`… |
| B9 | Faible | Les copies de `config.php` faites à chaque mise à jour restaient dans le dossier de l'application, lisibles par tous. | Copiées dans `/root/openwebrsat-backup/`. |
| B10 | Information | Les exemples des scripts contenaient un domaine et une adresse IP réels, à ne pas publier. | Remplacés par `corp.lan` / `192.168.1.10`. |

## Premier audit — 22/11/2026 (SambaWebAdmin)

| # | Gravité | Constat | Correction |
|---|---|---|---|
| A1 | Importante | Un nom de fichier contenant `"` et `;` permettait d'enchaîner des commandes `smbclient`, dont `!` qui exécute une commande sur le DC. | Noms contrôlés (`Samba::q()`) et commande complète vérifiée avant exécution. |
| A2 | Importante | Une valeur commençant par un tiret était lue comme une option de `samba-tool` : `-Hldap://autre-serveur` y aurait envoyé l'authentification de l'administrateur. | Toute valeur commençant par `-` ou contenant un caractère de contrôle est refusée (`Samba::checkArgs()`). |
| A3 | Moyenne | Le service root écrivait son état dans un dossier modifiable par le serveur web (lien symbolique → écrasement d'un fichier système). | État écrit dans `/var/lib/openwebrsat-maint`, propriété de root. |
| A4 | Moyenne | Le dossier de sauvegarde choisi dans l'interface pouvait être un dossier existant (`/srv`, `/mnt`) dont root changeait les droits. | Sous-dossier obligatoire, liens refusés, droits modifiés seulement sur un dossier créé par le service. |
| A5 | Moyenne | La restauration d'une GPO acceptait des archives avec liens symboliques ou chemins sortant de l'archive. | Archive listée avant extraction ; liens, fichiers spéciaux, chemins absolus ou `..`, plus de 5 000 fichiers refusés. |
| A6 | Moyenne | La limitation des tentatives de connexion était liée à la session (contournée en jetant le cookie). | Limitation côté serveur : 20 échecs par adresse IP, 8 par identifiant, en 15 minutes. |
| A7 | Moyenne | Les exports CSV recopiaient tel quel un champ commençant par `=`, `+`, `-` ou `@` (formule exécutée à l'ouverture dans Excel ; un utilisateur peut modifier son propre téléphone). | Cellules préfixées d'une apostrophe, retirée à l'import ; mots de passe générés sans symbole en tête. |
| A8 | Moyenne | Le rôle Support pouvait modifier script d'ouverture de session, profil, dossier de base, UPN et « le mot de passe n'expire jamais ». | Support limité aux coordonnées ; le reste est réservé aux administrateurs. |
| A9 | Faible | CSP incomplète, pages conservées dans le cache du navigateur. | CSP complétée, `Cache-Control: no-store`, `Permissions-Policy`. |
| A10 | Faible | Pas de durée maximale de session. | 10 h maximum (`session_max`), en plus de 30 minutes d'inactivité. |
| A11 | Faible | Journal d'audit modifiable par le compte du serveur web. | Copie de chaque entrée dans journald (`journalctl -t openwebrsat`). |
| A12 | Faible | Téléchargement d'une sauvegarde complète non journalisé. | Journalisé. |
| A13 | Faible | La clé SSH du second DC donnait un accès root complet au premier. | Remplacée par une clé limitée à la lecture de SYSVOL (`rrsync -ro`). |
| A14 | Faible | Le rôle Support pouvait lister les GPO par l'API. | API réservée aux rôles qui voient les GPO. |
| A15 | Faible | Apache affichait sa version et acceptait `TRACE`. | `ServerTokens Prod`, `ServerSignature Off`, `TraceEnable Off`. |

## Risques acceptés

| # | Risque | Pourquoi il est accepté | Ce que vous pouvez faire |
|---|---|---|---|
| R1 | Pendant l'installation d'un DC, le mot de passe `Administrator` passe en argument de `samba-tool` (visible par `ps` quelques secondes). | Serveur neuf, sans autre utilisateur. | Évitez l'option `-p` de `join-linux-client.sh`, qui le garde dans l'historique du shell. |
| R2 | Les sauvegardes complètes (avec les empreintes des mots de passe) sont lisibles par le serveur web, pour être téléchargeables. | Téléchargement réservé aux administrateurs et journalisé. | `chmod 600` sur les sauvegardes : le téléchargement depuis l'outil cesse alors de fonctionner. |
| R3 | Certificat HTTPS auto-signé par défaut. | Aucun certificat ne peut être fourni d'office. | `install.sh -c cert.pem -k cle.key` avec un certificat de votre autorité interne. |
| R4 | La limitation par identifiant permet à un tiers de bloquer l'accès d'un compte à l'outil pendant 15 minutes. | Le compte AD n'est pas verrouillé ; le blocage s'arrête seul. | Aucune action nécessaire. |

## Points vérifiés sans anomalie

- **Authentification** : LDAPS avec le compte de l'utilisateur, bind anonyme refusé, certificat de l'annuaire vérifié
  quand la CA Samba est installée.
- **Mot de passe en session** : chiffré en AES-256-GCM, clé uniquement dans un cookie `HttpOnly`, `Secure`,
  `SameSite=Strict` ; identifiant de session régénéré à la connexion.
- **CSRF** : jeton obligatoire sur tous les formulaires et sur l'API d'actions.
- **Contrôle d'accès** : rôle vérifié côté serveur pour chaque page, action et opération d'API ; une opération d'API
  non répertoriée exige le droit de gestion des objets.
- **Injections** : filtres et DN LDAP échappés ; commandes lancées sans shell, arguments en tableau, mot de passe dans
  l'environnement ; XML des préférences échappé ; cache des modèles désérialisé sans objets.
- **Affichage** : sorties HTML et JavaScript échappées, aucun script en ligne (interdit par la CSP).
- **Fichiers** : configuration en 640 `root:www-data`, dossier de travail et sessions en 700, configuration du service
  root lue ligne à ligne sans être exécutée.

## Recommandations d'exploitation

1. Activer une stratégie de verrouillage des comptes AD (par exemple 10 essais, 15 minutes).
2. Limiter l'accès à l'interface au réseau d'administration (`install.sh -a`).
3. Copier chaque nuit une sauvegarde hors du DC, sur un support chiffré.
4. Réserver le rôle Administrateur de l'outil à un groupe dédié, le moins peuplé possible.
5. Activer sur GitHub le signalement privé des failles (*Settings › Code security › Private vulnerability reporting*).
