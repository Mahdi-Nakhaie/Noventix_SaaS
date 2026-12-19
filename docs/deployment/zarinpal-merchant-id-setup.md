# راه‌اندازی Merchant ID زرین‌پال در Production

این سند محل نگهداری، نحوهٔ ثبت، تأیید و بازگردانی متغیر `ZARINPAL_MERCHANT_ID` را برای درگاه زرین‌پال Noventix در Production توضیح می‌دهد. هیچ مقدار واقعی Merchant ID در این فایل، مخزن Git، `.env.example`، پوشهٔ public یا لاگ‌ها قرار نمی‌گیرد.

## ۱. معماری و محل متغیرها

اپلیکیشن Production در `/var/www/noventix` و ریشهٔ وب آن `/var/www/noventix/public` است. تنظیمات درگاه به دو بخش تقسیم شده‌اند:

| متغیر | محل | مقدار فعلی |
| --- | --- | --- |
| `PAYMENT_BASE_URL` | `/etc/php/8.2/fpm/pool.d/www.conf` (بلوک `env[...]`) | `https://noventix.ir` |
| `ZARINPAL_SANDBOX` | `/etc/php/8.2/fpm/pool.d/www.conf` (بلوک `env[...]`) | `0` (درگاه اصلی `payment.zarinpal.com`) |
| `PAYMENT_SANDBOX` | `/etc/php/8.2/fpm/pool.d/www.conf` یا پیش‌فرض کد | `0` (سندباکس محلی خاموش است) |
| `ZARINPAL_MERCHANT_ID` | `/etc/noventix/payment.env` | مقدار واقعی فقط در همین فایل محافظت‌شده؛ هرگز چاپ یا در Git ثبت نمی‌شود |

PHP-FPM مقدار خالی برای `env[...]` را نمی‌پذیرد (`empty value`)، بنابراین Merchant ID در یک فایل محیطی محافظت‌شده بیرون از web root نگه‌داری می‌شود. `config/config.php` این فایل را در زمان اجرای وب (و در CLI فقط با `APP_ENV=production`) می‌خواند و آن را با `putenv()` در دسترس `config_value()` قرار می‌دهد. مقدار فایل برای کلیدهای موجود در آن ملاک است (تا workerهای پایدار FPM مقدار قدیمی را نگه ندارند) و خطوط خالی یا کامنت نادیده گرفته می‌شود.

### سندباکس محلی و رفتار fail-closed

سندباکس محلی (`payment/sandbox/...`) یک صفحهٔ پرداخت خودمیزبان است که هیچ مبلغی دریافت نمی‌کند و فقط برای توسعه/آزمایش است. این سندباکس فقط وقتی فعال می‌شود که درگاه واقعی آماده نباشد **و** `PAYMENT_SANDBOX=1` به‌صورت صریح تنظیم شده باشد. پیش‌فرض کد `0` است؛ یعنی اگر فایل Merchant ID ناخوانا شود، مقدار آن خراب یا خالی شود یا `PAYMENT_BASE_URL` معتبر نباشد، `payment_ready()` برابر `false` می‌شود و درگاه بسته می‌ماند و هیچ سفارش رایگانی از مسیر سندباکس فعال نمی‌شود. در Production هرگز `PAYMENT_SANDBOX=1` قرار ندهید.

فرمت فایل:

```text
# comment
ZARINPAL_MERCHANT_ID=
```

## ۲. مجوزها

- `/etc/noventix`: مالک `root:root`، مجوز `0755`
- `/etc/noventix/payment.env`: مالک `root:www-data`، مجوز `0640`
- `/etc/php/8.2/fpm/pool.d/www.conf`: مالک `root:www-data`، مجوز `0640`

فقط کاربر `www-data` (گروه) باید فایل را بخواند؛ سایر کاربران و وب نباید به آن دسترسی داشته باشند. فایل خارج از `/var/www/noventix/public` است و نباید در Git، `.env.example`، frontend، public یا لاگ نوشته شود.

## ۳. ثبت Merchant ID واقعی توسط مالک

Merchant ID واقعی را از پنل زرین‌پال بگیرید و فقط روی سرور، در فایل زیر قرار دهید. آن را در چت نفرستید.

```bash
sudo nano /etc/noventix/payment.env
```

خط زیر را پیدا کنید و بعد از `=` فقط UUID واقعی زرین‌پال را قرار دهید (بدون فاصله اضافی و بدون نقل‌قول):

```text
ZARINPAL_MERCHANT_ID=<real-zarinpal-merchant-uuid>
```

سپس مالکیت و مجوز را بررسی کنید:

```bash
stat -c '%U:%G %a %n' /etc/noventix/payment.env
# انتظار: root:www-data 640 /etc/noventix/payment.env
```

هیچ‌گاه مقدار تستی، جعلی یا placeholder شبیه UUID وارد نکنید. تا وقتی مقدار خالی یا یک UUID معتبر نباشد، `payment_ready()` باید `false` بماند.

### آیا PHP-FPM باید reload شود؟

- پس از ویرایش فقط `/etc/noventix/payment.env` نیازی به reload نیست؛ `config/config.php` فایل را در هر درخواست وب می‌خواند و مقدار جدید بلافاصله در درخواست‌های بعدی دیده می‌شود.
- اگر فایل pool یعنی `/etc/php/8.2/fpm/pool.d/www.conf` را تغییر دادید، PHP-FPM را reload کنید:

```bash
sudo php-fpm8.2 -t
sudo systemctl reload php8.2-fpm.service
```

- اگر بعد از ویرایش فایل env، مقدار جدید در دسترس نبود، reload امن است:

```bash
sudo systemctl reload php8.2-fpm.service
```

## ۴. تأیید آماده‌شدن درگاه (بدون شروع پرداخت)

این دستور فقط وضعیت را برمی‌گرداند و هیچ Merchant ID یا رازی را چاپ نمی‌کند:

```bash
sudo runuser -u www-data -- env \
  APP_ENV=production \
  DB_DSN=sqlite:/var/www/noventix/storage/noventix.sqlite \
  PAYMENT_BASE_URL=https://noventix.ir \
  ZARINPAL_SANDBOX=0 \
  php -r 'require "/var/www/noventix/src/app.php"; echo "payment_ready=".(payment_ready()?"true":"false").PHP_EOL; echo "gateway_host=".payment_gateway_host().PHP_EOL; echo "callback_url=".payment_callback_url().PHP_EOL;'
```

- قبل از ورود Merchant ID واقعی: `payment_ready=false`
- بعد از ورود UUID معتبر: `payment_ready=true`
- `gateway_host=payment.zarinpal.com`
- `callback_url=https://noventix.ir/payment/zarinpal/callback`

`payment_ready()` فقط زمانی `true` می‌شود که همهٔ این شرط‌ها برقرار باشند: `ZARINPAL_MERCHANT_ID` یک UUID معتبر باشد، `PAYMENT_BASE_URL` یک آدرس `https` با host معتبر و بدون path/query/user/pass باشد، و افزونهٔ `curl` فعال باشد. مقدار خالی هرگز `true` نمی‌شود.

پس از ثبت Merchant ID واقعی، یک بررسی غیرمالی دیگر هم ممکن است: باز کردن صفحهٔ عادی سایت و اطمینان از پاسخ سالم. هیچ پرداخت واقعی یا تراکنش مالی برای این تأیید لازم نیست.

## ۵. تأیید عدم افشای راز

- فایل env بیرون از web root است و نباید در `/var/www/noventix/public` کپی شود.
- `display_errors` و `expose_php` خاموش هستند.
- صفحه‌ها، پاسخ‌های JSON، خطاها و لاگ‌ها نباید مقدار `ZARINPAL_MERCHANT_ID` را داشته باشند.
- برای بررسی وجود نام متغیر در لاگ‌ها (مقدار را چاپ نکنید):

```bash
sudo grep -RIl 'ZARINPAL_MERCHANT_ID' /var/log/nginx /var/www/noventix/storage/logs 2>/dev/null || true
sudo grep -RIl 'ZARINPAL_MERCHANT_ID' /var/www/noventix/public 2>/dev/null || true
```

خروجی هر دو باید خالی باشد. برای اطمینان از دسترسی‌ها:

```bash
stat -c '%U:%G %a %n' /etc/noventix /etc/noventix/payment.env /etc/php/8.2/fpm/pool.d/www.conf
```

## ۶. عیب‌یابی

- **`payment_ready=false` با وجود مقدار:** UUID باید دقیقاً فرمت `8-4-4-4-12` هگزادسیمال داشته باشد؛ فاصله، نقل‌قول یا کاراکتر اضافه را حذف کنید. `PAYMENT_BASE_URL` باید `https://noventix.ir` باشد (بدون `/` انتهایی مشکلی ندارد، اما بدون path/query). افزونهٔ `curl` را با `php -m | grep curl` بررسی کنید.
- **خطای `empty value` در `php-fpm8.2 -t`:** مقدار خالی را در `env[...]` داخل pool قرار ندهید؛ `ZARINPAL_MERCHANT_ID` فقط باید در `/etc/noventix/payment.env` باشد.
- **تغییر اعمال نشد:** مجوز خواندن `www-data` را بررسی کنید: `sudo -u www-data test -r /etc/noventix/payment.env && echo readable`. سپس `sudo systemctl reload php8.2-fpm.service` را امتحان کنید.
- **خطای دسترسی فایل:** مالک باید `root:www-data` و مجوز `0640` باشد: `sudo chown root:www-data /etc/noventix/payment.env && sudo chmod 0640 /etc/noventix/payment.env`.
- **مشکوک به افشای راز در لاگ یا خطا:** بدون چاپ مقدار، وجود کلید را با `grep` بالا بررسی کنید؛ در صورت افشای واقعی، Merchant ID را از پنل زرین‌پال تغییر دهید و لاگ‌های مربوط را پاک/چرخش دهید.
- **سلامت سرویس:** `systemctl is-active php8.2-fpm nginx` و `curl -s -o /dev/null -w '%{http_code}\n' https://noventix.ir/` باید سالم باشند.

## ۷. بازگردانی (Rollback)

پشتیبان این استقرار در مسیر زیر است (نام پوشه با زمان UTC ساخته شده است):

```text
/var/backups/noventix/zarinpal-20261217-172829/
```

شامل:

- `previous/` نسخهٔ قبلی فایل‌های اپلیکیشن که جایگزین شدند (`src/payments.php`، `src/admin_finance.php`، `database/connection.php`، فایل‌های schema، `.env.example`، فایل‌های تست، و `config/config.php`)
- `previous/etc/php/8.2/fpm/pool.d/www.conf` و نسخهٔ قبل از ویرایش آن (`www.conf.before-edit`)
- `database/noventix.sqlite` پشتیبان سازگار پایگاه‌دادهٔ SQLite (ساخته‌شده با `.backup`)
- `new-files.txt` فهرست فایل‌های جدید این استقرار

برای بازگردانی کد:

1. فایل‌های `previous/` را به `/var/www/noventix` برگردانید (مالکیت/مجوز فایل‌های اصلی را حفظ کنید).
2. فایل‌های جدید `new-files.txt` را حذف کنید: `src/logger.php`، `database/migrations/044_payment_currency.*`، `tools/tests/tests-payments.php` (و در صورت لزوم مستند).
3. اگر `www.conf` را تغییر داده بودید، نسخهٔ پشتیبان را برگردانید: `cp -p /var/backups/noventix/zarinpal-20261217-172829/previous/etc/php/8.2/fpm/pool.d/www.conf /etc/php/8.2/fpm/pool.d/www.conf` (مجوز `root:www-data 0640`).
4. `php-fpm8.2 -t`، `nginx -t` و `systemctl reload php8.2-fpm.service` را اجرا کنید.

ستون جدید `currency` در Migration 044 افزودنی است (`ALTER TABLE payment_orders ADD COLUMN currency VARCHAR(3) NOT NULL DEFAULT 'IRR'`). بازگرداندن کد قدیمی با وجود این ستون مشکلی ندارد و داده‌های موجود حفظ می‌شوند؛ اگر لازم شد پایگاه‌داده هم به‌طور کامل برگردد، ابتدا PHP-FPM را متوقف/سرویس را از ترافیک خارج کنید و سپس پشتیبان `database/noventix.sqlite` را با حفظ مالکیت `www-data:www-data` جایگزین کنید و سرویس را دوباره بالا بیاورید. پس از هر بازگردانی، سلامت سایت و مسیر `/payment/zarinpal/callback` را بررسی کنید.

## ۸. یادآوری امنیتی

Merchant ID یک راز است: آن را در چت، ایمیل، مستندات، Git، `.env.example`، frontend یا خروجی لاگ قرار ندهید. اگر مقدار فعلی خالی است، درگاه پیکربندی‌نشده محسوب می‌شود و نباید تا زمان ثبت UUID واقعی، پرداخت واقعی آغاز شود.
