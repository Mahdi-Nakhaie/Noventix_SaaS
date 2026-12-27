# زیرساخت بک‌اند B2B نونتکس (Task 00-B و 00-C)

این سند لایهٔ سرویس، زمینهٔ سازمان، مجوزدهی، تیم‌ها، دعوت‌نامه و تحویل آن، audit
و قرارداد API را شرح می‌دهد که روی مدل دادهٔ Task 00-A (`docs/b2b-data-model.md`،
مهاجرت 048) ساخته شده است. Task 00-C این لایه را با سرویس تیم‌ها، مرز تحویل
دعوت‌نامه و انقضای پایدار دعوت تکمیل کرد. هیچ مهاجرت جدیدی در 00-B یا 00-C ساخته
نشد؛ بازبینی اسکیمای 048 نقصی که نیاز به اصلاح ساختاری داشته باشد نشان نداد و
کلیدهای `teams.view`/`teams.manage` از پیش در 048 seed شده‌اند.

## ماژول‌ها

| فایل | مسئولیت |
|---|---|
| `src/b2b_common.php` | `B2BError` (کد HTTP + `errorCode` + فیلدهای اعتبارسنجی)، تراکنش با پیوستن به تراکنش بیرونی و سه تلاش مجدد هنگام `busy`، اعتبارسنجی رشته/عدد/ایمیل/تلفن، `b2b_slugify`، کاتالوگ مجوزها از جدول `organization_permissions`، کدگذاری امن JSON |
| `src/b2b_context.php` | ساخت زمینهٔ سازمان از کاربر نشست + شناسهٔ مسیر، بررسی عضویت فعال و نقش، جست‌وجوهای tenant-scoped، فهرست وضعیت‌های قابل‌نوشتن سازمان (`pending`, `active`) |
| `src/b2b_authorization.php` | مدل مجوز مبتنی بر داده: `b2b_authorization_can` / `_require`، `b2b_authorization_assert_subset`، نقش‌ها (فهرست/جزئیات/ساخت/تغییر مجوزها) و کاتالوگ پیش‌فرض نقش‌های سیستمی برای زمان ساخت سازمان |
| `src/b2b_audit.php` | نوشتن رویداد در `organization_audit_logs` با پاک‌سازی کلیدهای حساس، قالب‌بندی و فهرست صفحه‌بندی‌شده |
| `src/b2b_organizations.php` | ساخت تراکنشی سازمان + نقش‌های سیستمی + عضویت owner، فهرست سازمان‌های در دسترس کاربر، دریافت/ویرایش با فهرست فیلدهای محافظت‌شده، تغییر وضعیت با نقشهٔ انتقال، انتقال مالکیت |
| `src/b2b_memberships.php` | فهرست/جزئیات عضو، تغییر وضعیت با نقشهٔ انتقال، انتساب نقش، محافظت از مالک و خود |
| `src/b2b_invitations.php` | ساخت (توکن یک‌بارهٔ هش‌شده)، فهرست، لغو، پذیرش اتمی، انقضای پایدار و توزیع تحویل/تلاش مجدد |
| `src/b2b_invitation_delivery.php` | مرز ارائه‌دهندهٔ تحویل (SMS.ir برای پیامک؛ ایمیل بدون ارائه‌دهنده) و پیکربندی از طریق `config_value` |
| `src/b2b_teams.php` | سرویس تیم: ساخت، فهرست، جزئیات، ویرایش، وضعیت (`active`/`archived`)، اعضا و مدیر تیم، پاک‌سازی تیم‌ها هنگام حذف عضویت |
| `src/b2b_api.php` | قرارداد JSON، گارد درخواست، مسیرها، تبدیل خطا به پاسخ امن |

اتصال به برنامه: `src/app.php` فایل `b2b_api.php` را بارگذاری می‌کند و
POSTهای `api/b2b*` را پس از `validate_csrf()` می‌فرستد؛ `src/router.php` خواندن‌های
GET همان مسیرها را به `b2b_api_get` می‌سپارد. احراز هویت و CSRF موجود دست‌نخورده‌اند.

## زمینهٔ سازمان (fail-closed)

`b2b_context_require($user, $organizationId)` تنها مجرای ساخت زمینه است:

1. کاربر از نشست (`user()`) خوانده می‌شود؛ شناسهٔ مسیر فقط «کدام سازمان» را تعیین
   می‌کند و هرگز مجوز نمی‌سازد. بدنهٔ درخواست یا query هیچ نقشی در تعیین سازمان ندارد.
2. شناسهٔ مسیر پیش از هر پرس‌وجو با `/^[1-9][0-9]{0,17}$/` اعتبارسنجی می‌شود.
3. سازمان نبود یا کاربر عضویتی در آن نداشت → `404 organization_not_found` (افشای
   وجود سازمان دیگر ممنوع). عضویت غیرفعال (`invited`, `suspended`, `removed`) →
   `403 membership_inactive`. نقش نامعتبر → `403 membership_inactive`.
4. مجوزهای مؤثر در هر درخواست از `organization_role_permissions` خوانده می‌شوند؛
   هیچ کش نشست یا توکنی وجود ندارد، پس تغییر مجوز در درخواست بعدی اعمال می‌شود.

نتیجهٔ زمینه: `organization_id`, `user_id`, `organization`, `membership`, `role`,
`role_key`, `permissions`. سرویس‌ها فقط این ساختار را می‌گیرند.

سازمان در وضعیت `suspended` یا `closed` همچنان خواندنی است، اما
`b2b_context_require_writable()` هر تغییر عضو/دعوت/نقش/تیم/پروفایل را با
`409 organization_not_writable` رد می‌کند.

## جداسازی مستأجرها

- هر جست‌وجوی رکورد tenant در `b2b_context.php` (عضویت، نقش، دعوت) شناسهٔ سازمان را
  در `WHERE` دارد؛ رکورد سازمان دیگر به «یافت نشد» (`404`) تبدیل می‌شود.
- توابع فهرست (`organization_memberships`, `organization_invitations`,
  `organization_roles`, `organization_role_permissions`, `organization_audit_logs`)
  همیشه با `organization_id = ?` آغاز می‌شوند.
- انتساب نقش از سازمان دیگر (`b2b_role_fetch`)، دعوت با نقش سازمان دیگر
  (`b2b_role_fetch`)، هدف انتقال مالکیت از سازمان دیگر (`b2b_membership_fetch`) و
  شناسهٔ عضویت در مسیر همه پیش از هر نوشتن با همان سازمان تطبیق داده می‌شوند.
- FKهای مرکب اسکیمای 048 خط دفاعی دوم در سطح دیتابیس‌اند.

## مدل مجوزها

مجوزدهی نام‌محور نیست؛ هر تصمیم از کلید مجوز در `organization_permissions` و رابطهٔ
`organization_role_permissions` خوانده می‌شود.

```php
b2b_authorization_require($context, 'members.manage'); // 403 forbidden
b2b_authorization_can($context, 'audit.view');         // bool
```

کلیدهای seedشده: `organization.view`, `organization.manage`, `members.view`,
`members.manage`, `roles.view`, `roles.manage`, `teams.view`, `teams.manage`,
`learning.manage`, `billing.view`, `billing.manage`, `usage.view`, `audit.view`.

### نقش‌های سیستمی (قالب پیش‌فرض هنگام ساخت سازمان)

نقش‌ها در `organization_roles` ذخیره می‌شوند و پس از ساخت، داده مرجع‌اند؛ نام نقش
فقط در دو جا معنا دارد: حفاظت نقش‌های سیستمی و رزرو نقش `owner`.

| نقش | مجوزها |
|---|---|
| Owner | همهٔ ۱۳ کلید |
| Admin | organization.view/manage، members.view/manage، roles.view/manage، teams.view/manage، learning.manage، billing.view، usage.view، audit.view |
| Learning Manager | organization.view، members.view، teams.view، learning.manage، usage.view |
| Employee | organization.view، teams.view |

### قواعد ضد ارتقای دسترسی

- **زیرمجموعهٔ مجوزهای اعطاکننده:** هر اعطای مجوز (ساخت نقش، ویرایش مجوزهای نقش،
  انتساب نقش به عضو، ساخت دعوت با یک نقش) باید زیرمجموعهٔ مجوزهای خود بازیگر باشد؛
  در غیر این صورت `403 privilege_escalation`. ویرایش نقش همچنین مستلزم آن است که
  مجموعهٔ فعلی نقش از مجموعهٔ بازیگر بزرگ‌تر نباشد.
- **نقش‌های سیستمی محافظت‌شده‌اند:** `is_system = 1` از `roles/{id}/permissions` قابل
  تغییر نیست (`409 system_role_protected`). کلید نقش‌های سیستمی در ساخت نقش رزرو است
  (`409 reserved_role_key`).
- **نقش owner رزرو است:** فقط با `transfer-ownership` منتقل می‌شود؛ نه در انتساب نقش
  (`409 owner_role_reserved`) و نه در دعوت‌نامه.
- **عضویت مالک قابل تغییر نیست:** تغییر وضعیت یا نقش مالک با `409 owner_protected` رد
  می‌شود و بازیگر نمی‌تواند وضعیت یا نقش عضویت خود را عوض کند (`409 self_protected`).
- **انتقال مالکیت:** فقط مالک فعلی و فقط به عضویت فعال همان سازمان؛ در یک تراکنش
  `organizations.owner_user_id` عوض می‌شود، هدف به نقش owner و مالک پیشین به نقش admin
  منتقل می‌شوند و سه رویداد audit ثبت می‌شود.
- کاربر `removed` قابل نقش‌دهی نیست (`409 member_removed`).

## انتقال‌های وضعیت

سازمان (`B2B_ORGANIZATION_TRANSITIONS`):

```
pending → active | closed
active → suspended | closed
suspended → active | closed
closed → (هیچ)
```

عضویت (`B2B_MEMBERSHIP_TRANSITIONS`):

```
invited → removed
active → suspended | removed
suspended → active | removed
removed → (هیچ)
```

هر دو انتقال با `UPDATE ... WHERE status = ?` شرطی اجرا می‌شوند؛ اگر ردیفی عوض نشود
`409 invalid_status_transition` برمی‌گردد. عضویت `removed` حذف نمی‌شود و سابقه‌اش
(از جمله `removed_at`) می‌ماند.

## تیم‌ها (Task 00-C)

سرویس `src/b2b_teams.php` روی جداول `organization_teams` و
`organization_team_members` از مهاجرت 048 کار می‌کند (کلیدهای خارجی مرکب
`(organization_id, ...)`).

- **دسترسی:** خواندن (`فهرست`, `جزئیات`, `اعضا`) با `teams.view`؛ هر نوشتن
  (`ساخت`, `ویرایش`, `وضعیت`, `مدیر`, `افزودن/حذف عضو`) با `teams.manage` و
  `b2b_context_require_writable()`. مجوز از همان مدل RBAC پایگاه‌داده است؛ سازوکار
  مجوزدهی دومی وجود ندارد. Owner و Admin هر دو `teams.manage` دارند، Learning
  Manager و Employee فقط `teams.view`.
- **ایزوله‌سازی مستأجر:** هر تیم با `(organization_id, id)` و هر عضویت تیم با
  `(organization_id, team_id)` و هر عضویت سازمانی با `(organization_id, id)` خوانده
  می‌شود؛ شناسهٔ تیم/عضویت سازمان دیگر `404` است. `organization_id` هرگز از بدنه
  گرفته نمی‌شود.
- **نام تیم:** یکتا در همان سازمان (ناسازگاری نام تکراری → `409 team_exists`).
- **وضعیت تیم:** `active` ↔ `archived` با `UPDATE` شرطی؛ تیم آرشیوشده فهرست و
  خوانده می‌شود اما ویرایش، افزودن/حذف عضو و انتساب مدیر روی آن رد می‌شود
  (`409 team_archived`) تا دوباره فعال شود.
- **اعضا:** فقط عضویت `active` همان سازمان را می‌توان افزود (عضویت غیرفعال/سازمان
  دیگر → `404`/`422`). افزودن دوبارهٔ عضوی که در تیم `active` است → `409 team_member_exists`.
  حذف، ردیف را با `status='removed'` و `removed_at` نگه می‌دارد و سابقه حفظ
  می‌شود؛ افزودن مجدد همان ردیف را فعال می‌کند. عضو حذف‌شده هیچ دسترسی/وضعیت فعالی
  در تیم ندارد.
- **مدیر تیم:** `manager_membership_id` باید عضویت `active` همان سازمان باشد
  (`member_not_found`/`404` یا `409 member_not_active`؛ عضو سازمان دیگر → `404`).
  مدیر لزوماً باید عضو ردیف‌های تیم باشد نه؛ اما حذف عضوی که مدیر تیم است رد
  می‌شود (`409 team_manager_assigned`) تا ابتدا مدیر تغییر کند. انتساب اول
  `team.manager_assigned` و تغییر مدیر `team.manager_changed` می‌نویسد؛ انتساب
  همان مدیر فعلی بی‌اثر و بدون رویداد است.
- **حذف عضویت سازمان:** `b2b_membership_change_status` هنگام `removed` همان
  تراکنش `b2b_teams_on_membership_removed()` را صدا می‌زند: عضویت از همهٔ تیم‌های
  سازمان `removed` می‌شود و ارجاع مدیر هر تیمی که همین عضو مدیرش بود پاک می‌شود
  (رویدادهای `team.member_removed` و در صورت لزوم `team.manager_cleared`).
- رویدادهای audit: `team.created`, `team.updated`, `team.archived`,
  `team.activated`, `team.member_added`, `team.member_removed`,
  `team.manager_assigned`, `team.manager_changed`, `team.manager_cleared` — همگی
  با `organization_id` صحیح و بازیگر کاربر، در همان تراکنش عملیات.

## دعوت‌نامه

- **توکن:** ۳۲ بایت تصادف امن (`random_bytes(32)`) به شکل ۶۴ کاراکتر هگز؛ فقط
  `sha256` آن در `token_hash` ذخیره می‌شود. توکن خام تنها یک بار در پاسخ
  `POST .../invitations` برای تحویل به کاربر برگردانده می‌شود و در هیچ پاسخ یا
  رویداد audit بعدی نیست (`B2B_INVITATION_PUBLIC_COLUMNS` ستون هش را حذف می‌کند).
- **گیرنده:** دقیقاً یکی از `invited_user_id` (کاربر موجود `users`)، `invited_phone`
  (نرمال‌شده) یا `invited_email` (نرمال‌شده) و باید با حساب احراز هویت‌شدهٔ پذیرنده
  مطابقت کند (`b2b_invitation_recipient_matches`، با `hash_equals` برای ایمیل).
- **اعتبار:** پیش‌فرض ۱۶۸ ساعت، بازهٔ مجاز ۱ تا ۷۲۰ ساعت.
- **تکرار:** دعوت `pending` هم‌نوع برای همان گیرنده در همان سازمان → `409 invitation_exists`.
- **پذیرش اتمی:** در تراکنش، ابتدا `UPDATE ... SET status='accepted' WHERE status='pending' AND expires_at > now`
  اجرا می‌شود؛ اگر ردیفی تغییر نکند (پذیرش هم‌زمان، لغو یا انقضا) خطای متناظر
  برمی‌گردد. سپس اگر عضویت قبلی `removed` وجود داشته باشد همان ردیف دوباره فعال
  می‌شود، وگرنه عضویت فعال جدید ساخته می‌شود؛ در پایان `accepted_membership_id` و
  رویداد `invitation.accepted` ثبت می‌شوند.
- وضعیت‌ها: `pending`, `accepted`, `canceled`, `expired`. لغو فقط برای `pending`
  است (`invitation.revoked`).
- **انقضای پایدار (Task 00-C):** دعوت `pending` که از `expires_at` گذشته باشد
  به‌صورت تنبل (lazy) و در تراکنش به `expired` منتقل می‌شود
  (`b2b_invitation_expire_due`)؛ در فهرست، ساخت، پذیرش و تلاش مجدد تحویل فراخوانی
  می‌شود و هر انتقال یک رویداد `invitation.expired` با عامل `system` در همان
  تراکنش می‌نویسد. `UPDATE` شرطی است (`status='pending' AND expires_at<=?`) تا
  پذیرش یا لغو هم‌زمان برنده شود و بازنویسی نشود. قبل از بازکردن تراکنش یک
  خواندن سریع انجام می‌شود و اگر چیزی سررسید نباشد تراکنش باز نمی‌شود. هیچ
  زمان‌بند یا worker دائمی وجود ندارد و امنیت به اجرای این پاک‌سازی وابسته نیست:
  پذیرش همیشه `expires_at` را در همان `UPDATE` شرطی دوباره بررسی می‌کند.

### تحویل دعوت (Task 00-C)

- **کانال از گیرنده:** `invited_phone` → `sms`، `invited_email` → `email`؛ دعوتی که
  با `invited_user_id` ساخته شده کانال بیرونی ندارد و نتیجهٔ تحویل آن
  `{"channel":null,"status":"not_applicable","reason":"no_recipient"}` است و هیچ
  رویداد audit تحویل نمی‌نویسد (توکن خام همچنان یک بار در پاسخ ساخت می‌آید).
- **ارائه‌دهنده:** فقط پیامک از طریق SMS.ir و همان `SMSIR_API_KEY` موجود
  (`config_value`)؛ متغیرهای `INVITATION_SMS_TEMPLATE_ID` (اجباری برای فعال‌شدن
  پیامک) و `INVITATION_SMS_PARAMETER` (نام پارامتر قالب، پیش‌فرض `Token`). برای
  ایمیل ارائه‌دهنده‌ای در برنامه وجود ندارد، پس همیشه `not_configured` است. در
  نبود پیکربندی، رفتار امن غیرفعال است و نتیجه `not_configured` گزارش می‌شود؛
  هیچ اعتبارنامه‌ای ساخته یا ذخیره نمی‌شود.
- **زمان‌بندی و ایمنی:** تحویل بعد از commit تراکنش ساخت دعوت (یا چرخش توکن در
  تلاش مجدد) انجام می‌شود تا تماس بیرونی قفل نوشتن را نگه ندارد و شکست تحویل
  دعوت را تغییر ندهد یا پذیرفته‌شده نکند. نتیجه بر اساس `status` گزارش می‌شود:
  `delivered`، `failed`، `not_configured`، `not_applicable`.
- **Audit تحویل:** هر تلاش خارجی یک `invitation.delivery_attempted` (کانال،
  وضعیت، دلیل، `token_rotated`) و در صورت شکست یک `invitation.delivery_failed`
  می‌نویسد؛ نه توکن خام، نه هش توکن و نه شماره/ایمیل گیرنده در متادیتا نیست.
  اگر نوشتن این رویداد پس از commit شکست بخورد، با `app_error_log` ثبت می‌شود و
  نتیجهٔ ارائه‌دهنده را عوض نمی‌کند (دعوت از پیش ذخیره شده است).
- **تلاش مجدد (`POST .../invitations/{id}/deliver`):** توکن خام از هش بازیابی
  نمی‌شود، پس تلاش مجدد یک توکن تازه برای همان ردیف `pending` می‌سازد (توکن قبلی
  بلافاصله باطل می‌شود)، شناسه/گیرنده/نقش/انقضا ثابت می‌ماند و دعوت `pending`
  دوم ساخته نمی‌شود. فقط برای `pending` و پیش از انقضا مجاز است؛ `accepted` →
  `409 invitation_accepted`، `canceled` → `409 invitation_canceled`، `expired` →
  `409 invitation_expired`. `UPDATE` چرخش توکن هم شرطی
  (`status='pending' AND expires_at>?`) است تا پذیرش هم‌زمان ایمن بماند.
- **تست‌پذیری:** `$GLOBALS['b2b_invitation_transport']` (اختیاری) برای جایگزینی
  ارسال واقعی در تست‌ها به کار می‌رود؛ در Production تنظیم نمی‌شود.

## Audit

`b2b_audit_record($organizationId, $actorType, $actorId, $eventType, $targetEntityType, $targetEntityId, $metadata)`
رویداد را در همان تراکنش عملیات تجاری می‌نویسد. خطای نوشتن audit تراکنش را
می‌شکند و بی‌صدا رد نمی‌شود (رویدادهای امنیتی باید با عملیات هم‌سرنوشت باشند).
`actor_type` یکی از `system`, `user`, `admin` است؛ برای `system` شناسه `NULL` می‌شود.
`b2b_audit_scrub` هر کلید با نام `password|passwd|token|secret|credential|authorization|cookie|session|api_key|private_key|hash`
را در هر سطح حذف می‌کند و شماره/ایمیل خام گیرنده در متادیتای دعوت ثبت نمی‌شود
(فقط `has_phone` و `has_email`).

رویدادهای این تسک:

| رویداد | هدف | تراکنش‌محور؟ |
|---|---|---|
| `organization.created` | organization | بله |
| `organization.updated` | organization | بله |
| `organization.status_changed` | organization | بله |
| `organization.ownership_transferred` | organization | بله |
| `membership.created` | membership | بله |
| `membership.status_changed` / `membership.removed` | membership | بله |
| `membership.role_changed` | membership | بله |
| `invitation.created` / `invitation.revoked` / `invitation.accepted` / `invitation.expired` | invitation | بله (`expired` با عامل `system`) |
| `invitation.delivery_attempted` / `invitation.delivery_failed` | invitation | تراکنش جدا پس از commit دعوت؛ بدون توکن/هش/گیرنده خام |
| `role.created` / `role.permissions_changed` | role | بله |
| `team.created` / `team.updated` / `team.archived` / `team.activated` | team | بله |
| `team.member_added` / `team.member_removed` | team | بله |
| `team.manager_assigned` / `team.manager_changed` / `team.manager_cleared` | team | بله |

خواندن با `GET .../audit` و مجوز `audit.view`؛ فیلتر `event_type`، صفحه‌بندی `before_id`
(نزولی بر اساس `id`) و `limit` (۱ تا ۱۰۰).

## خطاها و اعتبارسنجی

قالب پاسخ: موفق `{"ok":true,"data":...}`؛ ناموفق
`{"ok":false,"error":{"code","message","fields"?}}`. استثناهای `B2BError` با کد
HTTP خودشان برگردانده می‌شوند؛ استثنای دیگر فقط در Error log با کلاس ثبت می‌شود و
پاسخ `500` یا (در صورت نقض قید یکتایی/کلید خارجی) `409 state_conflict` با پیام ثابت
به کاربر می‌رسد — نه SQL، نه مسیر، نه trace، نه مقدار توکن.

| وضعیت | معنا |
|---|---|
| 401 | کاربر واردنشده (`auth_required`) |
| 403 | مجوز کافی نیست / عضویت غیرفعال / گیرندهٔ دعوت / ارتقای دسترسی |
| 404 | پیدا نشد یا رکورد مستأجر دیگر (پنهان‌شده) |
| 405 | متد نامجاز |
| 409 | تضاد وضعیت (انتقال نامجاز، نقش رزرو، مالک محافظت‌شده، دعوت تکراری/منقضی/پذیرفته، موجودیت تکراری) |
| 422 | اعتبارسنجی (`validation_error` یا `protected_field`) |
| 413 | بدنهٔ JSON بزرگ‌تر از ۶۴ کیلوبایت |

ورودی پذیرفته‌شده `application/json` (حداکثر ۶۴ کیلوبایت، عمق ۳۲) یا `$_POST` است.
همهٔ پرس‌وجوها پارامتری‌اند؛ نام ستون‌های به‌روزرسانی‌شونده فقط از فهرست ثابت می‌آید
(فضول‌کاری گروهی ناممکن است).

## قرارداد API

همهٔ مسیرها زیر `/api/b2b` هستند. POSTها به CSRF نشست نیاز دارند (هدر `X-CSRF-Token`
برای کلاینت JSON)؛ مسیرهای سازمانی بعد از احراز هویت، زمینهٔ سازمان را از شناسهٔ
مسیر می‌سازند و مجوز هر عملیات را بررسی می‌کنند.

| متد و مسیر | احراز هویت | مجوز | ورودی | خروجی |
|---|---|---|---|---|
| `GET api/b2b/organizations` | بله | — | — | سازمان‌هایی با عضویت `active` و نقش هرکدام |
| `POST api/b2b/organizations` | بله | — | `name` (۲ تا ۲۰۰)، `slug` اختیاری، `legal_name`، `contact_email`، `contact_phone` | `201` با `organization` و `membership` (نقش owner) |
| `GET api/b2b/permissions` | بله | — | — | کاتالوگ کلیدهای مجوز |
| `POST api/b2b/invitations/accept` | بله | — | `token` | `organization` و `membership` فعال |
| `GET api/b2b/organizations/{id}` | بله | `organization.view` | — | `organization`، `membership`، `permissions` |
| `POST api/b2b/organizations/{id}/update` | بله | `organization.manage` | زیرمجموعهٔ `name`, `legal_name`, `contact_email`, `contact_phone` | سازمان به‌روزشده |
| `POST api/b2b/organizations/{id}/status` | بله | `organization.manage` | `status` | سازمان با وضعیت تازه |
| `POST api/b2b/organizations/{id}/transfer-ownership` | بله | `organization.manage` و مالک فعلی | `membership_id` | مالک پیشین و جدید |
| `GET api/b2b/organizations/{id}/members` | بله | `members.view` | `status?`, `limit?`, `before_id?` | فهرست عضویت‌ها |
| `GET api/b2b/organizations/{id}/members/{membershipId}` | بله | `members.view` | — | عضویت با نقش و کاربر |
| `POST api/b2b/organizations/{id}/members/{membershipId}/status` | بله | `members.manage` | `status` | عضویت به‌روزشده |
| `POST api/b2b/organizations/{id}/members/{membershipId}/role` | بله | `members.manage` | `role_id` | عضویت با نقش تازه |
| `GET api/b2b/organizations/{id}/invitations` | بله | `members.view` | `status?`, `limit?` | فهرست دعوت‌ها (بدون هش) |
| `POST api/b2b/organizations/{id}/invitations` | بله | `members.manage` | `role_id`، یکی از `invited_user_id`/`invited_phone`/`invited_email`، `expires_in_hours?` | `201` دعوت + `token` خام (فقط همین بار) |
| `POST api/b2b/organizations/{id}/invitations/{invitationId}/revoke` | بله | `members.manage` | — | دعوت `canceled` |
| `POST api/b2b/organizations/{id}/invitations/{invitationId}/deliver` | بله | `members.manage` | — | `200` دعوت + `token` خام تازه (فقط همین بار) + `delivery` (`channel`, `status`, `reason`)؛ توکن قبلی باطل شد |
| `GET api/b2b/organizations/{id}/teams` | بله | `teams.view` | `status?`, `limit?` (۱–۲۰۰)، `before_id?` | `{"items":[...]}`؛ تیم‌ها با شمارندهٔ اعضای فعال و مدیر |
| `POST api/b2b/organizations/{id}/teams` | بله | `teams.manage` | `name` (۱–۱۶۰)، `description?` (تا ۱۰۰۰)، `manager_membership_id?` | `201` تیم |
| `GET api/b2b/organizations/{id}/teams/{teamId}` | بله | `teams.view` | — | تیم |
| `POST api/b2b/organizations/{id}/teams/{teamId}/update` | بله | `teams.manage` | زیرمجموعهٔ `name`, `description` | تیم به‌روزشده |
| `POST api/b2b/organizations/{id}/teams/{teamId}/status` | بله | `teams.manage` | `status` (`active`\|`archived`) | تیم با وضعیت تازه |
| `POST api/b2b/organizations/{id}/teams/{teamId}/manager` | بله | `teams.manage` | `membership_id` | تیم با مدیر تازه |
| `GET api/b2b/organizations/{id}/teams/{teamId}/members` | بله | `teams.view` | `status?`, `limit?` (۱–۲۰۰) | `{"items":[...]}` |
| `POST api/b2b/organizations/{id}/teams/{teamId}/members` | بله | `teams.manage` | `membership_id` | `201` عضویت تیم |
| `POST api/b2b/organizations/{id}/teams/{teamId}/members/{membershipId}/remove` | بله | `teams.manage` | — | عضویت تیم `removed` (ردیف و سابقه حفظ می‌شود) |
| `GET api/b2b/organizations/{id}/roles` | بله | `roles.view` | — | نقش‌ها با مجوزها (سیستمی‌ها اول) |
| `POST api/b2b/organizations/{id}/roles` | بله | `roles.manage` | `role_key`، `title`، `description?`، `permissions[]` | `201` نقش سفارشی |
| `GET api/b2b/organizations/{id}/roles/{roleId}` | بله | `roles.view` | — | نقش |
| `POST api/b2b/organizations/{id}/roles/{roleId}/permissions` | بله | `roles.manage` | `permissions[]` | نقش با مجوزهای تازه (فقط نقش سفارشی) |
| `GET api/b2b/organizations/{id}/audit` | بله | `audit.view` | `event_type?`, `limit?`, `before_id?` | رویدادها (نزولی) |

## تست‌ها

`tools/tests/tests-b2b-backend.php` (ثبت‌شده در `tools/tests/run.sh` با نام
`b2b-backend` و متغیر پایگاه `B2B_DB`) روی SQLite تازه اجرا می‌شود و پوشش می‌دهد:
یکپارچگی و قیدهای اسکیمای 048 و کلیدهای مرکب، برابری جدول‌های SQLite و MySQL،
ساخت تراکنشی سازمان، گارد زمینهٔ سازمان، RBAC و ضد ارتقا، چرخهٔ دعوت‌نامه (شامل
پذیرش تکراری و هم‌زمانی و گیرندهٔ اشتباه)، انتقال‌های عضویت و حفاظت مالک، انتقال
مالکیت، جداسازی مستأجرها در خواندن/نوشتن/حذف، پاک‌سازی و تراکنشی‌بودن audit و
قرارداد API و امنیت (۴۰۱/۴۰۳/۴۰۴/۴۰۵/۴۰۹/۴۲۲ و رد تزریق SQL).

تیم‌های 00-C نیز در همین مجموعه پوشش داده می‌شوند: ساخت/خواندن/ویرایش/وضعیت تیم،
افزودن/حذف عضو با حفظ سابقه، افزودن دوباره، انتساب/تغییر مدیر و رد مدیر نامعتبر،
رد دسترسی/نوشتن بین‌مستأجری (تیم، عضویت، مدیر)، IDOR، عدم دسترسی Employee به
`teams.manage`، پاک‌سازی تیم‌ها هنگام حذف عضویت سازمان، رویدادهای audit تیم،
انقضای پایدار دعوت (وضعیت ذخیره‌شده و رویداد `system`)، رفتار تحویل با انتقال
تست (`delivered`/`failed`/`not_configured`/`not_applicable`)، ثبت رویداد تحویل
بدون توکن، تلاش مجدد با چرخش توکن و نبود دعوت دوم، و رد دعوت منقضی/لغوشده/پذیرفته.
آخرین اجرا: ۸۱۶ assertion، بدون warning (SQLite تازه روی کپی موقت سرور).

## به‌تعویق‌افتاده

- تحویل ایمیل: ارائه‌دهندهٔ ایمیلی در برنامه وجود ندارد؛ مرز آن `not_configured` است
  و تا افزودن ارائه‌دهنده فعال نمی‌شود. پیامک به `SMSIR_API_KEY` و
  `INVITATION_SMS_TEMPLATE_ID` (قالب تأییدشده در SMS.ir) نیاز دارد.
- به‌روزرسانی/پاک‌سازی دسته‌ای `expired` توسط زمان‌بند: انتقال در مسیر خواندن/نوشتن
  تنبل انجام می‌شود و پذیرش مستقل از آن `expires_at` را بررسی می‌کند.
- لینک فرانت‌اند پذیرش دعوت و صفحه‌های دعوت.
- فعال‌سازی اشتراک، قیمت‌گذاری، سفارش/پرداخت و سقف‌های مصرف (سرویس‌های جدا در
  تسک‌های بعد).
- داشبورد سازمان و هر صفحهٔ فرانت‌اند.
