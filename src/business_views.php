<?php
declare(strict_types=1);

// Business landing page (/business) — Task 02.
//
// One page for the B2B audience, built on the landing visual language
// (`main.lp.biz`). Every interactive block is a plain ARIA tablist: the
// differences between this page and the static landing are all local to
// public/assets/business.css and public/assets/business.js. The first panel of
// every selector is rendered open, so the page still reads without JavaScript.
//
// Data honesty: the B2B backend exposes services and APIs only (no
// organisation-facing dashboard UI yet), so every product picture here is a
// faithful preview of the real UI and every figure is marked «نمونهٔ نمایش».
// Nothing in this file computes product data.

require_once __DIR__.'/icons.php';

/* --------------------------------------------------------------------------
   Selector helpers — one button + one panel, wired by id.
   -------------------------------------------------------------------------- */

function biz_tab(string $id,string $label,bool $selected=false,string $hint=''): string {
    $hintMarkup=$hint!=='' ? '<span class="bz-tab__hint">'.h($hint).'</span>' : '';
    return '<button type="button" class="bz-tab" id="'.h($id).'-tab" role="tab" aria-selected="'.($selected ? 'true' : 'false').'" aria-controls="'.h($id).'-panel" tabindex="'.($selected ? '0' : '-1').'" data-biz-tab>'
        .'<span class="bz-tab__label">'.h($label).'</span>'.$hintMarkup.'</button>';
}

function biz_panel(string $id,string $inner,string $class='',bool $selected=false): string {
    return '<div class="bz-panel'.($class!=='' ? ' '.h($class) : '').'" id="'.h($id).'-panel" role="tabpanel" aria-labelledby="'.h($id).'-tab" tabindex="0"'.($selected ? '' : ' hidden').'>'.$inner.'</div>';
}

/* A small consequence path (problem visualisation, plan rows). Rendered as an
   ordered list so a screen reader reads the steps in order; the arrows are
   drawn in CSS. */
function biz_chain(array $steps): string {
    $html='<ol class="bz-chain">';
    foreach ($steps as $step) $html.='<li>'.h($step).'</li>';
    return $html.'</ol>';
}

/* --------------------------------------------------------------------------
   Page
   -------------------------------------------------------------------------- */

function page_business(): void {
    echo '<main class="lp biz">';

    // 01 — Hero: split layout. Copy on the right, a real product composition
    // (learning path + session exam rule) on the left.
    $sessions=[
        ['done','جلسهٔ ۱ · مفاهیم پایه','قبولی در آزمون پایان جلسه',''],
        ['done','جلسهٔ ۲ · ساختار داده','قبولی در آزمون پایان جلسه',''],
        ['current','جلسهٔ ۳ · تمرین‌های مرحله‌ای','۲ از ۴ تمرین انجام شده','50'],
        ['locked','جلسهٔ ۴ · آزمون پایان جلسه','پس از قبولی جلسهٔ ۳ باز می‌شود',''],
    ];
    $sessionMarkup='';
    foreach ($sessions as [$state,$title,$note,$progress]) {
        $mark=$state==='done' ? panel_icon('check',16) : ($state==='locked' ? panel_icon('lock',16) : panel_icon('play',16));
        $bar=$progress!=='' ? '<span class="bz-session__bar" aria-hidden="true"><span style="width:'.$progress.'%"></span></span>' : '';
        $sessionMarkup.='<li class="bz-session is-'.$state.'"><span class="bz-session__mark" aria-hidden="true">'.$mark.'</span><span class="bz-session__body"><strong>'.h($title).'</strong><span>'.h($note).'</span>'.$bar.'</span></li>';
    }
    echo '<section class="lp-hero bz-hero" aria-labelledby="bz-hero-title"><div class="lp__container"><div class="bz-hero__grid">'
        .'<div class="lp-hero__copy"><h1 class="lp-hero__title" id="bz-hero-title">آموزش کارکنان را از مطالعه به <em>اجرا و ارزیابی عملی</em> برسانید</h1>'
        .'<p class="lp-hero__lede">Noventix به سازمان‌ها کمک می‌کند یادگیری کارکنان را از آموزش صرف به تمرین، اجرا و ارزیابی عملی تبدیل کنند؛ مسیر یادگیری، تمرین‌های مرحله‌ای، اجرای کد در مرورگر و نتیجهٔ ارزیابی، همه در یک فضای کاری.</p>'
        .'<div class="lp-hero__actions"><a class="lp__btn lp__btn--primary" href="'.h(url('contact')).'">شروع مسیر سازمانی</a><a class="lp__btn lp__btn--ghost" href="#journey">مشاهده تجربه محصول</a></div>'
        .'<ul class="lp-hero__proof"><li>مسیر جلسه‌به‌جلسه</li><li>میزکار کد در مرورگر</li><li>آزمون پایان هر جلسه</li></ul></div>'
        .'<div class="lp-hero__visual bz-hero__visual"><div class="bz-frame bz-hero__frame" role="img" aria-label="پیش‌نمایش مسیر یادگیری سازمانی در Noventix: جلسه‌های طی‌شده، جلسهٔ در حال انجام و جلسه‌ای که پس از قبولی در آزمون باز می‌شود. داده‌ها نمونه‌اند.">'
        .'<div class="bz-frame__bar"><span class="bz-frame__dots" aria-hidden="true"><i></i><i></i><i></i></span><span class="bz-frame__title">مسیر یادگیری · تیم محصول</span><span class="bz-frame__tag">نمونهٔ نمایش</span></div>'
        .'<div class="bz-hero__inside"><ol class="bz-sessions">'.$sessionMarkup.'</ol>'
        .'<aside class="bz-hero__side"><p class="bz-hero__side-title">قانون باز شدن جلسه‌ها</p><p>هر جلسه با محتوا و تمرین شروع می‌شود و تا آزمون پایان آن را نگذرانی، جلسهٔ بعد باز نمی‌شود.</p>'
        .'<dl class="bz-hero__facts"><div><dt>اجرای کد</dt><dd>در مرورگر، بدون نصب</dd></div><div><dt>تمرین</dt><dd>مرحله‌ای، پس از هر مفهوم</dd></div><div><dt>ارزیابی</dt><dd>آزمون پایان هر جلسه</dd></div></dl></aside></div></div></div>'
        .'</div></div></section>';

    // 02 — The problem: asymmetric grid. Four problems as tabs on the right;
    // the selected one opens a detail panel with its own consequence path.
    $problems=[
        ['id-p1','آموزش بدون تمرین واقعی','دوره دیده می‌شود و مفاهیم فهمیده می‌شوند، اما بدون تمرین روی مسئلهٔ واقعی، آن‌ها در لحظهٔ اجرا به کار نمی‌آیند.',['مفهوم در ذهن می‌ماند','تمرینی روی مسئلهٔ واقعی انجام نشده است','اجرا در کار واقعی با خطا روبه‌رو می‌شود']],
        ['id-p2','فاصله میان یادگیری و اجرای عملی','یادگیری با پایان درس تمام می‌شود و اجرا در پروژهٔ واقعی شروع می‌شود؛ میان این دو پل مشخصی وجود ندارد.',['مفهوم یاد گرفته شد','مسیر تمرین گام‌به‌گام ادامه پیدا نکرد','توانایی در عمل قابل اثبات نیست']],
        ['id-p3','نبود دید شفاف مدیر','مدیر می‌داند آموزش برگزار شده، اما نمی‌بیند هر کارمند کجای مسیر است و چه چیزی را واقعاً اجرا کرده است.',['حضور در آموزش دیده می‌شود، نه پیشرفت','نتیجهٔ تمرین و ارزیابی پراکنده می‌ماند','تصمیم آموزشی بدون داده گرفته می‌شود']],
        ['id-p4','پراکندگی فرایند آموزش و ارزیابی','محتوا، تمرین، اجرای کد و ارزیابی در فضاهای جدا انجام می‌شوند و پیگیری هر کدام کار جداگانه‌ای است.',['محتوا در یک فضا','تمرین و اجرای کد در فضای دیگر','ارزیابی و پیگیری در جای سوم']],
    ];
    echo '<section class="lp__section lp__section--tinted bz-problem" id="problem" aria-labelledby="bz-problem-title"><div class="lp__container"><div class="bz-problem__grid" data-biz-tabs>'
        .'<div class="bz-problem__copy"><h2 class="lp__title" id="bz-problem-title">آموزش انجام می‌شود، اما <em>توانایی اجرا</em> شکل نمی‌گیرد</h2>'
        .'<p class="lp__lede">شکاف اصلی سازمان‌ها در محتوای آموزشی نیست؛ در فاصلهٔ میان یادگیری و اجراست. یکی از مسئله‌ها را انتخاب کنید تا ببینید چه چیزی از دست می‌رود.</p>'
        .'<div class="bz-problem__tabs" role="tablist" aria-label="مسئله‌های اصلی آموزش سازمانی" aria-orientation="vertical">';
    foreach ($problems as $i => [$id,$label]) echo biz_tab($id,$label,$i===0);
    echo '</div></div><div class="bz-problem__stage">';
    foreach ($problems as $i => [$id,$label,$body,$steps]) {
        $inner='<h3 class="bz-problem-panel__title">'.h($label).'</h3><p class="bz-problem-panel__body">'.h($body).'</p>'
            .'<p class="bz-problem-panel__caption">مسیر شکل‌گیری این مسئله</p>'.biz_chain($steps);
        echo biz_panel($id,$inner,'bz-problem-panel',$i===0);
    }
    echo '</div></div></div></section>';

    // Small labelled preview frame used by the journey steps. The tag keeps
    // every illustrative block distinct from real product data.
    $preview=static function(string $title,string $inner): string {
        return '<div class="bz-preview"><div class="bz-preview__bar"><span class="bz-preview__title">'.h($title).'</span><span class="bz-preview__tag">نمونهٔ نمایش</span></div><div class="bz-preview__body">'.$inner.'</div></div>';
    };

    // 03 — Interactive journey: the winding step path sits on the left and the
    // selected step opens the large panel on the right. On mobile the path
    // becomes a compact vertical timeline above the panel (see business.css).
    $journey=[
        ['bz-j1','تعیین مسیر یادگیری','هدف و ترتیب جلسه‌ها','مسیر از هدف شروع می‌شود: چه مهارتی قرار است ساخته شود و کارمند از کدام جلسه آغاز کند. جلسه‌ها به ترتیب و پشت سر هم باز می‌شوند تا مسیر شفاف و قابل پیگیری بماند.',
            '<p class="bz-preview__strong">مسیر مهارتی پایتون</p><ul class="bz-preview__rules"><li>جلسه‌ها به ترتیب باز می‌شوند؛ جلسهٔ بعد پس از قبولی در آزمون جلسهٔ قبل.</li><li>هر جلسه شامل درس، تمرین‌های مرحله‌ای و آزمون پایان جلسه است.</li></ul>'],
        ['bz-j2','یادگیری مفاهیم','درس‌های کوتاه و روشن','هر جلسه با توضیح مفاهیم به زبان ساده و مثال‌های قابل فهم شروع می‌شود؛ کوتاه و روشن، تا کارمند بداند قرار است چه چیزی را تمرین کند.',
            '<div class="bz-skel" aria-hidden="true"><span></span><span></span><span></span></div><p class="bz-preview__note">'.panel_icon('book',16).' متن درس و مثال‌های جلسه</p><p class="bz-preview__locked">'.panel_icon('lock',16).' آزمون پایان جلسه پس از مطالعهٔ درس باز می‌شود</p>'],
        ['bz-j3','تمرین‌های مرحله‌ای','تمرین پس از هر مفهوم','بعد از هر مفهوم، تمرین کوتاهی می‌آید تا فهم به توانایی تبدیل شود؛ کارمند تا تمرین را انجام نداده، سراغ بخش بعدی نمی‌رود.',
            '<ol class="bz-checks"><li class="is-done"><span class="bz-checks__mark" aria-hidden="true">'.panel_icon('check',15).'</span><span>تمرین ۱ · انجام شد</span></li><li class="is-current"><span class="bz-checks__mark" aria-hidden="true">'.panel_icon('play',15).'</span><span>تمرین ۲ · در حال انجام</span></li><li class="is-locked"><span class="bz-checks__mark" aria-hidden="true">'.panel_icon('lock',15).'</span><span>تمرین ۳ · پس از تمرین ۲</span></li></ol>'],
        ['bz-j4','اجرای عملی کد','نوشتن و اجرا در مرورگر','کد در میزکار مرورگر نوشته و اجرا می‌شود؛ بدون نصب و راه‌اندازی محیط روی رایانه. خروجی همان لحظه دیده می‌شود.',
            '<div class="bz-code" dir="ltr"><div class="bz-code__bar"><span>exercise.py</span><span>PYTHON</span></div><pre class="bz-code__body" tabindex="0"><code><span class="bz-code__line">grades = [12, 20, 20]</span><span class="bz-code__line">average = sum(grades) / len(grades)</span><span class="bz-code__line">print(f"Average: {average:.1f}")</span></code></pre><div class="bz-code__out"><span class="bz-code__dot" aria-hidden="true"></span><span>Average: 17.3</span><span class="bz-code__tag">Python 3</span></div></div>'],
        ['bz-j5','ارزیابی و مشاهده پیشرفت','آزمون پایان جلسه','هر جلسه با آزمون پایان جمع می‌شود. نتیجه مشخص می‌کند جلسهٔ بعد باز شود یا تمرین دوباره انجام شود و پیشرفت هر نفر در مسیر ثبت می‌ماند.',
            '<p class="bz-preview__strong">آزمون پایان جلسه</p><p class="bz-preview__verdict">'.panel_icon('check',16).' قبولی — جلسهٔ بعد باز شد</p><div class="bz-meta-row"><span>پیشرفت مسیر</span><span>۳ از ۵ جلسه</span></div><span class="bz-progress" aria-hidden="true"><span style="width:60%"></span></span>'],
    ];
    $journeyTabs='';
    $journeyPanels='';
    foreach ($journey as $i => [$id,$short,$hint,$body,$previewInner]) {
        $journeyTabs.='<li class="bz-path__item">'.biz_tab($id,fa($i+1).'. '.$short,$i===0,$hint).'</li>';
        $inner='<p class="bz-journey-panel__step">گام '.fa($i+1).' از '.fa(count($journey)).'</p><h3 class="bz-journey-panel__title">'.h($short).'</h3><p class="bz-journey-panel__body">'.h($body).'</p>'.$preview('نمای این مرحله',$previewInner);
        $journeyPanels.=biz_panel($id,$inner,'bz-journey-panel',$i===0);
    }
    echo '<section class="lp__section bz-journey" id="journey" aria-labelledby="bz-journey-title"><div class="lp__container"><div class="lp__head"><h2 class="lp__title" id="bz-journey-title">مسیر یادگیری کارکنان، <em>از هدف تا ارزیابی</em></h2><p class="lp__lede">در Noventix یادگیری یک مسیر پیوسته است: هر مرحله روی مرحلهٔ قبل ساخته می‌شود و تا انجام نشود، مرحلهٔ بعد شروع نمی‌شود. یکی از مراحل را انتخاب کنید.</p></div>'
        .'<div class="bz-journey__grid" data-biz-tabs><div class="bz-journey__panel-col">'.$journeyPanels.'</div>'
        .'<div class="bz-journey__path-col"><ol class="bz-path" role="tablist" aria-label="مراحل تجربهٔ یادگیری" aria-orientation="vertical">'.$journeyTabs.'</ol><p class="bz-journey__note">مسیر همیشه از گام اول شروع می‌شود؛ هر گام فقط پس از تکمیل گام قبل باز می‌شود.</p></div></div></div></section>';

    // 04 — Perspective switcher: the same product seen from the manager's desk
    // and from the employee's seat. The switch swaps both the preview and the
    // capability list, not just a highlight.
    $persp=[
        ['bz-manager','نمای مدیر','سازمان، اعضا، نقش‌ها',
            '<div class="bz-table"><div class="bz-table__head"><span>عضو</span><span>نقش</span><span>وضعیت</span></div>'
            .'<div class="bz-table__row"><span class="bz-table__who"><span class="bz-avatar" aria-hidden="true">م</span>حساب مدیر</span><span>مالک سازمان</span><span class="bz-state is-on">فعال</span></div>'
            .'<div class="bz-table__row"><span class="bz-table__who"><span class="bz-avatar" aria-hidden="true">آ</span>حساب مدیر یادگیری</span><span>مدیر یادگیری</span><span class="bz-state is-on">فعال</span></div>'
            .'<div class="bz-table__row"><span class="bz-table__who"><span class="bz-avatar" aria-hidden="true">ک</span>حساب کارمند</span><span>کارمند</span><span class="bz-state is-wait">دعوت‌شده</span></div></div>',
            [['مدیریت سازمان و اعضا','سازمان با نام و اطلاعات تماس ثبت می‌شود و اعضا با وضعیت و نقش مشخص مدیریت می‌شوند.'],['دعوت کارکنان','کارمند با پیامک یا شناسهٔ حساب دعوت می‌شود و پس از پذیرش، عضو فعال سازمان می‌شود.'],['نقش‌ها و دسترسی‌ها','نقش‌های سیستمی مالک، مدیر، مدیر یادگیری و کارمند، هر یک با مجموعهٔ مشخصی از دسترسی‌ها.'],['تیم‌ها','اعضا در تیم‌ها سازمان‌دهی می‌شوند و برای هر تیم مدیر تعیین می‌شود.'],['رویدادها و مصرف','رویدادهای سازمان و مصرف منابع برای نقش‌هایی که این دسترسی را دارند قابل مشاهده است.']]],
        ['bz-employee','نمای کارمند','مسیر، تمرین، ارزیابی',
            '<ol class="bz-sessions"><li class="bz-session is-done"><span class="bz-session__mark" aria-hidden="true">'.panel_icon('check',16).'</span><span class="bz-session__body"><strong>جلسهٔ ۱ · مفاهیم پایه</strong><span>قبولی در آزمون پایان جلسه</span></span></li><li class="bz-session is-current"><span class="bz-session__mark" aria-hidden="true">'.panel_icon('play',16).'</span><span class="bz-session__body"><strong>جلسهٔ ۲ · تمرین‌های مرحله‌ای</strong><span>در حال انجام</span><span class="bz-session__bar" aria-hidden="true"><span style="width:50%"></span></span></span></li><li class="bz-session is-locked"><span class="bz-session__mark" aria-hidden="true">'.panel_icon('lock',16).'</span><span class="bz-session__body"><strong>جلسهٔ ۳ · آزمون پایان جلسه</strong><span>پس از قبولی جلسهٔ ۲ باز می‌شود</span></span></li></ol>',
            [['مشاهدهٔ مسیر یادگیری','جلسه‌های مسیر به ترتیب باز می‌شوند و وضعیت هر جلسه مشخص است.'],['انجام درس و تمرین','مفاهیم را می‌خواند و بلافاصله با تمرین مرحله‌ای تثبیت می‌کند.'],['اجرای کد در میزکار','کد را در مرورگر می‌نویسد و اجرا می‌کند؛ بدون نصب روی رایانهٔ سازمان.'],['نتیجهٔ ارزیابی و پیشرفت','نتیجهٔ آزمون پایان جلسه و پیشرفت خودش را در طول مسیر می‌بیند.']]],
    ];
    $perspTabs='';
    foreach ($persp as $i => [$id,$label,$hint]) $perspTabs.=biz_tab($id,$label,$i===0,$hint);
    echo '<section class="lp__section lp__section--tinted bz-persp" id="perspective" aria-labelledby="bz-persp-title"><div class="lp__container" data-biz-tabs>'
        .'<div class="bz-persp__head"><div class="lp__head"><h2 class="lp__title" id="bz-persp-title">یک محصول، <em>دو تجربهٔ متفاوت</em></h2><p class="lp__lede">مدیر سازمان و کارمند، هر کدام نمای خودشان را دارند. نقش را عوض کنید تا محیط و امکانات مربوط به آن را ببینید.</p></div>'
        .'<div class="bz-seg" role="tablist" aria-label="انتخاب نقش">'.$perspTabs.'</div></div><div class="bz-persp__stage">';
    foreach ($persp as $i => [$id,$label,$hint,$previewInner,$items]) {
        $list='';
        foreach ($items as [$title,$text]) $list.='<li><strong>'.h($title).'</strong><span>'.h($text).'</span></li>';
        $inner='<div class="bz-persp__view"><div class="bz-persp__preview"><div class="bz-preview"><div class="bz-preview__bar"><span class="bz-preview__title">'.h($label).' · Noventix</span><span class="bz-preview__tag">نمونهٔ نمایش</span></div><div class="bz-preview__body">'.$previewInner.'</div></div></div>'
            .'<div class="bz-persp__info"><h3 class="bz-persp__role">'.h($label).'</h3><p class="bz-persp__hint">'.h($hint).'</p><ul class="bz-persp__list">'.$list.'</ul></div></div>';
        echo biz_panel($id,$inner,'bz-persp__panel',$i===0);
    }
    echo '</div></div></section>';

    // 05 — Learning preview: one lesson interface whose four regions (lesson,
    // practice, run, evaluation) are switchable. It is a static mock and says
    // so twice — on the frame and under it.
    $learning=[
        ['bz-l1','درس','<div class="bz-lesson__split"><div><p class="bz-lesson__kicker">متن درس</p><h3 class="bz-lesson__h">مفاهیم اصلی جلسه</h3><div class="bz-skel bz-skel--lg" aria-hidden="true"><span></span><span></span><span></span><span></span></div></div>'
            .'<aside class="bz-lesson__side"><p class="bz-side-title">بعد از مطالعهٔ درس</p><ul class="bz-side-list"><li>تمرین‌های مرحله‌ای جلسه</li><li>آزمون پایان جلسه</li></ul></aside></div>'],
        ['bz-l2','تمرین','<div class="bz-lesson__split"><div><p class="bz-lesson__kicker">صورت تمرین</p><h3 class="bz-lesson__h">محاسبهٔ میانگین نمره‌ها</h3><p class="bz-lesson__body">لیستی از نمره‌ها داده شده است؛ تابعی بنویس که میانگین آن‌ها را برگرداند.</p>'
            .'<ol class="bz-checks"><li class="is-done"><span class="bz-checks__mark" aria-hidden="true">'.panel_icon('check',15).'</span><span>ورودی را به‌صورت لیست بگیرد</span></li><li class="is-current"><span class="bz-checks__mark" aria-hidden="true">'.panel_icon('play',15).'</span><span>میانگین را بر تعداد نمره‌ها تقسیم کند</span></li><li class="is-locked"><span class="bz-checks__mark" aria-hidden="true">'.panel_icon('target',15).'</span><span>خروجی را با یک رقم اعشار چاپ کند</span></li></ol></div>'
            .'<aside class="bz-lesson__side"><p class="bz-side-title">راهنما</p><p class="bz-side-text">تعداد اعضای لیست با <span dir="ltr" class="bz-inline-code">len()</span> به دست می‌آید.</p></aside></div>'],
        ['bz-l3','اجرا','<div class="bz-editor"><div class="bz-editor__bar"><span class="bz-editor__file" dir="ltr">exercise.py</span><span class="bz-editor__tag">پیش‌نمایش · غیرفعال</span></div>'
            .'<div class="bz-editor__grid"><pre class="bz-editor__code" dir="ltr" tabindex="0" aria-label="کد نمونهٔ تمرین"><code><span class="bz-code__line"><span class="tk-kw">def</span> <span class="tk-fn">average</span>(scores):</span><span class="bz-code__line">    <span class="tk-kw">return</span> <span class="tk-fn">sum</span>(scores) / <span class="tk-fn">len</span>(scores)</span><span class="bz-code__line"></span><span class="bz-code__line">scores = [<span class="tk-num">12</span>, <span class="tk-num">20</span>, <span class="tk-num">20</span>]</span><span class="bz-code__line"><span class="tk-fn">print</span>(<span class="tk-str">f"Average: {average(scores):.1f}"</span>)</span></code></pre>'
            .'<div class="bz-editor__out"><span class="bz-editor__out-tag">خروجی اجرا</span><pre dir="ltr">Average: 17.3</pre></div></div></div>'],
        ['bz-l4','ارزیابی','<div class="bz-eval"><p class="bz-lesson__kicker">آزمون پایان جلسه</p><p class="bz-eval__verdict">'.panel_icon('check',18).' قبولی</p><p class="bz-lesson__body">نتیجهٔ آزمون تعیین می‌کند جلسهٔ بعد باز شود یا تمرین دوباره انجام شود.</p>'
            .'<dl class="bz-eval__facts"><div><dt>جلسهٔ بعد</dt><dd>باز شد</dd></div><div><dt>پیشرفت مسیر</dt><dd>۳ از ۵ جلسه</dd></div></dl><span class="bz-progress" aria-hidden="true"><span style="width:60%"></span></span></div>'],
    ];
    $learnTabs='';
    $learnPanels='';
    foreach ($learning as $i => [$id,$label,$inner]) {
        $learnTabs.=biz_tab($id,$label,$i===0);
        $learnPanels.=biz_panel($id,$inner,'bz-lesson__panel',$i===0);
    }
    echo '<section class="lp__section bz-learning" id="learning" aria-labelledby="bz-learning-title"><div class="lp__container"><div class="lp__head lp__head--center"><h2 class="lp__title" id="bz-learning-title">تجربهٔ یادگیری عملی، <em>در یک محیط</em></h2><p class="lp__lede">درس، تمرین، اجرای کد و ارزیابی در یک جریان کنار هم قرار می‌گیرند؛ کارمند از خواندن به انجام دادن می‌رسد.</p></div>'
        .'<div class="bz-lesson" data-biz-tabs><div class="bz-lesson__bar"><span class="bz-lesson__title">جلسهٔ نمونه · محیط یادگیری</span><span class="bz-lesson__tag">پیش‌نمایش غیرفعال</span></div>'
        .'<div class="bz-lesson__tabs" role="tablist" aria-label="بخش‌های تجربهٔ یادگیری">'.$learnTabs.'</div>'
        .'<div class="bz-lesson__stage">'.$learnPanels.'</div></div>'
        .'<div class="bz-lesson__foot"><p>این نما برای معرفی تجربهٔ محصول است و ورودی نمی‌گیرد؛ محیط واقعی پس از ورود به حساب در دسترس است.</p><a class="lp__btn lp__btn--ghost lp__btn--sm" href="'.h(url('courses')).'">دیدن دوره‌ها</a></div>'
        .'</div></section>';

    // 06 — Cloud workspace showcase: a dark band with the workspace preview on
    // the left and four selectable regions on the right. Each region's ring is
    // drawn over the preview and switched with the matching tab.
    $wsRegions=[
        ['bz-w1','نوار پروژه','نام پروژهٔ فعال و وضعیت ذخیره در بالای میزکار دیده می‌شود؛ ذخیره، اجرا و توقف از همان میزکار انجام می‌شود.','bar'],
        ['bz-w2','فایل‌ها و پوشه‌ها','فایل‌ها و پوشه‌های پروژه در نوار کناری مرور و مدیریت می‌شوند؛ فایل تازه بساز، فایل بارگذاری کن یا نام فایل را جست‌وجو کن.','side'],
        ['bz-w3','ویرایشگر کد','ویرایشگر پایتون با شمارهٔ خط، برجسته‌سازی نحو و تب‌های فایل؛ کد همان‌جا نوشته و ذخیره می‌شود.','code'],
        ['bz-w4','اجرا و خروجی','دکمهٔ اجرا فایل را اجرا می‌کند و خروجی در پنل پایین نشان داده می‌شود؛ خطاها هم در همان پنل مشخص می‌شوند.','dock'],
    ];
    $wsTabs='';
    $wsPanels='';
    foreach ($wsRegions as $i => [$id,$label,$body]) {
        $wsTabs.=biz_tab($id,$label,$i===0);
        $wsPanels.=biz_panel($id,'<p>'.h($body).'</p>','bz-wssec__panel',$i===0);
    }
    $wsRail='';
    foreach (['files'=>'فایل‌ها','search'=>'جست‌وجو','version'=>'تاریخچه','alert'=>'مشکلات','measures'=>'منابع','terminal'=>'ترمینال','database'=>'دیتاست'] as $icon=>$label) {
        $wsRail.='<span class="bz-ws__tool" title="'.h($label).'">'.panel_icon($icon,18).'</span>';
    }
    $wsTree='<span class="bz-ws__tree-head">'.panel_icon('files',14).' فایل‌های پروژه</span>'
        .'<span class="bz-ws__tree is-open">'.panel_icon('folder',14).' <b>project</b></span>'
        .'<span class="bz-ws__tree is-file is-active">'.panel_icon('file',14).' main.py</span>'
        .'<span class="bz-ws__tree is-file">'.panel_icon('file',14).' utils.py</span>'
        .'<span class="bz-ws__tree is-file">'.panel_icon('file',14).' data.csv</span>';
    $wsRings='';
    foreach (['bar','side','code','dock'] as $i => $region) $wsRings.='<span class="bz-ws__ring bz-ws__ring--'.$region.($i===0 ? ' is-on' : '').'" data-biz-region="'.$region.'" aria-hidden="true"></span>';
    echo '<section class="lp__section lp__section--dark bz-wssec" id="workspace" aria-labelledby="bz-wssec-title"><div class="lp__container"><div class="bz-wssec__grid" data-biz-tabs>'
        .'<div class="bz-wssec__copy"><h2 class="lp__title" id="bz-wssec-title">میزکار کد ابری، <em>بدون نصب روی رایانه‌ها</em></h2><p class="lp__lede">کارمند همان‌جا که درس می‌خواند، کد می‌نویسد و اجرا می‌کند. یکی از بخش‌های میزکار را انتخاب کنید تا کار آن را ببینید.</p>'
        .'<div class="bz-wssec__tabs" role="tablist" aria-label="بخش‌های میزکار کد" aria-orientation="vertical">'.$wsTabs.'</div><div class="bz-wssec__panels">'.$wsPanels.'</div></div>'
        .'<div class="bz-ws-wrap"><div class="bz-frame bz-ws" role="img" aria-label="پیش‌نمایش میزکار کد Noventix Studio: نوار پروژه، فایل‌ها، ویرایشگر کد و پنل خروجی اجرا. دادهٔ نمایشی است.">'
        .'<div class="bz-ws__bar" aria-hidden="true"><span class="bz-ws__brand"><b lang="en" dir="ltr">NOVENTIX</b> <span lang="en" dir="ltr">Studio</span></span><span class="bz-ws__project"><small>پروژهٔ فعال</small>تمرین_میانگین</span><span class="bz-frame__tag">نمونهٔ نمایش</span></div>'
        .'<div class="bz-ws__ide" aria-hidden="true"><div class="bz-ws__rail">'.$wsRail.'</div><div class="bz-ws__side">'.$wsTree.'</div>'
        .'<div class="bz-ws__main"><div class="bz-ws__tabbar"><span class="is-active">main.py</span><span>utils.py</span></div>'
        .'<div class="bz-ws__toolbar"><span class="bz-ws__btn is-primary">'.panel_icon('save',14).' ذخیره</span><span class="bz-ws__btn">'.panel_icon('play',14).' اجرا</span><span class="bz-ws__btn">'.panel_icon('stop',14).' توقف</span></div>'
        .'<pre class="bz-ws__code" dir="ltr"><span><i>1</i>scores = [12, 20, 20]</span><span><i>2</i>average = sum(scores) / len(scores)</span><span><i>3</i>print(f"Average: {average:.1f}")</span></pre></div></div>'
        .'<div class="bz-ws__dock" aria-hidden="true"><div class="bz-ws__dockbar"><span class="is-active">خروجی</span><span>ترمینال</span><span>مشکلات</span></div><div class="bz-ws__dockbody" dir="ltr"><span>Average: 17.3</span><span>Python 3</span></div></div>'
        .$wsRings.'</div></div></div></div></section>';

    // 07 — Management visibility: a dashboard preview. The figures below are
    // fixed demo values, labelled twice (frame tag + notice strip) so nobody
    // mistakes them for live organisation data. No user row is read here.
    $dashWeeks=[['هفتهٔ ۱',4],['هفتهٔ ۲',7],['هفتهٔ ۳',6],['هفتهٔ ۴',11],['هفتهٔ ۵',9]];
    $dashMax=max(array_column($dashWeeks,1));
    $dashBars='';
    foreach ($dashWeeks as [$week,$value]) {
        $dashBars.='<li><span class="bz-dash__bar-wrap" aria-hidden="true"><span class="bz-dash__bar" style="height:'.round($value/$dashMax*100).'%"></span></span><span class="bz-dash__bar-label">'.h($week).'</span><span class="bz-dash__bar-value">'.fa($value).'</span></li>';
    }
    $dashTeams=[['تیم محصول',62,'۵ از ۸ نفر'],['تیم داده',50,'۳ از ۶ نفر'],['تیم زیرساخت',40,'۲ از ۵ نفر']];
    $dashTeamMarkup='';
    foreach ($dashTeams as [$team,$percent,$count]) {
        $dashTeamMarkup.='<li><div class="bz-dash__team-head"><span>'.h($team).'</span><span>'.h($count).'</span></div><span class="bz-progress" aria-hidden="true"><span style="width:'.$percent.'%"></span></span></li>';
    }
    $dashRows=[
        ['سارا احمدی','تیم محصول','جلسهٔ ۳ · تمرین',60,'در حال انجام'],
        ['امیر رضایی','تیم داده','جلسهٔ ۲ · درس',45,'در حال انجام'],
        ['نگار موسوی','تیم محصول','جلسهٔ ۱ · آزمون پایان',100,'قبول'],
        ['حسین کریمی','تیم زیرساخت','جلسهٔ ۴ · تمرین',30,'در حال انجام'],
    ];
    $dashTable='';
    foreach ($dashRows as [$name,$team,$where,$percent,$state]) {
        $dashTable.='<tr><td>'.h($name).'</td><td>'.h($team).'</td><td>'.h($where).'</td><td><span class="bz-dash__cell-progress"><span class="bz-progress" aria-hidden="true"><span style="width:'.$percent.'%"></span></span><span>'.fa($percent).'٪</span></span></td><td><span class="bz-state '.($state==='قبول' ? 'is-on' : 'is-wait').'">'.h($state).'</span></td></tr>';
    }
    echo '<section class="lp__section bz-dashsec" id="progress" aria-labelledby="bz-dashsec-title"><div class="lp__container">'
        .'<div class="lp__head"><h2 class="lp__title" id="bz-dashsec-title">مدیر می‌بیند هر کارمند <em>کجای مسیر</em> است</h2>'
        .'<p class="lp__lede">جای حدس و گزارش‌های پراکنده، یک نمای واحد از پیشرفت کارکنان، تمرین‌ها و نتیجهٔ ارزیابی‌ها می‌ماند. داشبورد زیر ساختار این گزارش را نشان می‌دهد.</p></div>'
        .'<div class="bz-frame bz-dash">'
        .'<div class="bz-dash__bar"><span class="bz-frame__dots" aria-hidden="true"><i></i><i></i><i></i></span><span class="bz-frame__title">پیشرفت سازمان · Noventix</span><span class="bz-frame__tag">دادهٔ نمونه · Demo</span></div>'
        .'<p class="bz-dash__notice"><span class="bz-dash__notice-mark" aria-hidden="true">'.panel_icon('alert',15).'</span>داده‌های این داشبورد نمونه‌اند و تنها برای نمایش ساختار گزارش ساخته شده‌اند؛ اعداد واقعی سازمان شما پس از راه‌اندازی در همین نما دیده می‌شود.</p>'
        .'<div class="bz-dash__grid">'
        .'<div class="bz-dash__main">'
        .'<div class="bz-dash__panel"><h3 class="bz-dash__panel-title">تمرین‌های تکمیل‌شده در پنج هفتهٔ اخیر</h3>'
        .'<ol class="bz-dash__bars" aria-label="نمودار میله‌ای نمونه: تمرین‌های تکمیل‌شده در هر هفته">'.$dashBars.'</ol></div>'
        .'<div class="bz-dash__panel"><h3 class="bz-dash__panel-title">فعالیت کارکنان</h3>'
        .'<div class="bz-dash__table-wrap"><table class="bz-dash__table"><thead><tr><th scope="col">کارمند</th><th scope="col">تیم</th><th scope="col">مرحلهٔ فعلی</th><th scope="col">پیشرفت جلسه</th><th scope="col">وضعیت</th></tr></thead><tbody>'.$dashTable.'</tbody></table></div></div>'
        .'</div>'
        .'<aside class="bz-dash__side">'
        .'<dl class="bz-dash__kpis"><div><dt>کارکنان فعال</dt><dd>۱۲</dd></div><div><dt>در حال یادگیری</dt><dd>۷</dd></div><div><dt>تمرین‌های تکمیل‌شده</dt><dd>۳۴</dd></div><div><dt>آزمون‌های قبول‌شده</dt><dd>۱۹</dd></div></dl>'
        .'<div class="bz-dash__panel"><h3 class="bz-dash__panel-title">پیشرفت تیم‌ها</h3><ul class="bz-dash__teams">'.$dashTeamMarkup.'</ul></div>'
        .'</aside></div></div></div></section>';

    // 08 — Plan overview: a comparison matrix rather than two sales cards.
    // Every figure and capability comes from the real PLANS table through the
    // shared plan helpers; this section prints no price (the full plan page
    // and calculator belong to later tasks).
    $planRows=[];
    $freeLimits=plan_limits('free');
    $proLimits=plan_limits('pro');
    foreach ($freeLimits as $i => [$label,$freeValue]) $planRows[]=[$label,$freeValue,$proLimits[$i][1]];
    $planRows[]=['ترمینال میزکار',plan_level_label('free','terminal'),plan_level_label('pro','terminal')];
    $planRows[]=['تاریخچه و بازیابی نسخه‌ها',plan_level_label('free','project_history'),plan_level_label('pro','project_history')];
    $planRows[]=['دسته‌بندی و سازمان‌دهی پروژه',plan_level_label('free','project_categories'),plan_level_label('pro','project_categories')];
    $planRows[]=['اجرای هم‌زمان',plan_number((int)PLANS['free']['quotas']['concurrent_runs']).' اجرا',plan_number((int)PLANS['pro']['quotas']['concurrent_runs']).' اجرا'];
    $planMarkup='';
    foreach ($planRows as [$label,$freeValue,$proValue]) {
        $planMarkup.='<tr><th scope="row">'.h($label).'</th><td>'.h($freeValue).'</td><td class="bz-plans__pro">'.h($proValue).'</td></tr>';
    }
    $planHead='';
    foreach (['free','pro'] as $key) {
        $isPro=$key==='pro';
        $planHead.='<th scope="col" class="bz-plans__head'.($isPro ? ' bz-plans__pro' : '').'"><span class="bz-plans__name">'.h(PLANS[$key]['name']).'</span><span class="bz-plans__tag">'.h(PLANS[$key]['tag']).'</span><span class="bz-plans__summary">'.h(PLANS[$key]['summary']).'</span></th>';
    }
    echo '<section class="lp__section lp__section--tinted bz-plans" id="plans" aria-labelledby="bz-plans-title"><div class="lp__container">'
        .'<div class="lp__head lp__head--center"><h2 class="lp__title" id="bz-plans-title">دو پلن روشن؛ <em>یکی برای شروع، یکی برای کار جدی</em></h2>'
        .'<p class="lp__lede">هر دو پلن روی یک محصول کار می‌کنند؛ تفاوت در سقف منابع و امکانات میزکار است. جدول زیر نمای کلی تفاوت‌هاست و قیمت و جزئیات کامل را در صفحهٔ دوره‌ها ببینید.</p></div>'
        .'<div class="bz-plans__shell"><div class="bz-plans__scroll" role="region" tabindex="0" aria-label="جدول مقایسهٔ کلی پلن رایگان و پرو">'
        .'<table class="bz-plans__table"><caption class="sr-only">مقایسهٔ کلی امکانات پلن رایگان و پرو</caption>'
        .'<thead><tr><th scope="col" class="bz-plans__corner">امکانات</th>'.$planHead.'</tr></thead><tbody>'.$planMarkup.'</tbody></table>'
        .'</div></div>'
        .'<div class="bz-plans__foot"><p>خرید اشتراک فقط امکانات میزکار را فعال می‌کند و دوره‌های پولی جداگانه خریداری می‌شوند.</p>'
        .'<div class="bz-plans__actions"><a class="lp__btn lp__btn--primary lp__btn--sm" href="'.h(url('courses').'#plans').'">دیدن پلن‌ها و قیمت‌ها</a><a class="lp__btn lp__btn--ghost lp__btn--sm" href="'.h(url('contact')).'">گفت‌وگو دربارهٔ پلن سازمانی</a></div></div>'
        .'</div></section>';

    // 09 — FAQ: the questions an organisation actually asks before starting.
    // Answers describe only what the product does today.
    $faqs=[
        ['Noventix Business برای چه سازمان‌هایی مناسب است؟','برای سازمان‌هایی که می‌خواهند مهارت عملی کارکنان‌شان در پایتون و حوزه‌های داده و هوش مصنوعی ساخته شود و مدیر هم تصویر روشنی از پیشرفت هر نفر داشته باشد. تیم‌های فنی، محصول و داده، و سازمان‌هایی که برنامهٔ آموزش داخلی دارند بیشترین بهره را می‌برند.'],
        ['راه‌اندازی سازمان چگونه انجام می‌شود؟','سازمان از طریق تیم Noventix ثبت و آماده می‌شود؛ درخواست خود را از فرم تماس بفرستید تا دربارهٔ ساختار تیم‌ها و مسیر مناسب صحبت کنیم. پس از ثبت سازمان، اعضا با نقش مشخص به آن اضافه می‌شوند.'],
        ['مدیر چگونه کارکنان را مدیریت می‌کند؟','مدیر سازمان اعضا را با نقش‌های مالک، مدیر، مدیر یادگیری و کارمند مدیریت می‌کند، آن‌ها را در تیم‌ها سازمان‌دهی می‌کند، دعوت‌ها را می‌فرستد و وضعیت اعضا و رویدادهای سازمان را برای نقش‌هایی که دسترسی دارند می‌بیند.'],
        ['کارکنان چگونه آموزش می‌بینند؟','هر کارمند یک مسیر جلسه‌به‌جلسه دارد: مفاهیم را می‌خواند، تمرین‌های مرحله‌ای را انجام می‌دهد، کد را در مرورگر اجرا می‌کند و با آزمون پایان جلسه ارزیابی می‌شود. جلسهٔ بعد پس از قبولی در آزمون جلسهٔ قبل باز می‌شود.'],
        ['محیط اجرای کد چگونه در اختیار کارکنان قرار می‌گیرد؟','کد در میزکار ابری Noventix و مستقیم در مرورگر نوشته و اجرا می‌شود؛ کارمند و مدیر لازم نیست روی رایانه‌ها چیزی نصب کنند. فایل‌ها در حساب ذخیره می‌شوند و سقف منابع اجرا به پلن سازمان بستگی دارد.'],
        ['تفاوت پلن رایگان و پرو چیست؟','پلن رایگان برای شروع و پروژه‌های مقدماتی است؛ پلن پرو تعداد پروژهٔ فعال، حافظه و زمان اجرا را بیشتر می‌کند و ترمینال میزکار، تاریخچهٔ نسخه‌ها و دسته‌بندی پروژه‌ها را هم در دسترس می‌گذارد. مقایسهٔ کلی را در همین صفحه و جزئیات کامل را در صفحهٔ دوره‌ها ببینید.'],
    ];
    $faqMarkup='';
    foreach ($faqs as $i => [$question,$answer]) {
        $panelId='bz-faq-panel-'.$i;
        $faqMarkup.='<details class="lp-faq__item" name="biz-faq"'.($i===0 ? ' open' : '').'>'
            .'<summary aria-controls="'.$panelId.'">'.h($question).'</summary>'
            .'<div class="lp-faq__body" id="'.$panelId.'" role="region"><p>'.h($answer).'</p></div></details>';
    }
    echo '<section class="lp__section bz-faq" id="faq" aria-labelledby="bz-faq-title"><div class="lp__container"><div class="bz-faq__grid">'
        .'<div class="bz-faq__head"><h2 class="lp__title" id="bz-faq-title">پرسش‌هایی که پیش از <em>شروع سازمانی</em> پیش می‌آید</h2>'
        .'<p class="lp__lede">پاسخ کوتاه و روشن به پرسش‌های رایج مدیران. اگر پاسخ سؤالتان این‌جا نبود، از فرم تماس بپرسید.</p>'
        .'<a class="lp__btn lp__btn--ghost lp__btn--sm" href="'.h(url('contact')).'">پرسیدن سؤال دیگر</a></div>'
        .'<div class="lp-faq">'.$faqMarkup.'</div>'
        .'</div></div></section>';
    // FAQPage markup so the same answers can surface as rich results.
    $faqData=['@context'=>'https://schema.org','@type'=>'FAQPage','mainEntity'=>array_map(static fn(array $faq): array=>['@type'=>'Question','name'=>$faq[0],'acceptedAnswer'=>['@type'=>'Answer','text'=>$faq[1]]],$faqs)];
    echo '<script type="application/ld+json">'.json_encode($faqData,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT).'</script>';

    // 10 — Final conversion: the closing band pairs the request with the three
    // steps that actually follow it, so the CTA has a visible path behind it.
    $finalSteps=[
        ['گفت‌وگو دربارهٔ نیاز سازمان','پیام‌تان را از فرم تماس بفرستید تا دربارهٔ تیم‌ها، مسیر یادگیری و پلن مناسب صحبت کنیم.'],
        ['ثبت سازمان و دعوت کارکنان','سازمان ثبت می‌شود و اعضا با نقش و وضعیت مشخص — مالک، مدیر، مدیر یادگیری یا کارمند — اضافه می‌شوند.'],
        ['شروع مسیر یادگیری','کارکنان از جلسهٔ اول شروع می‌کنند و مدیر پیشرفت و نتیجهٔ ارزیابی‌ها را در یک نما می‌بیند.'],
    ];
    $finalMarkup='';
    foreach ($finalSteps as $i => [$title,$text]) {
        $finalMarkup.='<li><span class="bz-final__num" aria-hidden="true">'.fa($i+1).'</span><div><strong>'.h($title).'</strong><p>'.h($text).'</p></div></li>';
    }
    echo '<section class="lp__section lp__section--dark bz-final" id="start" aria-labelledby="bz-final-title"><div class="lp__container"><div class="bz-final__grid">'
        .'<div class="bz-final__copy"><h2 class="lp__title" id="bz-final-title">مسیر سازمانی را از <em>یک گفت‌وگو</em> شروع کنید</h2>'
        .'<p class="lp__lede">راه‌اندازی سازمان Noventix با تیم ما انجام می‌شود. درخواست‌تان را بفرستید تا دربارهٔ مسیر و پلن مناسب تیم شما تصمیم بگیریم.</p>'
        .'<div class="lp-hero__actions"><a class="lp__btn lp__btn--primary" href="'.h(url('contact')).'">شروع مسیر سازمانی</a><a class="lp__btn lp__btn--ghost" href="'.h(url('courses')).'">مشاهدهٔ دوره‌ها</a></div></div>'
        .'<ol class="bz-final__steps">'.$finalMarkup.'</ol>'
        .'</div></div></section>';

    echo '</main>';
}
