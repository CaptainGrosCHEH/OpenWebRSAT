# Contribuer à OpenWebRSAT

Merci de votre intérêt ! Le projet est écrit en PHP 8.1+ sans dépendance ni framework, pour pouvoir
être installé sur un contrôleur de domaine sans rien télécharger d'autre que les paquets de la distribution.

## Signaler un problème

Ouvrez une issue avec : la version (`VERSION`), la distribution et la version de Samba (`samba --version`),
ce que vous avez fait, ce que vous attendiez et ce qui s'est passé (message affiché, extrait de
`/var/log/apache2/openwebrsat-error.log`). Retirez noms de domaine, adresses IP et comptes réels si besoin.

Pour une faille de sécurité, suivez [SECURITY.md](SECURITY.md).

## Proposer une modification

1. Une branche par sujet, des commits courts et explicites.
2. Vérifiez avant d'ouvrir la pull request :
   ```bash
   find . -name '*.php' -print0 | xargs -0 -n1 php -l
   for f in public/assets/*.js; do node --check "$f"; done
   bash -n install.sh system/openwebrsat-maint tools/*.sh
   ```
   L'intégration continue refait ces vérifications.
3. Décrivez comment vous avez testé (idéalement sur un DC de test, jamais sur la production).

## Règles du code

- **Aucune commande via un shell** : `Samba::exec()` avec un tableau d'arguments ; les mots de passe passent par
  l'environnement. Toute valeur saisie qui part vers `samba-tool` passe par `Samba::checkArgs()`, tout nom de
  fichier vers `smbclient` par `Samba::q()`.
- **LDAP** : `ldap_escape()` pour les filtres et les DN.
- **HTML** : toute valeur affichée passe par `h()` ; pas de JavaScript ni de style en ligne (la CSP les bloque).
- **Écriture** : tout formulaire POST passe par `do_post()` (jeton CSRF et droit du rôle) ; une page nouvelle
  doit être déclarée dans `Roles::PAGES` et `Roles::WRITE`, sinon seuls les administrateurs peuvent écrire.
- **Audit** : toute modification de l'annuaire, des GPO, du DNS ou des réglages appelle `Audit::log()`.
- Interface et messages en français, clairs pour un administrateur non spécialiste.
