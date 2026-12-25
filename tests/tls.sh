#!/usr/bin/env bash
# تست deploy/chatroom-tls.sh در پوشه موقت؛ به root، Nginx و سرور نیاز ندارد
#   bash tests/tls.sh
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
PASS=0
FAIL=0
OUT=""
LAST=""

section() {
    OUT=""
    LAST=""
    printf '\n%s\n' "$1"
    export CHATROOM_TLS_DIR="$WORK/$2"
    T="$CHATROOM_TLS_DIR"
}
tls() { LAST="$*"; OUT="$(bash "$ROOT/deploy/chatroom-tls.sh" "$@" 2>&1)"; }
check() {
    local name="$1"; shift
    if "$@"; then PASS=$((PASS + 1)); echo "  PASS  $name"
    else FAIL=$((FAIL + 1)); echo "  FAIL  $name"; echo "        خروجی آخرین دستور (${LAST:-هیچ}): $OUT"; fi
}
not() { ! "$@"; }
print() { sha256sum < "$T/$1"; }
valid_days() { openssl x509 -in "$T/fullchain.pem" -noout -checkend $(($1 * 86400)) >/dev/null; }
has_name() { openssl x509 -in "$T/fullchain.pem" -noout -ext subjectAltName | grep -qE "(DNS|IP Address):$1(,|\$)"; }
trusted() { openssl verify -CAfile "$T/ca.crt" -verify_hostname "$1" "$T/fullchain.pem" >/dev/null 2>&1; }
key_matches() { [ "$(openssl x509 -in "$T/fullchain.pem" -noout -pubkey)" = "$(openssl pkey -in "$T/privkey.pem" -pubout)" ]; }
no_leftovers() { [ -z "$(find "$T" -name '.work*')" ]; }

# گواهی خارجی: own NAME CN DAYS
own() {
    openssl req -x509 -nodes -newkey rsa:2048 -subj "/CN=$2" -addext "subjectAltName=DNS:$2" -days "$3" \
        -keyout "$WORK/$1.key" -out "$WORK/$1.crt" >/dev/null 2>&1
}
own good chat.test 200
own soon chat.test 10
own other other.test 200

section 'گواهی داخلی تازه' fresh
tls issue chat.test 10.0.0.5
check 'صادر می‌شود' test $? -eq 0
check 'با CA داخلی معتبر است' trusted chat.test
check 'IP هم در گواهی هست' has_name 10.0.0.5
check 'کلید با گواهی جور است' key_matches
check 'اعتبار بیش از ۸۰۰ روز است' valid_days 800
check 'کلیدها فقط برای مالک خوانا هستند' test "$(stat -c %a "$T/privkey.pem")$(stat -c %a "$T/ca.key")" = 600600
check 'داخلی شناخته می‌شود' tls is-internal
before="$(print fullchain.pem)"
tls issue chat.test
check 'اجرای دوباره گواهی سالم را عوض نمی‌کند' test "$(print fullchain.pem)" = "$before"
tls renew
check 'renew گواهی سالم را عوض نمی‌کند' test "$(print fullchain.pem)" = "$before"

section 'تمدید' renew
CHATROOM_TLS_DAYS=10 tls issue chat.test 10.0.0.5
check 'گواهی آزمایشی نزدیک انقضا است' not valid_days 30
ca="$(print ca.crt)"
tls renew
check 'renew موفق است' test $? -eq 0
check 'گواهی تازه اعتبار کامل دارد' valid_days 800
check 'CA عوض نشده است' test "$(print ca.crt)" = "$ca"
check 'نام‌ها حفظ شده‌اند' has_name 10.0.0.5
check 'با همان CA معتبر است' trusted chat.test
check 'کلید تازه جور است' key_matches
check 'فایل موقت نمانده است' no_leftovers
before="$(print fullchain.pem)"
tls renew --force
check '--force گواهی سالم را هم تمدید می‌کند' test "$(print fullchain.pem)" != "$before"

section 'گواهی منقضی‌شده' expired
tls issue chat.test
openssl req -new -key "$T/privkey.pem" -subj /CN=chat.test -out "$WORK/exp.csr" 2>/dev/null
printf '[ca]\ndefault_ca=l\n[l]\ndatabase=%s/i\nserial=%s/s\nnew_certs_dir=%s\ndefault_md=sha256\npolicy=p\n[p]\ncommonName=supplied\n[e]\nsubjectAltName=DNS:chat.test\n' \
    "$WORK" "$WORK" "$WORK" > "$WORK/exp.cnf"
: > "$WORK/i"; echo 01 > "$WORK/s"
openssl ca -batch -notext -config "$WORK/exp.cnf" -cert "$T/ca.crt" -keyfile "$T/ca.key" -extensions e \
    -startdate "$(date -u -d '5 days ago' +%Y%m%d%H%M%SZ)" -enddate "$(date -u -d '1 hour ago' +%Y%m%d%H%M%SZ)" -in "$WORK/exp.csr" -out "$T/fullchain.pem" >/dev/null 2>&1
check 'گواهی آزمایشی منقضی است' not valid_days 0
check 'منقضی هم داخلی شناخته می‌شود' tls is-internal
tls renew
check 'گواهی منقضی تمدید می‌شود' valid_days 800

section 'نام تازه' names
tls issue chat.test old.test
ca="$(print ca.crt)"
tls issue new.test
check 'نام تازه اضافه می‌شود' trusted new.test
check 'نام قبلی می‌ماند' trusted old.test
check 'CA همان است' test "$(print ca.crt)" = "$ca"

section 'گواهی خودتان' import
tls import "$WORK/good.crt" "$WORK/good.key"
check 'نصب می‌شود' cmp -s "$WORK/good.crt" "$T/fullchain.pem"
check 'داخلی شمرده نمی‌شود' not tls is-internal
before="$(print fullchain.pem)$(print privkey.pem)"
tls issue chat.test
check 'اجرای دوباره بدون گواهی، آن را نگه می‌دارد' test "$(print fullchain.pem)$(print privkey.pem)" = "$before"
check 'CA داخلی بی‌دلیل ساخته نمی‌شود' not test -e "$T/ca.crt"
tls issue wrong.test
check 'برای نام ناهماهنگ هشدار می‌دهد' grep -q 'wrong.test' <<< "$OUT"
tls renew --force
check 'renew --force آن را عوض نمی‌کند' test "$(print fullchain.pem)$(print privkey.pem)" = "$before"
tls import "$WORK/good.crt" "$WORK/other.key"
check 'کلید ناجور رد می‌شود و گواهی قبلی می‌ماند' test "$(print fullchain.pem)$(print privkey.pem)" = "$before"
tls import "$T/fullchain.pem" "$T/privkey.pem"
check 'دادن همان فایل‌های نصب‌شده خطا نیست' test $? -eq 0
tls import "$WORK/soon.crt" "$WORK/soon.key"
tls renew
check 'نزدیک انقضا هشدار می‌دهد' grep -q 'منقضی می‌شود' <<< "$OUT"

section 'از گواهی داخلی به گواهی خودتان' switch
tls issue chat.test
tls import "$WORK/good.crt" "$WORK/good.key"
check 'با وجود CA قبلی هم داخلی شمرده نمی‌شود' not tls is-internal
tls issue chat.test
check 'اجرای بعدی گواهی شما را نگه می‌دارد' cmp -s "$WORK/good.crt" "$T/fullchain.pem"

section 'قطع یا خطا وسط نصب گواهی' interrupted
tls issue chat.test
echo keep > "$T/server.crt"
tls renew --force
check 'فایل دیگری در پوشه حذف نمی‌شود' test -f "$T/server.crt"
cp "$WORK/other.key" "$T/privkey.pem"
tls renew
check 'renew جفت ناجور را ترمیم می‌کند' key_matches
cp "$WORK/other.key" "$T/privkey.pem"
tls issue chat.test
check 'issue جفت ناجور را ترمیم می‌کند' key_matches
# mv ساختگی که فقط انتقال گواهی را ناموفق می‌کند
mkdir "$WORK/bin"
printf '#!/bin/sh\ncase "$2" in */fullchain.pem) exit 1 ;; esac\nexec %s "$@"\n' "$(command -v mv)" > "$WORK/bin/mv"
chmod +x "$WORK/bin/mv"
before="$(print fullchain.pem)$(print privkey.pem)"
PATH="$WORK/bin:$PATH" tls renew --force
check 'شکست نصب خطا می‌دهد' test $? -ne 0
check 'renew ناموفق جفت قبلی را نگه می‌دارد' test "$(print fullchain.pem)$(print privkey.pem)" = "$before"
PATH="$WORK/bin:$PATH" tls import "$WORK/good.crt" "$WORK/good.key"
check 'import ناموفق جفت قبلی را نگه می‌دارد' test "$(print fullchain.pem)$(print privkey.pem)" = "$before"
check 'فایل موقت نمانده است' no_leftovers

section 'کلید CA در دسترس نیست' nokey
CHATROOM_TLS_DAYS=10 tls issue chat.test
rm "$T/ca.key"
before="$(print fullchain.pem)$(print privkey.pem)$(print ca.crt)"
tls renew
check 'renew خطا می‌دهد' test $? -ne 0
check 'هیچ فایلی عوض نمی‌شود' test "$(print fullchain.pem)$(print privkey.pem)$(print ca.crt)" = "$before"
check 'فایل موقت نمانده است' no_leftovers

printf '\nPASS: %d   FAIL: %d\n' "$PASS" "$FAIL"
[ "$FAIL" -eq 0 ]
