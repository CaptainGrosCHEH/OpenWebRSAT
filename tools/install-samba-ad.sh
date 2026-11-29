#!/usr/bin/env bash
# =============================================================================
#  install-samba-ad.sh
#  Installe et provisionne un contrôleur de domaine Samba Active Directory
#  sur Debian / Ubuntu (et dérivées), en VM ou en conteneur LXC Proxmox.
#
#  Usage :
#    sudo bash install-samba-ad.sh                 # mode interactif
#    sudo bash install-samba-ad.sh -r CORP.LAN -d CORP -n dc1 \
#         -p 'MotDePasse!2026' -f 192.168.1.1 -y   # mode non interactif
#
#  Options :
#    -r REALM      Royaume / domaine DNS AD          (ex: corp.lan)
#    -d DOMAIN     Nom NetBIOS du domaine            (ex: CORP, 15 car. max)
#    -n HOSTNAME   Nom court du serveur              (ex: dc1, 15 car. max)
#    -i IP         IP fixe du serveur                (défaut : IP détectée)
#    -f FORWARDER  Serveur DNS de redirection        (défaut : DNS actuel)
#    -p PASSWORD   Mot de passe Administrator
#    -R            Ne pas créer la zone DNS inverse
#    -F            Forcer : écrase un provisioning Samba existant
#    -y            Ne pas demander de confirmation
#    -J            Mode « second DC » : rejoindre un domaine existant
#    -s IP         (avec -J) IP d'un contrôleur de domaine existant
#    -h            Aide
#
#  Second contrôleur de domaine (redondance) :
#    sudo bash install-samba-ad.sh -J -s 192.168.1.10 -r corp.lan -n dc2
# =============================================================================

# Relance automatique sous bash si le script est lancé avec « sh » (dash)
if [ -z "${BASH_VERSION:-}" ]; then
  command -v bash >/dev/null 2>&1 || { echo "bash est requis : apt install bash" >&2; exit 1; }
  exec bash "$0" "$@"
fi

set -Eeuo pipefail

LOG_FILE="/var/log/samba-ad-install.log"
BACKUP_DIR="/root/samba-ad-backup-$(date +%Y%m%d-%H%M%S)"

# ---------- Couleurs / affichage --------------------------------------------
if [[ -t 1 ]]; then
  C_R=$'\e[31m'; C_G=$'\e[32m'; C_Y=$'\e[33m'; C_B=$'\e[34m'; C_0=$'\e[0m'
else
  C_R=""; C_G=""; C_Y=""; C_B=""; C_0=""
fi
info()  { echo "${C_B}[INFO]${C_0} $*"; }
ok()    { echo "${C_G}[ OK ]${C_0} $*"; }
warn()  { echo "${C_Y}[WARN]${C_0} $*"; }
die()   { echo "${C_R}[FAIL]${C_0} $*" >&2; exit 1; }
trap 'die "Erreur ligne $LINENO : « $BASH_COMMAND ». Voir $LOG_FILE"' ERR

usage() { sed -n '2,29p' "$0" | sed 's/^# \{0,1\}//'; exit 0; }

# ---------- Paramètres -------------------------------------------------------
REALM=""; DOMAIN=""; SHORTNAME=""; SERVER_IP=""; FORWARDER=""; ADMIN_PASS=""
CREATE_REVERSE=1; FORCE=0; ASSUME_YES=0; JOIN=0; DC1_IP=""

while getopts ":r:d:n:i:f:p:s:RFyJh" opt; do
  case "$opt" in
    r) REALM="$OPTARG" ;;
    d) DOMAIN="$OPTARG" ;;
    n) SHORTNAME="$OPTARG" ;;
    i) SERVER_IP="$OPTARG" ;;
    f) FORWARDER="$OPTARG" ;;
    p) ADMIN_PASS="$OPTARG" ;;
    R) CREATE_REVERSE=0 ;;
    F) FORCE=1 ;;
    y) ASSUME_YES=1 ;;
    J) JOIN=1 ;;
    s) DC1_IP="$OPTARG" ;;
    h) usage ;;
    \?) die "Option inconnue : -$OPTARG (voir -h)" ;;
    :)  die "L'option -$OPTARG attend une valeur" ;;
  esac
done

# ---------- Pré-requis -------------------------------------------------------
[[ $EUID -eq 0 ]] || die "Ce script doit être lancé en root (sudo)."
[[ -r /etc/os-release ]] || die "/etc/os-release introuvable."
# shellcheck disable=SC1091
. /etc/os-release
case "${ID:-} ${ID_LIKE:-}" in
  *debian*|*ubuntu*) ;;
  *) die "Distribution non supportée : ${PRETTY_NAME:-inconnue} (Debian/Ubuntu requis)." ;;
esac

mkdir -p "$(dirname "$LOG_FILE")"
exec > >(tee -a "$LOG_FILE") 2>&1
info "Journal : $LOG_FILE"
info "Système : ${PRETTY_NAME}"

# Détection de l'environnement (VM / LXC / bare-metal)
VIRT="$(systemd-detect-virt 2>/dev/null || echo none)"
IS_LXC=0
if systemd-detect-virt -c -q 2>/dev/null; then IS_LXC=1; fi
info "Virtualisation détectée : ${VIRT} $( ((IS_LXC)) && echo '(conteneur)')"

# ---------- Détection réseau -------------------------------------------------
DEF_IFACE="$(ip -o route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="dev"){print $(i+1); exit}}')"
DEF_IP="$(ip -o route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src"){print $(i+1); exit}}')"
[[ -n "$DEF_IFACE" ]] || die "Impossible de détecter l'interface réseau (pas de route par défaut ?)."

CUR_DNS="$(awk '/^nameserver/ && $2 !~ /^127\./ && $2 !~ /:/ {print $2; exit}' /etc/resolv.conf 2>/dev/null || true)"
if [[ -z "$CUR_DNS" ]] && command -v resolvectl >/dev/null 2>&1; then
  CUR_DNS="$(resolvectl dns 2>/dev/null | grep -oE '([0-9]{1,3}\.){3}[0-9]{1,3}' | grep -v '^127\.' | head -n1 || true)"
fi
GATEWAY="$(ip -o route show default | awk '{print $3; exit}')"

# ---------- Saisie interactive ----------------------------------------------
ask() { # ask VAR "Question" "défaut"
  local __var="$1" __q="$2" __def="${3:-}" __ans
  if [[ -n "${!__var}" ]]; then return; fi
  read -r -p "$__q${__def:+ [$__def]} : " __ans
  printf -v "$__var" '%s' "${__ans:-$__def}"
}

CUR_FQDN="$(hostname -f 2>/dev/null || hostname)"
CUR_DOMAIN_GUESS="${CUR_FQDN#*.}"; [[ "$CUR_DOMAIN_GUESS" == "$CUR_FQDN" ]] && CUR_DOMAIN_GUESS=""

if (( JOIN )); then
  info "Mode SECOND CONTRÔLEUR DE DOMAINE : ce serveur va rejoindre un domaine existant."
  ask DC1_IP "IP d'un contrôleur de domaine existant" "$CUR_DNS"
fi
ask REALM     "Domaine DNS Active Directory (ex: corp.lan)" "$CUR_DOMAIN_GUESS"
REALM_LC="${REALM,,}"; REALM="${REALM^^}"
DEF_NB="$(echo "${REALM%%.*}" | tr -cd 'A-Z0-9-' | cut -c1-15)"
ask DOMAIN    "Nom NetBIOS du domaine" "$DEF_NB"
DOMAIN="${DOMAIN^^}"
ask SHORTNAME "Nom court du serveur" "$(hostname -s)"
SHORTNAME="${SHORTNAME,,}"
ask SERVER_IP "Adresse IP (fixe) du serveur" "$DEF_IP"
ask FORWARDER "DNS de redirection (forwarder)" "${CUR_DNS:-${GATEWAY:-1.1.1.1}}"

if [[ -z "$ADMIN_PASS" && $JOIN -eq 1 ]]; then
  read -r -s -p "Mot de passe du compte Administrator du domaine : " ADMIN_PASS; echo
fi
if [[ -z "$ADMIN_PASS" ]]; then
  while :; do
    read -r -s -p "Mot de passe du compte Administrator : " ADMIN_PASS; echo
    read -r -s -p "Confirmation : " p2; echo
    [[ "$ADMIN_PASS" == "$p2" ]] && break
    warn "Les mots de passe ne correspondent pas."
  done
fi
FQDN="${SHORTNAME}.${REALM_LC}"

# ---------- Validations ------------------------------------------------------
valid_ip() { [[ "$1" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}$ ]] && \
             awk -F. '{for(i=1;i<=4;i++) if($i>255) exit 1}' <<<"$1"; }

[[ "$REALM_LC" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]] \
  || die "Domaine DNS invalide : $REALM_LC (il doit contenir au moins un point, ex: corp.lan)"
[[ "$REALM_LC" == *.local ]] && warn ".local est déconseillé (conflit mDNS/Avahi). Préférez .lan, .internal ou un sous-domaine réel (ad.exemple.fr)."
[[ "$DOMAIN" =~ ^[A-Z0-9][A-Z0-9-]{0,14}$ ]] || die "Nom NetBIOS invalide : $DOMAIN (1-15 car. A-Z 0-9 -)"
[[ "$SHORTNAME" =~ ^[a-z0-9][a-z0-9-]{0,14}$ ]] || die "Nom d'hôte invalide : $SHORTNAME (1-15 car. a-z 0-9 -)"
[[ "${SHORTNAME^^}" != "$DOMAIN" ]] || die "Le nom du serveur ne peut pas être identique au nom NetBIOS du domaine."
valid_ip "$SERVER_IP" || die "IP serveur invalide : $SERVER_IP"
valid_ip "$FORWARDER" || die "IP du forwarder invalide : $FORWARDER"
[[ "$FORWARDER" != "$SERVER_IP" && "$FORWARDER" != 127.* ]] || die "Le forwarder doit être un DNS externe (pas ce serveur)."
ip -o -4 addr show | grep -q " ${SERVER_IP}/" || die "L'IP $SERVER_IP n'est portée par aucune interface de cette machine."

IFACE="$(ip -o -4 addr show | awk -v ip="$SERVER_IP" '{split($4,a,"/"); if(a[1]==ip){print $2; exit}}')"
CIDR="$(ip -o -4 addr show dev "$IFACE" | awk -v ip="$SERVER_IP" '{split($4,a,"/"); if(a[1]==ip){print a[2]; exit}}')"
SUBNET="$(ip -o -4 route show dev "$IFACE" scope link proto kernel 2>/dev/null | awk '{print $1; exit}')"
SUBNET="${SUBNET:-${SERVER_IP}/${CIDR}}"

if (( JOIN )); then
  valid_ip "$DC1_IP" || die "IP du contrôleur de domaine existant invalide : $DC1_IP"
  [[ "$DC1_IP" != "$SERVER_IP" ]] || die "L'IP du DC existant doit être différente de celle de ce serveur."
  timeout 3 bash -c "</dev/tcp/$DC1_IP/389" 2>/dev/null || die "Le DC $DC1_IP ne répond pas sur le port LDAP (389)."
  timeout 3 bash -c "</dev/tcp/$DC1_IP/53" 2>/dev/null || die "Le DC $DC1_IP ne répond pas sur le port DNS (53)."
  ok "Contrôleur de domaine existant joignable ($DC1_IP)"
fi

# Complexité du mot de passe (politique AD par défaut)
classes=0
if (( ! JOIN )); then
[[ "$ADMIN_PASS" =~ [a-z] ]] && ((classes++)) || true
[[ "$ADMIN_PASS" =~ [A-Z] ]] && ((classes++)) || true
[[ "$ADMIN_PASS" =~ [0-9] ]] && ((classes++)) || true
[[ "$ADMIN_PASS" =~ [^a-zA-Z0-9] ]] && ((classes++)) || true
(( ${#ADMIN_PASS} >= 8 && classes >= 3 )) \
  || die "Mot de passe trop faible : 8 caractères min. et 3 types parmi minuscules/majuscules/chiffres/symboles."
[[ "${ADMIN_PASS,,}" != *administrator* ]] || die "Le mot de passe ne doit pas contenir « administrator »."
fi

# IP en DHCP ?
if ip -o -4 addr show dev "$IFACE" | grep -q " dynamic "; then
  warn "L'IP $SERVER_IP de $IFACE semble attribuée par DHCP. Un DC DOIT avoir une IP fixe"
  warn "(ou une réservation DHCP). En LXC Proxmox : configurez l'IP statique dans l'onglet Réseau du CT."
fi

# Provisioning existant ?
if [[ -f /var/lib/samba/private/sam.ldb ]]; then
  ((FORCE)) || die "Un domaine Samba semble déjà provisionné. Relancez avec -F pour tout écraser."
  warn "Option -F : le provisioning Samba existant sera supprimé."
fi

# ---------- Récapitulatif ----------------------------------------------------
cat <<EOF

${C_B}================= Récapitulatif =================${C_0}
  Domaine DNS (realm) : ${REALM}  (${REALM_LC})
  Domaine NetBIOS     : ${DOMAIN}
  Serveur             : ${FQDN}
  IP / interface      : ${SERVER_IP}/${CIDR} sur ${IFACE}
  Réseau autorisé NTP : ${SUBNET}
  DNS forwarder       : ${FORWARDER}
  Mode                : $( ((JOIN)) && echo "SECOND DC — rejoint le domaine via $DC1_IP" || echo "Nouveau domaine (premier DC)")
  Zone inverse        : $( ((CREATE_REVERSE && ! JOIN)) && echo oui || echo non)
  Environnement       : ${VIRT}$( ((IS_LXC)) && echo ' (LXC)')
${C_B}=================================================${C_0}

EOF
if (( ! ASSUME_YES )); then
  read -r -p "Lancer l'installation ? [o/N] " r
  [[ "${r,,}" =~ ^(o|oui|y|yes)$ ]] || die "Annulé."
fi

mkdir -p "$BACKUP_DIR"
backup() { for f in "$@"; do [[ -e "$f" || -L "$f" ]] && cp -a "$f" "$BACKUP_DIR/" 2>/dev/null || true; done; }
backup /etc/hosts /etc/hostname /etc/resolv.conf /etc/krb5.conf /etc/samba/smb.conf /etc/chrony/chrony.conf
info "Sauvegarde des fichiers d'origine dans $BACKUP_DIR"

# ---------- Spécificités LXC Proxmox ----------------------------------------
if (( IS_LXC )); then
  # Empêche Proxmox de réécrire ces fichiers au démarrage du CT
  touch /etc/.pve-ignore.hosts /etc/.pve-ignore.hostname /etc/.pve-ignore.resolv.conf
  ok "Fichiers .pve-ignore créés (hosts, hostname, resolv.conf ne seront plus écrasés par Proxmox)"

  # Samba AD stocke les ACL NT dans des xattrs « security.* » : impossible
  # dans un conteneur NON privilégié.
  command -v setfattr >/dev/null 2>&1 || { apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq attr; }
  tf="$(mktemp -p /var/tmp)"
  if ! setfattr -n security.sambatest -v 1 "$tf" 2>/dev/null; then
    rm -f "$tf"
    die "Les attributs étendus security.* ne sont pas disponibles : conteneur LXC NON privilégié.
       Samba AD nécessite un conteneur PRIVILÉGIÉ. Sur l'hôte Proxmox :
         - Créez le CT en décochant « Conteneur non privilégié »
         - Options > Fonctionnalités : cochez « nesting »
       (ou utilisez une VM)."
  fi
  rm -f "$tf"
  ok "Attributs étendus security.* supportés (conteneur privilégié)"
fi

# ---------- Nom d'hôte et /etc/hosts ----------------------------------------
info "Configuration du nom d'hôte : $FQDN"
hostnamectl set-hostname "$SHORTNAME" 2>/dev/null || echo "$SHORTNAME" > /etc/hostname
hostname "$SHORTNAME" 2>/dev/null || true

# Retire les anciennes entrées 127.0.1.1 et celles de l'IP du serveur
sed -i -E "/^127\.0\.1\.1[[:space:]]/d; /^${SERVER_IP//./\\.}[[:space:]]/d" /etc/hosts
grep -qE '^127\.0\.0\.1[[:space:]]+localhost' /etc/hosts || sed -i '1i 127.0.0.1\tlocalhost' /etc/hosts
sed -i "/^127\.0\.0\.1[[:space:]]/a ${SERVER_IP}\t${FQDN}\t${SHORTNAME}" /etc/hosts
[[ "$(hostname -f 2>/dev/null)" == "$FQDN" ]] || warn "hostname -f retourne « $(hostname -f 2>/dev/null) » au lieu de $FQDN"
ok "/etc/hosts configuré"

# ---------- Installation des paquets ----------------------------------------
info "Installation des paquets (cela peut prendre quelques minutes)…"
export DEBIAN_FRONTEND=noninteractive
# Pré-réponses pour krb5-config (le fichier sera de toute façon remplacé)
debconf-set-selections <<EOF
krb5-config krb5-config/default_realm string ${REALM}
krb5-config krb5-config/kerberos_servers string ${FQDN}
krb5-config krb5-config/admin_server string ${FQDN}
krb5-config krb5-config/add_servers_realm string ${REALM}
krb5-config krb5-config/add_servers boolean true
krb5-config krb5-config/read_conf boolean true
EOF

apt-get update -qq
PKGS=(samba samba-ad-dc samba-dsdb-modules samba-vfs-modules winbind libpam-winbind libnss-winbind
      krb5-user krb5-config smbclient ldb-tools dnsutils acl attr python3-setproctitle)
(( IS_LXC )) || PKGS+=(chrony)
# Certains paquets n'existent pas sur toutes les versions : on filtre.
AVAIL=()
for p in "${PKGS[@]}"; do
  if apt-cache show "$p" >/dev/null 2>&1; then AVAIL+=("$p"); else warn "Paquet indisponible, ignoré : $p"; fi
done
apt-get install -y -qq -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" "${AVAIL[@]}"
SAMBA_VER="$(samba --version 2>/dev/null | awk '{print $2}')"
ok "Paquets installés (Samba ${SAMBA_VER})"

# ---------- Arrêt des services « fichier » classiques -----------------------
info "Désactivation de smbd / nmbd / winbind (remplacés par samba-ad-dc)"
for s in smbd nmbd winbind samba-ad-dc; do systemctl stop "$s" 2>/dev/null || true; done
for s in smbd nmbd winbind; do
  systemctl disable "$s" 2>/dev/null || true
  systemctl mask "$s" 2>/dev/null || true
done

# ---------- Libère le port 53 (systemd-resolved) ----------------------------
if systemctl is-active --quiet systemd-resolved 2>/dev/null || systemctl is-enabled --quiet systemd-resolved 2>/dev/null; then
  info "Désactivation de systemd-resolved (conflit avec le DNS interne de Samba sur le port 53)"
  systemctl disable --now systemd-resolved 2>/dev/null || true
  systemctl mask systemd-resolved 2>/dev/null || true
fi
# Autres serveurs DNS éventuels
for s in bind9 named dnsmasq unbound; do
  if systemctl is-active --quiet "$s" 2>/dev/null; then
    warn "Service $s actif sur le port 53 : désactivation"
    systemctl disable --now "$s" || true
  fi
done

# resolv.conf temporaire (le forwarder) pour la suite de l'installation
rm -f /etc/resolv.conf
printf 'search %s\nnameserver %s\n' "$REALM_LC" "$( ((JOIN)) && echo "$DC1_IP" || echo "$FORWARDER")" > /etc/resolv.conf

# ---------- Nettoyage d'un éventuel ancien provisioning ---------------------
info "Nettoyage de la configuration Samba précédente"
rm -f /etc/samba/smb.conf
if (( FORCE )); then
  rm -rf /var/lib/samba/private/* /var/lib/samba/sysvol/* 2>/dev/null || true
  find /var/lib/samba /var/cache/samba /run/samba -maxdepth 2 -name '*.tdb' -delete 2>/dev/null || true
  find /var/lib/samba /var/cache/samba /run/samba -maxdepth 2 -name '*.ldb' -delete 2>/dev/null || true
fi

if (( ! JOIN )); then
# ---------- Provisioning du domaine -----------------------------------------
info "Provisioning du domaine ${REALM}…"
samba-tool domain provision \
  --use-rfc2307 \
  --realm="$REALM" \
  --domain="$DOMAIN" \
  --server-role=dc \
  --dns-backend=SAMBA_INTERNAL \
  --host-name="$SHORTNAME" \
  --host-ip="$SERVER_IP" \
  --adminpass="$ADMIN_PASS" \
  --option="dns forwarder = ${FORWARDER}" \
  --option="interfaces = lo ${IFACE}" \
  --option="bind interfaces only = yes" \
  --option="template shell = /bin/bash" \
  --option="template homedir = /home/%U" \
  --option="winbind use default domain = yes" \
  --option="winbind enum users = yes" \
  --option="winbind enum groups = yes"
ok "Domaine provisionné"
else
# ---------- Second DC : jonction au domaine existant ------------------------
SAMBA_OPTS=(--option="dns forwarder = ${FORWARDER}" --option="interfaces = lo ${IFACE}" --option="bind interfaces only = yes"
            --option="idmap_ldb:use rfc2307 = yes" --option="template shell = /bin/bash" --option="template homedir = /home/%U"
            --option="winbind use default domain = yes")
# Nom DNS du DC existant, d'après les enregistrements SRV
DC1_FQDN="$(host -t SRV "_ldap._tcp.${REALM_LC}." "$DC1_IP" 2>/dev/null | awk '/has SRV record/ {sub(/\.$/, "", $NF); print $NF}' | grep -iv "^${FQDN}$" | head -n1 || true)"
[[ -n "$DC1_FQDN" ]] || die "Aucun enregistrement SRV _ldap._tcp.${REALM_LC} sur $DC1_IP : est-ce bien un DC de ce domaine ?"
ok "DC existant : $DC1_FQDN"
cat > /etc/krb5.conf <<KRB
[libdefaults]
    default_realm = ${REALM}
    dns_lookup_realm = false
    dns_lookup_kdc = true
KRB
printf '%s\n' "$ADMIN_PASS" | kinit "administrator@${REALM}" >/dev/null 2>&1 \
  || die "Authentification Kerberos impossible avec Administrator (mot de passe ? heure synchronisée avec $DC1_IP ?)."
kdestroy >/dev/null 2>&1 || true
ok "Authentification sur le domaine réussie"
info "Jonction au domaine ${REALM} en tant que contrôleur de domaine (réplication de l'annuaire)…"
samba-tool domain join "$REALM_LC" DC -U "administrator" --password="$ADMIN_PASS" --realm="$REALM" \
  --server="$DC1_FQDN" --dns-backend=SAMBA_INTERNAL "${SAMBA_OPTS[@]}"
ok "Ce serveur est maintenant un contrôleur de domaine de ${REALM}"
fi

# ---------- Kerberos ---------------------------------------------------------
[[ -f /var/lib/samba/private/krb5.conf ]] && cp -f /var/lib/samba/private/krb5.conf /etc/krb5.conf
ok "/etc/krb5.conf mis en place"

# ---------- Second DC : identifiants (idmap) et SYSVOL depuis le DC existant -
SSH_OK=0
if (( JOIN )); then
  info "Synchronisation avec $DC1_FQDN (nécessite un accès SSH root au DC existant)"
  apt-get install -y -qq rsync tdb-tools openssh-client >/dev/null
  KEY=/root/.ssh/samba-sysvol-sync
  mkdir -p /root/.ssh && chmod 700 /root/.ssh
  [[ -f "$KEY" ]] || ssh-keygen -t ed25519 -N '' -f "$KEY" -C "sysvol-sync@${FQDN}" -q
  SSHO=(-i "$KEY" -o BatchMode=yes -o StrictHostKeyChecking=accept-new -o ConnectTimeout=8)
  if ssh "${SSHO[@]}" "root@$DC1_IP" true 2>/dev/null; then
    SSH_OK=1
  elif (( ! ASSUME_YES )); then
    echo "  → Le mot de passe root de $DC1_IP va être demandé UNE fois pour installer la clé SSH."
    ssh-copy-id -i "$KEY.pub" -o StrictHostKeyChecking=accept-new "root@$DC1_IP" && SSH_OK=1 || true
  fi
  if (( SSH_OK )); then
    ssh "${SSHO[@]}" "root@$DC1_IP" 'command -v rsync >/dev/null && command -v tdbbackup >/dev/null || (apt-get update -qq && apt-get install -y -qq rsync tdb-tools)' >/dev/null
    # 1) Correspondances d'identifiants : indispensables pour des droits SYSVOL identiques sur les deux DC
    ssh "${SSHO[@]}" "root@$DC1_IP" 'tdbbackup -s .bak /var/lib/samba/private/idmap.ldb'
    scp -q -i "$KEY" -o BatchMode=yes "root@$DC1_IP:/var/lib/samba/private/idmap.ldb.bak" /var/lib/samba/private/idmap.ldb
    ssh "${SSHO[@]}" "root@$DC1_IP" 'rm -f /var/lib/samba/private/idmap.ldb.bak' || true
    net cache flush >/dev/null 2>&1 || true
    ok "Table idmap copiée depuis $DC1_FQDN"
    # 2) SYSVOL : copie initiale puis synchronisation planifiée (le DC existant fait référence)
    cat > /usr/local/sbin/samba-sysvol-sync <<SYNC
#!/bin/bash
# Synchronise SYSVOL depuis ${DC1_FQDN} (DC de référence).
# Modifiez les GPO uniquement sur ce DC de référence : les modifications faites ici seraient écrasées.
set -euo pipefail
exec 9>/run/samba-sysvol-sync.lock; flock -n 9 || exit 0
if [[ -f /etc/default/samba-sysvol-sync ]]; then . /etc/default/samba-sysvol-sync; fi
KEY="\${SYNC_KEY:-${KEY}}"
SRC="\${SYNC_SRC:-/var/lib/samba/sysvol/}"
rsync -XAaz --delete-after -e "ssh -i \$KEY -o BatchMode=yes -o StrictHostKeyChecking=accept-new -o ConnectTimeout=10" \\
  "root@${DC1_IP}:\$SRC" /var/lib/samba/sysvol/
date -Iseconds > /var/lib/samba/sysvol-sync.last
SYNC
    chmod 755 /usr/local/sbin/samba-sysvol-sync
    cat > /etc/systemd/system/samba-sysvol-sync.service <<UNIT
[Unit]
Description=Synchronisation SYSVOL depuis ${DC1_FQDN}
After=network-online.target

[Service]
Type=oneshot
ExecStart=/usr/local/sbin/samba-sysvol-sync
UNIT
    cat > /etc/systemd/system/samba-sysvol-sync.timer <<UNIT
[Unit]
Description=Synchronisation SYSVOL toutes les 5 minutes

[Timer]
OnBootSec=2min
OnUnitActiveSec=5min

[Install]
WantedBy=timers.target
UNIT
    systemctl daemon-reload
    if /usr/local/sbin/samba-sysvol-sync; then ok "SYSVOL copié depuis $DC1_FQDN"; else warn "Copie initiale de SYSVOL en échec (voir ci-dessus)."; fi
    # 3) Moindre privilège : une seconde clé, limitée sur le DC de référence à la LECTURE de SYSVOL (rrsync -ro),
    #    remplace la clé d'installation, qui est ensuite retirée. Si rrsync manque, la clé complète est conservée.
    RR="$(ssh "${SSHO[@]}" "root@$DC1_IP" 'command -v rrsync' 2>/dev/null || true)"
    if [[ -n "$RR" ]]; then
      SKEY=/root/.ssh/samba-sysvol-sync-ro
      [[ -f "$SKEY" ]] || ssh-keygen -t ed25519 -N '' -f "$SKEY" -C "sysvol-sync-ro@${FQDN}" -q
      SPUB="$(cut -d' ' -f1,2 "$SKEY.pub")"; IPUB="$(cut -d' ' -f1,2 "$KEY.pub")"
      ssh "${SSHO[@]}" "root@$DC1_IP" "f=/root/.ssh/authorized_keys; grep -qF '$SPUB' \$f || echo 'command=\"$RR -ro /var/lib/samba/sysvol/\",restrict $SPUB sysvol-sync-ro@${FQDN}' >> \$f"
      RO_OK=0
      for src in / ./; do
        if SYNC_KEY="$SKEY" SYNC_SRC="$src" rsync -XAaz --dry-run -e "ssh -i $SKEY -o BatchMode=yes -o ConnectTimeout=10" "root@${DC1_IP}:$src" /var/lib/samba/sysvol/ >/dev/null 2>&1; then
          printf 'SYNC_KEY=%s\nSYNC_SRC=%s\n' "$SKEY" "$src" > /etc/default/samba-sysvol-sync; RO_OK=1; break
        fi
      done
      if (( RO_OK )); then
        ssh "${SSHO[@]}" "root@$DC1_IP" "f=/root/.ssh/authorized_keys; grep -vF '$IPUB' \$f > \$f.tmp && chmod 600 \$f.tmp && mv \$f.tmp \$f" \
          && ok "Clé SSH limitée à la lecture de SYSVOL sur $DC1_FQDN (clé d'installation retirée)" \
          || warn "Clé limitée installée, mais la clé d'installation n'a pas pu être retirée de $DC1_FQDN."
      else
        ssh "${SSHO[@]}" "root@$DC1_IP" "f=/root/.ssh/authorized_keys; grep -vF '$SPUB' \$f > \$f.tmp && chmod 600 \$f.tmp && mv \$f.tmp \$f" || true
        warn "Synchronisation en lecture seule (rrsync) impossible : la clé complète $KEY reste utilisée."
      fi
    else
      warn "rrsync absent sur $DC1_FQDN : la clé $KEY garde un accès root complet à ce DC (installez rsync ≥ 3.2.4 puis relancez -J pour la limiter)."
    fi
    systemctl enable --now samba-sysvol-sync.timer >/dev/null 2>&1 || warn "Activation du minuteur de synchronisation impossible."
    samba-tool ntacl sysvolreset >/dev/null 2>&1 || warn "sysvolreset a signalé une erreur."
    ok "Synchronisation SYSVOL planifiée toutes les 5 minutes (samba-sysvol-sync.timer)"
  else
    warn "Accès SSH root à $DC1_IP impossible : idmap et SYSVOL NON synchronisés."
    warn "Ajoutez cette clé dans /root/.ssh/authorized_keys sur $DC1_FQDN puis relancez le script avec -J :"
    warn "  $(cat "$KEY.pub")"
  fi
fi

# ---------- Démarrage de samba-ad-dc ----------------------------------------
systemctl unmask samba-ad-dc 2>/dev/null || true
systemctl enable samba-ad-dc
systemctl restart samba-ad-dc
sleep 3
systemctl is-active --quiet samba-ad-dc || die "samba-ad-dc ne démarre pas : journalctl -u samba-ad-dc"
ok "Service samba-ad-dc démarré"

# ---------- Le DC devient son propre DNS ------------------------------------
rm -f /etc/resolv.conf
if (( JOIN )); then
cat > /etc/resolv.conf <<EOF
# Géré par install-samba-ad.sh — second DC : DNS du DC existant, puis le sien
search ${REALM_LC}
nameserver ${DC1_IP}
nameserver 127.0.0.1
EOF
else
cat > /etc/resolv.conf <<EOF
# Géré par install-samba-ad.sh — le DC utilise son propre DNS (Samba interne)
search ${REALM_LC}
nameserver 127.0.0.1
EOF
fi
ok "/etc/resolv.conf pointe sur le DNS Samba"
# Empêche NetworkManager / dhclient d'écraser resolv.conf
if [[ -d /etc/NetworkManager/conf.d ]]; then
  printf '[main]\ndns=none\n' > /etc/NetworkManager/conf.d/90-samba-dns.conf
  systemctl reload NetworkManager 2>/dev/null || true
fi
if [[ -d /etc/dhcp ]]; then
  mkdir -p /etc/dhcp/dhclient-enter-hooks.d
  printf '#!/bin/sh\nmake_resolv_conf() { :; }\n' > /etc/dhcp/dhclient-enter-hooks.d/nodnsupdate
  chmod +x /etc/dhcp/dhclient-enter-hooks.d/nodnsupdate
fi

# ---------- Synchronisation horaire (NTP signé) -----------------------------
if (( IS_LXC )); then
  warn "LXC : l'heure est fournie par l'hôte Proxmox. Vérifiez que chrony/NTP tourne sur l'HÔTE"
  warn "(Kerberos refuse un décalage > 5 min). Le NTP signé pour les clients n'est pas configuré."
elif command -v chronyd >/dev/null 2>&1; then
  info "Configuration de chrony (NTP signé pour les clients Windows)"
  CHRONY_GRP="_chrony"; getent group _chrony >/dev/null || CHRONY_GRP="chrony"
  mkdir -p /var/lib/samba/ntp_signd
  chown root:"$CHRONY_GRP" /var/lib/samba/ntp_signd
  chmod 750 /var/lib/samba/ntp_signd
  if [[ -d /etc/chrony/conf.d ]] && grep -q '^confdir' /etc/chrony/chrony.conf 2>/dev/null; then
    CHRONY_CONF=/etc/chrony/conf.d/samba-ad.conf; : > "$CHRONY_CONF"
  else
    CHRONY_CONF=/etc/chrony/chrony.conf
    sed -i '/# --- samba-ad ---/,/# --- \/samba-ad ---/d' "$CHRONY_CONF"
  fi
  cat >> "$CHRONY_CONF" <<EOF
# --- samba-ad ---
allow ${SUBNET}
ntpsigndsocket /var/lib/samba/ntp_signd
# --- /samba-ad ---
EOF
  systemctl enable chrony >/dev/null 2>&1 || true
  systemctl restart chrony
  ok "chrony configuré (réseau autorisé : ${SUBNET})"
fi

# ---------- Zone DNS inverse -------------------------------------------------
if (( CREATE_REVERSE && ! JOIN )); then
  IFS=. read -r o1 o2 o3 o4 <<<"$SERVER_IP"
  RZONE="${o3}.${o2}.${o1}.in-addr.arpa"
  info "Création de la zone inverse ${RZONE}"
  if samba-tool dns zonecreate 127.0.0.1 "$RZONE" -U "Administrator%${ADMIN_PASS}" >/dev/null 2>&1; then
    samba-tool dns add 127.0.0.1 "$RZONE" "$o4" PTR "${FQDN}." -U "Administrator%${ADMIN_PASS}" >/dev/null 2>&1 || true
    ok "Zone inverse ${RZONE} + PTR ${SERVER_IP} → ${FQDN}"
  else
    warn "Impossible de créer la zone inverse (elle existe peut-être déjà)."
  fi
fi

# ---------- NSS : utilisateurs du domaine visibles côté Linux ---------------
if ! grep -qE '^passwd:.*winbind' /etc/nsswitch.conf; then
  sed -i -E 's/^(passwd:.*)$/\1 winbind/; s/^(group:.*)$/\1 winbind/' /etc/nsswitch.conf
fi

# ---------- Tests ------------------------------------------------------------
info "Tests de fonctionnement…"
FAILS=0
check() { local d="$1"; shift; if "$@" >/dev/null 2>&1; then ok "$d"; else warn "ÉCHEC : $d"; FAILS=$((FAILS+1)); fi; }

check "Partages netlogon/sysvol"        bash -c "smbclient -L localhost -N | grep -q sysvol"
check "SRV _ldap._tcp.${REALM_LC}"      host -t SRV "_ldap._tcp.${REALM_LC}." 127.0.0.1
check "SRV _kerberos._udp.${REALM_LC}"  host -t SRV "_kerberos._udp.${REALM_LC}." 127.0.0.1
check "A ${FQDN}"                       host -t A "${FQDN}." 127.0.0.1
check "Résolution externe (forwarder)"  host -W 3 debian.org 127.0.0.1
check "Ticket Kerberos Administrator"   bash -c "printf '%s\n' \"\$1\" | kinit administrator@${REALM} && klist" _ "$ADMIN_PASS"
check "Authentification SMB"            smbclient //localhost/netlogon -U "Administrator%${ADMIN_PASS}" -c ls
check "Winbind (wbinfo -u)"             wbinfo -u
if (( JOIN )); then
  check "Réplication entrante réussie"    bash -c "samba-tool drs showrepl 2>/dev/null | grep -q 'was successful'"
  check "SYSVOL synchronisé"              test -f /var/lib/samba/sysvol-sync.last
fi
kdestroy >/dev/null 2>&1 || true

# ---------- Fin --------------------------------------------------------------
echo
if (( FAILS == 0 )); then
  ok "Contrôleur de domaine ${FQDN} opérationnel pour ${REALM} 🎉"
else
  warn "${FAILS} test(s) en échec — consultez $LOG_FILE et 'journalctl -u samba-ad-dc'."
fi
cat <<EOF

${C_B}Prochaines étapes${C_0}
  • Clients : DNS = $( ((JOIN)) && echo "${DC1_IP} et ${SERVER_IP}" || echo "${SERVER_IP} uniquement" ), puis joindre le domaine ${REALM_LC}
    (compte : ${DOMAIN}\\Administrator).
  • Administration : RSAT (Windows) ou 'samba-tool user add <nom>' / 'samba-tool group …'
  • Politique de mots de passe : samba-tool domain passwordsettings show
  • Sauvegarde : samba-tool domain backup offline --targetdir=/root/ad-backup
$( ((IS_LXC)) && echo "  • Proxmox : dans le CT > DNS, mettez ${SERVER_IP} / ${REALM_LC} (ou laissez les .pve-ignore)." )
  • Fichiers d'origine sauvegardés dans : ${BACKUP_DIR}
EOF
if (( JOIN )); then
cat <<EOF
${C_B}Second contrôleur de domaine${C_0}
  • Donnez aux clients les DEUX DNS : ${DC1_IP} puis ${SERVER_IP} (DHCP option 6).
  • Réplication : samba-tool drs showrepl   (réplication de l'annuaire automatique)
  • SYSVOL (GPO) : copié depuis ${DC1_FQDN:-le DC existant} toutes les 5 min
    (samba-sysvol-sync.timer). Modifiez les GPO UNIQUEMENT sur ${DC1_FQDN:-le DC existant}.
  • Les deux DC sont égaux pour l'authentification : si l'un tombe, l'autre prend le relais.
EOF
fi
