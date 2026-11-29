# Politique de sécurité

## Signaler une faille

N'ouvrez pas d'issue publique. Utilisez le signalement privé de GitHub :
onglet **Security › Report a vulnerability** du dépôt
[CaptainGrosCHEH/OpenWebRSAT](https://github.com/CaptainGrosCHEH/OpenWebRSAT/security/advisories/new).

Indiquez la version (`VERSION`), la distribution, les étapes pour reproduire et l'impact constaté.
Une première réponse est visée sous 7 jours ; un correctif et un avis de sécurité sont publiés ensemble.

## Versions maintenues

| Version | Correctifs de sécurité |
|---|---|
| 1.x | Oui |
| SambaWebAdmin (ancien nom) | Non : mettez à jour vers OpenWebRSAT (`install.sh` migre l'installation) |

## Modèle de sécurité

- OpenWebRSAT est un outil d'**administration interne**. Il doit rester accessible uniquement depuis un réseau
  d'administration (option `-a` d'`install.sh`), jamais depuis Internet.
- Toute action s'exécute avec les identifiants de la personne connectée : l'outil ne possède aucun droit propre
  sur le domaine. Les rôles de l'outil (Administrateur, Support, Lecture seule) **restreignent** ce que l'interface
  propose ; ils ne donnent jamais plus que les droits AD du compte.
- Le compte du serveur web (`www-data`) ne possède aucun privilège système. Seul le service
  `openwebrsat-maint` (sauvegardes, contrôles) tourne en root, confiné par systemd ; il lit sa configuration
  ligne à ligne sans jamais l'exécuter.
- Un administrateur du domaine reste tout-puissant : les failles qui exigent déjà ce niveau de droits sont
  corrigées (défense en profondeur), mais classées avec une gravité réduite.

## Dans le périmètre

Contournement de l'authentification, des rôles, du CSRF ; injection (LDAP, commandes, fichiers SMB, XSS) ;
élévation de privilèges vers root ou vers un compte AD ; fuite d'identifiants ou de sauvegardes.

## Hors périmètre

Failles de Samba, PHP, Apache ou de la distribution (à signaler à leurs projets), attaques qui supposent
un accès root au DC, et interfaces exposées sur Internet contre la recommandation ci-dessus.

Le dernier audit est décrit dans [docs/audit-securite.md](docs/audit-securite.md).
