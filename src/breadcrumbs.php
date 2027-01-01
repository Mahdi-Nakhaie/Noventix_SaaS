<?php
declare(strict_types=1);

/* One breadcrumb for every section of the site.
 *
 * The trail is derived from the request path, never written by hand inside a
 * page, so every section reads the same way: خانه › بخش › زیربخش › صفحهٔ فعلی.
 * Public pages render it as a full-width trail right under the site header
 * (see head_page() in views.php); the student panel renders the same trail as
 * the first row of its content column, above the top bar, so the bar keeps
 * «پنل من» and the page title. Both use public/assets/breadcrumbs.css.
 */

/** The home glyph shown in the first crumb, on its brand tile. */
function breadcrumb_icon_home(): string {
    return '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M3.5 11.4 12 4l8.5 7.4"/><path d="M5.7 9.9V19a1 1 0 0 0 1 1h3.1v-4.5h4.4V20h3.1a1 1 0 0 0 1-1V9.9"/></svg>';
}

/** The separator between crumbs; it points toward the deeper item (RTL). */
function breadcrumb_icon_chevron(): string {
    return '<svg viewBox="0 0 20 20" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12.4 4.8 7.2 10l5.2 5.2"/></svg>';
}

/** A page title can carry a site suffix (SEO title); the crumb keeps the name. */
function breadcrumb_clean_title(string $title): string {
    foreach ([' | Noventix',' | لغت‌نامهٔ هوش مصنوعی',' · مرکز راهنما'] as $suffix) {
        if ($suffix!=='' && str_ends_with($title,$suffix)) $title=trim(substr($title,0,strlen($title)-strlen($suffix)));
    }
    return trim($title);
}

/** Drops a known leading phrase from a composed title, e.g. «پروفایل مهارتی امیر». */
function breadcrumb_strip_prefix(string $title,string $prefix): string {
    if ($prefix!=='' && str_starts_with($title,$prefix)) return trim(mb_substr($title,mb_strlen($prefix)));
    return trim($title);
}

/**
 * The trail for a path, as a list of ['label' => string, 'href' => string|null, 'home' => bool].
 * The last item is the current page (href null). An empty list means this page
 * should not show a breadcrumb (home, sign-in screens, unknown routes).
 */
function breadcrumb_trail(string $path,string $title=''): array {
    $path=trim($path,'/');
    $title=breadcrumb_clean_title(trim($title));
    $home=['label'=>'خانه','href'=>'','home'=>true];
    $page=static fn(string $label): array => ['label'=>$label,'href'=>null];
    $link=static fn(string $label,string $href): array => ['label'=>$label,'href'=>$href];

    // No trail on the home page or the account entry screens: they are the
    // first step, and a crumb above them would only repeat the header.
    if ($path==='' || in_array($path,['login','register','verify','admin-login'],true)) return [];

    // Learning sections.
    if ($path==='courses') return [$home,$page('دوره‌ها')];
    if ($path==='courses/all') return [$home,$link('دوره‌ها','courses'),$page('همه دوره‌ها')];
    if (str_starts_with($path,'course/')) return [$home,$link('دوره‌ها','courses'),$page($title!=='' ? $title : 'دوره')];

    if ($path==='articles') return [$home,$page('مقاله‌ها')];
    if (str_starts_with($path,'articles/')) return [$home,$link('مقاله‌ها','articles'),$page($title!=='' ? $title : 'مقاله')];

    if ($path==='projects') return [$home,$page('پروژه‌ها')];
    if (str_starts_with($path,'project/')) return [$home,$link('پروژه‌ها','projects'),$page($title!=='' ? $title : 'پروژه')];

    if ($path==='glossary') return [$home,$page('لغت‌نامه')];
    if (str_starts_with($path,'glossary/')) return [$home,$link('لغت‌نامه','glossary'),$page($title!=='' ? $title : 'واژه')];

    // Site pages.
    if ($path==='about') return [$home,$page('درباره ما')];
    if ($path==='contact') return [$home,$page('تماس با ما')];
    if ($path==='business') return [$home,$page('Noventix Business')];
    if ($path==='business/pricing') return [$home,$link('Noventix Business','business'),$page('قیمت‌گذاری سازمانی')];
    if ($path==='help') return [$home,$page('مرکز راهنما')];
    if ($path==='terms') return [$home,$page('قوانین و مقررات')];
    if ($path==='privacy') return [$home,$page('حریم خصوصی')];
    if ($path==='learners') return [$home,$page('جامعه یادگیرندگان')];
    // The cart is a checkout step, not a section: no trail above its title.
    if ($path==='cart') return [];
    if ($path==='payment/continue' || str_starts_with($path,'payment/')) {
        return [$home,$page($title!=='' ? $title : 'پرداخت سفارش')];
    }

    // Community and its public pages.
    if ($path==='community') return [$home,$page('انجمن')];
    if ($path==='community/feed') return [$home,$link('انجمن','community'),$page('فید انجمن')];
    if ($path==='community/rules') return [$home,$link('انجمن','community'),$page('قوانین انجمن')];
    if ($path==='community/notices') return [$home,$link('انجمن','community'),$page('اعلان‌های مدیریتی')];
    if ($path==='community/new') return [$home,$link('انجمن','community'),$page('ایجاد پست')];
    if (preg_match('~^community/post/([1-9][0-9]*)(?:/(edit|delete))?$~D',$path,$match)===1) {
        $trail=[$home,$link('انجمن','community'),$link('فید انجمن','community/feed')];
        $action=$match[2] ?? '';
        if ($action==='') { $trail[]=$page($title!=='' ? $title : 'پست'); return $trail; }
        $trail[]=$link('پست','community/post/'.$match[1]);
        $trail[]=$page($action==='edit' ? 'ویرایش پست' : 'حذف پست');
        return $trail;
    }

    // Member profiles and their two relationship lists. The list title is
    // composed as «دنبال‌کنندگان {نام}», so the name is split back out and
    // linked to the profile it belongs to.
    if (preg_match('~^member/([1-9][0-9]*)(?:/(followers|following))?$~D',$path,$match)===1) {
        $id=$match[1];
        $action=$match[2] ?? '';
        if ($action==='') {
            $name=breadcrumb_strip_prefix($title,'پروفایل مهارتی ');
            return [$home,$link('جامعه یادگیرندگان','learners'),$page($name!=='' ? $name : 'پروفایل مهارتی')];
        }
        $prefix=$action==='followers' ? 'دنبال‌کنندگان ' : 'دنبال‌شده‌های ';
        $name=breadcrumb_strip_prefix($title,$prefix);
        $trail=[$home,$link('جامعه یادگیرندگان','learners')];
        if ($name!=='') $trail[]=$link($name,'member/'.$id);
        $trail[]=$page($action==='followers' ? 'دنبال‌کنندگان' : 'دنبال‌شده‌ها');
        return $trail;
    }

    return [];
}

/** Renders one trail with the shared markup; variants only add wrapper classes. */
function breadcrumb_markup(array $trail,string $trailClass='',string $crumbClass='',bool $liveCurrent=false): string {
    // Hidden for now at the owner's request: no page prints a trail until the
    // breadcrumb design is revisited. The trail builder above is untouched.
    return '';
    $total=count($trail);
    if ($total<2) return '';
    $html='<div class="nx-trail'.($trailClass!==''?' '.$trailClass:'').'"><nav class="nx-crumb'.($crumbClass!==''?' '.$crumbClass:'').'" aria-label="مسیر صفحه"><ol class="nx-crumb__list">';
    foreach ($trail as $index=>$item) {
        if ($index>0) $html.='<li class="nx-crumb__sep" aria-hidden="true">'.breadcrumb_icon_chevron().'</li>';
        $label=(string)$item['label'];
        $current=$index===$total-1 || !isset($item['href']) || $item['href']===null;
        if (!empty($item['home'])) {
            $html.='<li class="nx-crumb__item nx-crumb__item--home"><a class="nx-crumb__home" href="'.h(url((string)$item['href'])).'" aria-label="خانه"><span class="nx-crumb__home-icon" aria-hidden="true">'.breadcrumb_icon_home().'</span><span class="nx-crumb__home-text" aria-hidden="true">'.h($label).'</span></a></li>';
        } elseif (!$current) {
            $html.='<li class="nx-crumb__item"><a class="nx-crumb__link" href="'.h(url((string)$item['href'])).'" title="'.h($label).'">'.h($label).'</a></li>';
        } else {
            $live=$liveCurrent ? ' data-pn-trail-current' : '';
            $html.='<li class="nx-crumb__item nx-crumb__item--current"><span class="nx-crumb__current" aria-current="page" title="'.h($label).'"><span class="nx-crumb__mark" aria-hidden="true"></span><span class="nx-crumb__current-text"'.$live.'>'.h($label).'</span></span></li>';
        }
    }
    return $html.'</ol></nav></div>';
}

/** Renders the public breadcrumb band, or an empty string when the trail is empty. */
function breadcrumb_view(string $path,string $title=''): string {
    return breadcrumb_markup(breadcrumb_trail($path,$title),'','container');
}

/** Renders the student panel trail: خانه › پنل من › [current page]. */
function breadcrumb_panel_view(string $path,string $label): string {
    $path=trim($path,'/');
    $label=trim($label);
    $home=['label'=>'خانه','href'=>'','home'=>true];
    if ($label==='' || $label==='پنل من') {
        return breadcrumb_markup([$home,['label'=>'پنل من','href'=>null]],'nx-trail--panel','nx-crumb--panel',true);
    }
    return breadcrumb_markup([$home,['label'=>'پنل من','href'=>'dashboard'],['label'=>$label,'href'=>null]],'nx-trail--panel','nx-crumb--panel',true);
}
