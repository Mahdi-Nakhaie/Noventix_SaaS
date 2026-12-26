<?php
declare(strict_types=1);

// Account settings domain: the member's own name, picture, password and
// visibility preferences. Every function here works on the signed-in user's
// id only; a posted user_id is checked by the caller and never trusted.

/**
 * The first and last name of a member. Accounts created before the two
 * columns existed carry one display name, so it is split on the first space
 * until the member saves the edit modal once.
 */
function account_split_name(string $name): array {
    $name=trim((string)preg_replace('/\s+/u',' ',$name));
    if ($name==='') return ['',''];
    $parts=preg_split('/\s+/u',$name,2);
    return [(string)($parts[0] ?? ''),(string)($parts[1] ?? '')];
}

function account_profile_names(array $user): array {
    $first=trim((string)($user['first_name'] ?? ''));
    $last=trim((string)($user['last_name'] ?? ''));
    if ($first==='' && $last==='') {
        [$first,$last]=account_split_name((string)($user['name'] ?? ''));
    }
    return ['first'=>$first,'last'=>$last];
}

function account_valid_name_part(string $value): bool {
    $length=mb_strlen($value);
    return $length>=2 && $length<=50 && preg_match('/[\x00-\x1F\x7F]/u',$value)!==1;
}

/* A redirect target after a settings form is a closed list, never the posted
   string itself, so the endpoint cannot be turned into an open redirect. */
function account_return_to(array $post,string $default='dashboard/settings'): string {
    $to=trim((string)($post['return_to'] ?? ''));
    return $to==='dashboard/settings' ? $to : $default;
}

/* True when the form explicitly names another account. Handlers refuse it
   before touching anything, so "users can only update themselves" is enforced
   even if a forged form bypasses the UI. */
function account_foreign_target(array $user,array $post): bool {
    if (!isset($post['user_id']) || $post['user_id']==='') return false;
    return (int)$post['user_id']!==(int)($user['id'] ?? 0);
}

/**
 * Saves the edit-account modal: first and last name (or a legacy display
 * name), an optional bio, an optional new picture from the editor and the
 * "remove picture" flag. Text is validated before any file is written, and
 * the picture is only stored once every check has passed.
 */
function account_update_profile(array $user,array $post,array $files,?string &$error=null): bool {
    $error=null;
    $userId=(int)$user['id'];

    $hasNames=array_key_exists('first_name',$post)||array_key_exists('last_name',$post);
    if ($hasNames) {
        $first=trim((string)preg_replace('/\s+/u',' ',(string)($post['first_name'] ?? '')));
        $last=trim((string)preg_replace('/\s+/u',' ',(string)($post['last_name'] ?? '')));
        if (!account_valid_name_part($first) || !account_valid_name_part($last)) {
            $error='نام و نام خانوادگی را وارد کنید؛ هر کدام باید بین ۲ تا ۵۰ نویسه باشد.';
            return false;
        }
        $name=$first.' '.$last;
    } else {
        $name=trim((string)preg_replace('/\s+/u',' ',(string)($post['name'] ?? '')));
        if (mb_strlen($name)<2 || mb_strlen($name)>100) {
            $error='نام نمایشی را وارد کنید؛ بین ۲ تا ۱۰۰ نویسه.';
            return false;
        }
        [$first,$last]=account_split_name($name);
    }

    $bio=(string)($user['bio'] ?? '');
    if (array_key_exists('bio',$post)) {
        $bio=trim((string)$post['bio']);
        if (mb_strlen($bio)>600) {
            $error='معرفی کوتاه حداکثر ۶۰۰ نویسه می‌تواند باشد.';
            return false;
        }
    }
    // The email is optional: an empty field clears it, a filled one must be a
    // valid address. It is only contact information, never a login identifier.
    $email=(string)($user['email'] ?? '');
    if (array_key_exists('email',$post)) {
        $email=trim((string)$post['email']);
        if ($email!=='' && (mb_strlen($email)>254 || !filter_var($email,FILTER_VALIDATE_EMAIL))) {
            $error='ایمیل معتبر وارد کنید.';
            return false;
        }
    }

    $current=(string)($user['profile_image'] ?? '');
    $imageError=null;
    $raw=profile_image_raw_from_post($post,$files,$imageError);
    if ($imageError!==null) { $error=$imageError; return false; }
    $newName=null;
    if ($raw!==null) {
        $bytes=profile_image_encode($raw,$imageError);
        if ($bytes===null) { $error=$imageError; return false; }
        $newName=profile_image_write_file($bytes);
        if ($newName===null) { $error='ذخیرهٔ تصویر ممکن نشد. دوباره تلاش کنید.'; return false; }
    }
    $remove=!empty($post['remove_image']);
    $finalImage=$newName ?? ($remove ? '' : $current);

    try {
        q('UPDATE users SET name=?,first_name=?,last_name=?,bio=?,email=?,profile_image=? WHERE id=?',
            [$name,$first,$last,$bio,$email,$finalImage,$userId]);
    } catch (Throwable $e) {
        if ($newName!==null) @unlink(profile_image_directory().'/'.$newName);
        $error='ذخیرهٔ تغییرات ممکن نشد. دوباره تلاش کنید.';
        return false;
    }
    // The old picture is removed only now, after the new state is committed.
    if (($newName!==null || $remove) && $current!=='' && $current!==$finalImage && profile_image_valid_name($current)) {
        @unlink(profile_image_directory().'/'.$current);
    }
    return true;
}

/**
 * Changes the password after verifying the current one. The new hash is
 * written first; only then are "remember me" tokens revoked and the session
 * id rotated so the member stays signed in on this device.
 */
function account_change_password(array $user,array $post,?string &$error=null): bool {
    $error=null;
    $userId=(int)$user['id'];
    $current=(string)($post['current_password'] ?? '');
    $new=(string)($post['new_password'] ?? '');
    $confirm=(string)($post['new_password_confirmation'] ?? '');
    $row=q('SELECT password_hash FROM users WHERE id=?',[$userId])->fetch();
    if (!$row || (string)($row['password_hash'] ?? '')==='' || !password_verify($current,(string)$row['password_hash'])) {
        $error='رمز عبور فعلی درست نیست.';
        return false;
    }
    if (strlen($new)<8 || strlen($new)>72) {
        $error='رمز عبور جدید باید بین ۸ تا ۷۲ نویسه باشد.';
        return false;
    }
    if (!hash_equals($new,$confirm)) {
        $error='تکرار رمز عبور جدید مطابقت ندارد.';
        return false;
    }
    if (password_verify($new,(string)$row['password_hash'])) {
        $error='رمز عبور جدید باید با رمز فعلی متفاوت باشد.';
        return false;
    }
    try {
        q('UPDATE users SET password_hash=? WHERE id=?',[password_hash($new,PASSWORD_DEFAULT),$userId]);
    } catch (Throwable $e) {
        $error='تغییر رمز عبور ممکن نشد. دوباره تلاش کنید.';
        return false;
    }
    remember_revoke_all($userId);
    if (session_status()===PHP_SESSION_ACTIVE) session_regenerate_id(true);
    return true;
}

/** Saves the two visibility preferences; unchecked boxes mean "off". */
function account_update_preferences(array $user,array $post): bool {
    $directory=!empty($post['directory_visible']) ? 1 : 0;
    $profile=!empty($post['profile_visible']) ? 1 : 0;
    try {
        q('UPDATE users SET directory_visible=?,profile_visible=? WHERE id=?',[$directory,$profile,(int)$user['id']]);
    } catch (Throwable $e) {
        return false;
    }
    return true;
}
