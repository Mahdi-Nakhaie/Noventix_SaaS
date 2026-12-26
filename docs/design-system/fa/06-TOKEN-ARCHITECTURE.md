# ۶. معماری توکن‌ها

## ۶.۱. سه لایه

1. **پرایمیتیو (خام):** مقادیر بنیادی بدون نقش — مقیاس فاصلهٔ ۴px (`--nv-s0…--nv-s20`)، رنگ‌های برند و خطوط معنایی، شعاع خام (`--nv-r-xs…--nv-r-full`)، سایه‌های خام (`--nv-shadow-sm/md/lg`)، حرکت (`--nv-t-*`، `--nv-mo-*`)، لایه‌ها (`--nv-z-*`). این‌ها برای قواعد قدیمی حفظ شدند.
2. **معنایی/نقش‌محور:** نام نقش، نه عدد — اندازه‌هایی که تصمیم طراحی‌اند:
   - فاصله: `--nv-space-page/card/panel/section/component`
   - شعاع: `--nv-radius-button/input/card/card-lg/dropdown/code/modal/tooltip/badge/avatar`
   - ارتفاع: `--nv-elevation-0/1/2/3`
   - فوکوس: `--nv-focus-ring`، `--nv-focus-ring-offset`
   - پرده: `--nv-overlay`
   - کانتینر: `--nv-container-sm/md/lg`، `--nv-content-max`
   - گرید: `--nv-grid-cols/gap/row-gap`
   - رنگ نقش‌محور تم: `--nv-bg`، `--nv-surface-1/2/3`، `--nv-border`، `--nv-border-strong`، `--nv-text`، `--nv-text-2`، `--nv-text-muted`، `--nv-primary`
3. **سطح کامپوننت:** پرایمیتیوها و قواعد پنل فقط نقش‌ها را می‌خوانند (`.nv-btn` → `--nv-radius-button`، `.nv-card` → `--nv-radius-card` و `--nv-space-card`، `.panel-content` → `--nv-content-max` و `--nv-space-page`). توکن‌های تایپ کامپوننت (`--type-button-size/weight` و…) در `typography.css` از قبل وجود داشتند و دست نخوردند.

## ۶.۲. جدول توکن‌های جدید

| توکن | دسکتاپ | موبایل | مصرف‌کنندهٔ نمونه |
|---|---:|---:|---|
| `--nv-space-page` | 32px | 16px | `.panel-content`، `.panel-body > .container`، `.nx-trail--panel` |
| `--nv-space-card` | 20px | 16px | `.nv-card`، `.stat-card`، `.gm-figure`، `.gm-card`، `.act-kind` |
| `--nv-space-panel` | 24px | 16px | `.gm-summary`، `.gm-panel` |
| `--nv-space-section` | 40px | 32px | گپ بخش‌های `.panel-content` و بخش‌های پنل |
| `--nv-space-component` | 16px | 12px | گپ اجزای درون کارت/نمودار |
| `--nv-radius-button` | 8px | — | `.nv-btn`، دکمه‌های پنل و `.pn-*` |
| `--nv-radius-input` | 8px | — | `.nv-input/.nv-select/.nv-textarea` (کادر) |
| `--nv-radius-dropdown` | 12px | — | `.nv-select` |
| `--nv-radius-card` | 12px | — | `.nv-card`، `.nv-metric`، کارت‌های پنل و `--pn-radius*` |
| `--nv-radius-card-lg` | 16px | — | `.nv-empty`، `.nv-table-wrap`، پنل‌های بزرگ |
| `--nv-radius-code` | 12px | — | ادیتور کد (نقش تعریف‌شده) |
| `--nv-radius-modal` | 16px | — | `.nv-modal` |
| `--nv-radius-tooltip` | 6px | — | `.nv-tooltip > [role="tooltip"]` |
| `--nv-radius-badge` | 6px | — | `.nv-badge`، تگ/چیپ پنل |
| `--nv-radius-avatar` | 50% | — | آواتار |
| `--nv-elevation-0…3` | none / sm / md / lg | — | کارت برجسته، کارت تعاملی، مودال |
| `--nv-focus-ring` (+offset) | 2px solid primary / 2px | — | دکمه، سوییچ، دکمه‌های آیکون |
| `--nv-overlay` | `rgba(11,10,16,.55)` | — | `::backdrop` مودال |
| `--nv-container-sm/md/lg` | 768 / 1200 / 1440px | — | `--nv-content-max` و کانتینر کم‌عرض |
| `--nv-grid-cols` | 12 | 4 (تبلت 8) | تعداد ستون منطقی گرید (در بلوک‌های شکست‌خط بازنویسی می‌شود) |
| `--nv-grid-gap` | 24px | 12px (تبلت 16) | گپ ستون گروه‌های کارت |
| `--nv-grid-row-gap` | 24px | 16px (تبلت 16) | گپ ردیف گروه‌های کارت |

## ۶.۳. پل‌های سازگاری

- `--pn-radius` و `--pn-radius-sm` حالا هر دو به `var(--nv-radius-card)` اشاره می‌کنند؛ نام قدیمی مانده تا ~۲۰ قاعده بدون ویرایش کار کند.
- نام‌های `--nv-r-*` و `--nv-s*` حذف نشدند چون در قواعد قدیمی و اجزای پایه استفاده می‌شوند.
- نام‌های تایپ (`--nv-body`، `--text-h1-size` و…) در `typography.css` تعریف‌اند و دست نخوردند.

## ۶.۴. قواعد نام‌گذاری و استفاده

- نقش با پیشوند هدف ساخته می‌شود: `--nv-<نقش>-<جزء>` (مثلاً `--nv-radius-card`، `--nv-space-panel`).
- یک مقدار مشترک فقط یک‌بار تعریف می‌شود؛ اگر مقداری به نقش دیگری اشاره دارد، با `var()` ارجاع می‌دهد (`--nv-content-max: var(--nv-container-md)`، `--nv-elevation-1: var(--nv-shadow-sm)`).
- در کد جدید عدد خام برای پدینگ/شعاع/گپ/کانتینر ننویس؛ نقش را صدا بزن.
- توکن جدید فقط وقتی اضافه شود که یک تصمیم نقش‌محور تازه باشد، نه برای تکرار یک مقدار موجود.
- تغییر در مقیاس واکنش‌گرا فقط در بلوک `:root` همان شکست‌خط انجام می‌شود؛ در قواعد کامپوننت مدیا کوئری عددی تازه نساز.

## ۶.۵. کجا توکن تعریف شود؟

| نوع | فایل |
|---|---|
| فاصله، شعاع، ارتفاع، رنگ، کانتینر، گرید، حرکت | `public/assets/design-system.css` |
| فونت، مقیاس و توکن‌های تایپوگرافی | `public/assets/typography.css` (فقط همان‌جا) |

هر توکن تایپ فقط در `typography.css` تعریف می‌شود و `design-system.css` نسخهٔ دوم ندارد (این قانون در تسک تایپوگرافی برقرار شد و حفظ شد).
