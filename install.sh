#!/usr/bin/env bash
# =============================================================================
#  install.sh — déploie OpenWebRSAT (ADUC / DNS / GPMC web) sur le DC Samba
#
#  Usage : sudo bash install.sh [-a "192.168.1.0/24 10.0.0.0/8"] [-g "Domain Admins"]
#                                [-c cert.pem -k cle.key] [-d /opt/openwebrsat] [-y]
#    -a  réseaux autorisés à accéder à l'interface (défaut : réseau local détecté,
#        ou ceux de l'installation existante)
#    -g  groupe AD administrateur de l'outil au premier démarrage (défaut : Domain Admins)
#    -c  certificat HTTPS (PEM) et -k sa clé privée (défaut : certificat déjà configuré,
#        sinon certificat auto-signé)
#    -d  dossier d'installation
#    -y  pas de confirmation
#
#  Une installation existante de « SambaWebAdmin » (ancien nom) est migrée automatiquement :
#  rôles, journal d'audit, réglages de sauvegarde, certificat et réseaux autorisés sont conservés.
# =============================================================================
if [ -z "${BASH_VERSION:-}" ]; then exec bash "$0" "$@"; fi
set -Eeuo pipefail

C_R=$'\e[31m'; C_G=$'\e[32m'; C_Y=$'\e[33m'; C_B=$'\e[34m'; C_0=$'\e[0m'
info() { echo "${C_B}[INFO]${C_0} $*"; }
ok()   { echo "${C_G}[ OK ]${C_0} $*"; }
warn() { echo "${C_Y}[WARN]${C_0} $*"; }
die()  { echo "${C_R}[FAIL]${C_0} $*" >&2; exit 1; }
trap 'die "Erreur ligne $LINENO : $BASH_COMMAND"' ERR

SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DEST="/opt/openwebrsat"
WORK="/var/lib/openwebrsat"
ETC="/etc/openwebrsat"
ALLOWED=""
GROUP="Domain Admins"
CERT=""; KEY=""
YES=0

while getopts ":a:g:c:k:d:yh" o; do
  case "$o" in
    a) ALLOWED="$OPTARG" ;; g) GROUP="$OPTARG" ;; c) CERT="$OPTARG" ;; k) KEY="$OPTARG" ;; d) DEST="$OPTARG" ;; y) YES=1 ;;
    h) sed -n '2,18p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) die "Option invalide (voir -h)" ;;
  esac
done

[[ $EUID -eq 0 ]] || die "Lancer en root (sudo)."
[[ -f "$SRC/public/index.php" ]] || die "Lancez ce script depuis le dossier OpenWebRSAT (dépôt cloné ou archive décompressée)."
[[ "$DEST" =~ ^/[A-Za-z0-9._/-]+$ && "$DEST" != "/" ]] || die "Dossier d'installation invalide : $DEST"
# Le groupe est écrit dans config.php (chaîne PHP entre apostrophes, apostrophes échappées) :
# pas de barre oblique inverse ni de caractère de contrôle
[[ -n "$GROUP" && ${#GROUP} -le 64 && "$GROUP" != *\\* && ! "$GROUP" =~ [[:cntrl:]] ]] || die "Nom de groupe invalide : $GROUP"
if [[ -n "$CERT$KEY" ]]; then
  [[ -n "$CERT" && -n "$KEY" ]] || die "-c et -k vont ensemble (certificat et clé privée)."
  [[ -r "$CERT" && -r "$KEY" ]] || die "Certificat ou clé illisible."
  openssl x509 -in "$CERT" -noout 2>/dev/null || die "$CERT n'est pas un certificat PEM."
  CERT="$(readlink -f "$CERT")"; KEY="$(readlink -f "$KEY")"
fi

# ---------- Ancienne installation « SambaWebAdmin » ---------------------------
OLD_SITE=/etc/apache2/sites-available/samba-webadmin.conf
CUR_SITE=/etc/apache2/sites-available/openwebrsat.conf
MIGRATE=0
[[ -f "$OLD_SITE" || -d /var/lib/samba-webadmin || -d /opt/samba-webadmin ]] && MIGRATE=1
# Réglages repris d'une installation existante (nouvelle, sinon ancienne) : certificat et réseaux autorisés
for site in "$CUR_SITE" "$OLD_SITE"; do
  [[ -f "$site" ]] || continue
  if [[ -z "$CERT" ]]; then
    c="$(awk '/^[[:space:]]*SSLCertificateFile/ {print $2; exit}' "$site")"
    k="$(awk '/^[[:space:]]*SSLCertificateKeyFile/ {print $2; exit}' "$site")"
    if [[ -n "$c" && -n "$k" && "$c" != *snakeoil* && -r "$c" && -r "$k" ]]; then CERT="$c"; KEY="$k"; fi
  fi
  if [[ -z "$ALLOWED" ]]; then
    ALLOWED="$(awk '/Require ip/ {for (i=3;i<=NF;i++) print $i}' "$site" | { grep -vxE '127\.0\.0\.1|::1' || true; } | sort -u | tr '\n' ' ' | sed 's/ $//')"
  fi
  break
done

# ---------- Détection du domaine -------------------------------------------
command -v testparm >/dev/null || die "Samba n'est pas installé sur cette machine."
ROLE="$(testparm -s --parameter-name='server role' 2>/dev/null || true)"
[[ "$ROLE" == *"active directory domain controller"* ]] || die "Cette machine n'est pas un DC Samba AD (server role = '$ROLE')."
REALM="$(testparm -s --parameter-name=realm 2>/dev/null | tr 'A-Z' 'a-z')"
NETBIOS="$(testparm -s --parameter-name=workgroup 2>/dev/null | tr 'a-z' 'A-Z')"
FQDN="$(hostname -s).${REALM}"
[[ -n "$REALM" && -n "$NETBIOS" ]] || die "Impossible de lire realm/workgroup dans smb.conf."
systemctl is-active --quiet samba-ad-dc || die "Le service samba-ad-dc n'est pas démarré."

if [[ -z "$ALLOWED" ]]; then
  IFACE="$(ip -o route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="dev"){print $(i+1); exit}}')"
  ALLOWED="$(ip -o -4 route show dev "$IFACE" scope link proto kernel 2>/dev/null | awk '{print $1; exit}')"
  ALLOWED="${ALLOWED:-127.0.0.1}"
fi
for n in $ALLOWED; do
  [[ "$n" =~ ^[0-9a-fA-F:.]+(/[0-9]{1,3})?$ ]] || die "Réseau autorisé invalide : $n (attendu : 192.168.0.0/24)"
done
ALLOWED="127.0.0.1 ::1 $ALLOWED"

cat <<EOF

${C_B}=========== OpenWebRSAT ===========${C_0}
  Domaine        : $REALM ($NETBIOS)
  DC             : $FQDN
  Installation   : $DEST
  URL            : https://$FQDN/
  Accès autorisé : $ALLOWED
  Administrateurs: ${GROUP:-Domain Admins}
  Certificat     : ${CERT:-auto-signé}
  Migration      : $( ((MIGRATE)) && echo "oui (ancienne installation SambaWebAdmin détectée)" || echo "non" )
${C_B}=====================================${C_0}
EOF
if (( ! YES )); then read -r -p "Continuer ? [o/N] " r; [[ "${r,,}" =~ ^(o|oui|y|yes)$ ]] || die "Annulé."; fi

# ---------- Paquets ---------------------------------------------------------
info "Installation d'Apache et PHP…"
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq apache2 libapache2-mod-php php-ldap php-mbstring php-xml php-cli ssl-cert smbclient samba-common-bin openssl curl >/dev/null
PHPV="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
php -r 'exit(PHP_VERSION_ID >= 80100 ? 0 : 1);' || die "PHP $PHPV détecté : PHP 8.1 minimum requis (Debian 12+ / Ubuntu 22.04+)."
ok "PHP $PHPV"

# ---------- Fichiers --------------------------------------------------------
info "Copie de l'application dans $DEST"
mkdir -p "$DEST"
# Copie propre : un fichier retiré d'une version à l'autre ne doit pas rester accessible
rm -rf "${DEST:?}/lib" "${DEST:?}/pages" "${DEST:?}/public" "${DEST:?}/tools"
cp -a "$SRC/lib" "$SRC/pages" "$SRC/public" "$DEST/"
[[ -d "$SRC/tools" ]] && cp -a "$SRC/tools" "$DEST/"
if [[ -f "$DEST/config.php" ]]; then
  mkdir -p /root/openwebrsat-backup
  cp -a "$DEST/config.php" "/root/openwebrsat-backup/config.php.$(date +%Y%m%d-%H%M%S)"
  warn "config.php existant sauvegardé dans /root/openwebrsat-backup, il est régénéré."
fi
esc() { printf '%s' "$1" | sed -e 's/[\/&|]/\\&/g' -e "s/'/\\\\'/g"; }
sed -e "s|__DC_FQDN__|$(esc "$FQDN")|g" -e "s|__REALM__|$(esc "$REALM")|g" -e "s|__NETBIOS__|$(esc "$NETBIOS")|g" \
    -e "s|'allowed_group'    => 'Domain Admins'|'allowed_group'    => '$(esc "$GROUP")'|" \
    "$SRC/config.php" > "$DEST/config.php"
chown -R root:root "$DEST"
find "$DEST" -type d -exec chmod 755 {} +
find "$DEST" -type f -exec chmod 644 {} +
chgrp www-data "$DEST/config.php"; chmod 640 "$DEST/config.php"

if (( MIGRATE )); then
  info "Migration de l'ancienne installation SambaWebAdmin"
  systemctl disable --now samba-webadmin-maint.timer samba-webadmin-maint.path >/dev/null 2>&1 || true
  rm -f /etc/systemd/system/samba-webadmin-maint{.service,.timer,.path,-request.service} /usr/local/sbin/samba-webadmin-maint
  [[ -d /var/lib/samba-webadmin && ! -d "$WORK" ]] && mv /var/lib/samba-webadmin "$WORK"
  [[ -d /etc/samba-webadmin && ! -d "$ETC" ]] && mv /etc/samba-webadmin "$ETC"
  [[ -d /var/lib/samba-webadmin-maint && ! -d /var/lib/openwebrsat-maint ]] && mv /var/lib/samba-webadmin-maint /var/lib/openwebrsat-maint
  rm -rf "$WORK/sessions"/sess_* 2>/dev/null || true          # anciens cookies : reconnexion nécessaire
  a2dissite -q samba-webadmin >/dev/null 2>&1 || true
  a2disconf -q samba-webadmin-hardening >/dev/null 2>&1 || true
  rm -f "$OLD_SITE" /etc/apache2/conf-available/samba-webadmin-hardening.conf
  [[ -d /opt/samba-webadmin && "$DEST" != /opt/samba-webadmin ]] && rm -rf /opt/samba-webadmin
  ok "Données reprises (rôles, journal d'audit, classement des GPO, sauvegardes)"
fi
mkdir -p "$WORK/sessions" "$ETC"
chown -R www-data:www-data "$WORK"; chmod 700 "$WORK" "$WORK/sessions"
# Statut de la maintenance : écrit par root, lu par le serveur web
mkdir -p /var/lib/openwebrsat-maint; chown root:www-data /var/lib/openwebrsat-maint; chmod 750 /var/lib/openwebrsat-maint

# ---------- Tâche de maintenance root (sauvegardes, contrôles) -------------
info "Installation de la tâche de maintenance (sauvegardes planifiées)"
install -m 755 "$SRC/system/openwebrsat-maint" /usr/local/sbin/openwebrsat-maint
for u in openwebrsat-maint.service openwebrsat-maint.timer openwebrsat-maint-request.service openwebrsat-maint.path; do
  install -m 644 "$SRC/system/$u" "/etc/systemd/system/$u"
done
if [[ ! -f "$ETC/backup.conf" ]]; then
  printf '# Géré par OpenWebRSAT\nENABLED=1\nHOUR=2\nDAYS=*\nKEEP=7\nDIR=/var/backups/samba-ad\n' > "$ETC/backup.conf"
fi
chown root:www-data "$ETC" "$ETC/backup.conf"; chmod 750 "$ETC"; chmod 664 "$ETC/backup.conf"
mkdir -p /var/backups/samba-ad; chown root:www-data /var/backups/samba-ad; chmod 750 /var/backups/samba-ad
systemctl daemon-reload
systemctl enable --now openwebrsat-maint.timer openwebrsat-maint.path >/dev/null 2>&1 || warn "Activation du minuteur systemd impossible"
ok "Sauvegarde quotidienne planifiée à 02:05 (modifiable dans « Santé du DC »)"

# ---------- Certificat de l'annuaire (LDAPS) --------------------------------
CA_SRC=/var/lib/samba/private/tls/ca.pem
CERT_SRC=/var/lib/samba/private/tls/cert.pem
if [[ -f "$CA_SRC" && -f "$CERT_SRC" ]] && openssl x509 -in "$CERT_SRC" -noout -checkhost "$FQDN" 2>/dev/null | grep -q 'does match'; then
  install -m 644 "$CA_SRC" "$ETC/ca.pem"
  ok "CA Samba installée : le certificat LDAPS sera vérifié"
else
  rm -f "$ETC/ca.pem"
  warn "Certificat LDAPS Samba absent ou ne correspondant pas à $FQDN : la vérification TLS LDAP sera désactivée (connexion locale)."
fi

# ---------- Apache -----------------------------------------------------------
info "Configuration d'Apache (HTTPS)"
if [[ -z "$CERT" ]]; then
  [[ -f /etc/ssl/certs/ssl-cert-snakeoil.pem ]] || make-ssl-cert generate-default-snakeoil >/dev/null 2>&1 || true
  CERT=/etc/ssl/certs/ssl-cert-snakeoil.pem; KEY=/etc/ssl/private/ssl-cert-snakeoil.key
  SELF=1
else
  SELF=0
fi
REQ=""; for n in $ALLOWED; do REQ+="        Require ip $n"$'\n'; done
cat > /etc/apache2/sites-available/openwebrsat.conf <<EOF
<VirtualHost *:80>
    ServerName $FQDN
    RewriteEngine On
    RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]
</VirtualHost>

<VirtualHost *:443>
    ServerName $FQDN
    DocumentRoot $DEST/public

    SSLEngine on
    SSLCertificateFile    $CERT
    SSLCertificateKeyFile $KEY
    SSLProtocol all -SSLv3 -TLSv1 -TLSv1.1
    SSLHonorCipherOrder off
    SSLSessionTickets off

    <Directory $DEST/public>
        Options -Indexes -FollowSymLinks
        AllowOverride None
        <RequireAny>
$REQ        </RequireAny>
    </Directory>

    Header always set Strict-Transport-Security "max-age=31536000"
    php_admin_value session.save_path "$WORK/sessions"
    php_admin_value session.gc_maxlifetime 3600
    php_admin_flag  expose_php off

    ErrorLog \${APACHE_LOG_DIR}/openwebrsat-error.log
    CustomLog \${APACHE_LOG_DIR}/openwebrsat-access.log combined
</VirtualHost>
EOF
# Durcissement global d'Apache : pas de version affichée, pas de méthode TRACE
cat > /etc/apache2/conf-available/openwebrsat-hardening.conf <<'EOF'
ServerTokens Prod
ServerSignature Off
TraceEnable Off
EOF
a2enconf -q openwebrsat-hardening >/dev/null
a2enmod -q ssl headers rewrite >/dev/null
a2enmod -q "php$PHPV" >/dev/null 2>&1 || true
a2dissite -q 000-default >/dev/null 2>&1 || true
a2ensite -q openwebrsat >/dev/null
apache2ctl configtest 2>&1 | grep -q 'Syntax OK' || { apache2ctl configtest; die "Configuration Apache invalide."; }
systemctl enable --now apache2 >/dev/null
systemctl reload apache2
ok "Apache configuré"

# ---------- Vérifications ----------------------------------------------------
runuser -u www-data -- php -r 'exit(function_exists("ldap_connect") ? 0 : 1);' && ok "Extension php-ldap chargée" || warn "php-ldap non chargée !"
if curl -sk --max-time 5 "https://127.0.0.1/index.php?p=login" -H "Host: $FQDN" | grep -q 'OpenWebRSAT'; then
  ok "Page de connexion accessible"
else
  warn "La page de connexion ne répond pas comme prévu : voir /var/log/apache2/openwebrsat-error.log"
fi

WHO="membre de « ${GROUP:-Domain Admins} »"
cat <<EOF

${C_G}Installation terminée.${C_0}
  → Ouvrez  https://$FQDN/   $( ((SELF)) && echo "(certificat auto-signé : remplacez-le avec -c/-k)" )
  → Connectez-vous avec un compte $WHO (ex : Administrator)
  Configuration : $DEST/config.php
  Journaux      : /var/log/apache2/openwebrsat-error.log
EOF
