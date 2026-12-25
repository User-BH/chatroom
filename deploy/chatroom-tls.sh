#!/usr/bin/env bash
# =====================================================================
# مدیریت گواهی HTTPS چت‌روم
#
#   chatroom-tls.sh issue NAME...      گواهی داخلی برای این نام‌ها؛ اگر گواهی سالم موجود باشد دست نمی‌خورد
#   chatroom-tls.sh import CERT KEY    نصب گواهی خودتان
#   chatroom-tls.sh check CERT KEY     بررسی گواهی خودتان بدون نصب
#   chatroom-tls.sh renew [--force]    تمدید گواهی داخلی نزدیک به انقضا (cron روزانه)
#   chatroom-tls.sh status             نوع، نام‌ها و تاریخ انقضا
#   chatroom-tls.sh is-internal        کد خروج 0 یعنی گواهی فعلی را CA داخلی صادر کرده
#
# گواهی‌ای که CA داخلی صادر نکرده هرگز با گواهی داخلی جایگزین نمی‌شود.
# در تمدید، CA عوض نمی‌شود؛ پس لازم نیست چیزی دوباره روی دستگاه‌ها نصب شود.
# =====================================================================
set -Eeuo pipefail

TLS_DIR="${CHATROOM_TLS_DIR:-/etc/chatroom/tls}"
# مرورگرهای Apple گواهی CA داخلی با اعتبار بیشتر از ۸۲۵ روز را نمی‌پذیرند
SERVER_DAYS="${CHATROOM_TLS_DAYS:-825}"
RENEW_DAYS=30
CA_WARN_DAYS=180

CERT="$TLS_DIR/fullchain.pem"
KEY="$TLS_DIR/privkey.pem"
CA_CERT="$TLS_DIR/ca.crt"
CA_KEY="$TLS_DIR/ca.key"
WORK=""
trap '[ -z "$WORK" ] || rm -rf "$WORK"' EXIT

# هشدار در syslog هم ثبت می‌شود تا مانیتورینگ سرور آن را ببیند
warn() {
    printf '!! %s\n' "$*" >&2
    if [ -d /run/systemd/system ] && command -v logger >/dev/null 2>&1; then
        logger -t chatroom-tls -p daemon.warning -- "$*" || true
    fi
}
die() { warn "$*"; exit 1; }

is_ip() { [[ "$1" =~ ^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$ ]]; }

# آیا گواهی تا این تعداد روز دیگر منقضی می‌شود؟
expires_within() { ! openssl x509 -in "$1" -noout -checkend $(( $2 * 86400 )) >/dev/null 2>&1; }
end_date() { openssl x509 -in "$1" -noout -enddate | cut -d= -f2; }

# نام‌های گواهی به شکل DNS:name یا IP:address، هر کدام در یک خط
cert_names() {
    openssl x509 -in "$1" -noout -ext subjectAltName 2>/dev/null \
        | sed 1d | tr ',' '\n' | sed -e 's/^ *//' -e 's/^IP Address:/IP:/' -e '/^$/d'
}

# مخزن گواهی‌های سیستم کنار گذاشته می‌شود تا گواهی عمومی معتبر، داخلی شمرده نشود
is_internal() {
    [ -f "$CERT" ] && [ -f "$CA_CERT" ] \
        && openssl verify -no_check_time -no-CApath -no-CAstore -CAfile "$CA_CERT" "$CERT" >/dev/null 2>&1
}

pair_matches() {
    local public
    [ -f "$1" ] && [ -f "$2" ] || return 1
    public="$(openssl x509 -in "$1" -noout -pubkey 2>/dev/null)" || return 1
    [ "$public" = "$(openssl pkey -in "$2" -passin pass: -pubout 2>/dev/null)" ]
}

check_pair() {
    local cert="$1" key="$2"
    [ -f "$cert" ] && [ -f "$key" ] || die "فایل گواهی یا کلید پیدا نشد."
    openssl x509 -in "$cert" -noout >/dev/null 2>&1 || die "فایل گواهی معتبر نیست: $cert"
    openssl pkey -in "$key" -passin pass: -noout >/dev/null 2>&1 || die "فایل کلید معتبر نیست یا رمز دارد: $key"
    pair_matches "$cert" "$key" || die "کلید با گواهی جور نیست."
    ! expires_within "$cert" 0 || die "گواهی منقضی شده است ($(end_date "$cert"))."
}

# جایگزینی گواهی و کلید آماده‌شده در WORK؛ اگر یکی منتقل نشود، جفت قبلی برمی‌گردد
# قطع ناگهانی بین دو mv را cmd_issue و cmd_renew با pair_matches تشخیص می‌دهند
install_pair() {
    check_pair "$WORK/fullchain.pem" "$WORK/privkey.pem"
    chmod 644 "$WORK/fullchain.pem"
    chmod 600 "$WORK/privkey.pem"
    [ ! -f "$KEY" ] || cp -p "$KEY" "$WORK/previous.key"
    if ! mv "$WORK/privkey.pem" "$KEY" || ! mv "$WORK/fullchain.pem" "$CERT"; then
        if [ -f "$WORK/previous.key" ]; then mv "$WORK/previous.key" "$KEY"; else rm -f "$KEY"; fi
        die "نصب گواهی ناموفق بود؛ گواهی قبلی حفظ شد."
    fi
    rm -rf "$WORK"
    WORK=""
}

reload_nginx() {
    if command -v nginx >/dev/null 2>&1 && systemctl is-active --quiet nginx 2>/dev/null; then
        nginx -t >/dev/null 2>&1 && systemctl reload nginx
    fi
}

write_ca_config() {
    : > "$WORK/index.txt"
    openssl rand -hex 16 > "$WORK/serial"
    cat > "$WORK/ca.cnf" <<EOF
[ ca ]
default_ca = local
[ local ]
database = $WORK/index.txt
serial = $WORK/serial
new_certs_dir = $WORK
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
subjectAltName = $1
authorityKeyIdentifier = keyid
EOF
}

# صدور گواهی سرور برای فهرست نام‌ها (DNS:a,IP:b)؛ CA فقط اگر اصلاً وجود نداشته باشد ساخته می‌شود
issue_certificate() {
    local san="$1" start end ca_end first
    umask 077
    # کنار مقصد ساخته می‌شود تا جابه‌جایی نهایی در یک فایل‌سیستم باشد
    WORK="$(mktemp -d "$TLS_DIR/.work.XXXXXX")"
    write_ca_config "$san"
    # شروع اعتبار یک روز عقب‌تر است تا ساعت کمی عقب گوشی یا کامپیوتر کاربر خطا ندهد
    start="$(date -u -d '1 day ago' +%Y%m%d%H%M%SZ)"

    if [ ! -f "$CA_CERT" ] && [ ! -f "$CA_KEY" ]; then
        openssl req -new -nodes -newkey rsa:3072 -subj "/CN=Chatroom Local CA" -keyout "$WORK/ca.key" -out "$WORK/ca.csr" >/dev/null 2>&1
        openssl ca -batch -notext -config "$WORK/ca.cnf" -selfsign -keyfile "$WORK/ca.key" -extensions ca_ext \
            -startdate "$start" -enddate "$(date -u -d '+10 years' +%Y%m%d%H%M%SZ)" -in "$WORK/ca.csr" -out "$WORK/ca.crt" >/dev/null 2>&1 \
            || die "ساخت CA داخلی ناموفق بود."
        chmod 644 "$WORK/ca.crt"
        mv "$WORK/ca.key" "$CA_KEY"
        mv "$WORK/ca.crt" "$CA_CERT"
    fi
    [ -f "$CA_CERT" ] && [ -f "$CA_KEY" ] || die "ca.crt یا ca.key در $TLS_DIR نیست؛ بدون هر دو نمی‌توان گواهی صادر کرد."
    ! expires_within "$CA_CERT" 0 || die "CA داخلی منقضی شده است ($(end_date "$CA_CERT"))."

    # اعتبار گواهی سرور از خود CA بیشتر نمی‌شود
    end="$(date -u -d "+$SERVER_DAYS days" +%Y%m%d%H%M%SZ)"
    ca_end="$(date -u -d "$(end_date "$CA_CERT")" +%Y%m%d%H%M%SZ)"
    [[ "$end" < "$ca_end" ]] || end="$ca_end"

    first="${san%%,*}"
    # CN حداکثر ۶۴ کاراکتر است؛ مرورگرها فقط subjectAltName را می‌خوانند
    first="${first#*:}"
    openssl req -new -nodes -newkey rsa:2048 -subj "/CN=${first:0:64}" -keyout "$WORK/privkey.pem" -out "$WORK/server.csr" >/dev/null 2>&1
    openssl ca -batch -notext -config "$WORK/ca.cnf" -cert "$CA_CERT" -keyfile "$CA_KEY" -extensions server_ext \
        -startdate "$start" -enddate "$end" -in "$WORK/server.csr" -out "$WORK/server.crt" >/dev/null 2>&1 \
        || die "صدور گواهی ناموفق بود."
    cat "$WORK/server.crt" "$CA_CERT" > "$WORK/fullchain.pem"
    # گواهی قبلی تا وقتی گواهی تازه کامل بررسی نشده سر جایش می‌ماند
    install_pair
}

warn_expiry() {
    if is_internal; then
        ! expires_within "$CA_CERT" "$CA_WARN_DAYS" \
            || warn "CA داخلی در $(end_date "$CA_CERT") منقضی می‌شود. CA تازه باید روی همه دستگاه‌ها نصب شود."
    elif ! pair_matches "$CERT" "$KEY"; then
        warn "کلید با گواهی HTTPS جور نیست. گواهی را دوباره با --tls-cert و --tls-key نصب کنید."
    elif expires_within "$CERT" 0; then
        warn "گواهی HTTPS منقضی شده است ($(end_date "$CERT")). گواهی تازه را با --tls-cert و --tls-key نصب کنید."
    elif expires_within "$CERT" "$RENEW_DAYS"; then
        warn "گواهی HTTPS در $(end_date "$CERT") منقضی می‌شود و خودکار تمدید نمی‌شود. گواهی تازه را با --tls-cert و --tls-key نصب کنید."
    fi
}

cmd_issue() {
    [ $# -gt 0 ] || die "حداقل یک نام لازم است."
    install -d -m 750 "$TLS_DIR"
    local name entry names=() current=() missing=0

    if [ -f "$CERT" ] && ! is_internal; then
        echo "گواهی فعلی را CA داخلی صادر نکرده است و حفظ می‌شود."
        for name in "$@"; do
            if is_ip "$name"; then entry="$(openssl x509 -in "$CERT" -noout -checkip "$name")"
            else entry="$(openssl x509 -in "$CERT" -noout -checkhost "$name")"; fi
            [[ "$entry" != *"NOT match"* ]] || warn "گواهی فعلی برای $name صادر نشده است."
        done
        warn_expiry
        return
    fi

    for name in "$@"; do
        if is_ip "$name"; then names+=("IP:$name"); else names+=("DNS:$name"); fi
    done
    if [ -f "$CERT" ]; then
        mapfile -t current < <(cert_names "$CERT")
    fi
    for entry in "${names[@]}"; do
        [[ " ${current[*]-} " == *" $entry "* ]] || missing=1
    done
    if pair_matches "$CERT" "$KEY" && [ "$missing" -eq 0 ] && ! expires_within "$CERT" "$RENEW_DAYS"; then
        warn_expiry
        return
    fi

    # نام‌های قبلی هم می‌مانند تا اجرای دوباره بدون --extra-names دسترسی کسی را قطع نکند
    issue_certificate "$(printf '%s\n' "${names[@]}" ${current[@]+"${current[@]}"} | awk '!seen[$0]++' | paste -sd,)"
    echo "گواهی داخلی صادر شد؛ اعتبار تا $(end_date "$CERT")"
    warn_expiry
}

cmd_import() {
    [ $# -eq 2 ] || die "گواهی و کلید هر دو لازم است."
    check_pair "$1" "$2"
    install -d -m 750 "$TLS_DIR"
    umask 077
    WORK="$(mktemp -d "$TLS_DIR/.work.XXXXXX")"
    cat "$1" > "$WORK/fullchain.pem"
    cat "$2" > "$WORK/privkey.pem"
    install_pair
    warn_expiry
}

cmd_renew() {
    [ -f "$CERT" ] || die "گواهی در $TLS_DIR نیست."
    if is_internal && { [ "${1:-}" = "--force" ] || expires_within "$CERT" "$RENEW_DAYS" || ! pair_matches "$CERT" "$KEY"; }; then
        issue_certificate "$(cert_names "$CERT" | paste -sd,)"
        echo "$(date '+%F %T') گواهی داخلی تمدید شد؛ اعتبار تا $(end_date "$CERT")"
        reload_nginx || die "گواهی تمدید شد ولی Nginx دوباره بارگذاری نشد."
    elif [ "${1:-}" = "--force" ]; then
        die "گواهی فعلی را CA داخلی صادر نکرده است و اینجا قابل تمدید نیست."
    fi
    warn_expiry
}

cmd_status() {
    [ -f "$CERT" ] || die "گواهی در $TLS_DIR نیست."
    if is_internal; then
        echo "نوع:    داخلی (تمدید خودکار، $RENEW_DAYS روز پیش از انقضا)"
        echo "CA تا:  $(end_date "$CA_CERT")"
    else
        echo "نوع:    گواهی شما (بدون تمدید خودکار)"
    fi
    echo "نام‌ها:  $(cert_names "$CERT" | paste -sd' ')"
    echo "اعتبار: $(end_date "$CERT")"
    warn_expiry
}

command="${1:-}"
[ $# -eq 0 ] || shift
case "$command" in
    issue) cmd_issue "$@" ;;
    import) cmd_import "$@" ;;
    check) [ $# -eq 2 ] || die "گواهی و کلید هر دو لازم است."; check_pair "$@" ;;
    renew) cmd_renew "$@" ;;
    status) cmd_status ;;
    is-internal) is_internal ;;
    *) echo "Usage: chatroom-tls.sh issue NAME... | import CERT KEY | check CERT KEY | renew [--force] | status | is-internal" >&2; exit 1 ;;
esac
