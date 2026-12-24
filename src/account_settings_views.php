<?php
declare(strict_types=1);

// The Account Settings page and its dialogs: edit account, change password,
// the profile-image editor and the delete-account flow. Everything shown here
// comes from the signed-in member's own record, and every form posts to the
// account endpoints in app.php (profile/account, profile/image,
// profile/image/remove, account/password, account/delete). The dialogs are
// native <dialog> elements; public/assets/profile-image.js drives them.

/** The red warning mark shared by the destructive confirmation cards. */
function account_delete_mark(): string {
    return '<span class="cp-dialog__mark" aria-hidden="true"><svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16"/><path d="M9.5 7V4.6a1 1 0 0 1 1-1h3a1 1 0 0 1 1 1V7"/><path d="M18.5 7l-1 12.4a1.6 1.6 0 0 1-1.6 1.5H8.1a1.6 1.6 0 0 1-1.6-1.5L5.5 7"/><path d="M10.2 11v5.6M13.8 11v5.6"/></svg></span>';
}

/**
 * Renders the settings page: account information, the profile image card,
 * account security and (for learners) deleting the account in the main
 * column; subscription, community links, support and legal links in the side
 * column. The dialogs follow.
 */
function account_settings_page(array $me,string $role): void {
    $names=account_profile_names($me);
    $fullName=trim($names['first'].' '.$names['last']);
    if ($fullName==='') $fullName=trim((string)($me['name'] ?? ''));
    $displayName=$fullName!=='' ? $fullName : 'کاربر Noventix';
    $firstName=$names['first']; $lastName=$names['last'];
    $bio=(string)($me['bio'] ?? '');
    $email=trim((string)($me['email'] ?? ''));
    $phone=trim((string)($me['phone'] ?? ''));
    $phoneLabel=$phone!=='' ? fa($phone) : 'ثبت نشده';
    $joined=(string)($me['created_at'] ?? '');
    $image=(string)($me['profile_image'] ?? '');
    $hasImage=profile_image_url($image)!=='';
    $roleLabel=$role==='admin' ? 'مدیر پلتفرم' : ($role==='owner' ? 'مالک پلتفرم' : 'یادگیرنده');

    panel_head('تنظیمات حساب','');

    echo '<div class="as-page">';
    echo '<div class="as-col as-col--main">';

    // --- Account information ---------------------------------------------
    // Stacked rows, label on the right and value on the left, the same rhythm
    // as the "اشتراک من" card. The edit button sits with the heading itself.
    echo '<section class="panel-card as-card" aria-labelledby="as-account-title">';
    echo '<header class="as-card__head as-card__head--row"><h2 id="as-account-title">اطلاعات حساب</h2>';
    echo '<button type="button" class="pp-btn pp-btn--primary pp-btn--sm" data-account-edit-open>'.panel_icon('pencil',18).'<span>ویرایش حساب</span></button></header>';
    echo '<dl class="as-facts as-facts--stack">';
    echo '<div><dt>نام و نام خانوادگی</dt><dd>'.h($displayName).'</dd></div>';
    echo '<div><dt>ایمیل</dt><dd>'.($email!=='' ? '<span dir="ltr">'.h($email).'</span>' : 'ثبت نشده').'</dd></div>';
    echo '<div><dt>شمارهٔ موبایل</dt><dd>'.h($phoneLabel).'</dd></div>';
    echo '<div><dt>تاریخ عضویت</dt><dd>'.h($joined!=='' ? jdate($joined) : 'ثبت نشده').'</dd></div>';
    echo '<div><dt>نوع حساب</dt><dd>'.h($roleLabel).'</dd></div>';
    echo '</dl></section>';

    // --- Profile image ---------------------------------------------------
    // Its own card: the current picture on the right, the edit action on the
    // left, which opens the circular cropper dialog.
    echo '<section class="panel-card as-card" aria-labelledby="as-photo-title">';
    echo '<header class="as-card__head"><h2 id="as-photo-title">تصویر پروفایل</h2></header>';
    echo '<div class="as-photo">';
    echo '<span class="as-photo__avatar" data-account-photo>'.profile_avatar_html($image,$displayName,'profile-avatar as-avatar',96).'</span>';
    echo '<div class="as-photo__action"><button type="button" class="pp-btn pp-btn--ghost" data-account-image-open>'.panel_icon('image',18).'<span>ویرایش تصویر پروفایل</span></button></div>';
    echo '</div></section>';

    // --- Security --------------------------------------------------------
    // One entry only: changing the password happens in its own dialog.
    echo '<section class="panel-card as-card" aria-labelledby="as-security-title">';
    echo '<header class="as-card__head"><h2 id="as-security-title">امنیت حساب</h2></header>';
    echo '<button type="button" class="as-link as-link--button" data-account-password-open>'.panel_icon('lock',18).'<span>تغییر رمز عبور</span></button>';
    echo '</section>';

    echo '</div>'; // main column

    echo '<div class="as-col as-col--side">';

    // --- Subscription ----------------------------------------------------
    if ($role!=='admin') {
        $state=entitlement_subscription_state($me);
        [$stateLabel]=subscription_state_label((string)$state['state']);
        $planName=PLANS[$state['plan']]['name'] ?? PLANS['free']['name'];
        echo '<section class="panel-card as-card" aria-labelledby="as-sub-title">';
        echo '<header class="as-card__head"><h2 id="as-sub-title">اشتراک من</h2></header>';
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

    // --- Community: messages and the learners directory ------------------
    echo '<section class="panel-card as-card" aria-labelledby="as-community-title">';
    echo '<header class="as-card__head"><h2 id="as-community-title">جامعه و پیام‌ها</h2></header>';
    echo '<div class="as-links">';
    linkto('messages','پیام‌های من','as-link');
    linkto('learners','جامعه یادگیرندگان','as-link');
    echo '</div></section>';

    // --- Support ---------------------------------------------------------
    echo '<section class="panel-card as-card" aria-labelledby="as-support-title">';
    echo '<header class="as-card__head"><h2 id="as-support-title">پشتیبانی</h2><p>برای مشکل حساب، پرداخت یا محتوا یک درخواست ثبت کن تا با سابقهٔ حسابت بررسی شود.</p></header>';
    echo '<div class="as-links">';
    linkto('dashboard/support','درخواست‌های پشتیبانی من','as-link');
    linkto('dashboard/support/new','ثبت درخواست جدید','as-link');
    echo '</div></section>';

    // --- Legal -----------------------------------------------------------
    echo '<section class="panel-card as-card" aria-labelledby="as-legal-title">';
    echo '<header class="as-card__head"><h2 id="as-legal-title">قوانین و حریم خصوصی</h2></header>';
    echo '<div class="as-links">';
    linkto('terms','قوانین و شرایط استفاده','as-link');
    linkto('privacy','سیاست حریم خصوصی','as-link');
    echo '</div></section>';

    echo '</div>'; // side column

    // --- Delete the account (learners only) ------------------------------
    // The button opens a confirmation card first; only its "continue" opens
    // the password + confirmation-phrase form that posts to account/delete.
    // It lives after both columns so on a narrow screen it is the last box.
    if ($role==='student') {
        echo '<section class="panel-card as-card as-card--danger" aria-labelledby="as-delete-title">';
        echo '<header class="as-card__head"><h2 id="as-delete-title">حذف کامل حساب</h2><p>حساب، پروفایل مهارتی، پروژه‌ها، پیشرفت آموزشی، پست‌ها، پاسخ‌ها، پیام‌ها و اطلاعات وابستهٔ شما برای همیشه حذف می‌شوند. ابتدا اجراها و دانلودهای فعال میزکار را متوقف کنید. این کار برگشت‌پذیر نیست.</p></header>';
        echo '<button type="button" class="pp-btn as-btn--danger-outline" data-account-delete-open>'.panel_icon('trash',18).'<span>حذف کامل حساب</span></button>';
        echo '</section>';
    }

    echo '</div>'; // .as-page

    account_edit_dialog($me,$displayName,$firstName,$lastName,$bio,$email);
    account_password_dialog();
    account_image_dialog($image);
    if ($role==='student') {
        account_delete_confirm_dialog();
        account_delete_dialog();
    }
}

/**
 * The edit-account modal. It posts once to profile/account: the first and last
 * name, the optional email and the optional bio. The profile picture has its
 * own card and dialog, so it is not part of this form. The hidden user_id is
 * never posted; the endpoint resolves the account from the session.
 */
function account_edit_dialog(array $me,string $displayName,string $firstName,string $lastName,string $bio,string $email=''): void {
    echo '<dialog class="pp-modal as-modal" id="account-edit-dialog" data-account-edit aria-labelledby="account-edit-title">';
    echo '<div class="pp-modal__panel">';
    echo '<header class="pp-modal__head"><div><h2 id="account-edit-title">ویرایش حساب</h2><p>نام، ایمیل و معرفی کوتاه را به‌روز کن؛ شمارهٔ موبایل شناسهٔ ورود است و تغییر نمی‌کند.</p></div><button type="button" class="pp-chip-btn" data-account-close aria-label="بستن">'.panel_icon('close',20).'</button></header>';
    echo '<form class="pp-modal__body as-edit" action="'.h(url('profile/account')).'" method="post" data-account-form novalidate>';
    echo '<input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="return_to" value="dashboard/settings">';
    echo '<div class="as-edit__row">';
    echo '<label class="pp-form-field"><span class="pp-field__label">نام</span><input class="nv-input" name="first_name" value="'.h($firstName).'" required minlength="2" maxlength="50" autocomplete="given-name"></label>';
    echo '<label class="pp-form-field"><span class="pp-field__label">نام خانوادگی</span><input class="nv-input" name="last_name" value="'.h($lastName).'" required minlength="2" maxlength="50" autocomplete="family-name"></label>';
    echo '</div>';
    echo '<label class="pp-form-field"><span class="pp-field__label">ایمیل <small>(اختیاری)</small></span><input class="nv-input" type="email" dir="ltr" name="email" value="'.h($email).'" maxlength="254" autocomplete="email" placeholder="you@example.com"><span class="nv-field__hint">اختیاری است؛ اگر وارد کنی فقط برای ارتباط دربارهٔ حسابت استفاده می‌شود و برای ورود لازم نیست.</span></label>';
    echo '<label class="pp-form-field"><span class="pp-field__label">معرفی کوتاه <small>(اختیاری)</small></span><textarea class="nv-textarea" name="bio" maxlength="600" rows="4" placeholder="دربارهٔ مسیر یادگیری، علاقه‌مندی‌ها و مهارت‌هایت بنویس...">'.h($bio).'</textarea><span class="nv-field__hint">حداکثر ۶۰۰ نویسه؛ این متن در پروفایل مهارتی تو نمایش داده می‌شود.</span></label>';
    echo '<p class="as-form__message" data-account-message role="alert" hidden></p>';
    echo '<footer class="pp-modal__foot"><button type="button" class="pp-btn pp-btn--ghost" data-account-close>انصراف</button><button type="submit" class="pp-btn pp-btn--primary" data-account-submit>ذخیرهٔ تغییرات</button></footer>';
    echo '</form></div></dialog>';
}

/**
 * The change-password dialog, opened from the security card. It posts to
 * account/password, which verifies the current password before replacing it.
 */
function account_password_dialog(): void {
    echo '<dialog class="pp-modal as-password-modal" id="account-password-dialog" data-account-password-dialog aria-labelledby="account-password-title">';
    echo '<div class="pp-modal__panel">';
    echo '<header class="pp-modal__head"><div><h2 id="account-password-title">تغییر رمز عبور</h2></div><button type="button" class="pp-chip-btn" data-account-password-close aria-label="بستن">'.panel_icon('close',20).'</button></header>';
    echo '<form class="pp-modal__body as-form" action="'.h(url('account/password')).'" method="post" data-account-password-form novalidate>';
    echo '<input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="return_to" value="dashboard/settings">';
    echo '<label class="as-field"><span>رمز عبور فعلی</span><input class="nv-input" type="password" name="current_password" autocomplete="current-password" required></label>';
    echo '<label class="as-field"><span>رمز عبور جدید</span><input class="nv-input" type="password" name="new_password" autocomplete="new-password" required minlength="8" maxlength="72"><small>بین ۸ تا ۷۲ نویسه؛ ترکیبی از حروف، عدد و نماد امن‌تر است.</small></label>';
    echo '<label class="as-field"><span>تکرار رمز عبور جدید</span><input class="nv-input" type="password" name="new_password_confirmation" autocomplete="new-password" required minlength="8" maxlength="72"></label>';
    echo '<p class="as-form__message" data-account-password-message role="alert" hidden></p>';
    echo '<footer class="pp-modal__foot"><button type="button" class="pp-btn pp-btn--ghost" data-account-password-close>انصراف</button><button type="submit" class="pp-btn pp-btn--primary" data-account-password-submit>تغییر رمز عبور</button></footer>';
    echo '</form></div></dialog>';
}

/**
 * The profile-image editor. The member picks a picture from the device, drags
 * it inside the circular frame, zooms and rotates it, and sees the final crop
 * live. "ذخیرهٔ تصویر" posts the 512px data URL straight to profile/image,
 * where the server re-encodes it to a compressed WebP. "حذف تصویر" first asks
 * for confirmation in the same warning card the delete-post dialog uses and
 * then posts to profile/image/remove to restore the default avatar.
 */
function account_image_dialog(string $image=''): void {
    $currentUrl=profile_image_url($image);
    $hasImage=$currentUrl!=='';
    $rotateIcon='<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 11a8 8 0 1 0-2.3 5.7"/><path d="M20 4v7h-7"/></svg>';
    echo '<dialog class="pp-modal as-image-modal" id="account-image-dialog" data-account-image-dialog'
        .($hasImage ? ' data-account-has-image="1" data-account-current-image="'.h($currentUrl).'"' : '')
        .' aria-labelledby="account-image-title">';
    echo '<div class="pp-modal__panel">';
    echo '<header class="pp-modal__head"><div><h2 id="account-image-title">ویرایش تصویر پروفایل</h2><p>تصویر را داخل دایره جابه‌جا کن، بزرگ‌نمایی یا بچرخان؛ پیش‌نمایش نهایی کنار آن دیده می‌شود.</p></div><button type="button" class="pp-chip-btn" data-account-image-close aria-label="بستن">'.panel_icon('close',20).'</button></header>';
    echo '<form class="pp-modal__body as-editor" action="'.h(url('profile/image')).'" method="post" data-account-image-form novalidate>';
    echo '<input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="return_to" value="dashboard/settings">';
    echo '<input type="hidden" name="cropped_image" value="" data-account-image-cropped>';
    echo '<input type="file" class="as-visually-hidden" id="account-image-file" accept="image/*" data-account-image-input>';
    echo '<label class="as-editor__pick" for="account-image-file">'.panel_icon('image',22).'<span><strong>انتخاب تصویر از دستگاه</strong><small>JPG، PNG یا WebP · حداکثر ۲۵ مگابایت · حداقل ۶۴×۶۴ پیکسل</small></span></label>';
    echo '<div class="as-editor__work" data-account-image-stage hidden>';
    echo '<div class="as-editor__crop" data-account-image-crop role="application" tabindex="0" aria-label="ناحیهٔ برش دایره‌ای؛ تصویر را با کشیدن یا کلیدهای جهت جابه‌جا کن"><canvas data-account-image-view></canvas><span class="as-editor__ring" aria-hidden="true"></span></div>';
    echo '<div class="as-editor__side">';
    echo '<div class="as-editor__preview"><span>پیش‌نمایش نهایی</span><canvas data-account-image-preview width="96" height="96" role="img" aria-label="پیش‌نمایش تصویر برش‌خورده"></canvas></div>';
    echo '<div class="as-editor__controls">';
    echo '<div class="as-zoom"><label for="account-image-zoom">بزرگ‌نمایی</label><div class="as-zoom__row"><button type="button" class="as-tool" data-account-image-zoom-out aria-label="کوچک‌تر">−</button><input id="account-image-zoom" type="range" min="100" max="300" step="1" value="100" data-account-image-zoom><button type="button" class="as-tool" data-account-image-zoom-in aria-label="بزرگ‌تر">+</button></div></div>';
    echo '<div class="as-editor__tools"><button type="button" class="pp-btn pp-btn--ghost pp-btn--sm" data-account-image-rotate>'.$rotateIcon.'<span>چرخش ۹۰ درجه</span></button><button type="button" class="pp-btn pp-btn--ghost pp-btn--sm" data-account-image-reset>'.panel_icon('refresh',18).'<span>بازنشانی</span></button></div>';
    echo '</div></div></div>';
    echo '<p class="as-form__message" data-account-image-message role="alert" hidden></p>';
    echo '<footer class="pp-modal__foot as-editor__foot"><button type="button" class="pp-btn pp-btn--ghost as-btn--danger" data-account-image-remove'.($hasImage?'':' disabled').'>'.panel_icon('trash',18).'<span>حذف تصویر و نمایش آواتار پیش‌فرض</span></button><span class="as-editor__spacer"></span><button type="button" class="pp-btn pp-btn--ghost" data-account-image-close>انصراف</button><button type="submit" class="pp-btn pp-btn--primary" data-account-image-save disabled>ذخیرهٔ تصویر</button></footer>';
    echo '</form>';
    // A separate form so removing the picture goes to its own endpoint once
    // the confirmation card is accepted.
    echo '<form id="account-image-remove-form" action="'.h(url('profile/image/remove')).'" method="post" data-account-image-remove-form hidden>';
    echo '<input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="return_to" value="dashboard/settings">';
    echo '</form></div></dialog>';

    // The confirmation card in front of removing the picture: the same warning
    // popup the post-delete and cart-clear dialogs use. Its red button submits
    // the hidden remove form above.
    echo '<dialog class="cp-dialog cp-dialog--delete" id="account-image-remove-confirm" data-account-image-remove-confirm data-account-confirm aria-labelledby="account-image-remove-title" aria-describedby="account-image-remove-note">';
    echo '<div class="cp-dialog__body">'.account_delete_mark();
    echo '<h2 id="account-image-remove-title">آیا از حذف تصویر پروفایل مطمئنید؟</h2>';
    echo '<p class="cp-dialog__note" id="account-image-remove-note">تصویر پروفایل حذف می‌شود و آواتار پیش‌فرض نمایش داده می‌شود.</p>';
    echo '<div class="cp-dialog__actions"><button type="submit" form="account-image-remove-form" class="cp-btn cp-btn--danger" data-account-image-remove-confirm>حذف تصویر</button><button type="button" class="cp-btn cp-btn--ghost" data-account-image-remove-cancel>انصراف</button></div>';
    echo '</div></dialog>';
}

/**
 * The warning card in front of deleting the whole account. "ادامه" closes it
 * and opens the form dialog; nothing is posted from this card.
 */
function account_delete_confirm_dialog(): void {
    echo '<dialog class="cp-dialog cp-dialog--delete" id="account-delete-confirm" data-account-delete-confirm data-account-confirm aria-labelledby="account-delete-confirm-title" aria-describedby="account-delete-confirm-note">';
    echo '<div class="cp-dialog__body">'.account_delete_mark();
    echo '<h2 id="account-delete-confirm-title">آیا از حذف کامل حساب مطمئنید؟</h2>';
    echo '<p class="cp-dialog__note" id="account-delete-confirm-note">حساب، پروفایل مهارتی، پروژه‌ها، پیشرفت آموزشی، پست‌ها، پاسخ‌ها و پیام‌ها برای همیشه حذف می‌شوند. این کار برگشت‌پذیر نیست.</p>';
    echo '<div class="cp-dialog__actions"><button type="button" class="cp-btn cp-btn--danger" data-account-delete-proceed>ادامه و حذف حساب</button><button type="button" class="cp-btn cp-btn--ghost" data-account-delete-cancel>انصراف</button></div>';
    echo '</div></dialog>';
}

/**
 * The final delete-account dialog: current password plus the typed phrase
 * «حذف حساب». It posts to account/delete, which re-checks both on the server.
 */
function account_delete_dialog(): void {
    echo '<dialog class="pp-modal as-modal as-delete-modal" id="account-delete-dialog" data-account-delete-dialog aria-labelledby="account-delete-title">';
    echo '<div class="pp-modal__panel">';
    echo '<header class="pp-modal__head"><div><h2 id="account-delete-title">حذف کامل حساب</h2><p>برای تأیید نهایی، رمز عبور فعلی و عبارت «حذف حساب» را وارد کن.</p></div><button type="button" class="pp-chip-btn" data-account-delete-close aria-label="بستن">'.panel_icon('close',20).'</button></header>';
    echo '<form class="pp-modal__body as-form" action="'.h(url('account/delete')).'" method="post" data-account-delete-form novalidate>';
    echo '<input type="hidden" name="csrf" value="'.h(csrf()).'">';
    echo '<label class="as-field"><span>رمز عبور فعلی</span><input class="nv-input" type="password" name="password" dir="ltr" autocomplete="current-password" required></label>';
    echo '<label class="as-field"><span>برای تأیید، عبارت «حذف حساب» را بنویسید</span><input class="nv-input" name="confirmation" autocomplete="off" placeholder="حذف حساب" required></label>';
    echo '<p class="as-form__message" data-account-delete-message role="alert" hidden></p>';
    echo '<footer class="pp-modal__foot"><button type="button" class="pp-btn pp-btn--ghost" data-account-delete-close>انصراف</button><button type="submit" class="pp-btn as-btn--danger-solid" data-account-delete-submit>حذف دائمی حساب و اطلاعات من</button></footer>';
    echo '</form></div></dialog>';
}
