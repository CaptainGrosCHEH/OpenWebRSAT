# Entretien et dépannage

L'essentiel de l'entretien prend 5 minutes par semaine : un coup d'œil à la page *Santé du DC*, un contrôle des
sauvegardes et les mises à jour. La sauvegarde automatique tourne chaque nuit à 2 h 05, avec 7 sauvegardes
conservées par défaut.

## Calendrier

| Fréquence | Tâche | Où |
|---|---|---|
| Chaque semaine | *Santé du DC* entièrement verte, dernière sauvegarde de moins de 24 h | Santé du DC |
| Chaque semaine | Avec plusieurs DC : réplication réussie et SYSVOL cohérent | Contrôleurs de domaine › Vérifier la cohérence SYSVOL |
| Chaque semaine | Copier la dernière sauvegarde hors du DC (NAS ou disque chiffré) | `/var/backups/samba-ad` |
| Chaque mois | Mises à jour système et Samba, un DC après l'autre | `apt update && apt full-upgrade`, redémarrage |
| Chaque mois | Comptes inactifs, mots de passe sans expiration, groupes vides, ordinateurs obsolètes | Ménage |
| Chaque mois | Relire le journal d'audit (connexions refusées, sauvegardes téléchargées) | Administration › Journal d'audit |
| Chaque trimestre | Revoir les membres de Domain Admins et des groupes de rôles de l'outil | Administration › Rôles |
| Chaque trimestre | Test de restauration sur une VM isolée | Hyperviseur |
| Chaque année | Renouveler le certificat HTTPS avant son expiration | `install.sh -c … -k …` |

## Mettre à jour

- **Système et Samba** : mettez à jour un DC, redémarrez-le, vérifiez *Santé du DC*, puis passez au suivant.
  Ne laissez pas deux DC sur des versions majeures de Samba différentes plus de quelques jours.
- **OpenWebRSAT** : `git pull` dans le dépôt cloné, puis `sudo bash install.sh -y`. L'application est recopiée
  proprement, `config.php` est régénéré (l'ancien est gardé dans `/root/openwebrsat-backup/`), et les rôles, le journal,
  le classement des GPO, le certificat, les réseaux autorisés et les réglages de sauvegarde sont conservés.
- **Depuis SambaWebAdmin** (ancien nom) : même commande ; `install.sh` détecte l'ancienne installation, reprend ses
  données et retire ses services. Les utilisateurs doivent se reconnecter.

## Sauvegardes

- **Réglages** : *Santé du DC › Sauvegardes* (heure, jours, nombre conservé, dossier). Le dossier doit être un
  sous-dossier de `/var/backups`, `/srv`, `/mnt`, `/media` ou `/backup`.
- **Contenu** : chaque archive `samba-backup-*.tar.bz2` contient l'annuaire complet, avec les empreintes de tous les
  mots de passe, et SYSVOL. Traitez-la comme un secret. Chaque téléchargement depuis l'outil est journalisé.
- **Instantanés de VM** : ils complètent la sauvegarde Samba sans la remplacer. Avec plusieurs DC, ne restaurez jamais
  un instantané ancien d'un seul DC : l'annuaire deviendrait incohérent.

## Restaurer le domaine

Cette procédure sert seulement si tous les DC sont perdus. Si un DC sur deux est perdu, réinstallez-le avec
`install-samba-ad.sh -J` : il se resynchronise depuis l'autre.

1. Machine neuve, de préférence avec le même nom et la même adresse IP ; installez les paquets Samba sans provisionner.
2. Copiez l'archive, puis :
   `samba-tool domain backup restore --backup-file=samba-backup-….tar.bz2 --newservername=dc1 --targetdir=/var/lib/samba-restore`
3. Démarrez Samba avec `samba -s /var/lib/samba-restore/etc/smb.conf`, ou recopiez la configuration restaurée aux
   emplacements standards.
4. Vérifiez avec `samba-tool dbcheck --cross-ncs` et `samba-tool ntacl sysvolreset`, puis réinstallez OpenWebRSAT.
5. Réinstallez les autres DC en mode `-J`.

## Surveiller sans ouvrir l'outil

```bash
journalctl -u openwebrsat-maint -u openwebrsat-maint-request   # sauvegardes et contrôles
journalctl -t openwebrsat --since today                        # journal d'audit (copie système)
systemctl status samba-sysvol-sync.timer                       # second DC : synchronisation SYSVOL
cat /var/lib/samba/sysvol-sync.last                            # dernière synchronisation réussie
samba-tool drs showrepl --summary                              # réplication, sur chaque DC
sudo /usr/local/sbin/openwebrsat-maint request                 # sauvegarde + contrôles immédiats
```

## Dépannage

Dans la plupart des cas, la cause est le DNS ou l'heure : vérifiez-les en premier. Le détail technique des erreurs est
dans `/var/log/apache2/openwebrsat-error.log`.

| Symptôme | Cause probable | Solution |
|---|---|---|
| Le DC ne répond plus au ping après l'installation | Conflit d'adresse IP | Changer l'adresse du DC ou de l'autre appareil |
| « Identifiant ou mot de passe incorrect » alors qu'il est bon | Compte verrouillé, mot de passe expiré, heure décalée | *Santé du DC › Heure* ; déverrouiller ; `samba-tool user setpassword` |
| « Trop de tentatives échouées » | 8 échecs par identifiant ou 20 par adresse IP en 15 minutes | Attendre 15 minutes, ou supprimer `/var/lib/openwebrsat/login-throttle.json` |
| « Votre compte n'appartient à aucun groupe autorisé » | Aucun rôle pour ce compte | *Administration › Rôles*, ou supprimer `roles.json` pour revenir au groupe de `config.php` |
| Page blanche ou erreur 500 | Erreur PHP | `/var/log/apache2/openwebrsat-error.log` |
| « Valeur refusée : ne doit pas commencer par un tiret » | Protection contre l'injection d'options `samba-tool` | Retirer le tiret initial |
| « Nom de fichier refusé » | Le nom contient `"`, `;` ou commence par `!` | Renommer le fichier |
| `\\dc1.corp.lan\SYSVOL` refusé depuis un PC hors domaine | Chemins UNC renforcés, compte non qualifié | Nom DNS complet et compte `Administrator@corp.lan` |
| Modèles d'administration en anglais | Dossier de langue absent ou en minuscules (`fr-fr`) | Choisir la langue dans l'onglet ; l'outil accepte les deux casses |
| Droits SYSVOL signalés en erreur | ACL différentes de celles attendues | `samba-tool ntacl sysvolreset`, puis « Lancer les contrôles » |
| GPO différentes entre DC | Synchronisation arrêtée, ou GPO modifiée sur le second DC | `systemctl start samba-sysvol-sync` sur le second DC, puis vérifier la cohérence |
| Synchronisation SYSVOL en échec après réinstallation du premier DC | Clé SSH absente du premier DC | Relancer `install-samba-ad.sh -J` sur le second DC |
| Poste Linux : `id <utilisateur>` ne répond pas | DNS du poste, ou winbind arrêté | `resolvectl status`, `wbinfo -t`, `systemctl restart winbind` |
| Poste Linux : GPO non appliquées | Poste hors de l'OU liée, `apply group policies` désactivé | `sudo samba-gpupdate --rsop`, puis `sudo samba-gpupdate --force -d 3` |
| Poste Linux : règle sudo ignorée (Ubuntu 25.10+) | Joker `*` non géré par sudo-rs | Réécrire la règle sans joker, ou `update-alternatives --config sudo` |
| Arborescence repliée après une action | Ancienne version de `app.js` en cache | Ctrl+F5 |
