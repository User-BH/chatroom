# چت‌روم پیشرفته - نسخه 3.0

## نیازمندی‌ها
- PHP 8.5 با PHP-FPM و افزونه‌های `pdo_mysql`، `mbstring` و `fileinfo`
- MySQL 8.0، 8.4 یا 9.7
- Nginx

## نصب خودکار روی Ubuntu Server 24.04
```bash
sudo bash deploy/install-ubuntu.sh --domain chat.example.ir --admin admin
```
- Nginx و MySQL 8.0 از مخزن خود Ubuntu نصب می‌شوند. برای آینه داخلی: `--mirror http://mirror.arvancloud.ir/ubuntu`
- PHP 8.5 از سورس رسمی php.net ساخته و با هش منتشرشده بررسی می‌شود (بدون SQLite). مخزن PPA لازم نیست.
- اگر گواهی ندارید، یک CA داخلی ساخته می‌شود. فایل `http://دامنه/chatroom-ca.crt` را یک بار روی هر دستگاه نصب کنید. گواهی خودتان: `--tls-cert fullchain.pem --tls-key privkey.pem`
- گواهی داخلی ۸۲۵ روز اعتبار دارد و cron روزانه آن را ۳۰ روز پیش از انقضا با همان CA تمدید می‌کند؛ لازم نیست چیزی دوباره روی دستگاه‌ها نصب شود.
- گواهی خودتان خودکار تمدید نمی‌شود. از ۳۰ روز پیش از انقضا هر روز در syslog و `/var/log/chatroom/cron.log` هشدار ثبت می‌شود. برای تعویض، نصب‌کننده را با `--tls-cert` و `--tls-key` تازه اجرا کنید؛ اجرای بدون این دو گزینه، گواهی فعلی را نگه می‌دارد.
- تنظیمات و رمز دیتابیس در `/etc/chatroom/config.php` (بیرون از webroot)، فایل‌ها در `/var/lib/chatroom/uploads`، پشتیبان روزانه در `/var/backups/chatroom`.
- پاکسازی پیام و پشتیبان با cron روزانه اجرا می‌شود.
- توضیحات کد از فایل‌های JS و CSS نسخه نصب‌شده حذف می‌شود.
- اجرای دوباره همین دستور، برنامه را به‌روز می‌کند: اول پشتیبان، بعد کپی فایل‌ها و مایگریشن.

### نصب بدون اینترنت
روی یک Ubuntu 24.04 که اینترنت دارد:
```bash
sudo bash deploy/install-ubuntu.sh --download-packages /root/chatroom-bundle
```
پوشه `chatroom-bundle` و برنامه را به سرور ببرید:
```bash
sudo bash deploy/install-ubuntu.sh --domain chat.example.ir --admin admin --packages /root/chatroom-bundle
```

### ابزار مدیریت روی سرور
```bash
sudo chatroom admin-password USERNAME     # ساخت ادمین یا تغییر رمز
sudo chatroom admin-2fa-reset USERNAME    # غیرفعال کردن ورود دومرحله‌ای ادمینی که گوشی‌اش را گم کرده
sudo chatroom backup                      # پشتیبان دستی
sudo chatroom restore ARCHIVE.tar.gz --yes
sudo chatroom tls-status                  # نوع گواهی، نام‌ها و تاریخ انقضا
sudo chatroom tls-renew --force           # تمدید فوری گواهی داخلی
```

## امکانات
- **پیام:** پاسخ، ویرایش، حذف تکی و گروهی، فوروارد با نام فرستنده اصلی، سنجاق، واکنش، منشن، جست‌وجو در گفتگو و در همه گفتگوها
- **حرکات مثل تلگرام:** راست‌کلیک یا ضربه برای منو، دوبار کلیک یا دو ضربه برای 👍، نگه‌داشتن برای انتخاب چند پیام، کشیدن پیام به چپ برای پاسخ، کلید بالا برای ویرایش آخرین پیام
- **نظرسنجی:** ناشناس یا عمومی، تک یا چند گزینه‌ای، پس گرفتن رأی و بستن؛ نتیجه تا رأی ندهید پنهان است
- **حضور:** آنلاین و آخرین بازدید اعضا، «در حال نوشتن…»، خوانده‌شده توسط چه کسانی
- **پیش‌نویس:** متن نیمه‌تمام هر گفتگو روی سرور ذخیره می‌شود و در دستگاه دیگر هم هست
- **اعلان:** اعلان مرورگر برای پیام تازه، بی‌صدا کردن هر گفتگو (۱ ساعت تا همیشه) که منشن را همچنان خبر می‌دهد
- **فایل:** تصویر، فایل و پیام صوتی با سهمیه روزانه و سهمیه فضای کل برای هر کاربر
- **پنل مدیریت:** کاربران، روم‌ها، ورود گروهی کاربران از CSV، اطلاعیه سراسری، لاگ امنیتی و ورود دومرحله‌ای (TOTP) با کدهای بازیابی

## نصب دستی

### 1. قرار دادن فایل‌ها
تمام فایل‌های پروژه را در پوشه وب سرور قرار دهید.

### 2. ساخت دیتابیس و کاربر اختصاصی
```bash
mysql -u root -p < database.sql
```
برنامه نباید با کاربر root به دیتابیس وصل شود:
```sql
CREATE USER 'chatroom'@'localhost' IDENTIFIED BY 'A_STRONG_PASSWORD';
GRANT SELECT, INSERT, UPDATE, DELETE ON chatroom_secure.* TO 'chatroom'@'localhost';
```

### 3. تنظیمات
```bash
cp config.local.example.php config.local.php
```
رمز دیتابیس را در `config.local.php` بنویسید. این فایل نباید وارد مخزن git شود.

### 4. ساخت ادمین
ادمین پیش‌فرض وجود ندارد. همین دستور برای تغییر رمز ادمین هم استفاده می‌شود:
```bash
php scripts/admin-password.php YOUR_ADMIN_USERNAME
```

### 5. مجوز پوشه‌ها
```bash
mkdir -p uploads logs
chown -R www-data:www-data uploads logs
chmod 750 uploads logs
```

### 6. Nginx و PHP-FPM
از `deploy/nginx-chatroom.conf.example` و `deploy/php-fpm-chatroom.conf.example` استفاده کنید. دسترسی به `uploads` و `logs` و فایل‌های داخلی برنامه فقط با قوانین Nginx بسته می‌شود.

SSE پول جدای PHP-FPM دارد تا اتصال‌های باز جلوی بقیه درخواست‌ها را نگیرند. سقف اتصال در Nginx (`limit_conn`) نباید از `pm.max_children` پول `chatroom-sse` بیشتر باشد؛ بیشتر از این سقف، کلاینت خودکار به polling برمی‌گردد. SSE در حالت بیکار به دیتابیس وصل نمی‌ماند و با فایل سیگنال `EVENT_SIGNAL_FILE` از رویداد جدید خبردار می‌شود؛ هر دو پول باید به این فایل دسترسی داشته باشند.

PWA، ضبط پیام صوتی و کپی با Clipboard API فقط روی HTTPS کار می‌کنند.

بدون HTTPS رمز عبور و پیام‌ها روی شبکه قابل شنود هستند.

### 7. فونت‌ها
فونت Vazirmatn داخل پروژه است و از `assets/fonts/` لود می‌شود. برای نصب مرحله دانلودی وجود ندارد.

## عملیات روزمره

### مایگریشن
روی نصب قبلی، پس از گرفتن پشتیبان:
```bash
CHATROOM_DB_USER=root CHATROOM_DB_PASS=... php scripts/migrate.php
```

### پشتیبان و بازیابی
```bash
php scripts/backup.php /var/backups/chatroom --keep=14
CHATROOM_DB_USER=root CHATROOM_DB_PASS=... php scripts/restore.php ARCHIVE.tar.gz --yes
```
به `mysqldump`، `mysql` و `tar` نیاز دارد. متن پیام‌ها داخل فایل پشتیبان رمزنگاری نشده است.

### نگهداری پیام
این دستور را روزانه با cron اجرا کنید. پیام حذف‌شده پس از 30 روز و پیام قدیمی‌تر از مدت نگهداری روم، همراه فایلش برای همیشه پاک می‌شود. مدت هر روم در صفحه ویرایش آن تعیین می‌شود.
```bash
php scripts/cleanup.php
```

### سلامت و لاگ
- `health.php` برای مانیتورینگ است و وضعیت دیتابیس و پوشه آپلود را می‌سنجد.
- نمونه چرخش لاگ: `deploy/logrotate-chatroom.conf.example`

## توسعه و تست با Docker
```bash
docker compose up -d --build
docker compose run --rm tests
docker compose run --rm tests php tests/webserver.php
docker compose down -v
```
برنامه روی `http://127.0.0.1:8080` با PHP-FPM، همان پیکربندی Nginx پروژه و MySQL بالا می‌آید. ساخت ادمین محلی:
```bash
docker compose exec fpm php scripts/admin-password.php localadmin
```
`tests/run.php` رفتار برنامه، `tests/webserver.php` قوانین Nginx، SSE و مسیر کامل کاربر و `tests/load.php` ظرفیت همگام‌سازی را می‌سنجد:
```bash
docker compose run --rm tests php tests/load.php --users=100 --mode=sse --seconds=40
```
 رمزهای `docker-compose.yml` فقط برای محیط محلی هستند.

## CI
GitHub Actions همین تست‌ها و ارتقا از schema اولیه را روی PHP 8.5 با MySQL 8.0، 8.4 و 9.7 اجرا می‌کند.
پس از قبولی روی `main` یا تگ، بسته انتشار (`tar.gz` و `sha256`) ساخته می‌شود؛ برای تگ `v*` به صورت GitHub Release هم منتشر می‌شود. استقرار روی سرور خودکار نیست.

---

## ساختار پوشه‌ها
```
chatroom/
├── index.php              # صفحه اصلی
├── login.php              # ورود کاربر
├── logout.php             # خروج کاربر
├── chat.php               # صفحه چت
├── config.php             # تنظیمات
├── config.local.example.php # نمونه تنظیمات محلی
├── db.php                 # اتصال دیتابیس
├── functions.php          # توابع کمکی
├── database.sql           # ساختار دیتابیس
│
├── get_messages.php       # API دریافت پیام
├── send_message.php       # API ارسال پیام
├── update_status.php      # API وضعیت کاربر
├── edit_message.php       # API ویرایش پیام
├── delete_message.php     # API حذف پیام
├── upload_file.php        # API آپلود فایل
├── download.php           # دانلود کنترل‌شده فایل
├── health.php             # بررسی سلامت
├── sync.php               # همگام‌سازی با polling
├── events.php             # همگام‌سازی با SSE
├── mark_read.php          # ثبت خوانده شدن
├── react_message.php      # واکنش
├── pin_message.php        # سنجاق
├── search_messages.php    # جست‌وجو
├── room_members.php       # پیشنهاد منشن
├── contacts.php           # هم‌روم‌ها
├── start_direct.php       # گفتگوی خصوصی
├── join.php               # پیوستن با لینک دعوت
├── manifest.webmanifest, sw.js, offline.html  # PWA
├── change-password.php    # تغییر رمز کاربر
│
├── admin-login.php        # ورود ادمین
├── admin-logout.php       # خروج ادمین
├── admin.php              # داشبورد ادمین
├── admin-create-user.php  # ایجاد کاربر
├── admin-create-room.php  # ایجاد روم
├── admin-assign-user.php  # تخصیص کاربر به روم
├── admin-users.php        # فهرست و جست‌وجوی کاربران
├── admin-user-edit.php    # ویرایش کاربر و تعیین رمز
├── admin-rooms.php        # فهرست روم‌ها
├── admin-room-edit.php    # ویرایش روم
├── admin-room-members.php # نقش، سکوت و حذف عضو
├── admin-security-logs.php # لاگ امنیتی
├── admin-change-password.php # تغییر رمز ادمین
│
├── includes/
│   ├── init.php           # فایل راه‌اندازی
│   ├── chat.php           # منطق مشترک چت، نظرسنجی، حضور و اطلاعیه
│   ├── totp.php           # ورود دومرحله‌ای ادمین
│   ├── qr.php             # ساخت QR بدون سرویس بیرونی
│   └── ui.php             # آیکون‌ها، سربرگ صفحه و دکمه تم
│
├── scripts/
│   ├── admin-password.php # ساخت ادمین و تغییر رمز
│   ├── migrate.php        # اجرای مایگریشن‌ها
│   ├── backup.php         # پشتیبان دیتابیس و فایل‌ها
│   ├── restore.php        # بازیابی پشتیبان
│   └── cleanup.php        # نگهداری پیام
├── migrations/            # ارتقای دیتابیس
├── deploy/                # اسکریپت نصب Ubuntu، پیکربندی Nginx و PHP-FPM
├── docker/                # محیط توسعه و تست
├── tests/                 # تست خودکار
│
├── assets/
│   ├── css/
│   │   ├── fonts.css      # تعریف فونت‌ها
│   │   ├── app.css        # رنگ‌ها، تم روشن و تیره، فرم‌ها و پنل مدیریت
│   │   └── chat.css       # ظاهر چت
│   ├── js/
│   │   ├── theme.js       # انتخاب تم (سیستم، روشن، تیره)
│   │   ├── admin.js       # منوی کشویی پنل مدیریت در موبایل
│   │   └── chat-app.js    # منطق صفحه چت
│   └── fonts/
│       └── (فونت‌های Vazirmatn)
│
├── uploads/               # فایل‌های آپلود شده (در Nginx بسته است)
└── logs/                  # فایل‌های لاگ
```

---

## ویژگی‌های امنیتی
- رمزنگاری BCrypt برای پسوردها
- محافظت CSRF در فرم‌ها و APIها
- محدودیت تلاش ورود سمت سرور (IP، نام کاربری و ترکیب هر دو)
- پیام خطای یکسان برای کاربر ناموجود، غیرفعال و رمز اشتباه
- نمایش نام روم‌ها فقط پس از ورود
- Session Fingerprinting و انقضای بیکاری
- بسته شدن نشست‌های قبلی پس از تغییر رمز
- Prepared Statements (PDO)
- CSP سخت‌گیرانه که هر اتصال خارجی مرورگر را مسدود می‌کند
- ذخیره فایل با پسوند فهرست سفید و دانلود فقط برای اعضای همان روم

### محدودیت‌های فعلی
پیام‌ها روی سرور رمزنگاری نمی‌شوند؛ هر کسی که به سرور یا دیتابیس دسترسی داشته باشد متن پیام‌ها را می‌بیند.

اعلان مرورگر فقط تا وقتی صفحه چت (یا تب آن) باز است کار می‌کند. Web Push واقعی به سرویس‌های Google یا Apple نیاز دارد و در قطعی اینترنت در دسترس نیست.

---

## سازگاری
- PHP 8.5
- MySQL 8.0، 8.4 و 9.7
- Nginx
- بدون نیاز به لینک‌های خارجی (کاملاً لوکال)

---

## مجوز
این پروژه برای استفاده آزاد است.
