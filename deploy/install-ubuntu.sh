#!/usr/bin/env bash
# =====================================================================
# نصب و به‌روزرسانی چت‌روم روی Ubuntu Server 24.04
#
#   sudo bash deploy/install-ubuntu.sh --domain chat.example.ir --admin admin
#
# - Nginx و MySQL از مخزن Ubuntu (یا آینه داخلی با --mirror)
# - PHP 8.5 از سورس رسمی php.net ساخته می‌شود (بدون SQLite)
# - گواهی TLS: گواهی خودتان با --tls-cert/--tls-key، وگرنه CA داخلی ساخته می‌شود
# - اجرای دوباره همین دستور برنامه را به‌روز می‌کند (پشتیبان، کپی، مایگریشن)
#
# نصب بدون اینترنت:
#   1) روی یک Ubuntu 24.04 با اینترنت:  sudo bash deploy/install-ubuntu.sh --download-packages /path/bundle
#   2) پوشه bundle و برنامه را به سرور ببرید:  sudo bash deploy/install-ubuntu.sh --domain ... --packages /path/bundle
# =====================================================================
set -Eeuo pipefail

PHP_SERIES="8.5"
PHP_PREFIX="/opt/php${PHP_SERIES/./}"
PHP_BIN="$PHP_PREFIX/bin/php"
APP_DIR="/var/www/chatroom"
DATA_DIR="/var/lib/chatroom"
LOG_DIR="/var/log/chatroom"
BACKUP_DIR="/var/backups/chatroom"
CONF_DIR="/etc/chatroom"
DB_NAME="chatroom_secure"
DB_USER="chatroom"
DOMAIN=""
EXTRA_NAMES=""
SITE_NAME=""
ADMIN_USER=""
TLS_CERT=""
TLS_KEY=""
PACKAGES_DIR=""
DOWNLOAD_DIR=""
MIRROR=""
PHP_VERSION=""
SSE_WORKERS=""
ENABLE_HSTS="false"
ASSUME_YES=0

SRC_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

RUNTIME_PACKAGES=(nginx mysql-server mysql-client openssl ca-certificates cron logrotate rsync curl tar gzip procps)
BUILD_PACKAGES=(build-essential pkg-config libssl-dev zlib1g-dev libonig-dev libcurl4-openssl-dev libsystemd-dev)

log() { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }
warn() { printf '\033[1;33m!! %s\033[0m\n' "$*" >&2; }
die() { printf '\033[1;31mخطا: %s\033[0m\n' "$*" >&2; exit 1; }
trap 'die "دستور ناموفق در خط $LINENO: $BASH_COMMAND"' ERR

usage() {
    cat <<'EOF'
Usage: sudo bash deploy/install-ubuntu.sh --domain NAME [options]

  --domain NAME           نام دامنه یا IP که کاربران با آن وارد می‌شوند (الزامی)
  --extra-names a,b       نام یا IP دیگر برای گواهی داخلی
  --admin USER            ساخت ادمین در نصب اول (رمز پرسیده می‌شود یا از CHATROOM_ADMIN_PASSWORD)
  --site-name NAME        نام نمایشی سایت
  --tls-cert FILE         گواهی خودتان (fullchain)
  --tls-key FILE          کلید گواهی
  --hsts                  فعال کردن HSTS (فقط وقتی همه دستگاه‌ها به گواهی اعتماد دارند)
  --mirror URL            آینه Ubuntu، مثلاً http://mirror.arvancloud.ir/ubuntu
  --packages DIR          نصب بدون اینترنت از پوشه‌ای که --download-packages ساخته
  --download-packages DIR فقط دانلود بسته‌ها و سورس PHP برای نصب بدون اینترنت
  --php-version X.Y.Z     نسخه مشخص PHP (پیش‌فرض: آخرین 8.5)
  --sse-workers N         تعداد worker پول SSE (پیش‌فرض بر اساس RAM)
  --app-dir DIR           پیش‌فرض /var/www/chatroom
  -y                      بدون پرسش
EOF
    exit "${1:-0}"
}

while [ $# -gt 0 ]; do
    case "$1" in
        --domain) DOMAIN="${2:-}"; shift 2 ;;
        --extra-names) EXTRA_NAMES="${2:-}"; shift 2 ;;
        --admin) ADMIN_USER="${2:-}"; shift 2 ;;
        --site-name) SITE_NAME="${2:-}"; shift 2 ;;
        --tls-cert) TLS_CERT="${2:-}"; shift 2 ;;
        --tls-key) TLS_KEY="${2:-}"; shift 2 ;;
        --hsts) ENABLE_HSTS="true"; shift ;;
        --mirror) MIRROR="${2:-}"; shift 2 ;;
        --packages) PACKAGES_DIR="${2:-}"; shift 2 ;;
        --download-packages) DOWNLOAD_DIR="${2:-}"; shift 2 ;;
        --php-version) PHP_VERSION="${2:-}"; shift 2 ;;
        --sse-workers) SSE_WORKERS="${2:-}"; shift 2 ;;
        --app-dir) APP_DIR="${2:-}"; shift 2 ;;
        -y|--yes) ASSUME_YES=1; shift ;;
        -h|--help) usage 0 ;;
        *) warn "گزینه ناشناخته: $1"; usage 1 ;;
    esac
done

[ "$(id -u)" -eq 0 ] || die "با sudo اجرا کنید."
. /etc/os-release
[ "${ID:-}" = "ubuntu" ] && [ "${VERSION_ID:-}" = "24.04" ] || die "این اسکریپت برای Ubuntu 24.04 است (این سیستم: ${PRETTY_NAME:-نامشخص})."
export DEBIAN_FRONTEND=noninteractive

# ---------------------------------------------------------------------
# مخزن و دانلود
# ---------------------------------------------------------------------

use_mirror() {
    [ -n "$MIRROR" ] || return 0
    [[ "$MIRROR" =~ ^https?://[A-Za-z0-9./_-]+$ ]] || die "آدرس آینه نامعتبر است."
    log "استفاده از آینه $MIRROR"
    local file=/etc/apt/sources.list.d/ubuntu.sources
    if [ -f "$file" ]; then
        [ -f "$file.chatroom-orig" ] || cp "$file" "$file.chatroom-orig"
        sed -i -E "s#^URIs: .*#URIs: ${MIRROR%/}/#" "$file"
    fi
}

# آخرین نسخه 8.5 و هش آن از php.net
php_release_info() {
    local json
    json="$(curl -fsS --max-time 30 "https://www.php.net/releases/index.php?json&version=${PHP_SERIES}")" || return 1
    printf '%s' "$json" | python3 -c '
import json, sys
data = json.load(sys.stdin)
for item in data["source"]:
    if item["filename"].endswith(".tar.gz"):
        print(data["version"], item["sha256"])
        break
'
}

fetch_php_source() {
    local dir="$1" version sha
    if [ -n "$PHP_VERSION" ]; then
        version="$PHP_VERSION"
        sha="$(curl -fsS --max-time 30 "https://www.php.net/releases/index.php?json&version=${version}" | python3 -c '
import json, sys
data = json.load(sys.stdin)
print(next(i["sha256"] for i in data["source"] if i["filename"].endswith(".tar.gz")))')" || die "اطلاعات PHP $version از php.net دریافت نشد."
    else
        read -r version sha < <(php_release_info) || die "php.net در دسترس نیست. از --packages استفاده کنید."
    fi
    log "دانلود PHP $version از php.net"
    curl -fSL --max-time 600 -o "$dir/php-$version.tar.gz" "https://www.php.net/distributions/php-$version.tar.gz"
    echo "$sha  php-$version.tar.gz" > "$dir/php-$version.tar.gz.sha256"
    (cd "$dir" && sha256sum -c "php-$version.tar.gz.sha256" >/dev/null) || die "هش سورس PHP درست نیست."
}

download_bundle() {
    local dir="$1"
    mkdir -p "$dir/debs"
    dir="$(cd "$dir" && pwd)"
    use_mirror
    log "به‌روزرسانی فهرست بسته‌ها"
    apt-get update -q
    apt-get install -y -q curl ca-certificates python3 >/dev/null
    log "محاسبه وابستگی‌ها"
    local closure
    closure="$(apt-cache depends --recurse --no-recommends --no-suggests --no-conflicts --no-breaks --no-replaces --no-enhances \
        "${RUNTIME_PACKAGES[@]}" "${BUILD_PACKAGES[@]}" python3 | grep -E '^[a-z0-9]' | sort -u)"
    log "دانلود $(echo "$closure" | wc -l) بسته"
    (
        cd "$dir/debs"
        # بسته مجازی نسخه قابل دانلود ندارد و نادیده گرفته می‌شود
        for package in $closure; do
            apt-get download -q "$package" >/dev/null 2>&1 || true
        done
    )
    # پوشه به یک مخزن محلی apt تبدیل می‌شود تا apt خودش از بین جایگزین‌ها انتخاب کند
    apt-get install -y -q dpkg-dev >/dev/null
    (cd "$dir/debs" && dpkg-scanpackages --multiversion . /dev/null 2>/dev/null > Packages)
    fetch_php_source "$dir"
    log "آماده شد: $dir ($(du -sh "$dir" | cut -f1))"
    echo "این پوشه را همراه برنامه به سرور ببرید و نصب را با --packages $dir اجرا کنید."
}

# فقط همین مخزن محلی خوانده می‌شود؛ نسخه نصب‌شده جدیدتر هرگز پایین نمی‌آید
install_from_bundle() {
    local dir sources
    dir="$(cd "$1" && pwd)"
    [ -s "$dir/debs/Packages" ] || die "فهرست بسته‌ها در $dir/debs نیست. پوشه را دوباره با --download-packages بسازید."
    sources="$(mktemp)"
    echo "deb [trusted=yes] file:$dir/debs ./" > "$sources"
    # پوشه ممکن است زیر /root باشد که کاربر محدود _apt به آن دسترسی ندارد
    local options=(-o "Dir::Etc::sourcelist=$sources" -o "Dir::Etc::sourceparts=-" -o "APT::Get::List-Cleanup=0" -o "APT::Sandbox::User=root")
    log "نصب از بسته‌های $dir (بدون اینترنت)"
    apt-get "${options[@]}" update -q
    apt-get "${options[@]}" install -y -q "${RUNTIME_PACKAGES[@]}" "${BUILD_PACKAGES[@]}" python3
    rm -f "$sources"
}

install_packages() {
    if [ -n "$PACKAGES_DIR" ]; then
        install_from_bundle "$PACKAGES_DIR"
    else
        use_mirror
        log "نصب Nginx، MySQL و ابزار ساخت از مخزن Ubuntu"
        apt-get update -q
        apt-get install -y -q "${RUNTIME_PACKAGES[@]}" "${BUILD_PACKAGES[@]}" python3
    fi
    systemctl enable --now mysql nginx cron >/dev/null 2>&1 || true
}

# ---------------------------------------------------------------------
# PHP
# ---------------------------------------------------------------------

build_php() {
    local work tarball version
    work="$(mktemp -d)"
    if [ -n "$PACKAGES_DIR" ]; then
        tarball="$(ls -1 "$PACKAGES_DIR"/php-${PHP_SERIES}.*.tar.gz 2>/dev/null | sort -V | tail -1)"
        [ -n "$tarball" ] || die "سورس PHP در $PACKAGES_DIR نیست."
        (cd "$PACKAGES_DIR" && sha256sum -c "$(basename "$tarball").sha256" >/dev/null) || die "هش سورس PHP درست نیست."
        cp "$tarball" "$work/"
    else
        fetch_php_source "$work"
    fi
    tarball="$(ls -1 "$work"/php-*.tar.gz)"
    version="$(basename "$tarball" .tar.gz)"
    version="${version#php-}"

    if [ -x "$PHP_PREFIX/bin/php" ] && [ "$("$PHP_PREFIX/bin/php" -r 'echo PHP_VERSION;')" = "$version" ]; then
        log "PHP $version از قبل نصب است"
        rm -rf "$work"
        return
    fi

    log "ساخت PHP $version (چند دقیقه طول می‌کشد)"
    tar -xzf "$tarball" -C "$work"
    (
        cd "$work/php-$version"
        ./configure --prefix="$PHP_PREFIX" \
            --with-config-file-path="$PHP_PREFIX/etc" \
            --with-config-file-scan-dir="$PHP_PREFIX/etc/conf.d" \
            --enable-fpm --with-fpm-user=www-data --with-fpm-group=www-data --with-fpm-systemd \
            --disable-cgi --disable-phpdbg \
            --without-sqlite3 --without-pdo-sqlite \
            --with-pdo-mysql=mysqlnd --enable-mbstring --with-openssl --with-zlib --with-curl \
            --without-libxml --disable-dom --disable-simplexml --disable-xml --disable-xmlreader --disable-xmlwriter \
            >"$work/configure.log" 2>&1 || { tail -30 "$work/configure.log"; exit 1; }
        make -j"$(nproc)" >"$work/make.log" 2>&1 || { tail -40 "$work/make.log"; exit 1; }
        make install >/dev/null
        install -D -m 644 php.ini-production "$PHP_PREFIX/etc/php.ini-production"
    )
    rm -rf "$work"
    ln -sf "$PHP_PREFIX/bin/php" /usr/local/bin/php
    "$PHP_PREFIX/bin/php" -m | grep -qx 'pdo_mysql' || die "PHP بدون pdo_mysql ساخته شد."
    log "PHP $("$PHP_PREFIX/bin/php" -r 'echo PHP_VERSION;') ساخته شد"
}

configure_php() {
    log "تنظیم PHP-FPM"
    mkdir -p "$PHP_PREFIX/etc/conf.d" "$PHP_PREFIX/etc/php-fpm.d"
    [ -f "$PHP_PREFIX/etc/php.ini" ] || cp "$PHP_PREFIX/etc/php.ini-production" "$PHP_PREFIX/etc/php.ini"

    cat > "$PHP_PREFIX/etc/conf.d/90-chatroom.ini" <<EOF
; باید کمی بیشتر از MAX_FILE_SIZE برنامه و هم‌اندازه client_max_body_size در Nginx باشد
upload_max_filesize = 12M
post_max_size = 12M
expose_php = Off
date.timezone = Asia/Tehran
; سوکت MySQL در Ubuntu؛ PHP ساخته‌شده از سورس پیش‌فرض دیگری دارد
pdo_mysql.default_socket = /run/mysqld/mysqld.sock
session.save_path = "$DATA_DIR/sessions"
session.gc_probability = 1
session.gc_divisor = 100
opcache.enable = 1
opcache.enable_cli = 0
opcache.memory_consumption = 64
opcache.revalidate_freq = 2
EOF

    cat > "$PHP_PREFIX/etc/php-fpm.conf" <<EOF
[global]
pid = /run/php/chatroom-fpm.pid
error_log = $LOG_DIR/php-fpm.log
include = $PHP_PREFIX/etc/php-fpm.d/*.conf
EOF

    local memory_mb workers sse_limit
    memory_mb="$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo)"
    if [ -n "$SSE_WORKERS" ]; then
        workers="$SSE_WORKERS"
    else
        # هر worker بیکار SSE حدود ۱۵ تا ۲۰ مگابایت حافظه می‌گیرد
        workers=$(( memory_mb / 24 ))
        [ "$workers" -lt 40 ] && workers=40
        [ "$workers" -gt 200 ] && workers=200
    fi
    sse_limit=$(( workers * 9 / 10 ))
    echo "$sse_limit" > "$CONF_DIR/sse-limit"

    sed -e "s/^pm.max_children = 200/pm.max_children = $workers/" \
        -e "s/^pm.start_servers = 30/pm.start_servers = $(( workers / 7 + 1 ))/" \
        -e "s/^pm.min_spare_servers = 20/pm.min_spare_servers = $(( workers / 10 + 1 ))/" \
        -e "s/^pm.max_spare_servers = 60/pm.max_spare_servers = $(( workers / 3 + 1 ))/" \
        "$SRC_DIR/deploy/php-fpm-chatroom.conf.example" > "$PHP_PREFIX/etc/php-fpm.d/chatroom.conf"
    # هر دو پول تنظیمات را از بیرون webroot می‌خوانند
    sed -i "/^\[chatroom\]/a env[CHATROOM_CONFIG_FILE] = $CONF_DIR/config.php" "$PHP_PREFIX/etc/php-fpm.d/chatroom.conf"
    sed -i "/^\[chatroom-sse\]/a env[CHATROOM_CONFIG_FILE] = $CONF_DIR/config.php" "$PHP_PREFIX/etc/php-fpm.d/chatroom.conf"

    cat > /etc/systemd/system/chatroom-php-fpm.service <<EOF
[Unit]
Description=PHP $PHP_SERIES FastCGI Process Manager (chatroom)
After=network.target mysql.service

[Service]
Type=notify
ExecStart=$PHP_PREFIX/sbin/php-fpm --nodaemonize --fpm-config $PHP_PREFIX/etc/php-fpm.conf
ExecReload=/bin/kill -USR2 \$MAINPID
RuntimeDirectory=php
RuntimeDirectoryPreserve=yes
PrivateTmp=true
Restart=on-failure

[Install]
WantedBy=multi-user.target
EOF
    "$PHP_PREFIX/sbin/php-fpm" --test --fpm-config "$PHP_PREFIX/etc/php-fpm.conf" >/dev/null 2>&1 \
        || "$PHP_PREFIX/sbin/php-fpm" --test --fpm-config "$PHP_PREFIX/etc/php-fpm.conf"
    systemctl daemon-reload
    systemctl enable chatroom-php-fpm >/dev/null 2>&1
}

# ---------------------------------------------------------------------
# برنامه، دیتابیس و تنظیمات
# ---------------------------------------------------------------------

prepare_dirs() {
    install -d -m 755 "$CONF_DIR" "$DATA_DIR" "$DATA_DIR/public" "$APP_DIR"
    install -d -m 750 -o www-data -g www-data "$DATA_DIR/uploads" "$DATA_DIR/state" "$LOG_DIR"
    install -d -m 700 -o www-data -g www-data "$DATA_DIR/sessions"
    install -d -m 700 "$BACKUP_DIR"
}

random_secret() {
    openssl rand -base64 36 | tr -d '/+=\n' | cut -c1-32
}

write_config() {
    if [ -f "$CONF_DIR/config.php" ]; then
        return
    fi
    log "ساخت $CONF_DIR/config.php"
    local password site
    password="$(random_secret)"
    site="${SITE_NAME:-چت روم امن}"
    CHATROOM_NEW_DB_PASSWORD="$password"
    SITE="$site" DBP="$password" DBN="$DB_NAME" DBU="$DB_USER" DATA="$DATA_DIR" LOGS="$LOG_DIR" HSTS="$ENABLE_HSTS" \
        "$PHP_BIN" -r '
$config = [
    "DB_HOST" => "localhost",
    "DB_NAME" => getenv("DBN"),
    "DB_USER" => getenv("DBU"),
    "DB_PASS" => getenv("DBP"),
    "SITE_NAME" => getenv("SITE"),
    "UPLOAD_DIR" => getenv("DATA") . "/uploads",
    "EVENT_SIGNAL_FILE" => getenv("DATA") . "/state/events.signal",
    "ERROR_LOG_FILE" => getenv("LOGS") . "/error.log",
    "ENABLE_HSTS" => getenv("HSTS") === "true",
    "DEBUG_MODE" => false,
];
echo "<?php\n// ساخته‌شده توسط install-ubuntu.sh؛ رمز دیتابیس اینجاست و فقط root و www-data آن را می‌خوانند\nreturn " . var_export($config, true) . ";\n";
' > "$CONF_DIR/config.php"
    chown root:www-data "$CONF_DIR/config.php"
    chmod 640 "$CONF_DIR/config.php"
}

setup_database() {
    log "آماده‌سازی دیتابیس"
    systemctl start mysql
    local exists tables
    exists="$(mysql -N -e "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '$DB_NAME'")"
    if [ "$exists" = "0" ]; then
        sed -e "s/chatroom_secure/$DB_NAME/g" "$SRC_DIR/database.sql" | mysql
    fi
    if [ -n "${CHATROOM_NEW_DB_PASSWORD:-}" ]; then
        mysql <<EOF
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$CHATROOM_NEW_DB_PASSWORD';
ALTER USER '$DB_USER'@'localhost' IDENTIFIED BY '$CHATROOM_NEW_DB_PASSWORD';
EOF
    fi
    # کاربر برنامه فقط داده را می‌خواند و می‌نویسد؛ تغییر ساختار با root انجام می‌شود
    mysql -e "GRANT SELECT, INSERT, UPDATE, DELETE ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost'"
    tables="$(mysql -N -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$DB_NAME'")"
    [ "$tables" -gt 0 ] || die "جدول‌های دیتابیس ساخته نشدند."
}

deploy_files() {
    log "کپی برنامه در $APP_DIR"
    rsync -a --delete --chown=root:root --chmod=D755,F644 \
        --exclude='.git*' --exclude='.github' --exclude='tests' --exclude='docker' --exclude='docker-compose.yml' \
        --exclude='.dockerignore' --exclude='deploy' --exclude='design-demos' --exclude='*.md' \
        --exclude='config.local.php' --exclude='uploads/*' --exclude='logs/*' \
        "$SRC_DIR/" "$APP_DIR/"
    "$PHP_BIN" "$SRC_DIR/deploy/strip-comments.php" "$APP_DIR" >/dev/null
}

run_migrations() {
    log "اجرای مایگریشن‌ها"
    CHATROOM_CONFIG_FILE="$CONF_DIR/config.php" CHATROOM_DB_USER=root CHATROOM_DB_PASS='' \
        CHATROOM_ERROR_LOG_FILE="$LOG_DIR/migrate.log" "$PHP_BIN" "$APP_DIR/scripts/migrate.php"
}

# ---------------------------------------------------------------------
# TLS و Nginx
# ---------------------------------------------------------------------

is_ip() { [[ "$1" =~ ^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$ ]]; }

setup_tls() {
    install -d -m 750 "$CONF_DIR/tls"
    if [ -n "$TLS_CERT" ]; then
        [ -f "$TLS_CERT" ] && [ -f "$TLS_KEY" ] || die "فایل گواهی یا کلید پیدا نشد."
        install -m 644 "$TLS_CERT" "$CONF_DIR/tls/fullchain.pem"
        install -m 600 "$TLS_KEY" "$CONF_DIR/tls/privkey.pem"
        return
    fi
    if [ -f "$CONF_DIR/tls/fullchain.pem" ] && [ -f "$CONF_DIR/tls/ca.crt" ]; then
        return
    fi
    log "ساخت CA داخلی و گواهی برای $DOMAIN"
    local san="" name
    for name in $DOMAIN ${EXTRA_NAMES//,/ }; do
        if is_ip "$name"; then san="$san,IP:$name"; else san="$san,DNS:$name"; fi
    done
    san="${san#,}"
    (
        cd "$CONF_DIR/tls"
        umask 077
        # شروع اعتبار یک روز عقب‌تر است تا ساعت کمی عقب گوشی یا کامپیوتر کاربر خطا ندهد
        local start ca_end server_end work
        start="$(date -u -d '1 day ago' +%Y%m%d%H%M%SZ)"
        ca_end="$(date -u -d '+10 years' +%Y%m%d%H%M%SZ)"
        server_end="$(date -u -d '+825 days' +%Y%m%d%H%M%SZ)"
        work="$(mktemp -d)"
        : > "$work/index.txt"
        openssl rand -hex 16 > "$work/serial"
        cat > "$work/ca.cnf" <<EOF
[ ca ]
default_ca = local
[ local ]
database = $work/index.txt
serial = $work/serial
new_certs_dir = $work
default_md = sha256
policy = any
unique_subject = no
[ any ]
commonName = supplied
[ ca_ext ]
basicConstraints = critical, CA:TRUE
keyUsage = critical, keyCertSign, cRLSign
subjectKeyIdentifier = hash
[ server_ext ]
basicConstraints = CA:FALSE
keyUsage = critical, digitalSignature, keyEncipherment
extendedKeyUsage = serverAuth
subjectAltName = $san
authorityKeyIdentifier = keyid
EOF
        openssl req -new -nodes -newkey rsa:3072 -subj "/CN=Chatroom Local CA" -keyout ca.key -out "$work/ca.csr" >/dev/null 2>&1
        openssl ca -batch -notext -config "$work/ca.cnf" -selfsign -keyfile ca.key -extensions ca_ext \
            -startdate "$start" -enddate "$ca_end" -in "$work/ca.csr" -out ca.crt >/dev/null 2>&1
        openssl req -new -nodes -newkey rsa:2048 -subj "/CN=$DOMAIN" -keyout privkey.pem -out "$work/server.csr" >/dev/null 2>&1
        openssl ca -batch -notext -config "$work/ca.cnf" -cert ca.crt -keyfile ca.key -extensions server_ext \
            -startdate "$start" -enddate "$server_end" -in "$work/server.csr" -out server.crt >/dev/null 2>&1
        cat server.crt ca.crt > fullchain.pem
        rm -rf "$work"
        chmod 644 ca.crt fullchain.pem server.crt
    )
}

configure_nginx() {
    log "تنظیم Nginx"
    local limit names conf=/etc/nginx/sites-available/chatroom
    limit="$(cat "$CONF_DIR/sse-limit")"
    names="$DOMAIN ${EXTRA_NAMES//,/ }"
    sed -e "s#server_name chat.example.ir;#server_name $names;#" \
        -e "s#root /var/www/chatroom;#root $APP_DIR;#" \
        -e "s#limit_conn chatroom_sse 180;#limit_conn chatroom_sse $limit;#" \
        "$SRC_DIR/deploy/nginx-chatroom.conf.example" > "$conf"
    # Nginx مخزن Ubuntu 24.04 نسخه 1.24 است و دستور «http2 on» از 1.25.1 آمده است
    local nginx_version
    nginx_version="$(nginx -v 2>&1 | sed -n 's#.*nginx/\([0-9.]*\).*#\1#p')"
    if dpkg --compare-versions "$nginx_version" lt 1.25.1; then
        sed -i -e 's#^\(\s*\)listen 443 ssl;#\1listen 443 ssl http2;#' -e '/^\s*http2 on;/d' "$conf"
    fi
    if [ -f "$CONF_DIR/tls/ca.crt" ] && [ -z "$TLS_CERT" ]; then
        # دستگاه‌ها گواهی CA داخلی را از همین آدرس می‌گیرند؛ پوشه tls فقط برای root است
        install -m 644 "$CONF_DIR/tls/ca.crt" "$DATA_DIR/public/chatroom-ca.crt"
        sed -i "0,/    return 301 https:\/\/\$host\$request_uri;/s##    location = /chatroom-ca.crt {\n        alias $DATA_DIR/public/chatroom-ca.crt;\n        default_type application/x-x509-ca-cert;\n    }\n    location / {\n        return 301 https://\$host\$request_uri;\n    }#" "$conf"
    fi
    ln -sf "$conf" /etc/nginx/sites-enabled/chatroom
    rm -f /etc/nginx/sites-enabled/default
    nginx -t
}

# ---------------------------------------------------------------------
# کارهای زمان‌بندی‌شده، ابزار و ادمین
# ---------------------------------------------------------------------

install_tools() {
    cat > /usr/local/sbin/chatroom <<EOF
#!/bin/sh
# ابزار مدیریت: chatroom admin-password USER | admin-2fa-reset USER | migrate | backup | restore FILE --yes | cleanup
export CHATROOM_CONFIG_FILE=$CONF_DIR/config.php
command="\$1"
[ -n "\$command" ] && shift
case "\$command" in
    admin-password|admin-2fa-reset|cleanup)
        exec $PHP_BIN $APP_DIR/scripts/\$command.php "\$@" ;;
    backup)
        exec $PHP_BIN $APP_DIR/scripts/backup.php "\${1:-$BACKUP_DIR}" --keep=14 ;;
    migrate|restore)
        CHATROOM_DB_USER=root CHATROOM_DB_PASS= exec $PHP_BIN $APP_DIR/scripts/\$command.php "\$@" ;;
    *)
        echo "Usage: chatroom admin-password USER | admin-2fa-reset USER | migrate | backup [DIR] | restore FILE --yes | cleanup" >&2
        exit 1 ;;
esac
EOF
    chmod 750 /usr/local/sbin/chatroom

    cat > /etc/cron.d/chatroom <<EOF
# نگهداری پیام و پشتیبان روزانه چت‌روم
SHELL=/bin/sh
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
CHATROOM_CONFIG_FILE=$CONF_DIR/config.php
15 3 * * * www-data $PHP_BIN $APP_DIR/scripts/cleanup.php >> $LOG_DIR/cron.log 2>&1
45 3 * * * root $PHP_BIN $APP_DIR/scripts/backup.php $BACKUP_DIR --keep=14 >> $LOG_DIR/cron.log 2>&1
EOF
    chmod 644 /etc/cron.d/chatroom

    cat > /etc/logrotate.d/chatroom <<EOF
$LOG_DIR/*.log {
    weekly
    rotate 8
    compress
    delaycompress
    missingok
    notifempty
    create 0640 www-data www-data
    sharedscripts
    postrotate
        systemctl kill -s USR1 chatroom-php-fpm >/dev/null 2>&1 || true
    endscript
}
EOF
}

create_admin() {
    local count
    count="$(mysql -N -e "SELECT COUNT(*) FROM \`$DB_NAME\`.admins")"
    [ "$count" = "0" ] || return 0
    if [ -z "$ADMIN_USER" ]; then
        if [ "$ASSUME_YES" -eq 0 ] && [ -t 0 ]; then
            read -r -p "نام کاربری ادمین: " ADMIN_USER
        fi
    fi
    if [ -z "$ADMIN_USER" ]; then
        warn "ادمینی ساخته نشد. بعداً اجرا کنید: sudo chatroom admin-password USERNAME"
        return 0
    fi
    local password="${CHATROOM_ADMIN_PASSWORD:-}" again=""
    if [ -z "$password" ]; then
        [ -t 0 ] || { warn "رمز ادمین داده نشد. بعداً اجرا کنید: sudo chatroom admin-password $ADMIN_USER"; return 0; }
        read -r -s -p "رمز ادمین (حداقل ۸ کاراکتر با حرف بزرگ، کوچک و عدد): " password; echo
        read -r -s -p "تکرار رمز: " again; echo
        [ "$password" = "$again" ] || die "رمزها یکسان نیستند."
    fi
    printf '%s\n' "$password" | CHATROOM_CONFIG_FILE="$CONF_DIR/config.php" "$PHP_BIN" "$APP_DIR/scripts/admin-password.php" "$ADMIN_USER"
}

open_firewall() {
    if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q 'Status: active'; then
        ufw allow 80/tcp >/dev/null
        ufw allow 443/tcp >/dev/null
    fi
}

health_check() {
    log "بررسی سلامت"
    local url="https://$DOMAIN/health.php" result
    result="$(curl -fsS --max-time 15 --resolve "$DOMAIN:443:127.0.0.1" -k "$url" || true)"
    if printf '%s' "$result" | grep -q '"ok"\|ok'; then
        echo "سلامت: $result"
    else
        warn "health.php پاسخ درستی نداد: $result"
        return 1
    fi
}

# ---------------------------------------------------------------------
# اجرا
# ---------------------------------------------------------------------

if [ -n "$DOWNLOAD_DIR" ]; then
    download_bundle "$DOWNLOAD_DIR"
    exit 0
fi

[ -n "$DOMAIN" ] || usage 1
[[ "$DOMAIN" =~ ^[A-Za-z0-9.-]+$ ]] || die "نام دامنه نامعتبر است."
[ -z "$EXTRA_NAMES" ] || [[ "$EXTRA_NAMES" =~ ^[A-Za-z0-9.,-]+$ ]] || die "نام‌های اضافه نامعتبر است."
[[ "$DB_NAME" =~ ^[A-Za-z0-9_]+$ ]] || die "نام دیتابیس نامعتبر است."
[ -f "$SRC_DIR/chat.php" ] && [ -f "$SRC_DIR/database.sql" ] || die "اسکریپت باید از داخل پوشه برنامه اجرا شود."

UPGRADE=0
[ -f "$CONF_DIR/config.php" ] && UPGRADE=1

prepare_dirs
install_packages
build_php
configure_php
write_config

if [ "$UPGRADE" -eq 1 ] && [ -f "$APP_DIR/scripts/backup.php" ]; then
    log "پشتیبان پیش از به‌روزرسانی"
    CHATROOM_CONFIG_FILE="$CONF_DIR/config.php" "$PHP_BIN" "$APP_DIR/scripts/backup.php" "$BACKUP_DIR" --keep=14
fi

setup_database
deploy_files
run_migrations
setup_tls
configure_nginx
install_tools
systemctl restart chatroom-php-fpm
systemctl reload nginx || systemctl restart nginx
create_admin
open_firewall
health_check || true

log "تمام شد"
cat <<EOF

  آدرس:          https://$DOMAIN/
  پنل مدیریت:    https://$DOMAIN/admin-login.php
  تنظیمات:       $CONF_DIR/config.php
  فایل‌ها:        $DATA_DIR/uploads
  پشتیبان روزانه: $BACKUP_DIR
  ابزار مدیریت:  sudo chatroom (admin-password, admin-2fa-reset, backup, restore, migrate)
EOF
if [ -f "$CONF_DIR/tls/ca.crt" ] && [ -z "$TLS_CERT" ]; then
    cat <<EOF

  گواهی CA داخلی را یک بار روی هر دستگاه نصب کنید تا مرورگر هشدار ندهد:
    http://$DOMAIN/chatroom-ca.crt
EOF
fi
