<?php
declare(strict_types=1);

// The Account Settings page and its two dialogs. Everything shown here comes
// from the signed-in member's own record, and every form posts to the account
// endpoints in app.php (profile/account, account/password, account/preferences).
// The dialogs are native <dialog> elements: the edit modal and, as its sibling,
// the profile-image editor. public/assets/profile-image.js drives both.

/**
 * Renders the settings page: account information, preferences, security,
 * subscription, support and legal links, followed by the edit and image
 * editing dialogs.
 */
function account_settings_page(array $me,string $role): void {
    $names=account_profile_names($me);
    $fullName=trim($names['first'].' '.$names['last']);
    if ($fullName==='') $fullName=trim((string)($me['name'] ?? ''));
    $displayName=$fullName!=='' ? $fullName : 'کاربر Noventix';
    $firstName=$names['first']; $lastName=$names['last'];
    $bio=(string)($me['bio'] ?? '');
    $phone=trim((string)($me['phone'] ?? ''));
    $joined=(string)($me['created_at'] ?? '');
    $verified=trim((string)($me['phone_verified_at'] ?? ''))!=='';
    $directoryOn=(int)($me['directory_visible'] ?? 1)!==0;
    $profileOn=(int)($me['profile_visible'] ?? 1)!==0;
    $image=(string)($me['profile_image'] ?? '');
    $hasImage=profile_image_url($image)!=='';
    $roleLabel=$role==='admin' ? 'مدیر پلتفرم' : ($role==='owner' ? 'مالک پلتفرم' : 'یادگیرنده');

    panel_head('تنظیمات حساب','مدیریت اطلاعات حساب، تصویر پروفایل، امنیت و ترجیحات شما.');

    echo '<div class="as-page">';
    echo '<div class="as-col as-col--main">';

    // --- Account information ---------------------------------------------
    echo '<section class="panel-card as-card" aria-labelledby="as-account-title">';
    echo '<header class="as-card__head"><span class="as-eyebrow">حساب</span><h2 id="as-account-title">اطلاعات حساب</h2><p>نام، شمارهٔ موبایل و تصویر پروفایلی که در پنل و جامعه نمایش داده می‌شود.</p></header>';
    echo '<div class="as-identity">';
    echo '<span class="as-identity__avatar" data-account-avatar-current>'.profile_avatar_html($image,$displayName,'profile-avatar as-avatar',96).'</span>';
    echo '<div class="as-identity__meta"><strong class="as-identity__name">'.h($displayName).'</strong>';
    echo '<dl class="as-facts">';
    echo '<div><dt>شمارهٔ موبایل</dt><dd dir="ltr">'.h($phone!=='' ? $phone : 'ثبت نشده').'</dd></div>';
    echo '<div><dt>تاریخ عضویت</dt><dd>'.h($joined!=='' ? jdate($joined) : 'ثبت نشده').'</dd></div>';
    echo '<div><dt>نوع حساب</dt><dd>'.h($roleLabel).'</dd></div>';
    echo '</dl></div>';
    echo '<div class="as-identity__action"><button type="button" class="pp-btn pp-btn--primary" data-account-edit-open>'.panel_icon('pencil',18).'<span>ویرایش حساب</span></button></div>';
    echo '</div></section>';

    // --- Preferences -----------------------------------------------------
    echo '<section class="panel-card as-card" aria-labelledby="as-prefs-title">';
    echo '<header class="as-card__head"><span class="as-eyebrow">ترجیحات</span><h2 id="as-prefs-title">ترجیحات حساب</h2><p>کنترل کن چه کسانی می‌توانند تو را در جامعه پیدا کنند و پروفایل مهارتی‌ات را ببینند.</p></header>';
    echo '<form class="as-form" action="'.h(url('account/preferences')).'" method="post">';
    echo '<input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="return_to" value="dashboard/settings">';
    echo '<label class="as-toggle"><input type="checkbox" name="directory_visible" value="1"'.($directoryOn?' checked':'').'><span class="as-toggle__text"><strong>نمایش در فهرست یادگیرندگان</strong><small>اگر خاموش باشد، نام تو در صفحهٔ «شهر برنامه‌نویس‌ها» و نتایج جست‌وجوی آن دیده نمی‌شود.</small></span></label>';
    echo '<label class="as-toggle"><input type="checkbox" name="profile_visible" value="1"'.($profileOn?' checked':'').'><span class="as-toggle__text"><strong>نمایش پروفایل مهارتی برای دیگران</strong><small>اگر خاموش باشد، صفحهٔ پروفایل مهارتی و فهرست دنبال‌کنندگان برای اعضای دیگر در دسترس نیست؛ خودت همیشه می‌توانی ببینی.</small></span></label>';
    echo '<div class="as-form__actions"><button class="pp-btn pp-btn--primary" type="submit">ذخیرهٔ ترجیحات</button></div>';
    echo '</form></section>';

    // --- Security --------------------------------------------------------
    echo '<section class="panel-card as-card" aria-labelledby="as-security-title">';
    echo '<header class="as-card__head"><span class="as-eyebrow">امنیت</span><h2 id="as-security-title">امنیت حساب</h2><p>رمز عبور را تغییر بده و وضعیت امنیتی حسابت را ببین.</p></header>';
    echo '<dl class="as-facts as-facts--stack">';
    echo '<div><dt>وضعیت شمارهٔ موبایل</dt><dd>'.($verified ? '<span class="as-badge as-badge--ok">'.panel_icon('check',15).' تأییدشده</span>' : '<span class="as-badge as-badge--warn">'.panel_icon('alert',15).' تأییدنشده</span>').'</dd></div>';
    echo '<div><dt>روش ورود</dt><dd>شمارهٔ موبایل و رمز عبور</dd></div>';
    echo '<div><dt>اثر تغییر رمز</dt><dd>ورودهای ذخیره‌شده در دستگاه‌های دیگر باطل می‌شوند.</dd></div>';
    echo '</dl>';
    echo '<details class="as-disclosure"><summary>'.panel_icon('lock',18).'<span>تغییر رمز عبور</span>'.panel_icon('chevron-down',18).'</summary>';
    echo '<form class="as-form as-form--password" action="'.h(url('account/password')).'" method="post">';
    echo '<input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="return_to" value="dashboard/settings">';
    echo '<label class="as-field"><span>رمز عبور فعلی</span><input class="nv-input" type="password" name="current_password" autocomplete="current-password" required></label>';
    echo '<label class="as-field"><span>رمز عبور جدید</span><input class="nv-input" type="password" name="new_password" autocomplete="new-password" required minlength="8" maxlength="72"><small>بین ۸ تا ۷۲ نویسه؛ ترکیبی از حروف، عدد و نماد امن‌تر است.</small></label>';
    echo '<label class="as-field"><span>تکرار رمز عبور جدید</span><input class="nv-input" type="password" name="new_password_confirmation" autocomplete="new-password" required minlength="8" maxlength="72"></label>';
    echo '<div class="as-form__actions"><button class="pp-btn pp-btn--primary" type="submit">تغییر رمز عبور</button></div>';
    echo '</form></details></section>';

    echo '</div>'; // main column

    echo '<div class="as-col as-col--side">';

    // --- Subscription ----------------------------------------------------
    if ($role!=='admin') {
        $state=entitlement_subscription_state($me);
        [$stateLabel]=subscription_state_label((string)$state['state']);
        $planName=PLANS[$state['plan']]['name'] ?? PLANS['free']['name'];
        echo '<section class="panel-card as-card" aria-labelledby="as-sub-title">';
        echo '<header class="as-card__head"><span class="as-eyebrow">اشتراک</span><h2 id="as-sub-title">اشتراک من</h2></header>';
        echo '<dl class="as-facts as-facts--stack">';
        echo '<div><dt>پلن فعلی</dt><dd>'.h($planName).'</dd></div>';
        echo '<div><dt>وضعیت</dt><dd>'.h($stateLabel).'</dd></div>';
        if ($state['expires_at']!==null) echo '<div><dt>پایان دوره</dt><dd>'.h(jdate((string)$state['expires_at'])).'</dd></div>';
        echo '</dl>';
        if (COMMERCE_ENABLED) {
            echo '<div class="as-card__actions">'; linkto('dashboard/subscription','مدیریت اشتراک','pp-btn pp-btn--ghost'); echo '</div>';
        } else {
            echo '<p class="as-note">امکان خرید و تمدید اشتراک در حال حاضر فعال نیست.</p>';
        }
        echo '</section>';
    }

    // --- Support ---------------------------------------------------------
    echo '<section class="panel-card as-card" aria-labelledby="as-support-title">';
    echo '<header class="as-card__head"><span class="as-eyebrow">پشتیبانی</span><h2 id="as-support-title">پشتیبانی</h2><p>برای مشکل حساب، پرداخت یا محتوا یک درخواست ثبت کن تا با سابقهٔ حسابت بررسی شود.</p></header>';
    echo '<div class="as-links">';
    linkto('dashboard/support','درخواست‌های پشتیبانی من','as-link');
    linkto('dashboard/support/new','ثبت درخواست جدید','as-link');
    echo '</div></section>';

    // --- Legal -----------------------------------------------------------
    echo '<section class="panel-card as-card" aria-labelledby="as-legal-title">';
    echo '<header class="as-card__head"><span class="as-eyebrow">قوانین</span><h2 id="as-legal-title">قوانین و حریم خصوصی</h2></header>';
    echo '<div class="as-links">';
    linkto('terms','قوانین و شرایط استفاده','as-link');
    linkto('privacy','سیاست حریم خصوصی','as-link');
    echo '</div></section>';

    echo '</div>'; // side column
    echo '</div>'; // .as-page

    account_edit_dialog($me,$displayName,$firstName,$lastName,$bio,$image,$hasImage);
    account_image_dialog();
}

/**
 * The edit-account modal. It posts once to profile/account: the name and bio
 * fields plus, when the member edited the picture, the editor's cropped data
 * URL (cropped_image) or the remove flag. The hidden user_id is never posted;
 * the endpoint resolves the account from the session.
 */
function account_edit_dialog(array $me,string $displayName,string $firstName,string $lastName,string $bio,string $image,bool $hasImage): void {
    echo '<dialog class="pp-modal as-modal" id="account-edit-dialog" data-account-edit'.($hasImage?' data-account-has-image="1"':'').' aria-labelledby="account-edit-title">';
    echo '<div class="pp-modal__panel">';
    echo '<header class="pp-modal__head"><div><h2 id="account-edit-title">ویرایش حساب</h2><p>نام و تصویر پروفایل را به‌روز کن؛ شمارهٔ موبایل شناسهٔ ورود است و تغییر نمی‌کند.</p></div><button type="button" class="pp-chip-btn" data-account-close aria-label="بستن">'.panel_icon('close',20).'</button></header>';
    echo '<form class="pp-modal__body as-edit" action="'.h(url('profile/account')).'" method="post" data-account-form novalidate>';
    echo '<input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="return_to" value="dashboard/settings">';
    echo '<input type="hidden" name="cropped_image" value="" data-account-cropped><input type="hidden" name="remove_image" value="" data-account-remove>';
    echo '<div class="as-edit__avatar"><span class="as-edit__avatar-preview" data-account-avatar-preview>'.profile_avatar_html($image,$displayName,'profile-avatar as-avatar',96).'</span>';
    echo '<div class="as-edit__avatar-copy"><strong>تصویر پروفایل</strong><small>این تصویر در پنل، پروفایل مهارتی و جامعه یکسان نمایش داده می‌شود.</small><button type="button" class="pp-btn pp-btn--ghost pp-btn--sm" data-account-image-open>'.panel_icon('image',18).'<span>تغییر یا حذف تصویر</span></button></div></div>';
    echo '<div class="as-edit__row">';
    echo '<label class="pp-form-field"><span class="pp-field__label">نام</span><input class="nv-input" name="first_name" value="'.h($firstName).'" required minlength="2" maxlength="50" autocomplete="given-name"></label>';
    echo '<label class="pp-form-field"><span class="pp-field__label">نام خانوادگی</span><input class="nv-input" name="last_name" value="'.h($lastName).'" required minlength="2" maxlength="50" autocomplete="family-name"></label>';
    echo '</div>';
    echo '<label class="pp-form-field"><span class="pp-field__label">معرفی کوتاه <small>(اختیاری)</small></span><textarea class="nv-textarea" name="bio" maxlength="600" rows="4" placeholder="دربارهٔ مسیر یادگیری، علاقه‌مندی‌ها و مهارت‌هایت بنویس...">'.h($bio).'</textarea><span class="nv-field__hint">حداکثر ۶۰۰ نویسه؛ این متن در پروفایل مهارتی تو نمایش داده می‌شود.</span></label>';
    echo '<p class="as-form__message" data-account-message role="alert" hidden></p>';
    echo '<footer class="pp-modal__foot"><button type="button" class="pp-btn pp-btn--ghost" data-account-close>انصراف</button><button type="submit" class="pp-btn pp-btn--primary" data-account-submit>ذخیرهٔ تغییرات</button></footer>';
    echo '</form></div></dialog>';
}

/**
 * The profile-image editor. The member picks a picture from the device, drags
 * it inside the circular frame, zooms and rotates it, and sees the final crop
 * live. "ذخیرهٔ تصویر" hands the 512px data URL back to the edit modal's hidden
 * field; nothing is uploaded until the modal itself is saved.
 */
function account_image_dialog(): void {
    $rotateIcon='<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 11a8 8 0 1 0-2.3 5.7"/><path d="M20 4v7h-7"/></svg>';
    echo '<dialog class="pp-modal as-image-modal" id="account-image-dialog" data-account-image-dialog aria-labelledby="account-image-title">';
    echo '<div class="pp-modal__panel">';
    echo '<header class="pp-modal__head"><div><h2 id="account-image-title">ویرایش تصویر پروفایل</h2><p>تصویر را داخل دایره جابه‌جا کن، بزرگ‌نمایی یا بچرخان؛ پیش‌نمایش نهایی کنار آن دیده می‌شود.</p></div><button type="button" class="pp-chip-btn" data-account-image-close aria-label="بستن">'.panel_icon('close',20).'</button></header>';
    echo '<div class="pp-modal__body as-editor">';
    echo '<input type="file" class="as-visually-hidden" id="account-image-file" accept="image/jpeg,image/png,image/webp" data-account-image-input>';
    echo '<label class="as-editor__pick" for="account-image-file">'.panel_icon('image',22).'<span><strong>انتخاب تصویر از دستگاه</strong><small>JPG، PNG یا WebP · حداکثر ۲ مگابایت · حداقل ۶۴×۶۴ پیکسل</small></span></label>';
    echo '<div class="as-editor__work" data-account-image-stage hidden>';
    echo '<div class="as-editor__crop" data-account-image-crop role="application" tabindex="0" aria-label="ناحیهٔ برش دایره‌ای؛ تصویر را با کشیدن یا کلیدهای جهت جابه‌جا کن"><canvas data-account-image-view></canvas><span class="as-editor__ring" aria-hidden="true"></span></div>';
    echo '<div class="as-editor__side">';
    echo '<div class="as-editor__preview"><span>پیش‌نمایش نهایی</span><canvas data-account-image-preview width="96" height="96" role="img" aria-label="پیش‌نمایش تصویر برش‌خورده"></canvas></div>';
    echo '<div class="as-editor__controls">';
    echo '<div class="as-zoom"><label for="account-image-zoom">بزرگ‌نمایی</label><div class="as-zoom__row"><button type="button" class="as-tool" data-account-image-zoom-out aria-label="کوچک‌تر">−</button><input id="account-image-zoom" type="range" min="100" max="300" step="1" value="100" data-account-image-zoom><button type="button" class="as-tool" data-account-image-zoom-in aria-label="بزرگ‌تر">+</button></div></div>';
    echo '<div class="as-editor__tools"><button type="button" class="pp-btn pp-btn--ghost pp-btn--sm" data-account-image-rotate>'.$rotateIcon.'<span>چرخش ۹۰ درجه</span></button><button type="button" class="pp-btn pp-btn--ghost pp-btn--sm" data-account-image-reset>'.panel_icon('refresh',18).'<span>بازنشانی</span></button></div>';
    echo '</div></div></div>';
    echo '<p class="as-form__message" data-account-image-message role="alert" hidden></p>';
    echo '<footer class="pp-modal__foot as-editor__foot"><button type="button" class="pp-btn pp-btn--ghost as-btn--danger" data-account-image-remove>'.panel_icon('trash',18).'<span>حذف تصویر و نمایش آواتار پیش‌فرض</span></button><span class="as-editor__spacer"></span><button type="button" class="pp-btn pp-btn--ghost" data-account-image-close>انصراف</button><button type="button" class="pp-btn pp-btn--primary" data-account-image-save disabled>ذخیرهٔ تصویر</button></footer>';
    echo '</div></div></dialog>';
}
