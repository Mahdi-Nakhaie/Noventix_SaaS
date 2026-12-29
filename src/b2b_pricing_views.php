<?php
declare(strict_types=1);

// Public B2B pricing page (/business/pricing) — Task 03-C.
//
// Every commercial figure on this page comes from src/b2b_pricing.php: base
// prices, included capacities, seat add-ons, storage packages and billing
// discounts are read through b2b_pricing_quote(), b2b_pricing_plans(),
// b2b_pricing_storage_packages(), b2b_pricing_billing_periods() and
// b2b_pricing_excluded_features(). No rule or price is repeated here.
//
// Scope: the presentation page plus the Task 04 pricing calculator. The
// calculator's figures are computed by the same engine: the initial breakdown
// is rendered here from b2b_pricing_quote() and later changes are priced by the
// small read-only endpoint /api/pricing/quote (src/b2b_pricing_api.php), which
// itself calls this engine. Checkout and subscription activation are
// intentionally absent; the contact form is the only conversion path.
//
// Visual language: the shared landing primitives (lp__section, lp__btn,
// lp__title, lp-plan …, landing.css) and the business page components
// (bz-hero, bz-frame, bz-plans__table, bz-final, business.css). This view adds
// only page-local .bz-price-* layout rules in business.css and no new tokens.

function b2b_price_count(int $value): string {
    return plan_number(number_format($value,0,'.','٬'));
}

function b2b_price_bytes_to_size(int $bytes): string {
    return plan_size(intdiv($bytes,1048576));
}

function b2b_price_window(int $minutes): string {
    return plan_number(intdiv($minutes,60)).' ساعت';
}

function page_b2b_pricing(): void {
    $plans=b2b_pricing_plans();
    $free=b2b_pricing_quote('free');
    $pro=b2b_pricing_quote('pro');
    $periods=b2b_pricing_billing_periods();
    $storage=b2b_pricing_storage_packages();
    $excluded=b2b_pricing_excluded_features();

    $periodNames=['monthly'=>'ماهانه','quarterly'=>'سه‌ماهه','annual'=>'سالانه'];
    $excludedNames=['ai_tutor'=>'دستیار هوش مصنوعی (AI Tutor)','ai_debugger'=>'اشکال‌زن کد (AI Debugger)'];
    $maxEmployees=(int)$plans['pro']['max_employees'];
    $maxManagers=(int)$plans['pro']['max_managers'];

    $proAnnual=b2b_pricing_quote('pro',['billing_period'=>'annual']);

    // Task 04 — calculator. Defaults are the Pro base capacities read from the
    // quote; the initial breakdown below is rendered from the same engine call
    // the endpoint makes, so the page is correct before any script runs.
    $calcDefaults=['employees'=>(int)$pro['employees'],'managers'=>(int)$pro['managers'],'storage_gb'=>(int)$pro['storage_gb'],'billing_period'=>'monthly'];
    $calcQuote=b2b_pricing_quote('pro',$calcDefaults);
    $calcMinEmployees=(int)$plans['pro']['min_employees'];
    $calcMaxEmployees=(int)$plans['pro']['max_employees'];
    $calcMinManagers=(int)$plans['pro']['min_managers'];
    $calcMaxManagers=(int)$plans['pro']['max_managers'];

    echo '<main class="lp biz bz-price">';

    // Hero — the same split rhythm as /business. The visual frame is a real
    // price ticket whose numbers are computed, not a demo illustration.
    echo '<section class="lp-hero bz-hero" aria-labelledby="bz-price-title"><div class="lp__container"><div class="bz-hero__grid">'
        .'<div class="lp-hero__copy"><span class="pill">قیمت‌گذاری سازمانی</span>'
        .'<h1 class="lp-hero__title" id="bz-price-title">پلن‌های سازمانی <em>رایگان و پرو</em> با قیمت روشن</h1>'
        .'<p class="lp-hero__lede">دو پلن برای تیم‌ها: پلن رایگان با ظرفیت ثابت و پلن پرو با ظرفیت پایه و امکان افزودن کارمند، مدیر سازمان و فضای ذخیره‌سازی. همهٔ مبالغ، ظرفیت‌ها و تخفیف‌های این صفحه مستقیماً از قواعد قیمت‌گذاری Noventix Business خوانده می‌شوند.</p>'
        .'<div class="lp-hero__actions"><a class="lp__btn lp__btn--primary" href="#plans">مشاهدهٔ پلن‌ها و قیمت‌ها</a><a class="lp__btn lp__btn--ghost" href="'.h(url('contact')).'">گفت‌وگو دربارهٔ پلن سازمانی</a></div>'
        .'<ul class="lp-hero__proof"><li>ظرفیت ثابت پلن رایگان</li><li>افزودنی‌های پلن پرو</li><li>تخفیف پرداخت دوره‌ای</li></ul></div>'
        .'<div class="lp-hero__visual"><div class="bz-frame bz-price-ticket" role="group" aria-label="خلاصهٔ قیمت پلن‌های سازمانی">'
        .'<div class="bz-frame__bar"><span class="bz-frame__dots" aria-hidden="true"><i></i><i></i><i></i></span><span class="bz-frame__title">قیمت سازمانی · ظرفیت پایه</span><span class="bz-frame__tag">پلن‌های مصوب</span></div>'
        .'<dl class="bz-price-ticket__rows">'
        .'<div><dt>پلن '.h(PLANS['free']['name']).'</dt><dd><strong>'.h(plan_toman($free['monthly_toman'])).'</strong><span>در ماه · تا '.plan_number($free['included_employees']).' کارمند</span></dd></div>'
        .'<div><dt>پلن '.h(PLANS['pro']['name']).' · ظرفیت پایه</dt><dd><strong>'.h(plan_toman($pro['monthly_toman'])).'</strong><span>در ماه · '.plan_number($pro['included_employees']).' کارمند و '.plan_number($pro['included_managers']).' مدیر</span></dd></div>'
        .'<div><dt>پرو · پرداخت سالانه</dt><dd><strong>'.h(plan_toman($proAnnual['payable_toman'])).'</strong><span>در سال · معادل '.h(plan_toman($proAnnual['monthly_equivalent_toman'])).' در ماه · '.plan_number($proAnnual['discount_percent']).'٪ تخفیف</span></dd></div>'
        .'</dl></div></div>'
        .'</div></div></section>';

    // 01 — Plan cards. Base prices and included capacities are the monthly
    // quotes for each plan with no add-ons selected.
    $freeItems=[
        'تا '.plan_number($free['included_employees']).' کارمند سازمان',
        b2b_price_bytes_to_size($free['storage_bytes']).' فضای ذخیره‌سازی',
        b2b_price_count($free['code_execution_limit']).' اجرای کد در هر '.b2b_price_window($free['code_execution_window_minutes']),
        'بدون محاسبهٔ جداگانه؛ ظرفیت ثابت و بدون هزینه',
    ];
    $proItems=[
        plan_number($pro['included_employees']).' کارمند و '.plan_number($pro['included_managers']).' مدیر سازمان در ظرفیت پایه',
        b2b_price_bytes_to_size($pro['storage_bytes']).' فضای ذخیره‌سازی',
        b2b_price_count($pro['code_execution_limit']).' اجرای کد در هر '.b2b_price_window($pro['code_execution_window_minutes']),
        'کارمند اضافه: '.plan_toman((int)$plans['pro']['extra_employee_monthly_toman']).' در ماه برای هر نفر · تا '.plan_number($maxEmployees).' کارمند',
        'مدیر اضافه: '.plan_toman((int)$plans['pro']['extra_manager_monthly_toman']).' در ماه برای هر نفر · تا '.plan_number($maxManagers).' مدیر',
        'فضای ذخیره‌سازی تا '.plan_number(max(array_keys($storage))).' گیگابایت با پرداخت ماهانهٔ جداگانه',
    ];
    $planList=static function (array $items): string {
        $out='';
        foreach ($items as $item) $out.='<li>'.h($item).'</li>';
        return $out;
    };
    echo '<section class="lp__section lp__section--tinted" id="plans" aria-labelledby="bz-price-plans-title"><div class="lp__container">'
        .'<div class="lp__head lp__head--center"><h2 class="lp__title" id="bz-price-plans-title">دو پلن سازمانی؛ <em>قیمت پایه و ظرفیت روشن</em></h2>'
        .'<p class="lp__lede">قیمت‌های زیر ماهانه و بر پایهٔ ظرفیت پایهٔ هر پلن است. افزودن کارمند، مدیر و فضا فقط در پلن پرو ممکن است و مبلغ آن در بخش ظرفیت‌ها و افزودنی‌ها آمده است.</p></div>'
        .'<div class="lp-pricing__grid">'
        .'<article class="lp-plan" aria-labelledby="bz-plan-free"><span class="lp-plan__tag">'.h(PLANS['free']['tag']).'</span>'
        .'<h3 class="lp-plan__name" id="bz-plan-free">'.h(PLANS['free']['name']).'</h3>'
        .'<p class="lp-plan__price">'.h(plan_toman($free['monthly_toman'])).'<small> در ماه</small></p>'
        .'<p class="lp-plan__desc">ظرفیت ثابت برای شروع و تیم‌های کوچک؛ بدون افزودنی و بدون هزینهٔ اشتراک.</p>'
        .'<ul class="lp-plan__list">'.$planList($freeItems).'</ul>'
        .'<div class="lp-plan__cta"><a class="lp__btn lp__btn--ghost" href="'.h(url('contact')).'">درخواست پلن رایگان</a></div></article>'
        .'<article class="lp-plan lp-plan--featured" aria-labelledby="bz-plan-pro"><span class="lp-plan__tag">ظرفیت قابل‌افزایش</span>'
        .'<h3 class="lp-plan__name" id="bz-plan-pro">'.h(PLANS['pro']['name']).'</h3>'
        .'<p class="lp-plan__price">'.h(plan_toman($pro['monthly_toman'])).'<small> در ماه</small></p>'
        .'<p class="lp-plan__desc">ظرفیت پایه با امکان افزودن کارمند، مدیر سازمان و فضای ذخیره‌سازی؛ انتخاب ظرفیت با تیم Noventix Business انجام می‌شود.</p>'
        .'<ul class="lp-plan__list">'.$planList($proItems).'</ul>'
        .'<div class="lp-plan__cta"><a class="lp__btn lp__btn--primary" href="'.h(url('contact')).'">درخواست پلن پرو</a></div></article>'
        .'</div></div></section>';

    // 02 — Capacity comparison and purchases. The comparison table reuses the
    // business page's table component; every cell reads the pricing rules.
    $capRows=[
        ['کارمند سازمان', 'تا '.plan_number($free['included_employees']).' نفر', plan_number($pro['included_employees']).' نفر در ظرفیت پایه · تا '.plan_number($maxEmployees).' نفر'],
        ['مدیر سازمان', 'ندارد', plan_number($pro['included_managers']).' نفر در ظرفیت پایه · تا '.plan_number($maxManagers).' نفر'],
        ['فضای ذخیره‌سازی', b2b_price_bytes_to_size($free['storage_bytes']), b2b_price_bytes_to_size($pro['storage_bytes']).' در ظرفیت پایه'],
        ['اجرای کد', b2b_price_count($free['code_execution_limit']).' بار در هر '.b2b_price_window($free['code_execution_window_minutes']), b2b_price_count($pro['code_execution_limit']).' بار در هر '.b2b_price_window($pro['code_execution_window_minutes'])],
    ];
    $capMarkup='';
    foreach ($capRows as [$label,$freeValue,$proValue]) {
        $capMarkup.='<tr><th scope="row">'.h($label).'</th><td>'.h($freeValue).'</td><td class="bz-plans__pro">'.h($proValue).'</td></tr>';
    }
    $addonRows=[
        ['کارمند اضافه', plan_toman((int)$plans['pro']['extra_employee_monthly_toman']).' در ماه برای هر نفر', 'تا '.plan_number($maxEmployees).' کارمند'],
        ['مدیر اضافه', plan_toman((int)$plans['pro']['extra_manager_monthly_toman']).' در ماه برای هر نفر', 'تا '.plan_number($maxManagers).' مدیر'],
    ];
    $addonMarkup='';
    foreach ($addonRows as [$label,$price,$cap]) {
        $addonMarkup.='<tr><th scope="row">'.h($label).'</th><td class="bz-plans__pro">'.h($price).'</td><td>'.h($cap).'</td></tr>';
    }
    $storageMarkup='';
    foreach ($storage as $gb=>$amount) {
        $isBase=(int)$gb===(int)($pro['storage_gb'] ?? 1);
        $storageMarkup.='<tr><th scope="row">'.plan_number((int)$gb).' گیگابایت</th>'
            .'<td'.($isBase ? '' : ' class="bz-plans__pro"').'>'.($isBase ? 'شامل ظرفیت پایهٔ پلن پرو' : h(plan_toman((int)$amount)).' در ماه').'</td>'
            .'<td>'.($isBase ? 'بدون هزینهٔ اضافه' : 'افزودنی ماهانه').'</td></tr>';
    }
    echo '<section class="lp__section" id="capacity" aria-labelledby="bz-capacity-title"><div class="lp__container">'
        .'<div class="lp__head lp__head--center"><h2 class="lp__title" id="bz-capacity-title">ظرفیت‌ها و <em>افزودنی‌های پلن</em></h2>'
        .'<p class="lp__lede">پلن رایگان ظرفیت ثابتی دارد؛ پلن پرو از ظرفیت پایه شروع می‌شود و کارمند، مدیر و فضای ذخیره‌سازی را می‌توان جداگانه به آن افزود. قیمت افزودنی‌ها ماهانه است.</p></div>'
        .'<div class="bz-price-tables">'
        .'<h3 class="bz-price-subtitle">مقایسهٔ ظرفیت دو پلن</h3>'
        .'<div class="bz-plans__shell"><div class="bz-plans__scroll" role="region" tabindex="0" aria-label="جدول مقایسهٔ ظرفیت پلن رایگان و پرو"><table class="bz-plans__table">'
        .'<caption class="sr-only">مقایسهٔ ظرفیت کارکنان، مدیران، فضای ذخیره‌سازی و اجرای کد در پلن‌های سازمانی</caption>'
        .'<thead><tr><th scope="col" class="bz-plans__corner">ظرفیت</th><th scope="col">'.h(PLANS['free']['name']).'</th><th scope="col" class="bz-plans__pro">'.h(PLANS['pro']['name']).'</th></tr></thead>'
        .'<tbody>'.$capMarkup.'</tbody></table></div></div>'
        .'<h3 class="bz-price-subtitle">کارمند و مدیر اضافه — فقط پلن پرو</h3>'
        .'<div class="bz-plans__shell"><div class="bz-plans__scroll" role="region" tabindex="0" aria-label="جدول قیمت کارمند و مدیر اضافه در پلن پرو"><table class="bz-plans__table">'
        .'<caption class="sr-only">قیمت ماهانهٔ کارمند و مدیر اضافه در پلن پرو</caption>'
        .'<thead><tr><th scope="col" class="bz-plans__corner">افزودنی</th><th scope="col" class="bz-plans__pro">قیمت ماهانه</th><th scope="col">حداکثر ظرفیت</th></tr></thead>'
        .'<tbody>'.$addonMarkup.'</tbody></table></div></div>'
        .'<h3 class="bz-price-subtitle">فضای ذخیره‌سازی — فقط پلن پرو</h3>'
        .'<div class="bz-plans__shell"><div class="bz-plans__scroll" role="region" tabindex="0" aria-label="جدول قیمت فضای ذخیره‌سازی پلن پرو"><table class="bz-plans__table">'
        .'<caption class="sr-only">گزینه‌های فضای ذخیره‌سازی پلن پرو و قیمت ماهانهٔ هرکدام</caption>'
        .'<thead><tr><th scope="col" class="bz-plans__corner">حجم</th><th scope="col" class="bz-plans__pro">قیمت ماهانه</th><th scope="col">وضعیت</th></tr></thead>'
        .'<tbody>'.$storageMarkup.'</tbody></table></div></div>'
        .'</div></div></section>';

    // 02b — Interactive calculator. The only interactive block on the page:
    // it collects a Pro configuration and renders the breakdown produced by
    // b2b_pricing_quote(). Every number, limit and package is read from the
    // pricing engine or its catalogues; the script only transports the inputs
    // to /api/pricing/quote and prints the returned figures.
    $calcStorageOptions='';
    foreach ($storage as $gb=>$amount) {
        $gb=(int)$gb;
        $isIncluded=(int)$amount===0;
        $checked=$gb===(int)$calcDefaults['storage_gb'] ? ' checked' : '';
        $calcStorageOptions.='<label class="bz-calc__option"><input type="radio" name="storage_gb" value="'.$gb.'" data-bz-calc-input'.$checked.'>'
            .'<span class="bz-calc__option-title">'.plan_number($gb).' گیگابایت</span>'
            .'<span class="bz-calc__option-meta">'.($isIncluded ? 'شامل ظرفیت پایه' : h(plan_toman((int)$amount)).' در ماه').'</span></label>';
    }
    $calcPeriodOptions='';
    foreach ($periods as $key=>$period) {
        $key=(string)$key;
        $months=(int)$period['months'];
        $discountPercent=(int)$period['discount_percent'];
        $periodName=$periodNames[$key] ?? $key;
        $checked=$key===$calcDefaults['billing_period'] ? ' checked' : '';
        $meta=($months===1 ? 'یک پرداخت یک‌ماهه' : plan_number($months).' ماه در هر پرداخت').($discountPercent>0 ? ' · '.plan_number($discountPercent).'٪ تخفیف' : '');
        $calcPeriodOptions.='<label class="bz-calc__option"><input type="radio" name="billing_period" value="'.h($key).'" data-bz-calc-input data-bz-calc-period-label="'.h($periodName).'"'.$checked.'>'
            .'<span class="bz-calc__option-title">'.h($periodName).'</span>'
            .'<span class="bz-calc__option-meta">'.h($meta).'</span></label>';
    }
    $calcBreakdown=$calcQuote['monthly_breakdown'];
    $calcRow=static function (string $label,string $key,string $amount,string $detail): string {
        return '<div><dt>'.h($label).'</dt><dd><strong data-bz-calc-out="'.h($key).'">'.h($amount).'</strong><span data-bz-calc-out="'.h($key).'_detail">'.h($detail).'</span></dd></div>';
    };
    $calcExtraEmployees=$calcBreakdown['extra_employees'];
    $calcExtraManagers=$calcBreakdown['extra_managers'];
    $calcStorageRow=$calcBreakdown['storage'];
    $calcExtraEmployeesAmount=(int)$calcExtraEmployees['amount_toman'];
    $calcExtraManagersAmount=(int)$calcExtraManagers['amount_toman'];
    $calcStorageAmount=(int)$calcStorageRow['amount_toman'];
    $calcDiscountAmount=(int)$calcQuote['discount_toman'];
    $calcRows=$calcRow('قیمت پایهٔ اشتراک (ماهانه)','base',plan_toman((int)$calcBreakdown['base']['amount_toman']),'ظرفیت پایهٔ پلن '.PLANS['pro']['name'])
        .$calcRow('هزینهٔ کارکنان اضافی','extra_employees',$calcExtraEmployeesAmount>0 ? plan_toman($calcExtraEmployeesAmount) : 'ندارد',(int)$calcExtraEmployees['quantity']>0 ? plan_number((int)$calcExtraEmployees['quantity']).' نفر × '.plan_toman((int)$calcExtraEmployees['unit_toman']) : 'بدون کارمند اضافه')
        .$calcRow('هزینهٔ مدیران اضافی','extra_managers',$calcExtraManagersAmount>0 ? plan_toman($calcExtraManagersAmount) : 'ندارد',(int)$calcExtraManagers['quantity']>0 ? plan_number((int)$calcExtraManagers['quantity']).' مدیر × '.plan_toman((int)$calcExtraManagers['unit_toman']) : 'بدون مدیر اضافه')
        .$calcRow('هزینهٔ بستهٔ فضای ذخیره‌سازی','storage',$calcStorageAmount>0 ? plan_toman($calcStorageAmount) : 'شامل پلن',plan_number((int)$calcStorageRow['storage_gb']).' گیگابایت · '.($calcStorageAmount===0 ? 'شامل ظرفیت پایه' : 'افزودنی ماهانه'))
        .$calcRow('جمع قبل از تخفیف','subtotal',plan_toman((int)$calcQuote['subtotal_toman']),'برای '.plan_number((int)$calcQuote['months']).' ماه')
        .$calcRow('تخفیف دوره','discount',$calcDiscountAmount>0 ? '− '.plan_toman($calcDiscountAmount) : 'ندارد',(int)$calcQuote['discount_percent']>0 ? plan_number((int)$calcQuote['discount_percent']).'٪ تخفیف' : 'بدون تخفیف');
    echo '<section class="lp__section" id="calculator" aria-labelledby="bz-calc-title"><div class="lp__container">'
        .'<div class="lp__head lp__head--center"><h2 class="lp__title" id="bz-calc-title">ماشین‌حساب قیمت <em>پلن '.h(PLANS['pro']['name']).'</em></h2>'
        .'<p class="lp__lede">تعداد کارکنان، مدیران، بستهٔ فضای ذخیره‌سازی و دورهٔ پرداخت را انتخاب کنید تا مبلغ قابل پرداخت و جزئیات آن را ببینید. هر مبلغ با قوانین همین صفحه محاسبه می‌شود.</p></div>'
        .'<form class="bz-calc__form" method="get" action="/api/pricing/quote" data-bz-calc-form novalidate><div class="bz-calc__grid">'
        .'<div class="bz-calc__panel">'
        .'<div class="bz-calc__field"><label for="bz-calc-employees">تعداد کارکنان</label>'
        .'<input type="number" id="bz-calc-employees" name="employees" data-bz-calc-input min="'.$calcMinEmployees.'" max="'.$calcMaxEmployees.'" step="1" inputmode="numeric" value="'.(int)$calcDefaults['employees'].'" aria-describedby="bz-calc-employees-hint bz-calc-employees-error" required>'
        .'<p class="bz-calc__hint" id="bz-calc-employees-hint">از '.plan_number($calcMinEmployees).' تا '.plan_number($calcMaxEmployees).' نفر · '.plan_number((int)$pro['included_employees']).' نفر در ظرفیت پایه</p>'
        .'<p class="bz-calc__error" id="bz-calc-employees-error" data-bz-calc-error="employees" role="alert" hidden></p></div>'
        .'<div class="bz-calc__field"><label for="bz-calc-managers">تعداد مدیران</label>'
        .'<input type="number" id="bz-calc-managers" name="managers" data-bz-calc-input min="'.$calcMinManagers.'" max="'.$calcMaxManagers.'" step="1" inputmode="numeric" value="'.(int)$calcDefaults['managers'].'" aria-describedby="bz-calc-managers-hint bz-calc-managers-error" required>'
        .'<p class="bz-calc__hint" id="bz-calc-managers-hint">از '.plan_number($calcMinManagers).' تا '.plan_number($calcMaxManagers).' مدیر · '.plan_number((int)$pro['included_managers']).' مدیر در ظرفیت پایه</p>'
        .'<p class="bz-calc__error" id="bz-calc-managers-error" data-bz-calc-error="managers" role="alert" hidden></p></div>'
        .'<fieldset class="bz-calc__group"><legend>فضای ذخیره‌سازی</legend><div class="bz-calc__options">'.$calcStorageOptions.'</div></fieldset>'
        .'<fieldset class="bz-calc__group"><legend>دورهٔ پرداخت</legend><div class="bz-calc__options">'.$calcPeriodOptions.'</div></fieldset>'
        .'</div>'
        .'<div class="bz-calc__summary" data-bz-calc-summary aria-busy="false">'
        .'<p class="bz-calc__alert" data-bz-calc-alert role="alert" hidden></p>'
        .'<dl class="bz-price-ticket__rows bz-calc__rows">'.$calcRows.'</dl>'
        .'<div class="bz-calc__total" aria-live="polite"><span class="bz-calc__total-label">مبلغ قابل پرداخت · دورهٔ <span data-bz-calc-out="period_label">'.h($periodNames[$calcDefaults['billing_period']]).'</span></span>'
        .'<strong data-bz-calc-out="payable">'.h(plan_toman((int)$calcQuote['payable_toman'])).'</strong>'
        .'<span class="bz-calc__total-meta">معادل <span data-bz-calc-out="monthly_equivalent">'.h(plan_toman((int)$calcQuote['monthly_equivalent_toman'])).'</span> در ماه</span></div>'
        .'</div></div></form></div></section>';

    // 03 — Billing periods. The worked example uses the base Pro quote for
    // each period, so subtotal, discount and payable all come from the same
    // calculation the rules define.
    $periodCards='';
    foreach ($periods as $key=>$period) {
        $months=(int)$period['months'];
        $discountPercent=(int)$period['discount_percent'];
        $quote=b2b_pricing_quote('pro',['billing_period'=>$key]);
        $name=$periodNames[$key] ?? (string)$key;
        $periodCards.='<article class="bz-price-period">'
            .'<header class="bz-price-period__head"><h3>'.h($name).'</h3><span class="bz-price-period__badge">'.($discountPercent>0 ? plan_number($discountPercent).'٪ تخفیف' : 'بدون تخفیف').'</span></header>'
            .'<p class="bz-price-period__meta">'.($months===1 ? 'یک پرداخت یک‌ماهه' : plan_number($months).' ماه در هر پرداخت').'</p>'
            .'<dl class="bz-price-period__rows">'
            .'<div><dt>جمع دوره</dt><dd>'.h(plan_toman($quote['subtotal_toman'])).'</dd></div>'
            .'<div><dt>تخفیف دوره</dt><dd'.($discountPercent>0 ? ' class="is-discount"' : '').'>'.($discountPercent>0 ? '− '.h(plan_toman($quote['discount_toman'])) : 'ندارد').'</dd></div>'
            .'<div><dt>پرداختی هر دوره</dt><dd><strong>'.h(plan_toman($quote['payable_toman'])).'</strong></dd></div>'
            .'<div><dt>معادل ماهانه</dt><dd>'.h(plan_toman($quote['monthly_equivalent_toman'])).'</dd></div>'
            .'</dl></article>';
    }
    echo '<section class="lp__section lp__section--tinted" id="billing" aria-labelledby="bz-billing-title"><div class="lp__container">'
        .'<div class="lp__head lp__head--center"><h2 class="lp__title" id="bz-billing-title">دورهٔ پرداخت و <em>تخفیف پرداخت دوره‌ای</em></h2>'
        .'<p class="lp__lede">پرداخت ماهانه بدون تخفیف است؛ پرداخت سه‌ماهه و سالانه تخفیف روی کل مبلغ دوره اعمال می‌کند. نمونه‌های زیر بر مبنای پلن '.h(PLANS['pro']['name']).' با ظرفیت پایه و بدون افزودنی است.</p></div>'
        .'<div class="bz-price-periods">'.$periodCards.'</div></div></section>';

    // 04 — Exclusions. The list itself is read from the pricing rules so a
    // future change to the excluded set is reflected on the page.
    $excludedItems='';
    foreach ($excluded as $key) {
        $excludedItems.='<li>'.h($excludedNames[$key] ?? (string)$key).'</li>';
    }
    echo '<section class="lp__section" id="excluded" aria-labelledby="bz-excluded-title"><div class="lp__container"><div class="bz-price-excluded">'
        .'<h2 class="lp__title" id="bz-excluded-title">امکاناتی که در <em>پلن‌های سازمانی نیست</em></h2>'
        .'<p class="lp__lede">این امکانات در هیچ‌کدام از پلن‌های سازمانی ارائه نمی‌شوند و ظرفیت‌های بالا هم آن‌ها را فعال نمی‌کند:</p>'
        .'<ul class="bz-price-excluded__list">'.$excludedItems.'</ul>'
        .'</div></div></section>';

    // 05 — Closing band: the same final component as /business, describing the
    // path that actually exists — a conversation and manual setup by the team.
    $finalSteps=[
        ['نیاز تیم را بگویید','تعداد کارکنان، مدیران و فضای موردنیاز را از فرم تماس بفرستید تا پلن مناسب را مشخص کنیم.'],
        ['ظرفیت و دورهٔ پرداخت را نهایی کنید','پلن، افزودنی‌ها و دورهٔ پرداخت — ماهانه، سه‌ماهه یا سالانه — را با هم تأیید می‌کنیم.'],
        ['ثبت سازمان و شروع','سازمان ثبت و اعضا با نقش مشخص دعوت می‌شوند؛ راه‌اندازی و پرداخت از طریق تیم Noventix Business انجام می‌شود.'],
    ];
    $finalMarkup='';
    foreach ($finalSteps as $i => [$title,$text]) {
        $finalMarkup.='<li><span class="bz-final__num" aria-hidden="true">'.fa($i+1).'</span><div><strong>'.h($title).'</strong><p>'.h($text).'</p></div></li>';
    }
    echo '<section class="lp__section lp__section--dark bz-final" id="start" aria-labelledby="bz-price-final-title"><div class="lp__container"><div class="bz-final__grid">'
        .'<div class="bz-final__copy"><h2 class="lp__title" id="bz-price-final-title">پلن سازمانی‌تان را از <em>یک گفت‌وگو</em> شروع کنید</h2>'
        .'<p class="lp__lede">هنوز فرم آنلاین سفارش و پرداخت سازمانی فعال نیست؛ درخواست‌تان را بفرستید تا دربارهٔ پلن، ظرفیت و دورهٔ پرداخت مناسب تیم شما تصمیم بگیریم.</p>'
        .'<div class="lp-hero__actions"><a class="lp__btn lp__btn--primary" href="'.h(url('contact')).'">درخواست پلن سازمانی</a><a class="lp__btn lp__btn--ghost" href="'.h(url('business')).'#plans">مشاهدهٔ مقایسهٔ کلی پلن‌ها</a></div></div>'
        .'<ol class="bz-final__steps">'.$finalMarkup.'</ol>'
        .'</div></div></section>';

    echo '</main>';
}
