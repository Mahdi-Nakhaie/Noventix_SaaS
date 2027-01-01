<?php
declare(strict_types=1);

require_once __DIR__.'/b2b_professional_profiles.php';
require_once __DIR__.'/b2b_tools.php';
require_once __DIR__.'/b2b_automations.php';

/*
 * Task 07-B — the Noventix B2B organization panel shell.
 *
 * Presentation only. Every organization fact printed here is read from the
 * context returned by b2b_context_require(); nothing is trusted from a query
 * string or from the session, and no organization data is fetched again. The
 * shell owns its own document head so it does not pull the student panel's
 * stylesheet or script, and it never calls head_page(), which writes assets
 * for the learner panel.
 *
 * Layout is CSS grid and flex, with one scroll container: the mobile sidebar
 * is the same element moved by a body class, as in the admin console.
 */

function b2b_panel_asset_version(string $file): string {
    $stamp=@filemtime(__DIR__.'/../public/assets/'.$file);
    return $stamp===false ? '1' : (string)$stamp;
}

// The visible state of the organization, read from its lifecycle status.
// suspended and closed still render, read-only; they never offer an edit.
function b2b_panel_status_label(string $status): string {
    return match($status) {
        'pending'=>'در انتظار فعال‌سازی',
        'active'=>'فعال',
        'suspended'=>'معلق',
        'closed'=>'بسته‌شده',
        default=>'نامشخص',
    };
}
function b2b_panel_status_tone(string $status): string {
    return match($status) {
        'active'=>'success',
        'pending'=>'warning',
        default=>'danger',
    };
}

function b2b_panel_flash_html(): string {
    if (empty($_SESSION['flash'])) return '';
    $f=$_SESSION['flash'];
    unset($_SESSION['flash']);
    $kind=(string)($f['kind'] ?? 'success');
    $tone=match($kind) {
        'error'=>'danger',
        'info'=>'info',
        default=>'success',
    };
    return '<div class="b2b-flash"><div class="nv-alert nv-alert--'.h($tone).'" role="status">'
        .'<span>'.h((string)($f['text'] ?? '')).'</span></div></div>';
}

function b2b_panel_head(string $title,array $context): void {
    $organization=$context['organization'];
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: private, no-store');
    echo '<!doctype html><html lang="fa" dir="rtl" class="no-js"><head><meta charset="utf-8">'
        .'<meta name="viewport" content="width=device-width,initial-scale=1">'
        .'<meta name="theme-color" content="#171321">'
        .'<title>'.h($title).' | '.h((string)$organization['name']).' | Noventix</title>'
        .'<meta name="description" content="'.h('پنل سازمانی '.((string)$organization['name'])).' در Noventix">'
        .'<meta name="robots" content="noindex,nofollow">'
        .'<link rel="icon" href="/assets/favicon.webp?v=2" type="image/webp">'
        .'<link rel="stylesheet" href="/assets/typography.css?v='.b2b_panel_asset_version('typography.css').'">'
        .'<link rel="stylesheet" href="/assets/design-system.css?v='.b2b_panel_asset_version('design-system.css').'">'
        .'<link rel="stylesheet" href="/assets/b2b-panel.css?v='.b2b_panel_asset_version('b2b-panel.css').'">'
        .'<script>document.documentElement.classList.remove("no-js");</script>'
        .'</head><body class="b2b">';
    echo '<a class="b2b-skip" href="#b2b-content">پرش به محتوای اصلی</a>';
    echo '<div class="b2b-shell">';
}

function b2b_panel_sidebar(string $organizationPath,array $context): void {
    $organization=$context['organization'];
    $status=(string)($organization['status'] ?? '');
    echo '<aside class="b2b-sidebar" id="b2b-sidebar" aria-label="ناوبری پنل سازمانی">';
    echo '<div class="b2b-sidebar__brand">'
        .'<a class="b2b-brand" href="'.h(url($organizationPath)).'"><img src="/assets/noventix-logo.webp?v=2" alt="" width="34" height="34">'
        .'<span class="b2b-brand__text"><span class="b2b-brand__name" lang="en" dir="ltr">Noventix</span>'
        .'<span class="b2b-brand__tag">پنل سازمانی</span></span></a>'
        .'</div>';
    echo '<div class="b2b-sidebar__org">'
        .'<p class="b2b-sidebar__org-name">'.h((string)$organization['name']).'</p>'
        .'<span class="nv-badge nv-badge--'.h(b2b_panel_status_tone($status)).'"><span class="nv-badge__dot" aria-hidden="true"></span>'.h(b2b_panel_status_label($status)).'</span>'
        .'</div>';
    echo '<nav class="b2b-nav" aria-label="ناوبری سازمان">';
    echo '<p class="b2b-nav__heading">سازمان</p><ul class="b2b-nav__list">';
    echo '<li><a class="b2b-nav__link is-active" href="'.h(url($organizationPath)).'" aria-current="page">'.panel_icon('grid',20).'<span>نمای کلی سازمان</span></a></li>';
    echo '</ul>';
    echo '<p class="b2b-nav__heading">حساب کاربری</p><ul class="b2b-nav__list">';
    echo '<li><a class="b2b-nav__link" href="'.h(url('dashboard')).'">'.panel_icon('user',20).'<span>بازگشت به پنل شخصی</span></a></li>';
    echo '</ul></nav>';
    echo '<div class="b2b-sidebar__foot">';
    form_start('logout','b2b-sidebar__logout');
    echo '<button type="submit" class="b2b-sidebar__logout-btn">'.panel_icon('logout',18).'<span>خروج از حساب</span></button></form>';
    echo '</div>';
    echo '</aside>';
}

function b2b_panel_topbar(string $title,array $context,array $user): void {
    $name=(string)($user['name'] ?? '');
    $roleTitle=(string)($context['role']['title'] ?? ($context['role_key'] ?? ''));
    $initial=$name!=='' ? mb_substr($name,0,1,'UTF-8') : '?';
    echo '<header class="b2b-topbar">';
    echo '<button type="button" class="nv-btn nv-btn--ghost nv-btn--icon b2b-topbar__toggle" data-b2b-drawer-toggle aria-controls="b2b-sidebar" aria-expanded="false" aria-label="باز کردن منو">'.panel_icon('sidebar',22).'</button>';
    echo '<h1 class="b2b-topbar__title">'.h($title).'</h1>';
    echo '<details class="b2b-usermenu" data-b2b-usermenu>';
    echo '<summary class="b2b-usermenu__summary" aria-label="منوی کاربر">'
        .'<span class="b2b-avatar" aria-hidden="true">'.h($initial).'</span>'
        .'<span class="b2b-usermenu__identity"><span class="b2b-usermenu__name">'.h($name).'</span>'
        .'<span class="b2b-usermenu__role">'.h($roleTitle).'</span></span>'
        .panel_icon('chevron-down',16)
        .'</summary>';
    echo '<div class="b2b-usermenu__panel">'
        .'<div class="b2b-usermenu__meta"><p class="b2b-usermenu__meta-name">'.h($name).'</p>'
        .'<p class="b2b-usermenu__meta-role">'.h($roleTitle).'</p></div>'
        .'<a class="b2b-usermenu__item" href="'.h(url('dashboard')).'">'.panel_icon('user',18).'<span>پنل شخصی</span></a>';
    form_start('logout','b2b-usermenu__logout');
    echo '<button type="submit" class="b2b-usermenu__item b2b-usermenu__item--danger">'.panel_icon('logout',18).'<span>خروج از حساب</span></button></form>';
    echo '</div></details>';
    echo '</header>';
    echo '<main class="b2b-content" id="b2b-content" tabindex="-1">';
}

function b2b_panel_foot(): void {
    echo '</main></div></div>';
    echo '<button class="b2b-scrim" type="button" aria-label="بستن منو" data-b2b-drawer-close hidden></button>';
    echo '<script src="/assets/b2b-panel.js?v='.b2b_panel_asset_version('b2b-panel.js').'" defer></script>';
    echo '</body></html>';
}

// Task 07-C — helpers for the organization overview dashboard. Every value is
// read from the validated context or an existing authorized service; nothing
// is invented when the underlying data is absent.
function b2b_dashboard_plan_label(string $planKey): string {
    $plans=defined('PLANS') ? PLANS : [];
    $name=$plans[$planKey]['name'] ?? null;
    return is_string($name) && $name!=='' ? $name : $planKey;
}

function b2b_dashboard_subscription_status_label(string $status): string {
    return match($status) {
        'pending'=>'در انتظار فعال‌سازی',
        'active'=>'فعال',
        'grace'=>'مهلت تمدید',
        'expired'=>'منقضی‌شده',
        'canceled'=>'لغوشده',
        default=>$status,
    };
}

function b2b_dashboard_subscription_status_tone(string $status): string {
    return match($status) {
        'active'=>'success',
        'pending'=>'info',
        'grace'=>'warning',
        'expired','canceled'=>'danger',
        default=>'info',
    };
}

function b2b_dashboard_fact(string $label,string $valueHtml): string {
    return '<div class="b2b-facts__row"><dt>'.h($label).'</dt><dd>'.$valueHtml.'</dd></div>';
}

function b2b_dashboard_remaining_label(int $capacity,int $usage): string {
    if ($usage>$capacity) return 'بیش از ظرفیت ثبت‌شده';
    if ($usage===$capacity) return 'تکمیل‌شده';
    return fa($capacity-$usage).' نفر';
}

// Sections that need a permission are not rendered at all without it, so a
// member never learns member or billing facts from a denied placeholder.
function b2b_dashboard_members_section(array $context): void {
    if (!b2b_authorization_can($context,'members.view')) return;
    $organizationId=(int)$context['organization_id'];
    echo '<section class="b2b-overview" aria-labelledby="b2b-members-title">';
    echo '<div class="b2b-overview__head"><h2 class="b2b-overview__title" id="b2b-members-title">اعضای سازمان</h2></div>';
    $total=b2b_membership_active_count($context);
    $employees=b2b_membership_capacity_usage($organizationId,'employee');
    $managers=b2b_membership_capacity_usage($organizationId,'manager');
    echo '<div class="nv-grid-auto b2b-metrics">';
    echo '<div class="nv-metric"><span class="nv-metric__label">اعضای فعال</span><span class="nv-metric__value">'.h(fa($total)).'</span><span class="nv-metric__note">همهٔ عضویت‌های فعال سازمان</span></div>';
    echo '<div class="nv-metric"><span class="nv-metric__label">کارمندان فعال</span><span class="nv-metric__value">'.h(fa($employees)).'</span><span class="nv-metric__note">شمارندهٔ ظرفیت کارمندان</span></div>';
    echo '<div class="nv-metric"><span class="nv-metric__label">مدیران فعال</span><span class="nv-metric__value">'.h(fa($managers)).'</span><span class="nv-metric__note">مدیر سازمان و مدیر آموزشی</span></div>';
    echo '</div>';
    echo '<h3 class="b2b-overview__subtitle">ظرفیت اعضا</h3>';
    $subscription=b2b_membership_active_subscription($organizationId);
    if ($subscription===null) {
        echo '<div class="nv-empty b2b-overview__empty"><p class="nv-empty__body">اشتراک فعالی برای این سازمان وجود ندارد؛ ظرفیت مجاز و ظرفیت باقی‌مانده قابل نمایش نیست.</p></div></section>';
        return;
    }
    try {
        $employeeCapacity=b2b_membership_capacity_value($subscription,'employee');
        $managerCapacity=b2b_membership_capacity_value($subscription,'manager');
    } catch (B2BError $e) {
        echo '<div class="nv-alert nv-alert--danger b2b-overview__note"><span>ظرفیت ثبت‌شده در اشتراک سازمان معتبر نیست و قابل نمایش نیست.</span></div></section>';
        return;
    }
    $totalCapacity=$employeeCapacity+$managerCapacity;
    $totalUsage=$employees+$managers;
    echo '<dl class="b2b-facts">';
    echo b2b_dashboard_fact('ظرفیت مجاز اعضا (کارمندان و مدیران)',h(fa($totalCapacity)));
    echo b2b_dashboard_fact('ظرفیت باقی‌ماندهٔ اعضا',h(b2b_dashboard_remaining_label($totalCapacity,$totalUsage)));
    echo b2b_dashboard_fact('ظرفیت مجاز کارمندان',h(fa($employeeCapacity)));
    echo b2b_dashboard_fact('ظرفیت باقی‌ماندهٔ کارمندان',h(b2b_dashboard_remaining_label($employeeCapacity,$employees)));
    echo b2b_dashboard_fact('ظرفیت مجاز مدیران',h(fa($managerCapacity)));
    echo b2b_dashboard_fact('ظرفیت باقی‌ماندهٔ مدیران',h(b2b_dashboard_remaining_label($managerCapacity,$managers)));
    echo '</dl>';
    echo '<p class="b2b-overview__hint">نقش مالک و نقش‌های سفارشی در ظرفیت کارمندان و مدیران شمرده نمی‌شوند.</p>';
    if ($employees>$employeeCapacity || $managers>$managerCapacity) {
        echo '<div class="nv-alert nv-alert--info b2b-overview__note"><span>مصرف فعلی اعضا از ظرفیت ثبت‌شده در اشتراک بیشتر است.</span></div>';
    }
    echo '</section>';
}

// Task 07-G-1: professional tracks and per-member professional profiles. This
// is member-management data only; it never edits a role or a permission.
function b2b_dashboard_professional_section(array $context): void {
    if (!b2b_authorization_can($context,'members.view')) return;
    $organizationId=(int)$context['organization_id'];
    $writable=in_array((string)($context['organization']['status'] ?? ''),B2B_WRITABLE_ORGANIZATION_STATUSES,true)
        && b2b_authorization_can($context,'members.manage');
    $base=url('api/b2b/organizations/'.$organizationId);
    $tracks=b2b_professional_track_list($context,true);
    $activeTracks=array_values(array_filter($tracks,static fn(array $t): bool=>$t['status']==='active'));
    $members=b2b_membership_list($context);
    $profiles=b2b_professional_profile_map($organizationId);

    echo '<section class="b2b-overview b2b-professional" aria-labelledby="b2b-professional-title">';
    echo '<div class="b2b-overview__head"><h2 class="b2b-overview__title" id="b2b-professional-title">تخصص‌های حرفه‌ای و پروفایل کارمندان</h2></div>';
    echo '<p class="b2b-overview__hint">عنوان شغلی و تخصص حرفه‌ای از نقش سازمانی جداست؛ تغییر آن‌ها دسترسی‌های عضو را تغییر نمی‌دهد.</p>';
    echo '<div class="b2b-professional__panel" data-b2b-professional data-base="'.h($base).'" data-csrf="'.h(csrf()).'">';

    echo '<h3 class="b2b-overview__subtitle">تخصص‌های حرفه‌ای سازمان</h3>';
    if (!$tracks) {
        echo '<div class="nv-empty b2b-overview__empty"><p class="nv-empty__body">هنوز تخصص حرفه‌ای برای این سازمان ثبت نشده است.</p></div>';
    } else {
        echo '<ul class="b2b-professional__tracks">';
        foreach ($tracks as $track) {
            $tone=$track['status']==='active' ? 'success' : 'info';
            $label=$track['status']==='active' ? 'فعال' : 'بایگانی‌شده';
            echo '<li class="b2b-professional__track" data-track-id="'.(int)$track['id'].'">';
            echo '<span class="b2b-professional__track-name">'.h($track['name']).'</span>';
            echo '<code class="b2b-professional__track-key" lang="en" dir="ltr">'.h($track['track_key']).'</code>';
            echo '<span class="nv-badge nv-badge--'.h($tone).'">'.h($label).'</span>';
            if ($writable && $track['status']==='active') {
                echo '<button type="button" class="nv-btn nv-btn--secondary b2b-professional__archive" data-b2b-track-archive="'.(int)$track['id'].'">بایگانی تخصص</button>';
            }
            echo '</li>';
        }
        echo '</ul>';
    }
    if ($writable) {
        echo '<form class="b2b-professional__track-form" data-b2b-track-create novalidate>';
        echo '<label class="b2b-professional__field"><span>نام تخصص</span><input class="nv-input" name="name" maxlength="120" required></label>';
        echo '<label class="b2b-professional__field"><span>کلید (حروف کوچک انگلیسی)</span><input class="nv-input" name="track_key" maxlength="64" pattern="[a-z][a-z0-9_-]{1,63}" required lang="en" dir="ltr"></label>';
        echo '<label class="b2b-professional__field b2b-professional__field--wide"><span>توضیح (اختیاری)</span><input class="nv-input" name="description" maxlength="500"></label>';
        echo '<button type="submit" class="nv-btn nv-btn--primary">افزودن تخصص حرفه‌ای</button>';
        echo '</form>';
    }

    echo '<h3 class="b2b-overview__subtitle">پروفایل حرفه‌ای اعضا</h3>';
    if (!$members) {
        echo '<div class="nv-empty b2b-overview__empty"><p class="nv-empty__body">عضوی برای نمایش وجود ندارد.</p></div>';
    } else {
        echo '<ul class="b2b-professional__members">';
        foreach ($members as $member) {
            $membershipId=(int)$member['id'];
            if ($member['status']==='removed') continue;
            $profile=$profiles[$membershipId] ?? b2b_professional_profile_format();
            $jobTitle=(string)($profile['job_title'] ?? '');
            $selected=(int)($profile['professional_track_id'] ?? 0);
            echo '<li class="b2b-professional__member" data-b2b-member-profile data-membership-id="'.$membershipId.'" data-endpoint="'.h($base.'/members/'.$membershipId.'/professional-profile').'">';
            echo '<div class="b2b-professional__member-head"><span>'.h((string)($member['name'] ?? '')).'</span><span class="b2b-professional__member-role">'.h((string)($member['role_title'] ?? '')).'</span></div>';
            echo '<label class="b2b-professional__field"><span>عنوان شغلی</span><input class="nv-input" name="job_title" maxlength="120" value="'.h($jobTitle).'"'.($writable?'':' disabled').'></label>';
            echo '<label class="b2b-professional__field"><span>تخصص حرفه‌ای</span><select class="nv-input" name="professional_track_id"'.($writable?'':' disabled').'>';
            echo '<option value="">بدون تخصص</option>';
            foreach ($activeTracks as $track) {
                $sel=$selected===(int)$track['id'] ? ' selected' : '';
                echo '<option value="'.(int)$track['id'].'"'.$sel.'>'.h($track['name']).'</option>';
            }
            if ($selected>0 && !array_filter($activeTracks,static fn(array $t): bool=>$t['id']===$selected)) {
                echo '<option value="'.$selected.'" selected>'.h((string)($profile['professional_track']['name'] ?? 'تخصص بایگانی‌شده')).' (بایگانی‌شده)</option>';
            }
            echo '</select></label>';
            if ($writable) echo '<button type="button" class="nv-btn nv-btn--secondary b2b-professional__save" data-b2b-profile-save>ذخیرهٔ پروفایل</button>';
            echo '<p class="b2b-professional__status" data-b2b-profile-status role="status"></p>';
            echo '</li>';
        }
        echo '</ul>';
    }
    echo '</div>';
    echo '</section>';
}

// Task 07-G-4-B: management UI for the organization-scoped professional tools
// catalog built in Task 07-G-4-A. The panel only calls the real B2B API;
// permissions and tenant isolation remain enforced by the backend.
function b2b_dashboard_professional_tools_section(array $context): void {
    if (!b2b_authorization_can($context,'members.view')) return;
    $organizationId=(int)$context['organization_id'];
    $writable=in_array((string)($context['organization']['status'] ?? ''),B2B_WRITABLE_ORGANIZATION_STATUSES,true)
        && b2b_authorization_can($context,'learning.manage');
    $base=url('api/b2b/organizations/'.$organizationId);
    $tools=b2b_tool_list($context,true);
    $tracks=b2b_professional_track_list($context,true);
    $activeTracks=array_values(array_filter($tracks,static fn(array $t): bool=>$t['status']==='active'));

    $categoryLabels=[
        'finance'=>'مالی','hr'=>'منابع انسانی','sales'=>'فروش','marketing'=>'بازاریابی',
        'project_management'=>'مدیریت پروژه','engineering'=>'مهندسی','programming'=>'برنامه‌نویسی','other'=>'سایر',
    ];
    $typeLabels=[
        'software'=>'نرم‌افزار','service'=>'سرویس','template'=>'قالب','integration'=>'یکپارچه‌سازی','other'=>'سایر',
    ];
    $state=[
        'tools'=>$tools,
        'tracks'=>array_map(static fn(array $t): array=>[
            'id'=>(int)$t['id'],'name'=>(string)$t['name'],'track_key'=>(string)$t['track_key'],'status'=>(string)$t['status'],
        ],$tracks),
        'categories'=>$categoryLabels,
        'types'=>$typeLabels,
    ];
    $stateJson=json_encode($state,JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT);

    echo '<section class="b2b-overview b2b-tools" aria-labelledby="b2b-tools-title">';
    echo '<div class="b2b-overview__head"><h2 class="b2b-overview__title" id="b2b-tools-title">کاتالوگ ابزارهای حرفه‌ای سازمان</h2></div>';
    echo '<p class="b2b-overview__hint">این کاتالوگ فقط اطلاعات توصیفی ابزارها را نگه می‌دارد و هیچ ابزاری را اجرا یا خودکار نمی‌کند. اتصال ابزار به تخصص حرفه‌ای، نقش یا دسترسی اعضا را تغییر نمی‌دهد.</p>';
    echo '<div class="b2b-tools__panel" data-b2b-tools data-base="'.h($base).'" data-csrf="'.h(csrf()).'" data-can-manage="'.($writable?'1':'0').'">';
    echo '<script type="application/json" data-b2b-tools-state>'.$stateJson.'</script>';

    echo '<div class="b2b-tools__toolbar" role="search">';
    echo '<label class="b2b-tools__field b2b-tools__field--search"><span>جست‌وجوی ابزار</span><input class="nv-input" type="search" data-b2b-tools-search placeholder="نام یا توضیح ابزار" maxlength="120" autocomplete="off"></label>';
    echo '<label class="b2b-tools__field"><span>وضعیت</span><select class="nv-input" data-b2b-tools-status-filter>';
    echo '<option value="">همهٔ وضعیت‌ها</option><option value="active">فعال</option><option value="archived">بایگانی‌شده</option></select></label>';
    echo '<label class="b2b-tools__field"><span>دسته‌بندی</span><select class="nv-input" data-b2b-tools-category-filter>';
    echo '<option value="">همهٔ دسته‌بندی‌ها</option>';
    foreach ($categoryLabels as $key=>$label) echo '<option value="'.h($key).'">'.h($label).'</option>';
    echo '</select></label>';
    if ($writable) echo '<button type="button" class="nv-btn nv-btn--primary b2b-tools__create" data-b2b-tool-create>افزودن ابزار حرفه‌ای</button>';
    echo '</div>';

    echo '<p class="b2b-tools__status" data-b2b-tools-status role="status" aria-live="polite"></p>';
    echo '<div class="b2b-tools__table-wrap" data-b2b-tools-table>';
    echo '<table class="b2b-tools__table"><caption class="nv-sr-only">فهرست ابزارهای حرفه‌ای سازمان</caption><thead><tr>';
    foreach (['نام ابزار','دسته‌بندی','وضعیت','تخصص‌های حرفه‌ای متصل','عملیات'] as $th) echo '<th scope="col">'.h($th).'</th>';
    echo '</tr></thead><tbody data-b2b-tools-rows>';
    foreach ($tools as $tool) {
        $toolId=(int)$tool['id'];
        $status=(string)$tool['status'];
        echo '<tr data-tool-id="'.$toolId.'">';
        echo '<th scope="row" class="b2b-tools__name"><span>'.h((string)$tool['name']).'</span>';
        $description=trim((string)($tool['description'] ?? ''));
        if ($description!=='') echo '<small class="b2b-tools__desc">'.h($description).'</small>';
        echo '</th>';
        echo '<td>'.h($categoryLabels[(string)$tool['category']] ?? (string)$tool['category']).'</td>';
        echo '<td><span class="nv-badge nv-badge--'.($status==='active'?'success':'info').'">'.($status==='active'?'فعال':'بایگانی‌شده').'</span></td>';
        $linked=array_map(static fn(array $t): string=>$t['name'].($t['status']==='archived'?' (بایگانی‌شده)':''),$tool['tracks'] ?? []);
        echo '<td>'.($linked ? h(implode('، ',$linked)) : '<span class="b2b-tools__muted">متصل به تخصصی نیست</span>').'</td>';
        echo '<td class="b2b-tools__actions">';
        echo '<button type="button" class="nv-btn nv-btn--ghost nv-btn--sm" data-tool-action="detail" data-tool-id="'.$toolId.'">جزئیات</button>';
        if ($writable) {
            echo '<button type="button" class="nv-btn nv-btn--secondary nv-btn--sm" data-tool-action="edit" data-tool-id="'.$toolId.'">ویرایش</button>';
            echo '<button type="button" class="nv-btn nv-btn--secondary nv-btn--sm" data-tool-action="'.($status==='active'?'archive':'reactivate').'" data-tool-id="'.$toolId.'">'.($status==='active'?'بایگانی':'فعال‌سازی').'</button>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table>';
    echo '<div class="nv-empty b2b-tools__empty" data-b2b-tools-empty'.($tools?' hidden':'').'><p class="nv-empty__body">'.($tools?'ابزاری با این فیلترها پیدا نشد.':'هنوز ابزار حرفه‌ای برای این سازمان ثبت نشده است.').'</p></div>';
    echo '</div>';

    if ($writable) {
        echo '<dialog class="nv-modal" data-b2b-tool-dialog aria-labelledby="b2b-tool-dialog-title">';
        echo '<form class="b2b-tools__form" data-b2b-tool-form novalidate>';
        echo '<div class="nv-modal__head"><h3 class="nv-modal__title" id="b2b-tool-dialog-title" data-b2b-tool-dialog-title>افزودن ابزار حرفه‌ای</h3><button type="button" class="nv-btn nv-btn--ghost nv-btn--sm" data-b2b-dialog-close aria-label="بستن">×</button></div>';
        echo '<div class="nv-modal__body">';
        echo '<input type="hidden" name="tool_id" value="">';
        echo '<label class="b2b-tools__field"><span>نام ابزار</span><input class="nv-input" name="name" maxlength="120" required></label>';
        echo '<label class="b2b-tools__field"><span>توضیحات (اختیاری)</span><textarea class="nv-input" name="description" rows="3" maxlength="500"></textarea></label>';
        echo '<label class="b2b-tools__field"><span>دسته‌بندی</span><select class="nv-input" name="category" required>';
        foreach ($categoryLabels as $key=>$label) echo '<option value="'.h($key).'">'.h($label).'</option>';
        echo '</select></label>';
        echo '<label class="b2b-tools__field"><span>نوع ابزار</span><select class="nv-input" name="tool_type" required>';
        foreach ($typeLabels as $key=>$label) echo '<option value="'.h($key).'">'.h($label).'</option>';
        echo '</select></label>';
        echo '<p class="b2b-tools__form-status" data-b2b-tool-form-status role="status" aria-live="polite"></p>';
        echo '</div>';
        echo '<div class="nv-modal__foot"><button type="button" class="nv-btn nv-btn--ghost" data-b2b-dialog-close>انصراف</button><button type="submit" class="nv-btn nv-btn--primary">ذخیرهٔ ابزار</button></div>';
        echo '</form></dialog>';
    }

    echo '<dialog class="nv-modal" data-b2b-tool-detail-dialog aria-labelledby="b2b-tool-detail-title">';
    echo '<div class="nv-modal__head"><h3 class="nv-modal__title" id="b2b-tool-detail-title">جزئیات ابزار حرفه‌ای</h3><button type="button" class="nv-btn nv-btn--ghost nv-btn--sm" data-b2b-dialog-close aria-label="بستن">×</button></div>';
    echo '<div class="nv-modal__body" data-b2b-tool-detail-body></div>';
    echo '<div class="nv-modal__foot"><button type="button" class="nv-btn nv-btn--ghost" data-b2b-dialog-close>بستن</button></div>';
    echo '</dialog>';
    echo '</div>';
    echo '</section>';
}

// Task 07-G-4-D: management UI for the organization-scoped professional
// automations catalog built in Task 07-G-4-C. The panel only calls the real
// B2B API; permissions and tenant isolation remain enforced by the backend.
// This is a catalog only: nothing here executes, schedules or triggers an
// automation.
function b2b_dashboard_professional_automations_section(array $context): void {
    if (!b2b_authorization_can($context,'members.view')) return;
    $organizationId=(int)$context['organization_id'];
    $writable=in_array((string)($context['organization']['status'] ?? ''),B2B_WRITABLE_ORGANIZATION_STATUSES,true)
        && b2b_authorization_can($context,'learning.manage');
    $base=url('api/b2b/organizations/'.$organizationId);
    $automations=b2b_automation_list($context,true);
    $tracks=b2b_professional_track_list($context,true);

    $categoryLabels=[
        'finance'=>'مالی','hr'=>'منابع انسانی','sales'=>'فروش','marketing'=>'بازاریابی',
        'project_management'=>'مدیریت پروژه','engineering'=>'مهندسی','programming'=>'برنامه‌نویسی','other'=>'سایر',
    ];
    $state=[
        'automations'=>$automations,
        'tracks'=>array_map(static fn(array $t): array=>[
            'id'=>(int)$t['id'],'name'=>(string)$t['name'],'track_key'=>(string)$t['track_key'],'status'=>(string)$t['status'],
        ],$tracks),
        'categories'=>$categoryLabels,
    ];
    $stateJson=json_encode($state,JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT);

    echo '<section class="b2b-overview b2b-automations" aria-labelledby="b2b-automations-title">';
    echo '<div class="b2b-overview__head"><h2 class="b2b-overview__title" id="b2b-automations-title">کاتالوگ خودکارسازی‌های حرفه‌ای سازمان</h2></div>';
    echo '<p class="b2b-overview__hint">این کاتالوگ فقط اطلاعات توصیفی خودکارسازی‌ها را نگه می‌دارد و هیچ خودکارسازی را اجرا، زمان‌بندی یا فعال نمی‌کند. اتصال خودکارسازی به تخصص حرفه‌ای، نقش یا دسترسی اعضا را تغییر نمی‌دهد.</p>';
    echo '<div class="b2b-automations__panel" data-b2b-automations data-base="'.h($base).'" data-csrf="'.h(csrf()).'" data-can-manage="'.($writable?'1':'0').'">';
    echo '<script type="application/json" data-b2b-automations-state>'.$stateJson.'</script>';

    echo '<div class="b2b-automations__toolbar" role="search">';
    echo '<label class="b2b-automations__field b2b-automations__field--search"><span>جست‌وجوی خودکارسازی</span><input class="nv-input" type="search" data-b2b-automations-search placeholder="نام یا توضیح خودکارسازی" maxlength="120" autocomplete="off"></label>';
    echo '<label class="b2b-automations__field"><span>وضعیت</span><select class="nv-input" data-b2b-automations-status-filter>';
    echo '<option value="">همهٔ وضعیت‌ها</option><option value="active">فعال</option><option value="archived">بایگانی‌شده</option></select></label>';
    echo '<label class="b2b-automations__field"><span>دسته‌بندی</span><select class="nv-input" data-b2b-automations-category-filter>';
    echo '<option value="">همهٔ دسته‌بندی‌ها</option>';
    foreach ($categoryLabels as $key=>$label) echo '<option value="'.h($key).'">'.h($label).'</option>';
    echo '</select></label>';
    if ($writable) echo '<button type="button" class="nv-btn nv-btn--primary b2b-automations__create" data-b2b-automation-create>افزودن خودکارسازی حرفه‌ای</button>';
    echo '</div>';

    echo '<p class="b2b-automations__status" data-b2b-automations-status role="status" aria-live="polite"></p>';
    echo '<div class="b2b-automations__table-wrap" data-b2b-automations-table>';
    echo '<table class="b2b-automations__table"><caption class="nv-sr-only">فهرست خودکارسازی‌های حرفه‌ای سازمان</caption><thead><tr>';
    foreach (['نام خودکارسازی','دسته‌بندی','وضعیت','تخصص‌های حرفه‌ای متصل','عملیات'] as $th) echo '<th scope="col">'.h($th).'</th>';
    echo '</tr></thead><tbody data-b2b-automations-rows>';
    foreach ($automations as $automation) {
        $automationId=(int)$automation['id'];
        $status=(string)$automation['status'];
        echo '<tr data-automation-id="'.$automationId.'">';
        echo '<th scope="row" class="b2b-automations__name"><span>'.h((string)$automation['name']).'</span>';
        $description=trim((string)($automation['description'] ?? ''));
        if ($description!=='') echo '<small class="b2b-automations__desc">'.h($description).'</small>';
        echo '</th>';
        echo '<td>'.h($categoryLabels[(string)$automation['category']] ?? (string)$automation['category']).'</td>';
        echo '<td><span class="nv-badge nv-badge--'.($status==='active'?'success':'info').'">'.($status==='active'?'فعال':'بایگانی‌شده').'</span></td>';
        $linked=array_map(static fn(array $t): string=>$t['name'].($t['status']==='archived'?' (بایگانی‌شده)':''),$automation['tracks'] ?? []);
        echo '<td>'.($linked ? h(implode('، ',$linked)) : '<span class="b2b-automations__muted">متصل به تخصصی نیست</span>').'</td>';
        echo '<td class="b2b-automations__actions">';
        echo '<button type="button" class="nv-btn nv-btn--ghost nv-btn--sm" data-automation-action="detail" data-automation-id="'.$automationId.'">جزئیات</button>';
        if ($writable) {
            echo '<button type="button" class="nv-btn nv-btn--secondary nv-btn--sm" data-automation-action="edit" data-automation-id="'.$automationId.'">ویرایش</button>';
            echo '<button type="button" class="nv-btn nv-btn--secondary nv-btn--sm" data-automation-action="'.($status==='active'?'archive':'reactivate').'" data-automation-id="'.$automationId.'">'.($status==='active'?'بایگانی':'فعال‌سازی').'</button>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table>';
    echo '<div class="nv-empty b2b-automations__empty" data-b2b-automations-empty'.($automations?' hidden':'').'><p class="nv-empty__body">'.($automations?'خودکارسازی‌ای با این فیلترها پیدا نشد.':'هنوز خودکارسازی حرفه‌ای برای این سازمان ثبت نشده است.').'</p></div>';
    echo '</div>';

    if ($writable) {
        echo '<dialog class="nv-modal" data-b2b-automation-dialog aria-labelledby="b2b-automation-dialog-title">';
        echo '<form class="b2b-automations__form" data-b2b-automation-form novalidate>';
        echo '<div class="nv-modal__head"><h3 class="nv-modal__title" id="b2b-automation-dialog-title" data-b2b-automation-dialog-title>افزودن خودکارسازی حرفه‌ای</h3><button type="button" class="nv-btn nv-btn--ghost nv-btn--sm" data-b2b-dialog-close aria-label="بستن">×</button></div>';
        echo '<div class="nv-modal__body">';
        echo '<input type="hidden" name="automation_id" value="">';
        echo '<label class="b2b-automations__field"><span>نام خودکارسازی</span><input class="nv-input" name="name" maxlength="120" required></label>';
        echo '<label class="b2b-automations__field"><span>توضیحات (اختیاری)</span><textarea class="nv-input" name="description" rows="3" maxlength="500"></textarea></label>';
        echo '<label class="b2b-automations__field"><span>دسته‌بندی</span><select class="nv-input" name="category" required>';
        foreach ($categoryLabels as $key=>$label) echo '<option value="'.h($key).'">'.h($label).'</option>';
        echo '</select></label>';
        echo '<p class="b2b-automations__form-status" data-b2b-automation-form-status role="status" aria-live="polite"></p>';
        echo '</div>';
        echo '<div class="nv-modal__foot"><button type="button" class="nv-btn nv-btn--ghost" data-b2b-dialog-close>انصراف</button><button type="submit" class="nv-btn nv-btn--primary">ذخیرهٔ خودکارسازی</button></div>';
        echo '</form></dialog>';
    }

    echo '<dialog class="nv-modal" data-b2b-automation-detail-dialog aria-labelledby="b2b-automation-detail-title">';
    echo '<div class="nv-modal__head"><h3 class="nv-modal__title" id="b2b-automation-detail-title">جزئیات خودکارسازی حرفه‌ای</h3><button type="button" class="nv-btn nv-btn--ghost nv-btn--sm" data-b2b-dialog-close aria-label="بستن">×</button></div>';
    echo '<div class="nv-modal__body" data-b2b-automation-detail-body></div>';
    echo '<div class="nv-modal__foot"><button type="button" class="nv-btn nv-btn--ghost" data-b2b-dialog-close>بستن</button></div>';
    echo '</dialog>';
    echo '</div>';
    echo '</section>';
}

function b2b_dashboard_subscription_section(array $context): void {
    if (!b2b_authorization_can($context,'billing.view')) return;
    $organizationId=(int)$context['organization_id'];
    echo '<section class="b2b-overview" aria-labelledby="b2b-subscription-title">';
    echo '<div class="b2b-overview__head"><h2 class="b2b-overview__title" id="b2b-subscription-title">اشتراک سازمان</h2></div>';
    $row=b2b_membership_active_subscription($organizationId);
    if ($row===null) {
        echo '<div class="nv-empty b2b-overview__empty"><p class="nv-empty__body">اشتراک فعالی برای این سازمان ثبت نشده است.</p></div></section>';
        return;
    }
    $subscription=b2b_order_subscription_format($row);
    $planKey=(string)$subscription['plan_key'];
    $status=(string)$subscription['status'];
    $expiresAt=$subscription['expires_at'];
    echo '<dl class="b2b-facts">';
    echo b2b_dashboard_fact('پلن فعال','<span class="nv-badge nv-badge--brand">'.h(b2b_dashboard_plan_label($planKey)).'</span>');
    echo b2b_dashboard_fact('وضعیت اشتراک','<span class="nv-badge nv-badge--'.h(b2b_dashboard_subscription_status_tone($status)).'">'.h(b2b_dashboard_subscription_status_label($status)).'</span>');
    echo b2b_dashboard_fact('تاریخ شروع',h(jdate((string)$subscription['starts_at'])));
    echo b2b_dashboard_fact('تاریخ پایان',$expiresAt===null ? h('بدون تاریخ پایان') : h(jdate((string)$expiresAt)));
    echo b2b_dashboard_fact('ظرفیت کارمندان',h(fa((int)$subscription['employee_capacity'])));
    echo b2b_dashboard_fact('ظرفیت مدیران',h(fa((int)$subscription['manager_capacity'])));
    echo b2b_dashboard_fact('فضای ذخیره‌سازی',h(b2b_price_bytes_to_size((int)$subscription['storage_bytes'])));
    echo b2b_dashboard_fact('سقف اجرای کد',h(b2b_price_count((int)$subscription['code_execution_limit']).' در هر '.b2b_price_window((int)$subscription['code_execution_window_minutes'])));
    echo b2b_dashboard_fact('تمدید خودکار',h((int)$subscription['auto_renew']===1 ? 'فعال' : 'غیرفعال'));
    echo '</dl></section>';
}

function b2b_dashboard_access_card(string $title,string $valueHtml,string $description): string {
    return '<article class="b2b-access-card">'
        .'<h4 class="b2b-access-card__title">'.h($title).'</h4>'
        .$valueHtml
        .'<p class="b2b-access-card__text">'.h($description).'</p>'
        .'<p class="b2b-access-card__note">این بخش هنوز صفحهٔ مستقل در پنل سازمانی ندارد؛ اطلاعات فقط به‌صورت خلاصه نمایش داده می‌شود.</p>'
        .'</article>';
}

// Task 07-D — the Owner/Admin management overview. Each fact and each access
// card is gated by the same real permission its existing service enforces. A
// section without that permission is omitted entirely; sections that do not
// have a standalone page yet are summaries (never links to a fake route).
function b2b_dashboard_management_section(array $context): void {
    $canMembers=b2b_authorization_can($context,'members.view');
    $canRoles=b2b_authorization_can($context,'roles.view');
    $canTeams=b2b_authorization_can($context,'teams.view');
    $canBilling=b2b_authorization_can($context,'billing.view');
    $canOrganizationView=b2b_authorization_can($context,'organization.view');
    $canOrganizationManage=b2b_authorization_can($context,'organization.manage');
    // Employees and org-less roles do not get a management overview.
    if (!b2b_authorization_is_owner($context) && !$canOrganizationManage && !$canMembers && !$canRoles && !$canBilling) return;

    $organization=$context['organization'];
    $organizationId=(int)$context['organization_id'];
    $status=(string)($organization['status'] ?? '');

    echo '<section class="b2b-overview b2b-management" aria-labelledby="b2b-management-title">';
    echo '<div class="b2b-overview__head"><h2 class="b2b-overview__title" id="b2b-management-title">نمای مدیریتی سازمان</h2></div>';
    echo '<p class="b2b-overview__hint">خلاصهٔ اطلاعات مدیریتی بر اساس مجوزهای نقش شما نمایش داده می‌شود.</p>';

    echo '<h3 class="b2b-overview__subtitle">خلاصهٔ مدیریتی</h3>';
    echo '<div class="nv-grid-auto b2b-metrics">';
    if ($canOrganizationView) {
        echo '<div class="nv-metric"><span class="nv-metric__label">وضعیت سازمان</span><span class="nv-metric__value">'.h(b2b_panel_status_label($status)).'</span><span class="nv-metric__note">'.h((string)$organization['name']).'</span></div>';
    }
    if ($canMembers) {
        try {
            $activeMembers=b2b_membership_active_count($context);
            echo '<div class="nv-metric"><span class="nv-metric__label">اعضای فعال</span><span class="nv-metric__value">'.h(fa($activeMembers)).'</span><span class="nv-metric__note">همهٔ عضویت‌های فعال سازمان</span></div>';
        } catch (B2BError $e) {
            // The permission was checked; if the count service refuses, show nothing.
        }
        $subscription=b2b_membership_active_subscription($organizationId);
        if ($subscription!==null) {
            try {
                $capacity=b2b_membership_capacity_value($subscription,'employee')+b2b_membership_capacity_value($subscription,'manager');
                $usage=b2b_membership_capacity_usage($organizationId,'employee')+b2b_membership_capacity_usage($organizationId,'manager');
                echo '<div class="nv-metric"><span class="nv-metric__label">ظرفیت باقی‌ماندهٔ اعضا</span><span class="nv-metric__value">'.h(b2b_dashboard_remaining_label($capacity,$usage)).'</span><span class="nv-metric__note">'.h('از '.fa($capacity).' ظرفیت ثبت‌شده').'</span></div>';
            } catch (B2BError $e) {
                // An invalid stored capacity is never printed as a number.
            }
        }
    }
    if ($canBilling) {
        $row=b2b_membership_active_subscription($organizationId);
        if ($row===null) {
            echo '<div class="nv-metric"><span class="nv-metric__label">وضعیت اشتراک</span><span class="nv-metric__value">بدون اشتراک فعال</span><span class="nv-metric__note">اشتراک فعالی ثبت نشده است</span></div>';
        } else {
            $subscription=b2b_order_subscription_format($row);
            echo '<div class="nv-metric"><span class="nv-metric__label">وضعیت اشتراک</span><span class="nv-metric__value">'.h(b2b_dashboard_subscription_status_label((string)$subscription['status'])).'</span><span class="nv-metric__note">'.h('پلن '.b2b_dashboard_plan_label((string)$subscription['plan_key'])).'</span></div>';
        }
    }
    echo '</div>';

    $cards='';
    if ($canMembers) {
        $value='';
        try {
            $value='<p class="b2b-access-card__value">'.h(fa(b2b_membership_active_count($context)).' عضو فعال').'</p>';
        } catch (B2BError $e) {
            $value='';
        }
        $cards.=b2b_dashboard_access_card('اعضا',$value,'اعضای سازمان، وضعیت عضویت و ظرفیت‌های مجاز.');
    }
    if ($canRoles) {
        $value='';
        try {
            $roles=b2b_role_list($context);
            $system=0;
            foreach ($roles as $role) if (!empty($role['is_system'])) $system++;
            $custom=count($roles)-$system;
            $value='<p class="b2b-access-card__value">'.h(fa(count($roles)).' نقش').'</p>'
                .'<p class="b2b-access-card__detail">'.h(fa($system).' نقش سیستمی و '.fa($custom).' نقش سفارشی').'</p>';
        } catch (B2BError $e) {
            $value='';
        }
        $cards.=b2b_dashboard_access_card('نقش‌ها',$value,'نقش‌های سازمان و سطح دسترسی تعریف‌شده برای هر نقش.');
    }
    if ($canTeams) {
        $value='';
        try {
            $teams=b2b_team_list($context,[],200);
            $activeTeams=0;
            foreach ($teams as $team) if ((string)$team['status']==='active') $activeTeams++;
            $archived=count($teams)-$activeTeams;
            $value='<p class="b2b-access-card__value">'.h(fa($activeTeams).' تیم فعال').'</p>';
            if ($archived>0) $value.='<p class="b2b-access-card__detail">'.h(fa($archived).' تیم بایگانی‌شده').'</p>';
        } catch (B2BError $e) {
            $value='';
        }
        $cards.=b2b_dashboard_access_card('تیم‌ها',$value,'تیم‌های سازمان، اعضا و مدیران تیم‌ها.');
    }
    if ($canMembers) {
        $value='';
        try {
            $pending=0;
            foreach (b2b_invitation_list($context,[],200) as $invitation) {
                if ((string)$invitation['status']==='pending') $pending++;
            }
            $value='<p class="b2b-access-card__value">'.h(fa($pending).' دعوت در انتظار').'</p>';
        } catch (B2BError $e) {
            $value='';
        }
        // Invitation recipients (phone/email) are never printed here; only the aggregate count.
        $cards.=b2b_dashboard_access_card('دعوت‌نامه‌ها',$value,'دعوت‌های در انتظار عضویت در سازمان.');
    }
    if ($cards!=='') {
        echo '<h3 class="b2b-overview__subtitle">دسترسی مدیریتی</h3>';
        echo '<div class="nv-grid-auto b2b-access-grid">'.$cards.'</div>';
    }
    echo '</section>';
}

// Task 07-E-3 — the organization learning management dashboard.
//
// The section is rendered only for a member whose validated context carries
// learning.manage; every other role gets no section at all. Totals are never
// computed here: the browser reads the existing read-only report endpoint,
// which re-checks the permission and the organization scope on the server.
// The view prints only the loading state and the endpoint for the current
// organization from the validated context; the report itself (numbers or
// failure) is inserted by b2b-panel.js through text nodes.
function b2b_dashboard_learning_section(array $context): void {
    if (!b2b_authorization_can($context,'learning.manage')) return;
    $organizationId=(int)($context['organization_id'] ?? 0);
    if ($organizationId<1) return;
    $endpoint=url('api/b2b/organizations/'.$organizationId.'/learning/report');
    echo '<section class="b2b-overview b2b-learning" aria-labelledby="b2b-learning-title">';
    echo '<div class="b2b-overview__head"><h2 class="b2b-overview__title" id="b2b-learning-title">مدیریت یادگیری سازمان</h2></div>';
    echo '<p class="b2b-overview__hint">گزارش فعالیت‌های آموزشی سازمان بر اساس فعالیت‌های دارای منشأ معتبر سازمانی نمایش داده می‌شود.</p>';
    echo '<div class="b2b-learning__panel" data-b2b-learning data-endpoint="'.h($endpoint).'" aria-live="polite" aria-busy="true">';
    echo '<div class="b2b-learning__state" data-b2b-learning-state="loading" role="status">';
    echo '<div class="nv-grid-auto b2b-metrics" aria-hidden="true">';
    for ($i=0;$i<6;$i++) {
        echo '<div class="nv-metric b2b-learning__skeleton"><span class="nv-skeleton nv-skeleton--text b2b-learning__skeleton-line"></span><span class="nv-skeleton nv-skeleton--title b2b-learning__skeleton-value"></span></div>';
    }
    echo '</div>';
    echo '<p class="b2b-learning__state-text">در حال دریافت گزارش یادگیری سازمان…</p>';
    echo '</div>';
    echo '<noscript><div class="nv-alert nv-alert--info b2b-learning__noscript"><span>برای نمایش گزارش یادگیری سازمان، جاوااسکریپت مرورگر باید فعال باشد.</span></div></noscript>';
    echo '</div>';
    echo '</section>';
}

// Task 07-F — the employee's own organization learning dashboard.
//
// Rendered for an active member without learning.manage from the validated
// context only; management roles keep their existing Task 07-D/07-E sections.
// The learner name, role title and membership date are real facts from the
// validated context. All learning numbers come from the self-scoped
// learning/me endpoint and are inserted by b2b-panel.js as text nodes.
function b2b_dashboard_employee_section(array $context,array $user): void {
    if (b2b_authorization_can($context,'learning.manage')) return;
    $organizationId=(int)($context['organization_id'] ?? 0);
    if ($organizationId<1) return;
    $endpoint=url('api/b2b/organizations/'.$organizationId.'/learning/me');
    $roleTitle=(string)($context['role']['title'] ?? ($context['role_key'] ?? ''));
    $joinedAt=(string)($context['membership']['joined_at'] ?? '');
    echo '<section class="b2b-employee" aria-labelledby="b2b-employee-title">';
    echo '<div class="b2b-employee__hero">';
    echo '<div class="b2b-employee__intro">';
    echo '<p class="b2b-employee__eyebrow">یادگیری سازمانی</p>';
    echo '<h2 class="b2b-employee__title" id="b2b-employee-title">داشبورد یادگیری من</h2>';
    echo '<p class="b2b-employee__lead">فعالیت‌های آموزشی سازمانی ثبت‌شده برای شما در این سازمان در این بخش نمایش داده می‌شود.</p>';
    echo '</div>';
    echo '<dl class="b2b-employee__identity">';
    echo '<div class="b2b-employee__identity-item"><dt>کارمند</dt><dd>'.h((string)($user['name'] ?? '')).'</dd></div>';
    echo '<div class="b2b-employee__identity-item"><dt>نقش سازمانی</dt><dd>'.h($roleTitle).'</dd></div>';
    $ownProfile=b2b_professional_profile_me($context);
    $jobTitle=(string)($ownProfile['job_title'] ?? '');
    if ($jobTitle==='') $jobTitle='ثبت نشده';
    echo '<div class="b2b-employee__identity-item" data-b2b-profile-title><dt>عنوان شغلی</dt><dd>'.h($jobTitle).'</dd></div>';
    $trackName=isset($ownProfile['professional_track']['name']) ? (string)$ownProfile['professional_track']['name'] : 'بدون تخصص';
    echo '<div class="b2b-employee__identity-item" data-b2b-profile-track><dt>تخصص حرفه‌ای</dt><dd>'.h($trackName).'</dd></div>';
    if ($joinedAt!=='') echo '<div class="b2b-employee__identity-item"><dt>عضویت از</dt><dd>'.h(jdate($joinedAt)).'</dd></div>';
    echo '</dl>';
    echo '</div>';
    echo '<div class="b2b-employee__panel" data-b2b-employee data-endpoint="'.h($endpoint).'" aria-live="polite" aria-busy="true">';
    echo '<div class="b2b-employee__state" data-b2b-employee-state="loading" role="status">';
    echo '<div class="nv-grid-auto b2b-employee__metrics" aria-hidden="true">';
    for ($i=0;$i<4;$i++) {
        echo '<div class="nv-metric b2b-employee__skeleton"><span class="nv-skeleton nv-skeleton--text b2b-employee__skeleton-line"></span><span class="nv-skeleton nv-skeleton--title b2b-employee__skeleton-value"></span><span class="nv-skeleton nv-skeleton--text b2b-employee__skeleton-note"></span></div>';
    }
    echo '</div>';
    echo '<div class="b2b-employee__layout" aria-hidden="true">';
    echo '<div class="b2b-employee__skeleton-card">';
    echo '<span class="nv-skeleton nv-skeleton--title b2b-employee__skeleton-heading"></span>';
    for ($i=0;$i<3;$i++) {
        echo '<div class="b2b-employee__skeleton-row"><span class="nv-skeleton nv-skeleton--text b2b-employee__skeleton-line"></span><span class="nv-skeleton b2b-employee__skeleton-track"></span></div>';
    }
    echo '</div>';
    echo '<div class="b2b-employee__skeleton-card">';
    echo '<span class="nv-skeleton nv-skeleton--title b2b-employee__skeleton-heading"></span>';
    for ($i=0;$i<4;$i++) {
        echo '<div class="b2b-employee__skeleton-row"><span class="nv-skeleton nv-skeleton--text b2b-employee__skeleton-line"></span><span class="nv-skeleton nv-skeleton--text b2b-employee__skeleton-note"></span></div>';
    }
    echo '</div>';
    echo '</div>';
    echo '<p class="b2b-employee__state-text">در حال دریافت فعالیت‌های آموزشی شما…</p>';
    echo '</div>';
    echo '<noscript><div class="nv-alert nv-alert--info b2b-employee__noscript"><span>برای نمایش فعالیت‌های آموزشی شما، جاوااسکریپت مرورگر باید فعال باشد.</span></div></noscript>';
    echo '</div>';
    echo '</section>';
}

// The organization overview dashboard. It shows only facts that exist in the
// validated context or in data read through authorized, organization-scoped
// services. Each management section checks its own permission.
function page_org_dashboard(array $context,array $user): void {
    $organization=$context['organization'];
    $status=(string)($organization['status'] ?? '');
    $writable=in_array($status,B2B_WRITABLE_ORGANIZATION_STATUSES,true);
    $roleTitle=(string)($context['role']['title'] ?? ($context['role_key'] ?? ''));
    $organizationPath='org/'.(int)$context['organization_id'];

    b2b_panel_head('نمای کلی سازمان',$context);
    b2b_panel_sidebar($organizationPath,$context);
    echo '<div class="b2b-main">';
    b2b_panel_topbar('نمای کلی سازمان',$context,$user);
    echo b2b_panel_flash_html();
    if (!$writable) {
        echo '<div class="b2b-readonly" role="note"><div class="nv-alert nv-alert--warning">'
            .'<span>سازمان در وضعیت فعلی قابل تغییر نیست. محتوای پنل فقط برای مشاهده در دسترس است.</span></div></div>';
    }
    $canViewOrganization=b2b_authorization_can($context,'organization.view');
    echo '<section class="b2b-overview" aria-labelledby="b2b-overview-title">';
    if ($canViewOrganization) {
        echo '<div class="b2b-overview__head"><h2 class="b2b-overview__title" id="b2b-overview-title">'.h((string)$organization['name']).'</h2></div>';
        echo '<dl class="b2b-facts">';
        echo b2b_dashboard_fact('نام سازمان',h((string)$organization['name']));
        echo b2b_dashboard_fact('وضعیت سازمان','<span class="nv-badge nv-badge--'.h(b2b_panel_status_tone($status)).'"><span class="nv-badge__dot" aria-hidden="true"></span>'.h(b2b_panel_status_label($status)).'</span>');
        $legalName=trim((string)($organization['legal_name'] ?? ''));
        if ($legalName!=='') echo b2b_dashboard_fact('نام حقوقی',h($legalName));
        $email=trim((string)($organization['contact_email'] ?? ''));
        if ($email!=='') echo b2b_dashboard_fact('ایمیل تماس',h($email));
        $phone=trim((string)($organization['contact_phone'] ?? ''));
        if ($phone!=='') echo b2b_dashboard_fact('تلفن تماس',h($phone));
        $createdAt=(string)($organization['created_at'] ?? '');
        if ($createdAt!=='') echo b2b_dashboard_fact('تاریخ ایجاد سازمان',h(jdate($createdAt)));
        echo b2b_dashboard_fact('نقش شما',h($roleTitle));
        echo b2b_dashboard_fact('کاربر واردشده',h((string)($user['name'] ?? '')));
        echo '</dl>';
    } else {
        echo '<div class="b2b-overview__head"><h2 class="b2b-overview__title" id="b2b-overview-title">اطلاعات سازمان</h2></div>';
        echo '<div class="nv-empty b2b-overview__empty"><p class="nv-empty__body">شما دسترسی مشاهدهٔ اطلاعات این سازمان را ندارید.</p></div>';
    }
    echo '</section>';
    b2b_dashboard_employee_section($context,$user);
    b2b_dashboard_management_section($context);
    b2b_dashboard_learning_section($context);
    b2b_dashboard_members_section($context);
    b2b_dashboard_professional_section($context);
    b2b_dashboard_professional_tools_section($context);
    b2b_dashboard_professional_automations_section($context);
    b2b_dashboard_subscription_section($context);
    b2b_panel_foot();
}

// A failure before any organization context exists. It never names the
// organization, so a 404 for another tenant is indistinguishable from one for
// an organization that does not exist, and a 403 only reports the caller's own
// membership. No shell links to organization resources are shown here.
function page_org_panel_error(int $status,string $message): void {
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: private, no-store');
    $heading=match($status) {
        401=>'ورود لازم است',
        403=>'دسترسی به این سازمان ممکن نیست',
        404=>'سازمان پیدا نشد',
        409=>'این عملیات در وضعیت فعلی ممکن نیست',
        default=>'خطا',
    };
    $back=$status===401 ? ['login','ورود به حساب'] : ['dashboard','بازگشت به پنل شخصی'];
    echo '<!doctype html><html lang="fa" dir="rtl" class="no-js"><head><meta charset="utf-8">'
        .'<meta name="viewport" content="width=device-width,initial-scale=1">'
        .'<meta name="theme-color" content="#171321">'
        .'<title>'.h($heading).' | Noventix</title>'
        .'<meta name="robots" content="noindex,nofollow">'
        .'<link rel="icon" href="/assets/favicon.webp?v=2" type="image/webp">'
        .'<link rel="stylesheet" href="/assets/typography.css?v='.b2b_panel_asset_version('typography.css').'">'
        .'<link rel="stylesheet" href="/assets/design-system.css?v='.b2b_panel_asset_version('design-system.css').'">'
        .'<link rel="stylesheet" href="/assets/b2b-panel.css?v='.b2b_panel_asset_version('b2b-panel.css').'">'
        .'</head><body class="b2b b2b-error-page">';
    echo '<main class="b2b-error" id="b2b-content">';
    echo '<div class="b2b-error__brand"><img src="/assets/noventix-logo.webp?v=2" alt="" width="34" height="34"><span lang="en" dir="ltr">Noventix</span></div>';
    echo '<div class="nv-empty b2b-error__box"><h1 class="nv-empty__title b2b-error__title">'.h($heading).'</h1>'
        .'<p class="b2b-error__text">'.h($message).'</p>'
        .'<a class="nv-btn nv-btn--secondary" href="'.h(url($back[0])).'">'.h($back[1]).'</a></div>';
    echo '</main></body></html>';
}
