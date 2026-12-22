<?php
declare(strict_types=1);

// Profile images have one canonical source: users.profile_image stores the
// name of a server-generated file (32 hex characters + extension). Every
// screen reads that column through profile_image_url() / profile_avatar_html();
// nothing keeps a second copy of the picture.
//
// The upload path is deliberately narrow: a JPG, PNG or WebP of at most 2 MB
// and sane dimensions is decoded, centre-cropped to a square, scaled to one
// consistent 512x512 WebP and only then written. The old file is removed only
// after the new row and file are safely in place, so a failed upload never
// destroys the picture that was already there.

const PROFILE_IMAGE_MAX_BYTES = 2097152;
const PROFILE_IMAGE_MIN_SIDE = 64;
const PROFILE_IMAGE_MAX_SIDE = 4096;
const PROFILE_IMAGE_MAX_PIXELS = 12000000;
const PROFILE_IMAGE_TARGET = 512;
const PROFILE_IMAGE_QUALITY = 82;

function profile_image_directory(): string {
    return dirname(__DIR__).'/public/uploads/profiles';
}

function profile_image_valid_name(?string $name): bool {
    return is_string($name) && preg_match('/^[a-f0-9]{32}\.(?:jpg|jpeg|png|webp)$/D',$name)===1;
}

/**
 * One avatar for the panel, the dashboard and any other signed-in surface:
 * the stored picture, or the first letter of the name when there is none.
 * The image variant carries .has-image, which the stylesheets use to crop it
 * into the circle/rounded square the host component already defines.
 */
function profile_avatar_html(?string $image, string $name, string $class, int $size=0): string {
    $url=profile_image_url($image);
    $name=trim($name);
    $initial=mb_substr($name!=='' ? $name : 'ن',0,1);
    if ($url==='') return '<span class="'.h($class).'" aria-hidden="true">'.h($initial).'</span>';
    return '<span class="'.h($class).' has-image"><img src="'.h($url).'" alt=""'
        .($size>0 ? ' width="'.$size.'" height="'.$size.'"' : '')
        .' decoding="async"></span>';
}

/** Applies the camera's EXIF orientation to a decoded JPEG when the data carries one. */
function profile_image_orient($image,string $raw,string $mime) {
    if ($mime!=='image/jpeg' || !function_exists('exif_read_data')) return $image;
    $tmp=@tempnam(sys_get_temp_dir(),'nv-exif-');
    if ($tmp===false) return $image;
    if (@file_put_contents($tmp,$raw)===false) { @unlink($tmp); return $image; }
    $exif=@exif_read_data($tmp);
    @unlink($tmp);
    $orientation=(int)($exif['Orientation'] ?? 1);
    if ($orientation>=2 && $orientation<=8 && function_exists('imageflip')) {
        if ($orientation===2) imageflip($image,IMG_FLIP_HORIZONTAL);
        elseif ($orientation===3) { $rot=@imagerotate($image,180,0); if ($rot!==false) { imagedestroy($image); $image=$rot; } }
        elseif ($orientation===4) imageflip($image,IMG_FLIP_VERTICAL);
        elseif ($orientation===5) { $rot=@imagerotate($image,-90,0); if ($rot!==false) { imagedestroy($image); $image=$rot; } imageflip($image,IMG_FLIP_HORIZONTAL); }
        elseif ($orientation===6) { $rot=@imagerotate($image,-90,0); if ($rot!==false) { imagedestroy($image); $image=$rot; } }
        elseif ($orientation===7) { $rot=@imagerotate($image,90,0); if ($rot!==false) { imagedestroy($image); $image=$rot; } imageflip($image,IMG_FLIP_HORIZONTAL); }
        elseif ($orientation===8) { $rot=@imagerotate($image,90,0); if ($rot!==false) { imagedestroy($image); $image=$rot; } }
    }
    return $image;
}

/**
 * Validates raw image bytes and re-encodes them into the single profile
 * format: a 512x512 centre-cropped WebP with alpha preserved. Returns the
 * encoded bytes, or null with $error set to a user-facing message.
 */
function profile_image_encode(string $raw, ?string &$error=null): ?string {
    $error=null;
    if ($raw==='' || strlen($raw)>PROFILE_IMAGE_MAX_BYTES) {
        $error='حجم تصویر باید حداکثر ۲ مگابایت باشد.';
        return null;
    }
    if (!function_exists('imagewebp') || !function_exists('imagecreatetruecolor')) {
        $error='پردازش تصویر در این سرور فعال نیست.';
        return null;
    }
    $mime=(string)(new finfo(FILEINFO_MIME_TYPE))->buffer($raw);
    $types=['image/jpeg'=>IMAGETYPE_JPEG,'image/png'=>IMAGETYPE_PNG,'image/webp'=>IMAGETYPE_WEBP];
    if (!isset($types[$mime])) {
        $error='فرمت تصویر باید JPG، PNG یا WebP باشد.';
        return null;
    }
    $info=@getimagesizefromstring($raw);
    if (!is_array($info) || (int)($info[2] ?? 0)!==$types[$mime]) {
        $error='فایل انتخاب‌شده یک تصویر معتبر نیست.';
        return null;
    }
    $width=(int)$info[0]; $height=(int)$info[1];
    if ($width<PROFILE_IMAGE_MIN_SIDE || $height<PROFILE_IMAGE_MIN_SIDE) {
        $error='ابعاد تصویر باید حداقل ۶۴×۶۴ پیکسل باشد.';
        return null;
    }
    if ($width>PROFILE_IMAGE_MAX_SIDE || $height>PROFILE_IMAGE_MAX_SIDE || $width*$height>PROFILE_IMAGE_MAX_PIXELS) {
        $error='ابعاد تصویر بیش از حد مجاز است؛ تصویری با عرض و ارتفاع حداکثر ۴۰۹۶ پیکسل انتخاب کنید.';
        return null;
    }
    // The bytes must actually decode as a raster image; the decoder is GD, not
    // the browser or the file extension.
    $image=@imagecreatefromstring($raw);
    if ($image===false) {
        $error='فایل انتخاب‌شده یک تصویر معتبر نیست.';
        return null;
    }
    if (!imageistruecolor($image)) imagepalettetotruecolor($image);
    $image=profile_image_orient($image,$raw,$mime);

    $w=imagesx($image); $h=imagesy($image);
    $side=min($w,$h);
    $sourceX=(int)floor(($w-$side)/2); $sourceY=(int)floor(($h-$side)/2);
    $target=imagecreatetruecolor(PROFILE_IMAGE_TARGET,PROFILE_IMAGE_TARGET);
    if ($target===false) { imagedestroy($image); $error='پردازش تصویر ممکن نشد. دوباره تلاش کنید.'; return null; }
    imagealphablending($target,false);
    imagesavealpha($target,true);
    $transparent=imagecolorallocatealpha($target,0,0,0,127);
    imagefilledrectangle($target,0,0,PROFILE_IMAGE_TARGET-1,PROFILE_IMAGE_TARGET-1,$transparent);
    imagecopyresampled($target,$image,0,0,$sourceX,$sourceY,PROFILE_IMAGE_TARGET,PROFILE_IMAGE_TARGET,$side,$side);
    imagedestroy($image);

    ob_start();
    $encoded=imagewebp($target,null,PROFILE_IMAGE_QUALITY);
    $webp=(string)ob_get_clean();
    imagedestroy($target);
    if ($encoded!==true || $webp==='') {
        $error='پردازش تصویر ممکن نشد. دوباره تلاش کنید.';
        return null;
    }
    return $webp;
}

/** Writes encoded bytes to a fresh, server-named file; returns its name or null. */
function profile_image_write_file(string $bytes): ?string {
    $directory=profile_image_directory();
    if (!is_dir($directory) && !@mkdir($directory,0750,true) && !is_dir($directory)) return null;
    $name=bin2hex(random_bytes(16)).'.webp';
    $tmp=$directory.'/.tmp-'.bin2hex(random_bytes(8));
    if (@file_put_contents($tmp,$bytes,LOCK_EX)!==strlen($bytes)) { @unlink($tmp); return null; }
    @chmod($tmp,0644);
    if (!@rename($tmp,$directory.'/'.$name)) { @unlink($tmp); return null; }
    return $name;
}

/**
 * Replaces a user's picture: write the new file first, point the one
 * canonical column at it, and only then remove the old file. If the database
 * update fails the new file is discarded and the old picture stays in place.
 */
function profile_image_store_bytes(int $userId,string $current,string $bytes): ?string {
    $name=profile_image_write_file($bytes);
    if ($name===null) return null;
    try {
        q('UPDATE users SET profile_image=? WHERE id=?',[$name,$userId]);
    } catch (Throwable $e) {
        @unlink(profile_image_directory().'/'.$name);
        return null;
    }
    if ($current!=='' && $current!==$name && profile_image_valid_name($current)) @unlink(profile_image_directory().'/'.$current);
    return $name;
}

/** The full pipeline for an authenticated user's own account. Old image preserved on any failure. */
function profile_image_replace(int $userId,string $current,string $raw,?string &$error=null): ?string {
    $error=null;
    $bytes=profile_image_encode($raw,$error);
    if ($bytes===null) return null;
    $name=profile_image_store_bytes($userId,$current,$bytes);
    if ($name===null) { $error='ذخیرهٔ تصویر ممکن نشد. دوباره تلاش کنید.'; return null; }
    return $name;
}

/** Removes the picture and restores the initial-letter default avatar. */
function profile_image_remove(int $userId,string $current): bool {
    try {
        q("UPDATE users SET profile_image='' WHERE id=?",[$userId]);
    } catch (Throwable $e) {
        return false;
    }
    if ($current!=='' && profile_image_valid_name($current)) @unlink(profile_image_directory().'/'.$current);
    return true;
}

/**
 * Reads the editor's cropped data URL or a direct file upload. Returns raw
 * bytes, or null when nothing was submitted ($error stays null) or when the
 * request was rejected ($error carries the message).
 */
function profile_image_raw_from_post(array $post,array $files,?string &$error=null): ?string {
    $error=null;
    $cropped=trim((string)($post['cropped_image'] ?? ''));
    if ($cropped!=='') {
        if (strlen($cropped)>4000000 || !preg_match('~^data:image/(?:jpeg|png|webp);base64,([A-Za-z0-9+/=\s]+)$~D',$cropped,$match)) {
            $error='نسخهٔ برش‌خوردهٔ تصویر معتبر نیست.';
            return null;
        }
        $raw=base64_decode($match[1],true);
        if ($raw===false) {
            $error='نسخهٔ برش‌خوردهٔ تصویر معتبر نیست.';
            return null;
        }
        return $raw;
    }
    $upload=$files['profile_image'] ?? null;
    if (is_array($upload) && (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE) {
        $tmp=(string)($upload['tmp_name'] ?? '');
        if ((int)($upload['error'] ?? UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK
            || (int)($upload['size'] ?? 0)>PROFILE_IMAGE_MAX_BYTES
            || $tmp==='' || !is_uploaded_file($tmp)) {
            $error='تصویر معتبر نیست؛ فایل JPG، PNG یا WebP تا حداکثر ۲ مگابایت انتخاب کنید.';
            return null;
        }
        $raw=file_get_contents($tmp);
        if ($raw===false) {
            $error='خواندن فایل تصویر ممکن نشد.';
            return null;
        }
        return $raw;
    }
    return null;
}
