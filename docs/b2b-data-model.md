# مدل دادهٔ B2B نونتکس (Task 00-A)

پایهٔ داده‌ای سازمانی برای ماژول‌های بعدی B2B. این سند طرح **پیاده‌سازی‌شده** در
`database/schema.sqlite.sql`، `database/schema.mysql.sql` و مهاجرت
`048_organizations_b2b_foundation` را شرح می‌دهد. هیچ منطق تجاری، مسیر فرانت‌اند یا
جریان پرداختی در این مرحله فعال نشده است.

## اصول

- **هویت مشترک کاربر:** جدول `users` و احراز هویت فعلی دست‌نخورده‌اند. عضویت سازمانی یک
  رابطهٔ جدا (`organization_memberships`) است؛ یک کاربر می‌تواند عضو چند سازمان باشد و
  هویت جهانی او با نقش و وضعیت عضویت در هر سازمان مستقل است.
- **چندمستأجری در لایهٔ داده:** هر رکوردِ متعلق به سازمان ستون `organization_id` دارد و
  هر رابطه میان دو رکورد tenant با کلید خارجی مرکب روی `(organization_id, <parent id>)`
  قید شده است؛ بنابراین اتصال ردیف‌های دو سازمان در سطح دیتابیس ناممکن است، نه فقط در
  کد برنامه.
- **یکپارچگی ارجاعی و تاریخ:** کلیدهای اصلی/خارجی، قیدهای یکتایی و CHECK، و ایندکس‌های
  tenant. حذف پیش‌فرض (`NO ACTION`/`RESTRICT`) است؛ دادهٔ مالی و تاریخی آبشاری حذف
  نمی‌شود. تنها آبشار موجود حذف ردیف‌های `organization_plan_features` همراه با پلنِ
  کاتالوگ (که خودش با اشتراک‌ها FK دارد و در صورت استفاده قابل حذف نیست) است.
- **پلن‌ها و سقف‌ها داده‌اند، نه ثابت اسکیما:** `organization_plans` و
  `organization_plan_features` کاتالوگ تجاری را نگه می‌دارند و `organization_permissions`
  کلیدهای دسترسی را. مقادیر پیش‌نویس Free/Pro در مهاجرت seed می‌شوند و با ویرایش ردیف‌ها
  قابل تغییرند (اجرای دوبارهٔ مهاجرت آن‌ها را بازنویسی نمی‌کند).

## ERD (ناشی از اسکیمای پیاده‌شده)

```
users (موجود)
  │ 1:N  organizations.owner_user_id
  │ 1:N  organization_memberships.user_id
  │ 1:N  organization_invitations.invited_user_id / invited_by_user_id
  │ 1:N  organization_orders.purchaser_user_id
  │
  └─ organization_memberships ──N:1── organization_roles ──N:M── organization_permissions
         │  (organization_id, role_id) FK مرکب   (organization_role_permissions)
         │  1:N  organization_teams.manager_membership_id
         │  1:N  organization_team_members.membership_id
         │  1:N  organization_invitations.accepted_membership_id
         │
organizations
  │ 1:N  organization_roles
  │ 1:N  organization_memberships
  │ 1:N  organization_invitations
  │ 1:N  organization_teams ──1:N── organization_team_members
  │ 1:N  organization_subscriptions ──N:1── organization_plans ──1:N── organization_plan_features
  │        │  (self FK: renewed_from_id)
  │        └── 1:N  organization_entitlements
  │        └── 1:N  organization_orders.subscription_id
  │ 1:N  organization_orders ──1:N── organization_payments
  │ 1:N  organization_usage
  │ 1:N  organization_audit_logs
```

## جدول‌ها

### A — `organizations`
سازمان با `id`، `name`، `slug` یکتا، `legal_name` اختیاری، `status`
(`pending`/`active`/`suspended`/`closed`، پیش‌فرض `pending`)، تماس (`contact_email`،
`contact_phone`)، `logo_ref` (توکن الگوی `users.profile_image`؛ اختیاری)، مالک
(`owner_user_id` → `users.id`) و زمان‌ها. ایندکس: `status`، `owner_user_id`.

### B — `organization_memberships`
یک ردیف برای هر `(organization, user)` با `UNIQUE(organization_id, user_id)` (کلید
مرکب هم‌زمان برای FKهای مرکب والد). ستون‌ها: `role_id`، `status`
(`invited`/`active`/`suspended`/`removed`)، `joined_at`، `removed_at`، زمان‌ها.
CHECKها وضعیت `invited` را بدون `joined_at` و `removed` را فقط با `removed_at` می‌پذیرند.
حذف عضو یعنی `removed` (حفظ سابقه در همان ردیف + `organization_audit_logs`)؛ دعوت مجدد
همان ردیف را فعال می‌کند تا ارجاع تیم/تاریخ پایدار بماند. ایندکس‌ها: `(organization_id,
status)`، `(user_id, status)`، `(organization_id, role_id)`.

### C — `organization_invitations`
`organization_id` و `role_id` (FK مرکب → `organization_roles`، پس نقشِ سازمان دیگر
قابل انتساب نیست)، هدف دعوت (`invited_user_id` یا `invited_phone` یا `invited_email`؛
حداقل یکی با CHECK)، `token_hash` یکتا با طول دقیق ۶۴ (SHA-256 هگز؛ توکن خام هرگز ذخیره
نمی‌شود)، `status` (`pending`/`accepted`/`canceled`/`expired`)، دعوت‌کننده،
`expires_at` (> `created_at` با CHECK)، `accepted_at`، `accepted_membership_id` (FK مرکب
همان سازمان، فقط در وضعیت `accepted`). ایندکس‌ها برای `(organization_id, status,
expires_at)`، نقش، عضویت پذیرفته‌شده و جست‌وجوی هدف‌ها.

### D — `organization_roles` / `organization_permissions` / `organization_role_permissions`
نقش‌ها **به‌ازای هر سازمان** هستند (`UNIQUE(organization_id, role_key)` و
`UNIQUE(organization_id, id)` برای FK مرکب) و `is_system` نقش‌های چهارگانهٔ اولیه
(`owner`، `admin`، `learning_manager`، `employee`) را مشخص می‌کند؛ `role_key` enum
دیتابیسی نیست. `organization_permissions` کاتالوگ کلیدهای دسترسی است (۱۳ کلید اولیه،
مثل `members.manage`، `billing.view`، `audit.view`) و `organization_role_permissions`
با `PRIMARY KEY(role_id, permission_key)` آن‌ها را به نقشِ همان سازمان وصل می‌کند. موتور
مجوزدهی ساخته نشده است.

### E — `organization_teams` / `organization_team_members`
تیم با `name` (یکتا در هر سازمان)، `description`، `status`
(`active`/`archived`)، `manager_membership_id` اختیاری (FK مرکب → عضویت همان سازمان).
عضو تیم (`organization_team_members`) با `team_id` و `membership_id` هر دو FK مرکب به
همان سازمان، `status` (`active`/`removed`) و `removed_at`، با `UNIQUE(team_id,
membership_id)`؛ سابقهٔ خروج با وضعیت `removed` حفظ می‌شود.

### F — `organization_plans` / `organization_plan_features` / `organization_subscriptions` / `organization_entitlements` / `organization_usage`
- `organization_plans`: کاتالوگ قابل‌ویرایش (در مهاجرت seed شده: `free` و `pro`) با
  `employee_capacity`، `manager_capacity`، `storage_bytes` (عدد ثابت یا `NULL` به‌معنی
  ظرفیت انتخابی مشتری)، `code_execution_limit` و `code_execution_window_minutes` (پیش‌فرض
  ۱۸۰ دقیقه => «۳ ساعت»)، `active`، `sort_order`. مقادیر فعلی سند: Free = ۳ کارمند، ۰
  مدیر، ۵۰ اجرای کد/۳ساعت؛ Pro = ظرفیت‌های قابل‌تنظیم، ۲۰۰۰ اجرا/۳ساعت. AI Tutor و AI
  Debugger در `organization_plan_features` تعریف نشده‌اند (خارج از B2B).
- `organization_plan_features`: `(plan_key, feature_key)`؛ پیش‌نویس Pro شامل
  `data_tools`، `chart_tools`، `ready_made_tools`، `automation`.
- `organization_subscriptions`: `plan_key` (FK)، `status`
  (`pending`/`active`/`grace`/`expired`/`canceled`)، `starts_at`، `expires_at`
  (اختیاری، در صورت وجود > `starts_at`)، `auto_renew`، `renewed_from_id` (self FK؛
  تمدید = ردیف تازه، تاریخچه می‌ماند)، و کپی ظرفیت‌ها در زمان خرید
  (`employee_capacity`، `manager_capacity`، `storage_bytes`، `code_execution_limit`،
  `code_execution_window_minutes`) تا تغییر کاتالوگ، تاریخچه را بازنویسی نکند.
- `organization_entitlements`: `(organization_id, feature_key)` یکتا با `enabled` و
  ارجاع اختیاری به اشتراک همان سازمان.
- `organization_usage`: شمارندهٔ هر سنجه با `(organization_id, metric, bucket_start,
  bucket_minutes)` یکتا؛ `bucket_minutes=180` برای سهمیهٔ پنجره‌ای اجرای کد و
  `bucket_minutes=0` برای نمای تجمعی (مثل فضای ذخیره‌سازی)، همراه `used_amount` و
  `reserved_amount`.

### G — `organization_orders` / `organization_payments`
- `organization_orders`: `request_key` (یکتا در سازمان برای جلوگیری از سفارش تکراری)،
  خریدار (`purchaser_user_id`)، `plan_key`، ظرفیت‌های خریداری‌شده، `amount_rial`،
  `amount_toman` اختیاری، `currency` (۳ نویسه، پیش‌فرض `IRR` هم‌خوان با
  `payment_orders`)، `status` (`pending`/`paid`/`failed`/`cancelled`)،
  `subscription_id` (FK مرکب + یکتا در سازمان)، `paid_at`، `cancelled_at` با CHECKهای وضعیت.
- `organization_payments`: هر تلاش پرداخت یک ردیف در برابر سفارش (1:N) با `provider`
  (پیش‌فرض `zarinpal`)، `authority` (۳۶ نویسه، یکتا در هر provider)، `ref_id` (یکتا در
  هر provider)، `amount_rial`، `currency`، `status`
  (`requesting`/`pending`/`request_failed`/`paid`/`failed`/`cancelled` — هم‌نام با
  `payment_orders` موجود)، `verify_code`، `paid_at`. جدول‌ها از ZarinPal موجود
  (`src/payments.php`) الگو گرفته‌اند اما دروازهٔ پرداخت موازی ساخته نشده و جریان
  درخواست/تأیید پیاده‌سازی نشده است.

### H — `organization_audit_logs`
`organization_id`، `actor_type` (`system`/`user`/`admin`) و `actor_id` (بدون FK چون
بازیگر می‌تواند کاربر یا حساب ادمین باشد)، `event_type`، `target_entity_type`،
`target_entity_id`، `metadata_json` (در SQLite با `json_valid`، در MySQL نوع `JSON`) و
`created_at`. ایندکس‌های `(organization_id, created_at)`، `(organization_id,
event_type, created_at)` و هدف. جدول audit سراسری ادمین (`admin_audit_log`) و
gamification سازمان‌محور نیستند، پس بازاستفاده نشدند و رکورد حساس/رمز/توکن نباید در
`metadata_json` نوشته شود.

## کاردینالیتی

| رابطه | نوع |
|---|---|
| `organizations` ↔ `users` (مالک) | N:1 |
| `organizations` ↔ `organization_memberships` ↔ `users` | 1:N و N:M از طریق عضویت |
| `organization_roles` ↔ `organization_permissions` | N:M (`organization_role_permissions`) |
| `organization_teams` ↔ `organization_memberships` | N:M (`organization_team_members`) |
| `organization_teams.manager_membership_id` | N:1 اختیاری |
| `organization_subscriptions` ↔ `organization_plans` | N:1 |
| `organization_subscriptions` (تمدید) | 1:N خودارجاع |
| `organization_orders` ↔ `organization_subscriptions` | N:1 اختیاری (یک سفارش برای یک اشتراک) |
| `organization_orders` ↔ `organization_payments` | 1:N |

## جداسازی چندمستأجری

1. هر جدول tenant ستون `organization_id NOT NULL` دارد و ایندکس آن با `organization_id`
   شروع می‌شود.
2. جدول‌های والدِ قابل‌ارجاع یک `UNIQUE` روی `(organization_id, id)` دارند و فرزندها با
   FK مرکب `(organization_id, parent_id)` وصل می‌شوند: عضویت→نقش، دسترسی نقش→نقش،
   دعوت→نقش/عضویت/پذیرش، تیم→مدیر/عضو تیم، اشتراک→اشتراک تمدید/سفارش، سهمیه/مزیت→اشتراک،
   سفارش→اشتراک، پرداخت→سفارش.
3. `organization_id` فرزند با `organization_id` والدِ FK مرکب باید یکی باشد؛ عبور از مرز
   سازمان خطای محدودیت می‌دهد.
4. پرس‌وجوهای ماژول‌های بعدی باید همیشه با `WHERE organization_id = ?` و از مسیر عضویت
   تأییدشدهٔ کاربر اجرا شوند.

## ایندکس‌گذاری

- یکتایی‌ها: `organizations.slug`، `(organization_id, user_id)` عضویت،
  `(organization_id, role_key)` نقش، `token_hash` دعوت، `(organization_id, name)` تیم،
  `(team_id, membership_id)` عضو تیم، `(organization_id, feature_key)` مزیت،
  `(organization_id, metric, bucket_start, bucket_minutes)` مصرف،
  `(organization_id, request_key)` و `(organization_id, subscription_id)` سفارش،
  `(provider, authority)` و `(provider, ref_id)` پرداخت.
- ایندکس‌های lookup: همه با پیشوند `organization_id` برای وضعیت‌ها/زمان‌ها ( عضویت، دعوت،
  تیم، اشتراک، سفارش، پرداخت، audit )، به‌علاوه `memberships(user_id, status)` برای
  «سازمان‌های من» و ایندکس‌های هدف دعوت/پرداخت.

## مهاجرت

- فایل‌ها: `database/migrations/048_organizations_b2b_foundation.sqlite.sql` و
  `048_organizations_b2b_foundation.mysql.sql`؛ همان جدول‌ها و ایندکس‌ها در
  `database/schema.sqlite.sql` و `schema.mysql.sql` نیز اعلام شده‌اند (پایگاه تازه).
- سیم‌کشی در `database/connection.php` داخل `db()` افزوده شد: نشانگر تکمیل، وجود ردیف
  در `organization_plans` است؛ در صورت نبود، دستورهای فایل مهاجرت یکی‌یکی اجرا می‌شوند
  (همان الگوی مهاجرت‌های ۰۴۰–۰۴۳) و خطاهای «already exists/Duplicate» نادیده گرفته
  می‌شوند. seedها با `INSERT OR IGNORE`/`INSERT IGNORE` هستند، پس اجرای دوباره بی‌اثر و
  کاتالوگِ ویرایش‌شده دست‌نخورده است.
- مهاجرت افزایشی و غیرمخرب است: هیچ جدول موجودی تغییر نمی‌کند و دادهٔ B2C حفظ می‌شود.
  بازگشت: حذف جدول‌های جدید در صورت لزوم (پیش از شروع استفادهٔ واقعی)؛ چون هیچ FK از
  جدول‌های موجود به این جدول‌ها نیست، حذف آن‌ها اثری روی B2C ندارد.
- اعتبارسنجی: `python3 -m unittest tools.test_b2b_foundation` (۱۶ تست: هم‌خوانی دو موتور،
  seed، FKهای مرکب، یکتایی‌ها، JSON، عدم حذف آبشاری مالی/تاریخی، اجرای مستقل مهاجرت روی
  پایگاه موجود).

## فرض‌ها

- ایجاد سازمان در ماژول‌های بعدی چهار نقش سیستمی (`owner`، `admin`، `learning_manager`،
  `employee`) و عضویت فعال مالک را با نقش `owner` ایجاد می‌کند؛ اسکیما نقش‌ها را خودکار
  نمی‌سازد چون نقش‌ها سازمان‌محور و داده‌اند.
- `logo_ref` همان الگوی توکن ۴۰ نویسه‌ای آواتار/تصویر اجتماع است؛ ذخیره‌سازی فایل در
  معماری دارایی موجود انجام می‌شود.
- شناسهٔ ورود کاربر شمارهٔ تلفن است، از این‌رو دعوت می‌تواند با `invited_phone`،
  `invited_email` یا `invited_user_id` باشد.
- زمان‌ها در SQLite رشتهٔ `YYYY-MM-DD HH:MM:SS` (UTC، `CURRENT_TIMESTAMP`) و در MySQL
  `DATETIME` هستند؛ مقایسهٔ CHECKها بر همین مبناست.
- سقف‌های تجاری صرفاً مقادیر اولیهٔ seed هستند و منبع نهایی تعیین پلن در ماژول‌های بعدی
  است.

## به‌تعویق‌افتاده (خارج از این تسک)

- داشبورد سازمان/کارمند، ثبت‌نام سازمان، دعوت‌نامه و پذیرش، مدیریت نقش/عضو/تیم و UI آن‌ها.
- منطق فعال‌سازی اشتراک، محاسبهٔ قیمت، تمدید، اعمال سهمیه‌ها و سنجش مصرف.
- درخواست/تأیید پرداخت ZarinPal برای سفارش سازمانی و اتصال آن به اشتراک.
- مجوزدهی در سطح endpointها و middleware، لاگ‌نویسی رویدادهای audit.
- مهاجرت/ادغام دادهٔ B2C در سازمان‌ها (در صورت نیاز محصولی) و کتابخانهٔ محتوا/practice.
