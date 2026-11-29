#!/usr/bin/env bash
# =============================================================================
#  join-linux-client.sh
#  Joint un poste Debian / Ubuntu à un domaine Samba AD (ou Windows AD) avec
#  winbind, active les comptes du domaine et les GPO Linux (samba-gpupdate).
#
#  Usage :
#    sudo bash join-linux-client.sh -r corp.lan -s 192.168.1.10
#    sudo bash join-linux-client.sh -r corp.lan -s 192.168.1.10 -a "Domain Admins" -g Informatique -o Linux
#
#  Options :
#    -r REALM     Domaine AD (ex: corp.lan)                         [obligatoire]
#    -s IP        IP d'un contrôleur de domaine (DNS + heure)      [obligatoire]
#    -d DOMAIN    Nom NetBIOS du domaine (défaut : 1re partie du domaine, ex: HOME)
#    -n NOM       Renommer le poste (15 caractères max)
#    -u COMPTE    Compte autorisé à joindre des postes (défaut : Administrator)
#    -p MOTDEPASSE  Mot de passe de ce compte (sinon demandé)
#    -o OU        OU où créer le compte du poste, ex: "Linux" ou "Paris/Linux"
#    -g GROUPE    Seuls les membres de ce groupe AD peuvent ouvrir une session
#    -a GROUPE    Les membres de ce groupe AD ont sudo (ex: "Domain Admins")
#    -N           Ne pas activer les GPO Linux
#    -y           Ne pas demander de confirmation
#    -h           Aide
# =============================================================================
if [ -z "${BASH_VERSION:-}" ]; then exec bash "$0" "$@"; fi
set -Eeuo pipefail

C_0=$'\e[0m'; C_B=$'\e[1m'; C_G=$'\e[32m'; C_Y=$'\e[33m'; C_R=$'\e[31m'; C_C=$'\e[36m'
info() { echo "${C_C}➜${C_0} $*"; }
ok()   { echo "${C_G}✔${C_0} $*"; }
warn() { echo "${C_Y}⚠${C_0} $*" >&2; }
die()  { echo "${C_R}✘ $*${C_0}" >&2; exit 1; }
trap 'die "Erreur ligne $LINENO : $BASH_COMMAND"' ERR
usage() { sed -n '2,24p' "$0" | sed 's/^# \{0,1\}//'; exit 0; }

REALM=""; DC_IP=""; DOMAIN=""; NEWNAME=""; ADMIN="Administrator"; PASS=""; OU=""; LOGIN_GROUP=""; SUDO_GROUP=""
GPO=1; ASSUME_YES=0
while getopts ":r:s:d:n:u:p:o:g:a:Nyh" o; do
  case $o in
    r) REALM="$OPTARG" ;; s) DC_IP="$OPTARG" ;; d) DOMAIN="$OPTARG" ;; n) NEWNAME="$OPTARG" ;;
    u) ADMIN="$OPTARG" ;; p) PASS="$OPTARG" ;; o) OU="$OPTARG" ;; g) LOGIN_GROUP="$OPTARG" ;; a) SUDO_GROUP="$OPTARG" ;;
    N) GPO=0 ;; y) ASSUME_YES=1 ;; h) usage ;;
    :) die "L'option -$OPTARG attend une valeur." ;; *) die "Option inconnue : -$OPTARG (voir -h)" ;;
  esac
done

[[ $EUID -eq 0 ]] || die "À lancer en root (sudo)."
command -v apt-get >/dev/null || die "Ce script prend en charge Debian, Ubuntu et dérivées (apt)."
[[ -n "$REALM" ]] || read -r -p "Domaine AD (ex: corp.lan) : " REALM
[[ -n "$DC_IP" ]] || read -r -p "IP d'un contrôleur de domaine : " DC_IP
REALM_LC="${REALM,,}"; REALM_UC="${REALM^^}"
[[ "$REALM_LC" =~ ^[a-z0-9-]+(\.[a-z0-9-]+)+$ ]] || die "Domaine invalide : $REALM"
[[ "$DC_IP" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}$ ]] || die "IP du DC invalide : $DC_IP"
DOMAIN="${DOMAIN:-${REALM_LC%%.*}}"; DOMAIN="${DOMAIN^^}"
[[ ${#DOMAIN} -le 15 ]] || die "Nom NetBIOS trop long (15 max) : précisez -d."
if [[ -n "$NEWNAME" ]]; then
  NEWNAME="${NEWNAME,,}"
  [[ "$NEWNAME" =~ ^[a-z0-9][a-z0-9-]{0,14}$ ]] || die "Nom de poste invalide (lettres, chiffres, tirets ; 15 max)."
fi
SHORT="${NEWNAME:-$(hostname -s)}"; SHORT="${SHORT,,}"
[[ ${#SHORT} -le 15 ]] || die "Le nom du poste « $SHORT » dépasse 15 caractères : renommez-le avec -n."
FQDN="${SHORT}.${REALM_LC}"

for port in 53 88 389 445; do
  timeout 3 bash -c "</dev/tcp/$DC_IP/$port" 2>/dev/null || die "Le DC $DC_IP ne répond pas sur le port $port."
done

echo
echo "${C_B}Jonction de ce poste au domaine${C_0}"
echo "  Poste      : ${FQDN}"
echo "  Domaine    : ${REALM_LC} (${DOMAIN}) via ${DC_IP}"
echo "  Compte     : ${ADMIN}${OU:+   — OU : $OU}"
echo "  Connexion  : ${LOGIN_GROUP:-tous les comptes du domaine}"
echo "  sudo       : ${SUDO_GROUP:-aucun groupe du domaine}"
echo "  GPO Linux  : $( ((GPO)) && echo activées || echo désactivées )"
if (( ! ASSUME_YES )); then read -r -p "Continuer ? [o/N] " a; [[ "${a,,}" =~ ^(o|oui|y|yes)$ ]] || exit 0; fi
if [[ -z "$PASS" ]]; then read -r -s -p "Mot de passe de ${DOMAIN}\\${ADMIN} : " PASS; echo; fi
[[ -n "$PASS" ]] || die "Mot de passe vide."

BK="/root/join-ad-backup-$(date +%Y%m%d-%H%M%S)"; mkdir -p "$BK"
for f in /etc/hosts /etc/hostname /etc/resolv.conf /etc/krb5.conf /etc/samba/smb.conf /etc/nsswitch.conf /etc/security/pam_winbind.conf; do
  [[ -e "$f" ]] && cp -a "$f" "$BK/" || true
done

# ---------- Nom du poste ------------------------------------------------------
if [[ -n "$NEWNAME" ]]; then hostnamectl set-hostname "$NEWNAME" 2>/dev/null || echo "$NEWNAME" > /etc/hostname; hostname "$NEWNAME"; fi
MYIP="$(ip -o route get "$DC_IP" 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src"){print $(i+1); exit}}')"
sed -i -E "/[[:space:]]${SHORT}([[:space:]]|$)/d" /etc/hosts
sed -i "/^127\.0\.0\.1[[:space:]]/a ${MYIP:-127.0.1.1}\t${FQDN}\t${SHORT}" /etc/hosts
grep -q "[[:space:]]${FQDN}[[:space:]]" /etc/hosts || printf '%s\t%s\t%s\n' "${MYIP:-127.0.1.1}" "$FQDN" "$SHORT" >> /etc/hosts
ok "Nom du poste : ${FQDN}"

# ---------- DNS : le DC doit être le serveur DNS du poste ---------------------
info "Configuration du DNS (${DC_IP})"
if systemctl is-active --quiet systemd-resolved; then
  mkdir -p /etc/systemd/resolved.conf.d
  printf '[Resolve]\nDNS=%s\nDomains=%s\n' "$DC_IP" "$REALM_LC" > /etc/systemd/resolved.conf.d/ad-domain.conf
  systemctl restart systemd-resolved
else
  if [[ -L /etc/resolv.conf ]]; then rm -f /etc/resolv.conf; fi
  printf '# Écrit par join-linux-client.sh\nsearch %s\nnameserver %s\n' "$REALM_LC" "$DC_IP" > /etc/resolv.conf
  systemctl is-active --quiet NetworkManager && warn "NetworkManager peut réécrire /etc/resolv.conf : mettez aussi ${DC_IP} comme DNS dans la connexion réseau."
fi

# ---------- Paquets -----------------------------------------------------------
info "Installation de winbind et Kerberos…"
export DEBIAN_FRONTEND=noninteractive
debconf-set-selections <<EOF
krb5-config krb5-config/default_realm string ${REALM_UC}
krb5-config krb5-config/add_servers_realm string ${REALM_UC}
krb5-config krb5-config/read_conf boolean true
EOF
apt-get update -qq
PKGS=(winbind libnss-winbind libpam-winbind krb5-user samba-common-bin dnsutils)
(( GPO )) && PKGS+=(python3-samba)
apt-get install -y -qq "${PKGS[@]}" >/dev/null
if (( GPO )) && ! command -v samba-gpupdate >/dev/null; then
  apt-get install -y -qq samba >/dev/null || true          # samba-gpupdate est fourni avec le paquet samba sur certaines versions
  systemctl disable --now smbd nmbd >/dev/null 2>&1 || true # inutiles sur un simple poste
fi
ok "Paquets installés"

host -t SRV "_ldap._tcp.${REALM_LC}." >/dev/null 2>&1 \
  || die "Le DNS ne résout pas _ldap._tcp.${REALM_LC} : vérifiez que ${DC_IP} est bien le DNS du poste."
ok "DNS du domaine joignable"

# ---------- Heure (Kerberos tolère 5 minutes d'écart) -------------------------
if command -v chronyc >/dev/null; then
  grep -q "^server ${DC_IP}" /etc/chrony/chrony.conf 2>/dev/null || echo "server ${DC_IP} iburst prefer" >> /etc/chrony/chrony.conf
  systemctl restart chrony || true
elif systemctl list-unit-files systemd-timesyncd.service >/dev/null 2>&1; then
  mkdir -p /etc/systemd/timesyncd.conf.d
  printf '[Time]\nNTP=%s\n' "$DC_IP" > /etc/systemd/timesyncd.conf.d/ad-domain.conf
  systemctl restart systemd-timesyncd 2>/dev/null || true
fi
ok "Synchronisation de l'heure sur ${DC_IP} (sinon sur les serveurs par défaut)"

# ---------- Kerberos et Samba -------------------------------------------------
cat > /etc/krb5.conf <<EOF
[libdefaults]
    default_realm = ${REALM_UC}
    dns_lookup_realm = false
    dns_lookup_kdc = true
    rdns = false
EOF
mkdir -p /etc/samba
cat > /etc/samba/smb.conf <<EOF
# Écrit par join-linux-client.sh — poste membre du domaine ${REALM_LC}
[global]
    workgroup = ${DOMAIN}
    realm = ${REALM_UC}
    security = ADS
    kerberos method = secrets and keytab
    dedicated keytab file = /etc/krb5.keytab

    # Comptes du domaine : « jdupont » plutôt que « ${DOMAIN}\\jdupont »
    winbind use default domain = yes
    winbind refresh tickets = yes
    winbind offline logon = yes
    template shell = /bin/bash
    template homedir = /home/%U

    # Identifiants Unix calculés à partir des SID : identiques sur tous les postes
    idmap config * : backend = tdb
    idmap config * : range = 3000-7999
    idmap config ${DOMAIN} : backend = rid
    idmap config ${DOMAIN} : range = 10000-999999

    # GPO Linux (samba-gpupdate)
    apply group policies = $( ((GPO)) && echo yes || echo no )

    load printers = no
    printing = bsd
    disable spoolss = yes
EOF
ok "smb.conf et krb5.conf écrits"

# ---------- Jonction ----------------------------------------------------------
info "Jonction au domaine ${REALM_LC}…"
JOIN_ARGS=(ads join -U "$ADMIN")
[[ -n "$OU" ]] && JOIN_ARGS+=("createcomputer=$OU")
PASSWD="$PASS" net "${JOIN_ARGS[@]}" </dev/null \
  || { JOIN_ARGS[3]="${ADMIN}%${PASS}"; net "${JOIN_ARGS[@]}" </dev/null; } || die "Échec de la jonction (mot de passe ? droits du compte ? OU « $OU » existante ?)."
ok "Poste joint au domaine"

# ---------- Comptes du domaine sur le poste (NSS + PAM) -----------------------
sed -i -E '/^(passwd|group):/ { /winbind/! s/$/ winbind/ }' /etc/nsswitch.conf
cat > /etc/security/pam_winbind.conf <<EOF
[global]
    krb5_auth = yes
    krb5_ccache_type = FILE
    cached_login = yes
EOF
systemctl enable winbind >/dev/null 2>&1 || true
systemctl restart winbind
for i in {1..15}; do wbinfo -t >/dev/null 2>&1 && break; sleep 1; done

pam-auth-update --enable winbind >/dev/null 2>&1 || true
if [[ -f /usr/share/pam-configs/mkhomedir ]]; then
  pam-auth-update --enable mkhomedir >/dev/null 2>&1 || true
elif ! grep -q pam_mkhomedir /etc/pam.d/common-session; then
  echo "session optional pam_mkhomedir.so skel=/etc/skel umask=0077" >> /etc/pam.d/common-session
fi
ok "Ouverture de session avec les comptes du domaine (dossier personnel créé à la 1re connexion)"

if [[ -n "$LOGIN_GROUP" ]]; then
  SID="$(wbinfo -n "$LOGIN_GROUP" 2>/dev/null | awk '{print $1}')"
  [[ "$SID" == S-1-* ]] || die "Groupe « $LOGIN_GROUP » introuvable dans le domaine."
  echo "    require_membership_of = ${SID}" >> /etc/security/pam_winbind.conf
  ok "Connexion réservée au groupe « $LOGIN_GROUP » (les comptes locaux ne sont pas concernés)"
fi

if [[ -n "$SUDO_GROUP" ]]; then
  GID="$(getent group "$SUDO_GROUP" | cut -d: -f3 || true)"
  [[ -n "$GID" ]] || GID="$(getent group "${DOMAIN}\\${SUDO_GROUP}" | cut -d: -f3 || true)"
  [[ -n "$GID" ]] || die "Groupe « $SUDO_GROUP » introuvable via winbind."
  printf '# Écrit par join-linux-client.sh : groupe AD « %s »\n%%#%s ALL=(ALL:ALL) ALL\n' "$SUDO_GROUP" "$GID" > /etc/sudoers.d/ad-admins
  chmod 440 /etc/sudoers.d/ad-admins
  if ! visudo -cf /etc/sudoers.d/ad-admins >/dev/null 2>&1; then
    # Certaines implémentations (ex. sudo-rs d'Ubuntu 25.10+) peuvent refuser la forme %#GID : on utilise le nom du groupe
    GNAME="$(getent group "$GID" | cut -d: -f1)"
    printf '# Écrit par join-linux-client.sh : groupe AD « %s »\n%%%s ALL=(ALL:ALL) ALL\n' "$SUDO_GROUP" "${GNAME// /\\ }" > /etc/sudoers.d/ad-admins
    visudo -cf /etc/sudoers.d/ad-admins >/dev/null || { rm -f /etc/sudoers.d/ad-admins; die "Règle sudo refusée par visudo."; }
  fi
  ok "sudo accordé au groupe « $SUDO_GROUP »"
fi

# Écran de connexion : permettre de taper un nom de compte
if [[ -d /etc/lightdm ]]; then
  mkdir -p /etc/lightdm/lightdm.conf.d
  printf '[Seat:*]\ngreeter-show-manual-login=true\n' > /etc/lightdm/lightdm.conf.d/50-ad-login.conf
fi

# ---------- GPO ----------------------------------------------------------------
if (( GPO )); then
  if command -v samba-gpupdate >/dev/null; then
    info "Première application des GPO Linux…"
    samba-gpupdate --force >/dev/null 2>&1 && ok "GPO appliquées (puis toutes les 90 à 120 s par winbind)" \
      || warn "samba-gpupdate a signalé une erreur : relancez « sudo samba-gpupdate --force -d 3 » pour le détail."
  else
    warn "samba-gpupdate introuvable : les GPO Linux ne seront pas appliquées sur ce poste."
  fi
fi

# ---------- Vérifications -------------------------------------------------------
echo
FAILS=0
check() { local l="$1"; shift; if "$@" >/dev/null 2>&1; then ok "$l"; else warn "$l : ÉCHEC"; FAILS=$((FAILS+1)); fi; }
check "Secret du compte machine (wbinfo -t)"   wbinfo -t
check "Comptes du domaine visibles"            bash -c "getent passwd '${ADMIN}' | grep -q ."
check "Kerberos (keytab)"                       bash -c "klist -k /etc/krb5.keytab | grep -qi '${SHORT}'"
echo
if (( FAILS == 0 )); then ok "Poste ${FQDN} membre de ${REALM_LC} 🎉"; else warn "${FAILS} vérification(s) en échec ; sauvegardes dans ${BK}"; fi
cat <<EOF

${C_B}Ensuite${C_0}
  • Connexion : nom d'utilisateur du domaine (ex. jdupont) ; sous GNOME, « Non répertorié ? ».
  • Placez le compte du poste dans l'OU où sont liées vos GPO « Linux ».
  • Appliquer les GPO tout de suite : sudo samba-gpupdate --force
    Voir ce qui s'applique         : sudo samba-gpupdate --rsop
  • Fichiers d'origine sauvegardés dans ${BK}
EOF
