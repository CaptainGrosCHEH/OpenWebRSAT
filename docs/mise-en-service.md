# Mise en service

Comptez environ une heure pour le premier contrôleur de domaine (DC) et l'outil, puis 30 minutes par DC supplémentaire.
Les exemples utilisent le domaine `corp.lan` (NetBIOS `CORP`), un premier DC `dc1.corp.lan` en `192.168.1.10`
et une passerelle `192.168.1.1` : remplacez-les par vos valeurs.

## 1. Préparer le serveur

- **Système** : VM ou conteneur LXC (Proxmox…), Debian 12/13 ou Ubuntu 22.04/24.04 neuf, 2 vCPU, 2 Go de RAM, 20 Go de disque.
- **Réseau** : une adresse IP fixe libre. Vérifiez-la avant l'installation (`ping` ne doit pas répondre) : un conflit
  d'adresse rend le DC injoignable.
- **Heure** : correcte. Kerberos tolère 5 minutes d'écart.
- **Conteneur LXC** : privilégié de préférence. Samba AD a besoin des attributs étendus et des ACL du système de fichiers,
  souvent bloqués dans un conteneur non privilégié ; une VM évite la question.

## 2. Installer le premier contrôleur de domaine

```bash
sudo bash tools/install-samba-ad.sh -r corp.lan -n dc1 -i 192.168.1.10 -f 192.168.1.1
```

Le script demande le mot de passe `Administrator` (8 caractères minimum, avec au moins 3 types parmi majuscules,
minuscules, chiffres et symboles), puis affiche un bilan de vérifications. Toutes doivent être vertes avant de continuer.

## 3. Installer OpenWebRSAT sur ce DC

```bash
git clone https://github.com/CaptainGrosCHEH/OpenWebRSAT.git
cd OpenWebRSAT
sudo bash install.sh -a "192.168.1.0/24" -g "Domain Admins"
```

- `-a` limite l'accès à votre réseau d'administration ; `-g` désigne le groupe administrateur de départ.
- Ouvrez `https://dc1.corp.lan/` et connectez-vous avec `Administrator`.
- **Certificat** : par défaut, un certificat auto-signé est utilisé. Pour le vôtre (autorité interne) :
  `sudo bash install.sh -y -c /etc/ssl/certs/dc1.pem -k /etc/ssl/private/dc1.key`. Il est conservé lors des mises à jour.

## 4. Premiers réglages dans l'outil

1. **Domaine › Stratégie de mots de passe** : longueur, durée de validité et verrouillage (par exemple 10 essais, 15 minutes).
2. **Administration › Rôles** : créez un groupe dédié (par exemple « Admins OpenWebRSAT ») avec le rôle Administrateur ;
   ajoutez Support et Lecture seule si besoin, avec la délégation AD sur les OU concernées.
3. **Santé du DC** : vérifiez l'heure et le dossier des sauvegardes, puis « Sauvegarder maintenant ».
4. **GPO › Modèles d'administration** : copiez les modèles ADMX Windows (avec le dossier de langue, par exemple `fr-FR`)
   dans le magasin central `\\dc1.corp.lan\SYSVOL\corp.lan\Policies\PolicyDefinitions`, puis chargez les modèles Samba
   si vous avez des postes Linux.

## 5. Ajouter un second DC (recommandé)

1. Préparez un second serveur comme à l'étape 1 (par exemple `dc2` en `192.168.1.11`).
2. Sur le premier DC, installez SSH : `apt install openssh-server`. Le mot de passe root sera demandé une fois.
3. Ouvrez **Contrôleurs de domaine**, remplissez l'assistant et exécutez la commande générée sur le second serveur :
   ```bash
   sudo bash install-samba-ad.sh -J -s 192.168.1.10 -r corp.lan -n dc2 -i 192.168.1.11 -f 192.168.1.1
   ```
   La clé SSH utilisée ensuite est limitée à la lecture de SYSVOL sur le premier DC (`rrsync -ro`).
4. De retour sur **Contrôleurs de domaine** : le DC apparaît avec une réplication réussie. Cliquez sur
   « Vérifier la cohérence SYSVOL ».
5. Dans votre DHCP, donnez aux postes les deux DNS : `192.168.1.10` puis `192.168.1.11`.

## 6. Joindre les postes

- **Windows** : DNS = adresses des DC, puis *Paramètres › Système › Informations système › Domaine ou groupe de travail*
  › Domaine `corp.lan`, avec un compte autorisé à joindre des postes.
- **Linux (Debian, Ubuntu, Mint…)** :
  ```bash
  sudo bash join-linux-client.sh -r corp.lan -s 192.168.1.10 -a "Domain Admins" -o Linux
  ```
  L'OU `Linux` doit exister. Classez ensuite les GPO qui s'y appliquent en « Linux ».

## 7. Recette

- [ ] La page *Santé du DC* est entièrement verte, y compris les droits SYSVOL et `dbcheck`.
- [ ] Une sauvegarde manuelle se termine et apparaît dans la liste.
- [ ] Créer, déplacer, désactiver puis supprimer un utilisateur de test : chaque action apparaît dans le journal d'audit
      et dans `journalctl -t openwebrsat`.
- [ ] Une GPO de test liée à une OU de test, avec un paramètre : sur un poste Windows, `gpupdate /force` puis
      `gpresult /r` la montrent.
- [ ] Copier puis supprimer cette GPO de test, puis la restaurer depuis une sauvegarde.
- [ ] Un compte du rôle Support ne voit ni les GPO ni le DNS, et peut réinitialiser un mot de passe dans son OU déléguée.
- [ ] Avec deux DC : arrêter le premier, puis ouvrir une session sur un poste ; elle fonctionne grâce au second.
- [ ] Poste Linux : `id <utilisateur>` répond, `sudo samba-gpupdate --rsop` liste les GPO Linux.
