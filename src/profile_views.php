<?php
declare(strict_types=1);

function skill_badge(array $level,string $class=''): string {
    return '<span class="skill-level '.h($class).'"><span>سطح</span><strong>'.fa($level['level']).'</strong></span>';
}

function skill_meter(int $percent,string $label): void {
    $percent=max(0,min(100,$percent));
    echo '<div class="skill-meter" role="progressbar" aria-label="'.h($label).'" aria-valuemin="0" aria-valuemax="100" aria-valuenow="'.$percent.'"><span style="width:'.$percent.'%"></span><small>'.fa($percent).'٪</small></div>';
}

function skill_completion_title(string $key): array {
    foreach (PROJECTS as $index=>$project) if ($project['key']===$key) return ['title'=>$project['title'],'topic'=>$project['topic'],'index'=>$index];
    return ['title'=>$key,'topic'=>'','index'=>null];
}

/* A small medal image for member rows, suggestion strips and feed cards. A
   member with no rank renders nothing at all. */
function profile_medal_chip(?array $medal,string $class='pf-medal'): string {
    if (!$medal || empty($medal['key'])) return '';
    $key=(string)$medal['key'];
    $art=gamification_artwork_url(GAMIFICATION_MEDAL_ARTWORK[$key] ?? '');
    if ($art===null) return '';
    return '<img class="'.$class.'" src="'.h($art).'" alt="'.h('مدال مهارت '.($medal['title'] ?? '')).'" width="24" height="24" loading="lazy" decoding="async">';
}

/* The global medal on the public profile header: the artwork and the rank name
   in both languages. A learner with no rank gets no block, never a default. */
function profile_medal_block(?array $medal): string {
    if (!$medal || empty($medal['key'])) return '';
    $key=(string)$medal['key'];
    $title=(string)($medal['title'] ?? '');
    $titleEn=(string)($medal['title_en'] ?? '');
    $art=gamification_artwork_url(GAMIFICATION_MEDAL_ARTWORK[$key] ?? '');
    $html='<div class="profile-medal" data-profile-medal="'.h($key).'">';
    if ($art!==null) $html.='<img class="profile-medal__art" src="'.h($art).'" alt="'.h('مدال مهارت '.$title).'" width="132" height="132" loading="lazy" decoding="async">';
    $html.='<span class="profile-medal__copy"><strong class="profile-medal__title">'.h($title).'</strong>'.($titleEn!==''?'<span class="profile-medal__en" lang="en" dir="ltr">'.h($titleEn).'</span>':'').'</span></div>';
    return $html;
}

/* «نشان‌های منتخب» — the specialist badges the learner chose to feature.
   Visitors see only the selected badges (and nothing when none is selected).
   The owner also gets the selection form: only earned badges are listed, each
   with a checkbox and an order number; the backend re-checks ownership. */
function profile_featured_badges_section(array $profile,bool $own): void {
    $selected=is_array($profile['selected_badges'] ?? null) ? $profile['selected_badges'] : [];
    if (!$own && !$selected) return;
    echo '<section class="profile-card profile-featured" id="featured-badges" data-sp-reveal><span class="eyebrow">هویت تخصصی</span><h2>نشان‌های منتخب</h2>';
    if ($selected) {
        echo '<ul class="profile-featured__list">';
        foreach ($selected as $badge) {
            $key=(string)$badge['key'];
            $art=gamification_artwork_url(GAMIFICATION_SPECIALIST_ARTWORK[$key] ?? '');
            echo '<li class="profile-featured__item" data-featured-badge="'.h($key).'">';
            if ($art!==null) echo '<div class="profile-featured__art"><img src="'.h($art).'" alt="'.h('نشان '.$badge['title']).'" width="88" height="88" loading="lazy" decoding="async"></div>';
            echo '<div class="profile-featured__copy"><strong>'.h((string)$badge['title']).'</strong>'.((string)($badge['title_en'] ?? '')!==''?'<span lang="en" dir="ltr">'.h((string)$badge['title_en']).'</span>':'').'</div></li>';
        }
        echo '</ul>';
    } elseif ($own) {
        echo '<p class="muted">هنوز نشان منتخبی انتخاب نشده است.</p>';
    }
    if ($own) {
        $candidates=function_exists('badge_featured_candidates') ? badge_featured_candidates((int)$profile['id']) : [];
        echo '<div class="profile-featured__manage">';
        if (!$candidates) {
            echo '<p class="muted">برای انتخاب نشان منتخب، ابتدا باید یک نشان تخصصی کسب کنی. نشان‌هایی که کسب کنی همین‌جا برای انتخاب نمایش داده می‌شوند.</p>';
        } else {
            echo '<p class="profile-featured__hint">نشان‌هایی را که کسب کرده‌ای انتخاب کن تا در این بخش از پروفایل عمومی نمایش داده شوند. عدد «ترتیب» جای نمایش را مشخص می‌کند.</p>';
            echo '<form class="profile-featured__form" action="'.h(url('badges/selected')).'" method="post">';
            echo '<input type="hidden" name="csrf" value="'.h(csrf()).'">';
            echo '<ul class="profile-featured__choices">';
            foreach ($candidates as $candidate) {
                $key=(string)$candidate['key'];
                $checked=$candidate['featured'];
                $orderValue=$candidate['featured_order']!==null ? (string)(int)$candidate['featured_order'] : '';
                $art=gamification_artwork_url(GAMIFICATION_SPECIALIST_ARTWORK[$key] ?? '');
                echo '<li class="profile-featured__choice'.($checked?' is-selected':'').'">';
                echo '<label class="profile-featured__check"><input type="checkbox" name="selected[]" value="'.h($key).'"'.($checked?' checked':'').'>';
                if ($art!==null) echo '<img src="'.h($art).'" alt="" width="44" height="44" loading="lazy" decoding="async">';
                echo '<span><strong>'.h((string)$candidate['title']).'</strong>'.((string)$candidate['title_en']!==''?'<small lang="en" dir="ltr">'.h((string)$candidate['title_en']).'</small>':'').'</span></label>';
                echo '<label class="profile-featured__order"><span>ترتیب</span><input type="number" name="order['.h($key).']" min="1" max="6" inputmode="numeric" value="'.h($orderValue).'" placeholder="—"></label>';
                echo '</li>';
            }
            echo '</ul>';
            echo '<button type="submit" class="btn btn-primary profile-featured__save">ذخیرهٔ نشان‌های منتخب</button>';
            echo '</form>';
        }
        echo '</div>';
    }
    echo '</section>';
}

function profile_progress_section(array $profile): void {
    $level=$profile['level'];
    $next=$level['next']===null ? null : max(0,(int)$level['next']-(int)$level['xp']);
    echo '<section class="profile-card profile-progress" data-sp-reveal><div class="profile-progress-head"><div><span class="eyebrow">مهارت</span><h2>پیشرفت مهارتی</h2></div>'.skill_badge($level).'</div><div class="skill-stats">';
    foreach ([['XP',fa($level['xp']),'مجموع امتیاز پروژه‌های تأییدشده'],['پروژه تکمیل‌شده',fa(count($profile['completions'])).' از '.fa(count(PROJECTS)),'پس از ارزیابی موفق'],['درس تکمیل‌شده',fa($profile['lessons']),'دوره‌های منتشرشده']] as [$label,$value,$hint]) echo '<div class="skill-stat"><span>'.h($label).'</span><strong>'.h($value).'</strong><small>'.h($hint).'</small></div>';
    echo '</div><div class="skill-next-card">';
    if ($next===null) {
        echo '<span class="skill-next-card__label">بالاترین سطح</span><p class="skill-next-card__text">به بالاترین سطح فعلی رسیده‌اید؛ هر پروژه تازه هنوز XP اضافه می‌کند.</p>';
    } else {
        echo '<div class="skill-next-card__head"><span class="skill-next-card__label">مسیر تا سطح بعد</span><span class="skill-next-card__level">سطح '.fa($level['level']+1).'</span></div>'
            .'<p class="skill-next-card__text"><strong class="skill-next-card__xp">'.fa($next).'</strong> <span>XP دیگر تا سطح '.fa($level['level']+1).' لازم است.</span></p>';
    }
    skill_meter($level['progress'],'پیشرفت تا سطح بعد');
    echo '</div></section>';
}

function profile_skills_section(array $profile): void {
    echo '<section class="profile-card profile-skills" data-sp-reveal><span class="eyebrow">نقشه مهارت</span><h2>توانایی در هر حوزه</h2><p class="muted">درصدها فقط از پروژه‌های تأییدشدهٔ همین حساب محاسبه می‌شوند.</p><ul class="skill-topic-list">';
    foreach ($profile['topics'] as $topic) {
        $label=skill_topic_label((string)$topic['topic']);
        $level=$topic['level'] ?? skill_level((int)$topic['earned']);
        echo '<li class="skill-topic"><div class="skill-topic-head"><strong class="skill-topic__name">'.h($label).'</strong>'.skill_badge($level,'is-topic').'</div>'
            .'<div class="skill-topic__meta"><span class="skill-topic__xp"><strong>'.fa($topic['earned']).'</strong> از '.fa($topic['max']).' XP</span><span class="skill-topic__sep" aria-hidden="true">·</span><span>'.fa($topic['completed']).' پروژه</span>'
            .($level['next']===null ? '' : '<span class="skill-topic__next">'.fa($level['next']-$level['xp']).' XP تا سطح بعد</span>')
            .'</div>';
        skill_meter($topic['percent'],'مهارت '.$label);
        echo '</li>';
    }
    echo '</ul></section>';
}

function profile_projects_section(array $profile): void {
    $all=$profile['completions'] ?? [];
    $top=profile_top_projects($all,PROFILE_PROJECTS_CARD);
    echo '<section class="profile-card profile-projects"><span class="eyebrow">دستاورد</span><h2>پروژه‌های تکمیل‌شده</h2>';
    if (!$top) {
        echo '<p class="muted">هنوز پروژهٔ تأییدشده‌ای ثبت نشده است؛ نتیجهٔ ارزیابی پروژه‌ها پس از تأیید همین‌جا نمایش داده می‌شود.</p>';
    } else {
        echo '<p class="muted">تاپ‌ترین پروژه‌های تأییدشده بر اساس امتیاز کسب‌شده.</p><ul class="pf-projects">';
        foreach ($top as $completion) echo profile_project_item($completion);
        echo '</ul>';
        if (count($all)>count($top)) {
            echo '<a class="inline-link profile-projects__all" href="'.h(url('member/'.(int)$profile['id'].'?tab=projects')).'#profile-activity">همهٔ پروژه‌های تکمیل‌شده ←</a>';
        }
    }
    echo '</section>';
}

function profile_follow_section(array $profile,bool $own): void {
    $viewer=user();
    $following=$viewer!==null && (int)$viewer['id']!==(int)$profile['id'] && follow_is((int)$viewer['id'],(int)$profile['id']);
    $counts=follow_counts((int)$profile['id']);
    echo '<section class="profile-card"><span class="eyebrow">'.($own?'ارتباط من':'دنبال کردن').'</span><h2>'.($own?'شبکهٔ من':'مسیر این عضو').'</h2>';
    echo '<div class="skill-stats">';
    foreach ([['دنبال‌کننده',fa($counts['followers']),'member/'.$profile['id'].'/followers'],['دنبال‌شده',fa($counts['following']),'member/'.$profile['id'].'/following']] as [$label,$value,$href]) {
        echo '<a class="skill-stat skill-stat--link" href="'.h(url($href)).'"><span>'.h($label).'</span><strong>'.h($value).'</strong></a>';
    }
    echo '</div>';
    if (!$own) {
        echo '<p class="muted">با دنبال کردن، پست‌های این عضو در تب «دنبال‌شده‌ها»ی فید شما نمایش داده می‌شود.</p>';
        echo follow_button(['id'=>(int)$profile['id'],'name'=>$profile['name'],'following'=>$following],$viewer,'member/'.$profile['id']);
    }
    echo '</section>';
}

function profile_community_section(array $profile,bool $own): void {
    $counts=profile_community_counts((int)$profile['id']);
    $follow=follow_counts((int)$profile['id']);
    echo '<section class="profile-card"><span class="eyebrow">انجمن</span><h2>حضور در جامعه</h2><div class="skill-stats">';
    echo '<a class="skill-stat skill-stat--link" href="'.h(url('member/'.$profile['id'])).'#profile-activity"><span>گفت‌وگو</span><strong>'.fa($counts['posts']).'</strong></a>';
    echo '<a class="skill-stat skill-stat--link" href="'.h(url('member/'.$profile['id'].'?tab=replies')).'#profile-activity"><span>پاسخ</span><strong>'.fa($counts['replies']).'</strong></a>';
    echo '<a class="skill-stat skill-stat--link" href="'.h(url('member/'.$profile['id'].'/followers')).'"><span>دنبال‌کننده</span><strong>'.fa($follow['followers']).'</strong></a>';
    echo '<a class="skill-stat skill-stat--link" href="'.h(url('member/'.$profile['id'].'/following')).'"><span>دنبال‌شده</span><strong>'.fa($follow['following']).'</strong></a>';
    echo '</div>';
    linkto('community/feed','رفتن به فید انجمن ←','inline-link');
    echo '</section>';
}

/* Decorative code fragments: the same drifting layers the home page uses,
   hidden from assistive tech and from reduced-motion users. */
function profile_code_chips(array $chips,string $layer,string $chip): string {
    $html='<div class="'.$layer.'" aria-hidden="true">';
    foreach ($chips as $text) $html.='<span class="'.$chip.'" dir="ltr">'.h($text).'</span>';
    return $html.'</div>';
}

/* «نشان‌های تخصصی» — the seven specialist badges and this learner's earned
   state, read from the real badge backend. Earned badges carry their artwork;
   the rest stay as quiet locked slots so the record is honest. */
function profile_specialist_badges_section(array $profile): void {
    $badges=function_exists('gamification_specialist_badges')
        ? gamification_specialist_badges((int)$profile['id'])
        : ['items'=>[],'earned'=>0,'total'=>0];
    $items=is_array($badges['items'] ?? null) ? $badges['items'] : [];
    echo '<section class="profile-card profile-specialist" id="specialist-badges" data-sp-reveal><span class="eyebrow">هویت تخصصی</span><div class="profile-specialist__head"><h2>نشان‌های تخصصی</h2><span class="profile-specialist__count">'.fa((int)($badges['earned'] ?? 0)).' از '.fa((int)($badges['total'] ?? 0)).' کسب‌شده</span></div>';
    if (!$items) {
        echo '<p class="muted">نشان‌های تخصصی پس از تأیید پروژه‌های هر مسیر اعطا می‌شوند و همین‌جا نمایش داده می‌شوند.</p></section>';
        return;
    }
    echo '<ul class="profile-specialist__grid">';
    foreach ($items as $badge) {
        $key=(string)$badge['key'];
        $earned=!empty($badge['earned']);
        $title=(string)$badge['title'];
        $art=$badge['artwork'] ?? null;
        echo '<li class="profile-specialist__item '.($earned?'is-earned':'is-locked').'" data-specialist-badge="'.h($key).'">';
        if ($earned && is_string($art) && $art!=='') {
            echo '<span class="profile-specialist__art"><img src="'.h($art).'" alt="'.h('نشان '.$title).'" width="76" height="76" loading="lazy" decoding="async"></span>';
        } else {
            echo '<span class="profile-specialist__art profile-specialist__art--locked" aria-hidden="true">'.panel_icon('lock',26).'</span>';
        }
        echo '<strong class="profile-specialist__name">'.h($title).'</strong>';
        if ((string)($badge['title_en'] ?? '')!=='') echo '<small lang="en" dir="ltr">'.h((string)$badge['title_en']).'</small>';
        echo '<span class="profile-specialist__state">'.($earned?'کسب‌شده':'کسب‌نشده').'</span>';
        echo '</li>';
    }
    echo '</ul></section>';
}

/* The 3D code window: the learner's real numbers as a short Python snapshot.
   The whole code sits in the markup, so JS off and reduced motion show the
   finished block; skill-profile.js only adds typing and copy. */
function profile_code_section(array $profile): void {
    $level=$profile['level'];
    $xp=(int)$level['xp'];
    $completed=count($profile['completions'] ?? []);
    $lessons=(int)($profile['lessons'] ?? 0);
    $top=null;
    foreach (($profile['topics'] ?? []) as $topic) {
        if ($top===null || (int)$topic['percent']>(int)$top['percent']) $top=$topic;
    }
    $focus=$top ? trim((string)preg_replace('~[^A-Za-z0-9]+~','_',(string)$top['topic']),'_') : 'Python';
    if ($focus==='') $focus='Python';
    $lines=[
        '<span class="tk-cm"># NOVENTIX · skill profile snapshot</span>',
        '<span class="tk-kw">def</span> <span class="tk-fn">profile_summary</span>(member):',
        '    level = <span class="tk-num">'.max(1,(int)$level['level']).'</span>',
        '    xp = <span class="tk-num">'.$xp.'</span>',
        '    projects = <span class="tk-num">'.$completed.'</span>',
        '    lessons = <span class="tk-num">'.$lessons.'</span>',
        '    focus = <span class="tk-str">"'.h($focus).'"</span>',
        '    <span class="tk-kw">return</span> {"level": level, "xp": xp}',
        '',
        'summary = <span class="tk-fn">profile_summary</span>(member)',
        '<span class="tk-fn">print</span>(<span class="tk-str">"Level:"</span>, summary[<span class="tk-str">"level"</span>], <span class="tk-str">"·"</span>, summary[<span class="tk-str">"xp"</span>], <span class="tk-str">"XP"</span>)',
    ];
    echo '<section class="sp-code" aria-label="نمایهٔ مهارتی به شکل یک قطعه کد"><div class="sp-code__bar"><span class="sp-code__dots" aria-hidden="true"><i></i><i></i><i></i></span><span class="sp-code__file"><span class="sp-code__lang" dir="ltr">PYTHON</span><span dir="ltr">skill_profile.py</span></span><button type="button" class="sp-code__copy" data-sp-copy aria-label="کپی کد نمونه">کپی</button></div><div class="sp-code__scroll"><pre class="sp-code__body" dir="ltr" tabindex="0" data-sp-type aria-label="کد نمونهٔ نمایهٔ مهارتی"><code>';
    foreach ($lines as $index=>$line) echo '<span class="sp-code__line" style="--sp-i:'.$index.'">'.$line.'</span>';
    echo '</code></pre></div><div class="sp-code__out"><span class="sp-code__out-dot" aria-hidden="true"></span><span>سطح '.fa(max(1,(int)$level['level'])).' · '.fa($xp).' XP</span><span class="sp-code__out-tag">از داده‌های واقعی پروفایل</span></div></section>';
}

/* The standalone message box: the conversation lives on the messages page,
   so this card only carries the one button that opens the member's thread. */
function profile_message_box(array $profile,bool $own,bool $signedIn): void {
    if ($own) return;
    $id=(int)$profile['id'];
    $href=$signedIn ? url('messages/'.$id) : url('login?next='.rawurlencode('messages/'.$id));
    $label=$signedIn ? 'ارسال پیام' : 'ورود برای پیام دادن';
    echo '<section class="profile-card sp-message" data-sp-reveal><div class="sp-message__head"><span class="sp-message__icon" aria-hidden="true">'.panel_icon('mail',22).'</span><span class="eyebrow">ارتباط مستقیم</span></div><h2>پیام به '.h($profile['name']).'</h2><p class="muted">صفحهٔ پیام‌ها باز می‌شود؛ پیامت را همان‌جا می‌نویسی و گفت‌وگو را ادامه می‌دهی.</p><a class="btn btn-primary sp-message__btn" href="'.h($href).'">'.panel_icon('send',18).'<span>'.h($label).'</span></a></section>';
}

function page_skill_profile(array $profile,bool $own,bool $signedIn): void {
    message_notice();
    $viewer=user();
    $id=(int)$profile['id'];
    $followCounts=follow_counts($id);
    $following=$viewer!==null && !$own && follow_is((int)$viewer['id'],$id);
    $medal=is_array($profile['medal'] ?? null) ? $profile['medal'] : null;
    $about=trim((string)($profile['bio'] ?? ''));
    $heroChips=['xp += 10','return level','if xp >= next:','level += 1'];
    $pageChips=['for run in tests:','print("XP:", xp)','summary = profile(member)','model.fit(X, y)','return result'];
    echo '<main class="profile-page sp-page">'.profile_code_chips($pageChips,'sp-float','sp-float__chip').'<div class="container">';
    echo '<section class="profile-hero">'
        .profile_code_chips($heroChips,'sp-hero__float','sp-hero__chip')
        .'<div class="profile-hero-main"><div class="profile-identity"><span class="sp-hero__avatar">'.profile_member_avatar($profile,96,'sp-hero__avatar').'</span>'
        .'<div class="sp-hero__copy"><h1>'.h($profile['name']).'</h1></div></div></div>'
        .'<div class="sp-hero__aside"><div class="sp-facts"><a class="sp-fact" href="'.h(url('member/'.$id.'/followers')).'"><strong data-follow-count-for="'.$id.'">'.fa($followCounts['followers']).'</strong><span>دنبال‌کننده‌ها</span></a>'
        .'<a class="sp-fact" href="'.h(url('member/'.$id.'/following')).'"><strong>'.fa($followCounts['following']).'</strong><span>دنبال‌شوندگان</span></a></div>';
    if (!$own) {
        echo '<div class="profile-actions">'.follow_button(['id'=>$id,'name'=>$profile['name'],'following'=>$following],$viewer,'member/'.$id).'</div>';
    }
    echo '</div></section>';
    echo '<div class="profile-grid"><div class="profile-column">';
    profile_code_section($profile);
    profile_progress_section($profile);
    profile_specialist_badges_section($profile);
    profile_featured_badges_section($profile,$own);
    profile_skills_section($profile);
    echo '</div><aside class="profile-column">';
    echo '<section class="profile-card sp-medal-card" data-sp-reveal><span class="eyebrow">مدال مهارتی</span>';
    if ($medal) echo profile_medal_block($medal);
    else echo '<p class="muted">هنوز مدال مهارتی به این عضو تعلق نگرفته است؛ مدال پس از رسیدن به امتیاز لازم اعطا می‌شود.</p>';
    echo '</section>';
    echo '<section class="profile-card" data-sp-reveal><span class="eyebrow">دربارهٔ این پروفایل</span><h2>'.($about!==''?'دربارهٔ من':'چه چیزی اینجا دیده می‌شود؟').'</h2><p class="muted">'.($about!==''?nl2br(h($about)):'فقط پیشرفت واقعی ثبت‌شده نمایش داده می‌شود: پروژه‌هایی که ارزیابی را گذرانده‌اند و درس‌هایی که با آزمون تکمیل شده‌اند. شماره تماس و ایمیل هیچ‌وقت نمایش داده نمی‌شود.').'</p></section>';
    profile_message_box($profile,$own,$signedIn);
    echo '</aside></div></div></main>';
}

// Identity of the message control (ids, labels) lives here so the compact form on
// cards and the full form on a profile stay the same component.
function member_message_form(int $memberId,bool $signedIn,?string $returnTo=null,string $class='message-compose'): string {
    $returnTo ??= 'member/'.$memberId;
    $me=user();
    if (!$signedIn || !$me) return '<a class="btn btn-small btn-outline" href="'.h(url('login')).'">برای پیام دادن وارد شوید</a>';
    if ((int)$me['id']===$memberId) return '';
    $state=message_peer_state((int)$me['id'],$memberId);
    if ($state==='self') return '';
    $label=$state==='request'?'درخواست پیام':'ارسال پیام';
    ob_start();
    form_start('messages/send',$class);
    echo '<input type="hidden" name="recipient" value="'.$memberId.'"><input type="hidden" name="return_to" value="'.h($returnTo).'"><input type="hidden" name="form_token" value="'.h(message_token()).'"><label for="message-'.$memberId.'">پیام برای این عضو</label><textarea id="message-'.$memberId.'" name="body" required minlength="1" maxlength="2000" rows="2" placeholder="پیام کوتاه و محترمانه…"></textarea><button class="btn btn-small btn-primary">'.$label.'</button>';
    if ($state==='request') echo '<p class="fine-print">تا وقتی این عضو درخواست را نپذیرد، پیام برای او نمایش داده نمی‌شود.</p>';
    echo '</form>';
    return (string)ob_get_clean();
}

// A learner's page in the directory: the page number is the only state a link
// has to carry, and the search term rides along so paging never loses it.
function learner_page_url(int $page,string $query): string {
    $params=[];
    if ($query!=='') $params['q']=$query;
    if ($page>1) $params['page']=$page;
    return url('learners'.($params?'?'.http_build_query($params):''));
}
function learner_pager(int $page,int $pages,string $query): string {
    if ($pages<2) return '';
    $html='<nav class="lv-pager" aria-label="صفحه‌بندی اعضا"><div class="lv-pager__links">';
    $html.=$page>1
        ? '<a class="lv-pager__step" href="'.h(learner_page_url($page-1,$query)).'" rel="prev"><span aria-hidden="true">→</span><span>صفحهٔ قبل</span></a>'
        : '<span class="lv-pager__step is-disabled" aria-disabled="true"><span aria-hidden="true">→</span><span>صفحهٔ قبل</span></span>';
    foreach (pager_numbers($page,$pages) as $number) {
        if ($number===0) { $html.='<span class="lv-pager__gap" aria-hidden="true">…</span>'; continue; }
        $html.=$number===$page
            ? '<span class="lv-pager__num is-current" aria-current="page">'.fa($number).'</span>'
            : '<a class="lv-pager__num" href="'.h(learner_page_url($number,$query)).'" aria-label="صفحهٔ '.fa($number).'">'.fa($number).'</a>';
    }
    $html.=$page<$pages
        ? '<a class="lv-pager__step" href="'.h(learner_page_url($page+1,$query)).'" rel="next"><span>صفحهٔ بعد</span><span aria-hidden="true">←</span></a>'
        : '<span class="lv-pager__step is-disabled" aria-disabled="true"><span>صفحهٔ بعد</span><span aria-hidden="true">←</span></span>';
    return $html.'</div></nav>';
}

function page_learners(array $directory,string $query,bool $signedIn): void {
    $searchIcon='<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>';
    echo '<main class="profile-page learners-page"><div class="container">';
    // The hero is the page's one dark surface, with the same rotating wireframe
    // the home page uses; the copy sits above it and the search bar overlaps the
    // edge below it.
    echo '<section class="lv-hero"><div class="lv-hero__scene" aria-hidden="true"><canvas class="lv-hero__canvas" data-three-scene></canvas><span class="lv-hero__glow"></span></div><div class="lv-hero__copy"><span class="lv-hero__eyebrow"><span class="dot" aria-hidden="true"></span>شهر برنامه‌نویس‌ها</span><h1>یک پروفایل برای هر یادگیرنده</h1><p class="lv-hero__lead">پیشرفت واقعی اعضای انجمن را ببین؛ از هر پروفایل می‌توانی گفت‌وگو را شروع کنی.</p><p class="lv-hero__meta">'.($query!=='' ? fa($directory['total']).' نتیجه برای «'.h($query).'»' : fa($directory['total']).' عضو در جامعه').' · مرتب‌شده بر اساس XP</p></div></section>';
    echo '<form class="lv-search" action="'.h(url('learners')).'" method="get" role="search"><label class="sr-only" for="q">جست‌وجوی اعضا</label><div class="lv-search__field"><span class="lv-search__icon" aria-hidden="true">'.$searchIcon.'</span><input id="q" name="q" value="'.h($query).'" maxlength="60" placeholder="نام عضو یا موضوع مهارت، مثل Python" autocomplete="off"></div><button class="lv-search__submit">جست‌وجو</button></form>';
    if (!$directory['learners']) echo '<div class="empty-state lv-empty"><p>عضوی با این مشخصات پیدا نشد. عبارت دیگری را امتحان کنید.</p></div>';
    else {
        echo '<ul class="lv-grid">';
        foreach ($directory['learners'] as $learner) {
            $learnerMedal=is_array($learner['medal'] ?? null) ? $learner['medal'] : null;
            $medalArt=$learnerMedal!==null ? gamification_artwork_url(GAMIFICATION_MEDAL_ARTWORK[(string)$learnerMedal['key']] ?? '') : null;
            $medalMarkup=$medalArt!==null
                ? '<span class="lv-card__medal" title="'.h('مدال مهارت: '.$learnerMedal['title']).'"><img class="lv-card__medal-art" src="'.h($medalArt).'" alt="'.h('مدال '.$learnerMedal['title']).'" width="84" height="84" loading="lazy" decoding="async"><span class="lv-card__medal-name">'.h($learnerMedal['title']).'</span></span>'
                : '';
            echo '<li class="lv-card-item"><a class="lv-card" href="'.h(url('member/'.$learner['id'])).'">'.$medalMarkup.'<span class="lv-card__avatar">'.h(mb_substr($learner['name'] ?: 'ک',0,1)).'</span><strong class="lv-card__name">'.h($learner['name']).'</strong>'.skill_badge($learner['level'],'is-card').'<span class="lv-card__stats"><span class="lv-card__stat"><strong>'.fa($learner['xp']).'</strong><small>XP</small></span><span class="lv-card__stat"><strong>'.fa($learner['completed']).'</strong><small>پروژهٔ تکمیل‌شده</small></span></span></a></li>';
        }
        echo '</ul>';
        echo learner_pager($directory['page'],$directory['pages'],$query);
    }
    echo '</div></main>';
}
