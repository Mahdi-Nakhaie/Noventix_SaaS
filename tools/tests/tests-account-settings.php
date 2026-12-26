<?php
declare(strict_types=1);

/* Account settings and profile management: schema, image pipeline, account
 * updates, password changes, visibility preferences and the rendered page.
 *
 * Runs on a throwaway database built from the deployed schema plus every
 * migration (tools/tests/run.sh). Image files are the only thing written to
 * disk — always into public/uploads/profiles with a server-generated name —
 * and every file this suite creates is removed again on shutdown, so the
 * staging uploads directory is left exactly as it was found.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix-staging');
putenv('DB_DSN=sqlite:'.(getenv('ACCOUNT_DB') ?: '/tmp/nv-accounts/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';

$pass=0; $fail=0;
function ok(bool $condition,string $label): void {
    global $pass,$fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label\n"; }
}
function same($got,$want,string $label): void {
    ok($got===$want,$label.($got===$want ? '' : ' — got '.var_export($got,true).', expected '.var_export($want,true)));
}
function render(callable $view): string {
    ob_start();
    try { $view(); } finally { $html=ob_get_clean(); }
    return (string)$html;
}

$createdFiles=[];
function track_image(?string $name): ?string {
    global $createdFiles;
    if ($name!==null && profile_image_valid_name($name)) $createdFiles[]=$name;
    return $name;
}
register_shutdown_function(static function () use (&$createdFiles): void {
    foreach (array_unique($createdFiles) as $name) {
        if (profile_image_valid_name($name)) @unlink(profile_image_directory().'/'.$name);
    }
});

function png_bytes(int $w,int $h): string {
    $im=imagecreatetruecolor($w,$h);
    $color=imagecolorallocate($im,0x6A,0x0D,0xAD);
    imagefilledrectangle($im,0,0,$w-1,$h-1,$color);
    ob_start(); imagepng($im); $raw=(string)ob_get_clean(); imagedestroy($im);
    return $raw;
}
function jpeg_bytes(int $w,int $h): string {
    $im=imagecreatetruecolor($w,$h);
    $color=imagecolorallocate($im,0x20,0x90,0x60);
    imagefilledrectangle($im,0,0,$w-1,$h-1,$color);
    ob_start(); imagejpeg($im,null,90); $raw=(string)ob_get_clean(); imagedestroy($im);
    return $raw;
}
function data_url(string $mime,string $raw): string {
    return 'data:'.$mime.';base64,'.base64_encode($raw);
}

$phoneSeq=0;
function make_user(string $name,string $role='student',string $password=''): int {
    global $phoneSeq;
    $phoneSeq++;
    q('INSERT INTO users(name,phone,role,password_hash,phone_verified_at,created_at) VALUES (?,?,?,?,?,?)',[
        $name,'09995'.str_pad((string)$phoneSeq,6,'0',STR_PAD_LEFT),$role,$password!=='' ? password_hash($password,PASSWORD_DEFAULT) : '',time(),'2026-01-15 10:00:00',
    ]);
    return (int)db()->lastInsertId();
}
function fresh_user(int $id): array {
    return (array)q('SELECT * FROM users WHERE id=?',[$id])->fetch();
}

/* ---------------------------------------------------------------- schema */
echo "\nmigration 046 adds the account columns without touching existing rows\n";
{
    $columns=array_column(db()->query('PRAGMA table_info(users)')->fetchAll(),'name');
    foreach (['first_name','last_name','directory_visible','profile_visible','email'] as $column) {
        ok(in_array($column,$columns,true),'users.'.$column.' exists after the migrations run');
    }
    $legacy=make_user('مریم احمدی');
    $row=fresh_user($legacy);
    same((string)$row['first_name'],'','existing accounts start with an empty first_name');
    same((int)$row['directory_visible'],1,'directory_visible defaults to on');
    same((int)$row['profile_visible'],1,'profile_visible defaults to on');
    same((string)$row['email'],'','migration 047: existing accounts start with an empty optional email');
    $names=account_profile_names($row);
    same($names,['first'=>'مریم','last'=>'احمدی'],'the legacy single name is split lazily for the editor');
    same(account_split_name('  علی   رضا  محمدی '),['علی','رضا محمدی'],'the split keeps the rest of the name together');
}

/* -------------------------------------------------------------- avatars */
echo "\nthe avatar markup has one canonical form\n";
{
    $plain=profile_avatar_html('', 'سارا', 'profile-avatar');
    ok(str_contains($plain,'>س<') && !str_contains($plain,'<img'),'no picture shows the name initial, not an image');
    $name=str_repeat('a',32).'.webp';
    $with=profile_avatar_html($name,'سارا','profile-avatar',96);
    ok(str_contains($with,'has-image') && str_contains($with,'<img src="/uploads/profiles/'.$name.'"'),'a stored picture renders as one img pointing at the canonical upload URL');
    ok(str_contains($with,'width="96" height="96"'),'the requested size is passed through');
    $bad=profile_avatar_html('../../config/app.php','سارا','profile-avatar');
    ok(!str_contains($bad,'<img'),'a path that is not a server-generated profile name never becomes an image URL');
    same(profile_image_url(strtoupper($name)),'','profile_image_url only accepts lower hex names');
}

/* ------------------------------------------------------------- validation */
echo "\nimage bytes are validated by content, not by name\n";
{
    $error=null;
    ok(profile_image_encode('<?php system($_GET[0]); ?>',$error)===null,'a PHP script dressed as an upload is refused');
    ok($error!==null && str_contains($error,'JPG'),'the refusal names the accepted formats');

    $error=null;
    ok(profile_image_encode(str_repeat('a',PROFILE_IMAGE_MAX_BYTES+1),$error)===null && $error!==null,'a payload over 2 MB is refused');
    ok(str_contains((string)$error,'۲ مگابایت'),'the size refusal explains the limit');

    $error=null;
    ok(profile_image_encode(png_bytes(32,32),$error)===null && str_contains((string)$error,'۶۴'),'an image smaller than 64 px is refused');
    $error=null;
    ok(profile_image_encode(png_bytes(4200,80),$error)===null && str_contains((string)$error,'۴۰۹۶'),'an image wider than 4096 px is refused');

    $error=null;
    $webp=profile_image_encode(png_bytes(300,180),$error);
    ok(is_string($webp) && $error===null,'a valid PNG is accepted');
    $info=is_string($webp) ? getimagesizefromstring($webp) : false;
    ok(is_array($info) && $info[0]===512 && $info[1]===512,'the stored picture is one consistent 512x512 square');
    same(is_array($info) ? (string)$info['mime'] : '', 'image/webp','the stored format is WebP');
    ok(is_string($webp) && str_starts_with($webp,'RIFF') && substr($webp,8,4)==='WEBP','the bytes really are a WebP container, not a renamed file');

    $error=null;
    ok(is_string(profile_image_encode(jpeg_bytes(120,200),$error)),'a JPEG is accepted too');
}

echo "\nthe editor's cropped data URL is checked before it is decoded\n";
{
    $error=null;
    $raw=profile_image_raw_from_post(['cropped_image'=>data_url('image/jpeg',jpeg_bytes(100,100))],[],$error);
    ok($raw!==null && $error===null && strlen($raw)>0,'a valid data URL yields the raw image bytes');
    $error=null;
    ok(profile_image_raw_from_post(['cropped_image'=>'data:text/html;base64,'.base64_encode('<script>')],[],$error)===null && $error!==null,'a non-image data URL is refused');
    $error=null;
    ok(profile_image_raw_from_post(['cropped_image'=>'data:image/png;base64,@@@'],[],$error)===null && $error!==null,'malformed base64 is refused');
    $error=null;
    ok(profile_image_raw_from_post([],[],$error)===null && $error===null,'no picture submitted is not an error by itself');
    $error=null;
    ok(profile_image_raw_from_post(['profile_image'=>'x'],[],$error)===null && $error===null,'a posted field without a file is ignored, never treated as bytes');
}

/* ------------------------------------------------------- store / replace */
echo "\nreplacing and deleting a picture keeps the old one until the new one is safe\n";
{
    $user=make_user('نگار رضایی');
    $first=track_image(profile_image_replace($user,'',png_bytes(200,200),$error));
    ok(is_string($first) && profile_image_valid_name($first),'the saved picture has a server-generated 32-hex name');
    ok(is_file(profile_image_directory().'/'.$first),'the file exists under public/uploads/profiles');
    same((string)q('SELECT profile_image FROM users WHERE id=?',[$user])->fetchColumn(),$first,'the one canonical users.profile_image column points at it');

    $error=null;
    ok(profile_image_replace($user,$first,'not an image',$error)===null && $error!==null,'an invalid replacement fails');
    ok(is_file(profile_image_directory().'/'.$first),'the failed replacement leaves the existing picture on disk');
    same((string)q('SELECT profile_image FROM users WHERE id=?',[$user])->fetchColumn(),$first,'and the account still points at it');

    $second=track_image(profile_image_replace($user,$first,png_bytes(240,160),$error));
    ok(is_string($second) && $second!==$first,'a valid replacement gets a new name');
    ok(is_file(profile_image_directory().'/'.$second),'the new file is present');
    ok(!is_file(profile_image_directory().'/'.$first),'the old file is removed only after the new one is stored');
    same((string)q('SELECT profile_image FROM users WHERE id=?',[$user])->fetchColumn(),$second,'the column now points at the new file');

    ok(profile_image_remove($user,$second),'removing the picture succeeds');
    ok(!is_file(profile_image_directory().'/'.$second),'the removed file is deleted');
    same((string)q('SELECT profile_image FROM users WHERE id=?',[$user])->fetchColumn(),'','the column is empty so the default avatar is shown');
}

/* ---------------------------------------------------- account form update */
echo "\nthe account form validates names before it touches the picture\n";
{
    $user=make_user('سارا');
    $before=track_image(profile_image_replace($user,'',png_bytes(128,128),$error));

    $error=null;
    ok(!account_update_profile(fresh_user($user),['first_name'=>'س','last_name'=>'احمدی'],[],$error),'a one-letter first name is refused');
    ok($error!==null,'the refusal carries a message');
    same((string)q('SELECT profile_image FROM users WHERE id=?',[$user])->fetchColumn(),$before,'the existing picture is untouched by a failed save');
    same((string)q('SELECT name FROM users WHERE id=?',[$user])->fetchColumn(),'سارا','the stored name is untouched too');

    $error=null;
    $badCropped=data_url('image/png',str_repeat('x',1200));
    ok(!account_update_profile(fresh_user($user),['first_name'=>'سارا','last_name'=>'احمدی','bio'=>'سلام','cropped_image'=>$badCropped],[],$error),'a corrupt picture fails the whole save');
    ok($error!==null,'the picture refusal carries a message');
    ok(profile_image_valid_name($before) && is_file(profile_image_directory().'/'.$before),'the previous picture still exists after the failed save');
    same((string)q('SELECT first_name FROM users WHERE id=?',[$user])->fetchColumn(),'','names are not half-saved when the picture fails');
    same((string)q('SELECT profile_image FROM users WHERE id=?',[$user])->fetchColumn(),$before,'the account still points at the previous picture');

    $error=null;
    $cropped=data_url('image/png',png_bytes(400,300));
    ok(account_update_profile(fresh_user($user),['first_name'=>' سارا ','last_name'=>' احمدی ','bio'=>'علاقه‌مند به پایتون','cropped_image'=>$cropped],[],$error),'a complete valid save succeeds');
    $row=fresh_user($user);
    same((string)$row['name'],'سارا احمدی','first and last name are combined into the canonical display name');
    same((string)$row['first_name'],'سارا','first_name is stored');
    same((string)$row['last_name'],'احمدی','last_name is stored');
    same((string)$row['bio'],'علاقه‌مند به پایتون','the bio is stored');
    $newPicture=track_image((string)$row['profile_image']);
    ok(profile_image_valid_name($newPicture) && $newPicture!==$before,'the edited picture is stored under a new name');
    ok(is_file(profile_image_directory().'/'.$newPicture),'the new picture file exists');
    ok(!is_file(profile_image_directory().'/'.$before),'the old picture file is cleaned up after the successful save');

    $error=null;
    ok(!account_update_profile(fresh_user($user),['first_name'=>'سارا','last_name'=>'احمدی','bio'=>str_repeat('ب',601)],[],$error),'a bio over 600 characters is refused');
    ok($error!==null,'the bio refusal carries a message');

    $error=null;
    ok(account_update_profile(fresh_user($user),['first_name'=>'سارا','last_name'=>'احمدی','remove_image'=>'1'],[],$error),'the remove flag saves');
    same((string)q('SELECT profile_image FROM users WHERE id=?',[$user])->fetchColumn(),'','remove_image clears the picture and restores the default avatar');
    ok(!is_file(profile_image_directory().'/'.$newPicture),'the removed picture file is deleted');

    $error=null;
    ok(account_update_profile(fresh_user($user),['first_name'=>'سارا','last_name'=>'احمدی','email'=>'sara@example.com'],[],$error),'an optional email is stored with the account');
    same((string)q('SELECT email FROM users WHERE id=?',[$user])->fetchColumn(),'sara@example.com','the email column keeps the entered address');
    ok(account_update_profile(fresh_user($user),['first_name'=>'سارا','last_name'=>'احمدی'],[],$error),'a save without an email field keeps the stored email');
    same((string)q('SELECT email FROM users WHERE id=?',[$user])->fetchColumn(),'sara@example.com','omitting the field never clears the address');
    ok(account_update_profile(fresh_user($user),['first_name'=>'سارا','last_name'=>'احمدی','email'=>''],[],$error),'an empty email field is accepted');
    same((string)q('SELECT email FROM users WHERE id=?',[$user])->fetchColumn(),'','an empty email clears the optional address');
    $error=null;
    ok(!account_update_profile(fresh_user($user),['first_name'=>'سارا','last_name'=>'احمدی','email'=>'not-an-email'],[],$error),'a malformed email is refused');
    ok($error!==null,'the email refusal carries a message');
    same((string)q('SELECT email FROM users WHERE id=?',[$user])->fetchColumn(),'','a refused email leaves the stored address untouched');
    account_update_profile(fresh_user($user),['first_name'=>'سارا','last_name'=>'احمدی','email'=>'sara@example.com'],[],$error);
    $_SESSION['uid']=$user;
    $signedIn=user();
    same((string)($signedIn['email'] ?? ''),'sara@example.com','the signed-in user carries the stored email so settings can show and keep it');
    unset($_SESSION['uid']);
    account_update_profile(fresh_user($user),['first_name'=>'سارا','last_name'=>'احمدی','email'=>''],[],$error);

    $error=null;
    ok(account_update_profile(fresh_user($user),['name'=>'نام نمایشی قدیمی'],[],$error),'the legacy single-name form still works for compatibility');
    same((string)q('SELECT first_name FROM users WHERE id=?',[$user])->fetchColumn(),'نام','the legacy name is split into first_name');
    same((string)q('SELECT last_name FROM users WHERE id=?',[$user])->fetchColumn(),'نمایشی قدیمی','and the rest into last_name');
}

echo "\na submission can only ever target the signed-in account\n";
{
    $row=['id'=>11];
    ok(account_foreign_target($row,['user_id'=>'12'])===true,'a posted user_id for another account is detected');
    ok(account_foreign_target($row,['user_id'=>'11'])===false,'the same id is the member own account');
    ok(account_foreign_target($row,['user_id'=>''])===false,'an empty user_id is not a target');
    ok(account_foreign_target($row,[])===false,'no user_id at all is the normal form');

    same(account_return_to(['return_to'=>'dashboard/settings']),'dashboard/settings','an allow-listed return target is honoured');
    same(account_return_to(['return_to'=>'dashboard/profile']),'dashboard/settings','the removed profile page is no longer a return target');
    same(account_return_to(['return_to'=>'dashboard/profile'],'dashboard/settings'),'dashboard/settings','a stale profile return falls back to settings');
    same(account_return_to(['return_to'=>'https://evil.example/']),'dashboard/settings','an outside URL is replaced by the default');
    same(account_return_to(['return_to'=>'//evil.example']),'dashboard/settings','a protocol-relative URL is replaced by the default');
}

/* ------------------------------------------------------------ preferences */
echo "\nthe two visibility switches really hide the member\n";
{
    $viewer=make_user('بیننده');
    $hiddenDir=make_user('مخفی از فهرست');
    $hiddenProfile=make_user('مخفی از پروفایل');
    q('UPDATE users SET directory_visible=0 WHERE id=?',[$hiddenDir]);
    q('UPDATE users SET profile_visible=0 WHERE id=?',[$hiddenProfile]);

    $directory=array_column(learner_directory('',1)['learners'],'id');
    ok(in_array($viewer,$directory,true),'a visible member is listed in the learners directory');
    ok(!in_array($hiddenDir,$directory,true),'directory_visible=0 removes the member from the directory');
    ok(in_array($hiddenProfile,$directory,true),'the profile switch does not affect the directory (separate preference)');

    $state=follow_suggestions(['id'=>$hiddenDir],12);
    $ids=array_column($state,'id');
    ok(!in_array($hiddenProfile,$ids,true),'profile_visible=0 removes the member from follow suggestions');
    ok(!in_array($hiddenDir,$ids,true),'the viewer is never suggested to themselves');

    $target=make_user('کاربر ترجیحات');
    ok(account_update_preferences(fresh_user($target),[]),'saving with both boxes unchecked succeeds');
    $row=fresh_user($target);
    same((int)$row['directory_visible'],0,'an unchecked directory box is stored as 0');
    same((int)$row['profile_visible'],0,'an unchecked profile box is stored as 0');
    ok(account_update_preferences(fresh_user($target),['directory_visible'=>'1','profile_visible'=>'1']),'saving with both boxes checked succeeds');
    $row=fresh_user($target);
    same((int)$row['directory_visible'],1,'checked directory box is stored as 1');
    same((int)$row['profile_visible'],1,'checked profile box is stored as 1');
}

/* --------------------------------------------------------------- password */
echo "\nchanging the password verifies the current one and revokes remembered devices\n";
{
    $pwOld='NvPass-Alpha1';
    $pwWrong='NvPass-Bravo2';
    $pwNew='NvPass-Charlie3';
    $pwOther='NvPass-Delta4';
    $pwShort='Nv7xY2';
    $user=make_user('کاربر رمز', 'student', $pwOld);
    q('INSERT INTO auth_tokens(user_id,selector,validator_hash,expires_at,created_at,last_used_at) VALUES (?,?,?,?,?,?)',[$user,bin2hex(random_bytes(16)),str_repeat('a',64),time()+3600,time(),time()]);

    $error=null;
    ok(!account_change_password(fresh_user($user),['current_password'=>$pwWrong,'new_password'=>$pwNew,'new_password_confirmation'=>$pwNew],$error),'a wrong current password is refused');
    ok($error!==null && str_contains((string)$error,'فعلی'),'the refusal names the current password');

    $error=null;
    ok(!account_change_password(fresh_user($user),['current_password'=>$pwOld,'new_password'=>$pwNew,'new_password_confirmation'=>$pwOther],$error),'a mismatched confirmation is refused');
    ok($error!==null && str_contains((string)$error,'مطابقت'),'the refusal says the confirmation does not match');

    $error=null;
    ok(!account_change_password(fresh_user($user),['current_password'=>$pwOld,'new_password'=>$pwShort,'new_password_confirmation'=>$pwShort],$error),'a password under 8 characters is refused');
    ok($error!==null && str_contains((string)$error,'۸ تا ۷۲'),'the short-password refusal states the length range');

    $error=null;
    ok(!account_change_password(fresh_user($user),['current_password'=>$pwOld,'new_password'=>$pwOld,'new_password_confirmation'=>$pwOld],$error),'reusing the current password is refused');

    $error=null;
    ok(account_change_password(fresh_user($user),['current_password'=>$pwOld,'new_password'=>$pwNew,'new_password_confirmation'=>$pwNew],$error),'a valid change succeeds');
    ok($error===null,'a valid change reports no error');
    $hash=(string)q('SELECT password_hash FROM users WHERE id=?',[$user])->fetchColumn();
    ok(password_verify($pwNew,$hash),'the new password verifies against the stored hash');
    ok(!password_verify($pwOld,$hash),'the old password no longer works');
    same((int)q('SELECT COUNT(*) FROM auth_tokens WHERE user_id=?',[$user])->fetchColumn(),0,'remember-me tokens for the account are revoked');
}

/* ----------------------------------------------------------- page render */
echo "\nthe settings page is the real page with real controls\n";
{
    $user=make_user('مریم احمدی');
    $picture=track_image(profile_image_replace($user,'',png_bytes(180,180),$error));
    account_update_profile(fresh_user($user),['first_name'=>'مریم','last_name'=>'احمدی','bio'=>'معرفی من'],[],$error);
    $_SESSION=['uid'=>$user,'csrf'=>bin2hex(random_bytes(16))];
    $me=fresh_user($user);
    $html=render(static function () use ($me): void { account_settings_page($me,'student'); });

    foreach ([
        'اطلاعات حساب','ویرایش حساب','امنیت حساب','تغییر رمز عبور','تصویر پروفایل','ویرایش تصویر پروفایل',
        'پشتیبانی','قوانین و حریم خصوصی','اشتراک من',
        'جامعه و پیام‌ها','پیام‌های من','جامعه یادگیرندگان','حذف کامل حساب',
        'id="account-edit-dialog"','id="account-password-dialog"','id="account-image-dialog"',
        'id="account-image-remove-confirm"','id="account-delete-confirm"','id="account-delete-dialog"',
        'data-account-delete-open','data-account-delete-confirm','data-account-delete-proceed',
        'data-account-delete-dialog','data-account-delete-form','data-account-delete-submit',
        'data-account-image-remove-confirm','data-account-image-remove-cancel',
        'cp-dialog cp-dialog--delete','name="email"','name="password"','name="confirmation"',
        'data-account-edit-open','data-account-password-open','data-account-password-close',
        'data-account-password-form','data-account-password-submit','data-account-image-open',
        'data-account-image-input','data-account-image-crop','data-account-image-preview',
        'data-account-image-zoom','data-account-image-rotate','data-account-image-reset',
        'data-account-image-save','data-account-image-remove','data-account-image-remove-form',
        'data-account-image-cropped','data-account-has-image','data-account-current-image',
        'name="cropped_image"','name="current_password"','name="new_password"','name="new_password_confirmation"',
        'class="as-card__head as-card__head--row"','class="as-photo"','class="as-facts as-facts--stack"',
        'class="as-link as-link--button"','as-password-modal',
    ] as $needle) {
        ok(str_contains($html,$needle),'the page contains '.$needle);
    }
    ok(substr_count($html,'name="csrf"')>=3,'every form on the page carries the CSRF token');
    ok(str_contains($html,'action="'.htmlspecialchars(url('profile/account'),ENT_QUOTES).'"'),'the edit form posts to the account endpoint');
    ok(str_contains($html,'action="'.htmlspecialchars(url('account/password'),ENT_QUOTES).'"'),'the password form posts to the password endpoint');
    ok(str_contains($html,'action="'.htmlspecialchars(url('profile/image'),ENT_QUOTES).'"'),'the picture form posts straight to the image endpoint');
    ok(str_contains($html,'action="'.htmlspecialchars(url('profile/image/remove'),ENT_QUOTES).'"'),'removing the picture has its own endpoint');
    ok(str_contains($html,'action="'.htmlspecialchars(url('account/delete'),ENT_QUOTES).'"'),'the delete-account form posts to the account delete endpoint');
    ok(str_contains($html,'href="'.htmlspecialchars(url('messages'),ENT_QUOTES).'"'),'the messages link moved into settings');
    ok(str_contains($html,'href="'.htmlspecialchars(url('learners'),ENT_QUOTES).'"'),'the learners directory link moved into settings');

    // The email field is optional in the edit dialog: no required attribute.
    $emailStart=strpos($html,'name="email"');
    $emailTag='';
    if ($emailStart!==false) {
        $tagStart=strrpos(substr($html,0,$emailStart),'<input');
        $tagEnd=strpos($html,'>',$emailStart);
        if ($tagStart!==false && $tagEnd!==false) $emailTag=substr($html,$tagStart,$tagEnd-$tagStart+1);
    }
    ok($emailTag!=='' && str_contains($emailTag,'type="email"') && !str_contains($emailTag,'required'),
        'the email input in the edit dialog is optional (no required attribute)');

    // The remove-picture button is not a direct submit; it opens the warning
    // card whose red button submits the hidden remove form.
    $removeStart=strpos($html,'data-account-image-remove>');
    $removeTag='';
    if ($removeStart!==false) {
        $tagStart=strrpos(substr($html,0,$removeStart),'<button');
        $tagEnd=strpos($html,'>',$removeStart);
        if ($tagStart!==false && $tagEnd!==false) $removeTag=substr($html,$tagStart,$tagEnd-$tagStart+1);
    }
    ok($removeTag!=='' && str_contains($removeTag,'type="button"') && !str_contains($removeTag,'type="submit"') && !str_contains($removeTag,'form="account-image-remove-form"'),
        'the remove-picture button opens the confirmation card instead of submitting directly');
    $removeCardStart=strpos($html,'id="account-image-remove-confirm"');
    if ($removeCardStart!==false) {
        $removeTagStart=strrpos(substr($html,0,$removeCardStart),'<dialog');
        if ($removeTagStart!==false) $removeCardStart=$removeTagStart;
    }
    $removeCardEnd=$removeCardStart!==false ? strpos($html,'</dialog>',$removeCardStart) : false;
    $removeCard=$removeCardStart!==false && $removeCardEnd!==false ? substr($html,$removeCardStart,$removeCardEnd-$removeCardStart) : '';
    ok(str_contains($removeCard,'آیا از حذف تصویر پروفایل مطمئنید؟'),'the remove-picture card asks before deleting');
    ok(str_contains($removeCard,'class="cp-dialog cp-dialog--delete"') && str_contains($removeCard,'form="account-image-remove-form"'),
        'the remove-picture card uses the shared warning style and its red button submits the remove form');

    // Delete account: the card button opens the same warning popup first, and
    // the password + phrase form lives in the final dialog behind it.
    $deleteConfirmStart=strpos($html,'id="account-delete-confirm"');
    if ($deleteConfirmStart!==false) {
        $deleteConfirmTagStart=strrpos(substr($html,0,$deleteConfirmStart),'<dialog');
        if ($deleteConfirmTagStart!==false) $deleteConfirmStart=$deleteConfirmTagStart;
    }
    $deleteConfirmEnd=$deleteConfirmStart!==false ? strpos($html,'</dialog>',$deleteConfirmStart) : false;
    $deleteConfirm=$deleteConfirmStart!==false && $deleteConfirmEnd!==false ? substr($html,$deleteConfirmStart,$deleteConfirmEnd-$deleteConfirmStart) : '';
    ok(str_contains($deleteConfirm,'آیا از حذف کامل حساب مطمئنید؟') && str_contains($deleteConfirm,'cp-dialog--delete'),
        'deleting the account opens the same confirmation popup first');
    ok(!str_contains($deleteConfirm,'name="password"'),'the first popup posts nothing; the password form comes after it');
    $deleteFormStart=strpos($html,'id="account-delete-dialog"');
    $deleteFormEnd=$deleteFormStart!==false ? strpos($html,'</dialog>',$deleteFormStart) : false;
    $deleteFormHtml=$deleteFormStart!==false && $deleteFormEnd!==false ? substr($html,$deleteFormStart,$deleteFormEnd-$deleteFormStart) : '';
    ok(str_contains($deleteFormHtml,'name="password"') && str_contains($deleteFormHtml,'name="confirmation"') && str_contains($deleteFormHtml,'account/delete'),
        'the final delete dialog keeps the password and typed-phrase form');
    ok(str_contains($html,'<img src="/uploads/profiles/'.$picture.'"'),'the page renders the stored picture through the canonical URL');
    ok(str_contains($html,'<img src="/uploads/profiles/'.$picture.'"') && str_contains($html,'data-account-current-image="/uploads/profiles/'.$picture.'"'),
        'the editor starts from the member current picture');
    ok(!str_contains($html,'name="user_id"'),'no form sends a user id; the server uses the session');
    ok(str_contains($html,'dashboard/support'),'the support card links to the existing support system');
    ok(str_contains($html,'/terms') && str_contains($html,'/privacy'),'the legal card links to the real terms and privacy pages');

    // Removed on request: the whole preferences card, the old security rows,
    // the subtitle under the title and the small purple eyebrow labels.
    foreach ([
        'ترجیحات حساب','حساب','ترجیحات','وضعیت شمارهٔ موبایل','تأییدنشده','روش ورود','اثر تغییر رمز',
        'مدیریت اطلاعات حساب، تصویر پروفایل، امنیت و ترجیحات شما.',
        'account/preferences','name="directory_visible"','name="profile_visible"',
        'as-eyebrow','as-disclosure','as-badge','as-toggle','<details',
    ] as $gone) {
        if ($gone==='حساب' || $gone==='ترجیحات') {
            ok(!str_contains($html,'<span class="as-eyebrow">'.$gone.'</span>'),'the eyebrow label '.$gone.' is gone');
            continue;
        }
        ok(!str_contains($html,$gone),'the page no longer contains '.$gone);
    }
    ok(str_contains($html,'<div class="panel-heading"><h1>تنظیمات حساب</h1></div>'),'the page title has no subtitle underneath it');

    // Account information: the phone number and the member date are shown in
    // Persian digits, stacked like the subscription card.
    $phone=(string)$me['phone'];
    ok(!str_contains($html,'<dd dir="ltr">'.$phone.'</dd>'),'the phone number is no longer printed with Latin digits');
    ok(str_contains($html,'<dt>شمارهٔ موبایل</dt><dd>'.h(fa($phone)).'</dd>'),'the phone number row shows Persian digits on the left of its label');
    ok(str_contains($html,'<dt>تاریخ عضویت</dt><dd>'.h(jdate((string)$me['created_at'])).'</dd>'),'the join date row uses the same stacked layout');
    ok(str_contains($html,'<dt>نوع حساب</dt><dd>یادگیرنده</dd>'),'the account type row uses the same stacked layout');

    // The edit heading carries its button on the left edge of the card.
    ok((bool)preg_match('~<header class="as-card__head as-card__head--row"><h2 id="as-account-title">اطلاعات حساب</h2><button[^>]*data-account-edit-open~u',$html),
        'the edit-account button is placed beside the account information heading');

    // The edit dialog no longer touches the profile picture at all.
    $editStart=strpos($html,'id="account-edit-dialog"');
    $editEnd=strpos($html,'</dialog>',$editStart);
    $editHtml=$editStart!==false && $editEnd!==false ? substr($html,$editStart,$editEnd-$editStart) : '';
    ok($editHtml!=='','the edit dialog is present');
    foreach (['data-account-image-open','cropped_image','remove_image','data-account-avatar-preview','profile-avatar'] as $notInEdit) {
        ok(!str_contains($editHtml,$notInEdit),'the edit dialog no longer contains '.$notInEdit);
    }

    // The change-password dialog owns the form, opened from the security card.
    $pwStart=strpos($html,'id="account-password-dialog"');
    $pwEnd=strpos($html,'</dialog>',$pwStart);
    $pwHtml=$pwStart!==false && $pwEnd!==false ? substr($html,$pwStart,$pwEnd-$pwStart) : '';
    ok(str_contains($pwHtml,'data-account-password-form') && str_contains($pwHtml,'name="current_password"')
        && str_contains($pwHtml,'name="new_password_confirmation"'),'the password dialog contains the full change-password form');
    ok(str_contains($html,'<h2 id="as-security-title">امنیت حساب</h2></header><button type="button" class="as-link as-link--button" data-account-password-open>'),
        'the security card has exactly one action: change password');

    $empty=render(static function (): void { account_image_dialog(); });
    ok(str_contains($empty,'accept="image/*"'),'the file picker accepts images from the device');
    ok(str_contains($empty,'حداکثر ۲۵ مگابایت'),'the picker states the size limit up front');
    ok(str_contains($empty,'data-account-image-save disabled'),'saving is disabled until a picture is loaded');
    ok(str_contains($empty,'data-account-image-remove disabled'),'removing is disabled while there is no picture');
    ok(!str_contains($empty,'data-account-has-image'),'an account without a picture has no current image to preload');

    $withPicture=render(static function () use ($picture): void { account_image_dialog($picture); });
    ok(str_contains($withPicture,'data-account-has-image="1"'),'an account with a picture can preload and remove it');
    ok(str_contains($withPicture,'data-account-current-image="/uploads/profiles/'.$picture.'"'),'the editor receives the canonical URL of the current picture');
    ok(!str_contains($withPicture,'data-account-image-remove disabled'),'the remove button is enabled when a picture exists');
    ok(str_contains($withPicture,'id="account-image-remove-confirm"'),'the remove-picture confirmation card is part of the editor markup');

    // Deleting the account belongs to learners; the admin shell has no such card.
    $adminHtml=render(static function () use ($me): void { account_settings_page($me,'admin'); });
    ok(!str_contains($adminHtml,'data-account-delete-open') && !str_contains($adminHtml,'id="account-delete-dialog"'),
        'the delete-account card and its dialogs are only rendered for learners');
}

echo "\nevery stored picture is re-encoded to WebP at one small canonical size\n";
{
    // A photographic-looking source (gradient noise) uploaded through the same
    // data-URL path the editor uses must come back as a compact WebP.
    $im=imagecreatetruecolor(900,700);
    for ($y=0;$y<700;$y+=10) {
        for ($x=0;$x<900;$x+=10) {
            $color=imagecolorallocate($im,($x*7+$y*3)%256,($y*5+$x*2)%256,($x*3+$y*9)%256);
            imagefilledrectangle($im,$x,$y,$x+9,$y+9,$color);
        }
    }
    ob_start(); imagejpeg($im,null,92); $jpeg=(string)ob_get_clean(); imagedestroy($im);
    $error=null;
    $raw=profile_image_raw_from_post(['cropped_image'=>data_url('image/jpeg',$jpeg)],[],$error);
    $webp=$raw!==null ? profile_image_encode($raw,$error) : null;
    ok(is_string($webp) && $error===null,'a data-URL upload encodes to WebP');
    $info=is_string($webp) ? getimagesizefromstring($webp) : false;
    ok(is_array($info) && $info[0]===512 && $info[1]===512 && (string)$info['mime']==='image/webp','the encoded upload is a 512x512 WebP');
    ok(is_string($webp) && strlen($webp)>1000 && strlen($webp)<400000,'the WebP is compressed to a small file (under 400 KB)');
}

echo "\n".($fail===0 ? 'ALL ACCOUNT-SETTINGS CHECKS PASSED' : 'SOME SUITES FAILED')."\n";
echo "passed: $pass, failed: $fail\n";
exit($fail===0 ? 0 : 1);
