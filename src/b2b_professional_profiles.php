<?php
declare(strict_types=1);

require_once __DIR__.'/b2b_context.php';
require_once __DIR__.'/b2b_authorization.php';
require_once __DIR__.'/b2b_audit.php';
require_once __DIR__.'/b2b_memberships.php';

// Task 07-G-1 — organization-scoped professional profiles and learning tracks.
//
// Three concepts stay strictly separate here:
//   Organization Role   authorization only (organization_roles/permissions).
//   Job Title           free-text organizational position on the profile.
//   Professional Track  organization-owned specialization used to decide which
//                       learning content is relevant.
// No function in this file writes role_id or permissions; a profile or track
// change can never alter what a member is allowed to do.

const B2B_PROFESSIONAL_TRACK_STATUSES=['active','archived'];

function b2b_professional_track_key_valid(string $key): bool {
    return preg_match('/^[a-z][a-z0-9_-]{1,63}$/D',$key)===1;
}

function b2b_professional_track_format(array $row): array {
    return [
        'id'=>(int)$row['id'],
        'organization_id'=>(int)$row['organization_id'],
        'track_key'=>(string)$row['track_key'],
        'name'=>(string)$row['name'],
        'description'=>$row['description']===null ? null : (string)$row['description'],
        'status'=>(string)$row['status'],
        'created_at'=>(string)$row['created_at'],
        'updated_at'=>(string)$row['updated_at'],
    ];
}

function b2b_professional_track_fetch(int $organizationId,int $trackId): ?array {
    $row=b2b_read_retry(fn()=>q('SELECT * FROM organization_professional_tracks WHERE organization_id=? AND id=?',[$organizationId,$trackId])->fetch());
    return $row ?: null;
}

// Only active tracks may be assigned to a member; archived ones stay readable.
function b2b_professional_track_assignable(int $organizationId,int $trackId): array {
    $track=b2b_require_scoped(b2b_professional_track_fetch($organizationId,$trackId),'professional_track_not_found','تخصص حرفه‌ای پیدا نشد.');
    if ((string)$track['status']!=='active') {
        throw new B2BError(409,'professional_track_archived','این تخصص حرفه‌ای بایگانی شده و قابل تخصیص نیست.',['professional_track_id'=>'تخصص حرفه‌ای بایگانی شده است.']);
    }
    return $track;
}

function b2b_professional_track_list(array $context,bool $includeArchived=false): array {
    b2b_authorization_require($context,'members.view');
    $organizationId=(int)$context['organization_id'];
    $sql='SELECT * FROM organization_professional_tracks WHERE organization_id=?';
    $params=[$organizationId];
    if (!$includeArchived) { $sql.=" AND status='active'"; }
    $sql.=' ORDER BY status ASC, id ASC';
    $rows=b2b_read_retry(fn()=>q($sql,$params)->fetchAll());
    return array_map('b2b_professional_track_format',$rows);
}

function b2b_professional_track_fields(array $input,bool $creating): array {
    $fields=[];
    if ($creating) {
        $fields['name']=b2b_field_string($input,'name',2,120,'نام تخصص حرفه‌ای',true);
        $fields['description']=b2b_field_string($input,'description',0,500,'توضیح',false);
        $trackKey=b2b_field_string($input,'track_key',2,64,'کلید تخصص حرفه‌ای',true);
        if (!b2b_professional_track_key_valid((string)$trackKey)) {
            throw new B2BError(422,'validation_error','کلید تخصص حرفه‌ای معتبر نیست؛ فقط حروف کوچک انگلیسی، رقم، خط تیره و زیرخط.',['track_key'=>'کلید معتبر نیست.']);
        }
        $fields['track_key']=(string)$trackKey;
        return $fields;
    }
    if (array_key_exists('name',$input)) {
        $fields['name']=b2b_field_string($input,'name',2,120,'نام تخصص حرفه‌ای',true);
    }
    if (array_key_exists('description',$input)) {
        $fields['description']=b2b_field_string($input,'description',0,500,'توضیح',false);
    }
    if (array_key_exists('status',$input) && $input['status']!==null) {
        $status=is_string($input['status']) ? trim($input['status']) : '';
        if (!in_array($status,B2B_PROFESSIONAL_TRACK_STATUSES,true)) {
            throw new B2BError(422,'validation_error','وضعیت تخصص حرفه‌ای معتبر نیست.',['status'=>'وضعیت معتبر نیست.']);
        }
        $fields['status']=$status;
    }
    return $fields;
}

function b2b_professional_track_create(array $context,array $input): array {
    b2b_authorization_require($context,'members.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];
    $fields=b2b_professional_track_fields($input,true);
    $now=b2b_now();
    return b2b_transaction(function() use ($context,$organizationId,$fields,$now): array {
        $existing=b2b_read_retry(fn()=>q('SELECT id FROM organization_professional_tracks WHERE organization_id=? AND track_key=?',[$organizationId,$fields['track_key']])->fetch());
        if ($existing) {
            throw new B2BError(409,'professional_track_key_taken','این کلید تخصص حرفه‌ای قبلاً ثبت شده است.',['track_key'=>'کلید تکراری است.']);
        }
        q('INSERT INTO organization_professional_tracks (organization_id,track_key,name,description,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?)',
            [$organizationId,$fields['track_key'],$fields['name'],$fields['description'],'active',$now,$now]);
        $trackId=(int)db()->lastInsertId();
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'professional_track.created','professional_track',$trackId,[
            'track_key'=>$fields['track_key'],
        ]);
        return b2b_professional_track_format((array)b2b_professional_track_fetch($organizationId,$trackId));
    });
}

function b2b_professional_track_update(array $context,int $trackId,array $input): array {
    b2b_authorization_require($context,'members.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];
    $fields=b2b_professional_track_fields($input,false);
    $replaceDescription=array_key_exists('description',$input);
    return b2b_transaction(function() use ($context,$organizationId,$trackId,$fields,$replaceDescription): array {
        $track=b2b_require_scoped(b2b_professional_track_fetch($organizationId,$trackId),'professional_track_not_found','تخصص حرفه‌ای پیدا نشد.');
        $name=$fields['name'] ?? (string)$track['name'];
        $description=$replaceDescription ? ($fields['description'] ?? null) : $track['description'];
        $status=$fields['status'] ?? (string)$track['status'];
        q('UPDATE organization_professional_tracks SET name=?,description=?,status=?,updated_at=? WHERE organization_id=? AND id=?',
            [$name,$description,$status,b2b_now(),$organizationId,$trackId]);
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'professional_track.updated','professional_track',$trackId,[
            'status'=>$status,
        ]);
        return b2b_professional_track_format((array)b2b_professional_track_fetch($organizationId,$trackId));
    });
}

function b2b_professional_profile_fetch(int $organizationId,int $membershipId): ?array {
    return b2b_read_retry(fn()=>q('SELECT * FROM organization_member_professional_profiles WHERE organization_id=? AND membership_id=?',[$organizationId,$membershipId])->fetch()) ?: null;
}

function b2b_professional_profile_format(?array $profile=null,?array $track=null): array {
    $profile=$profile ?: [];
    return [
        'membership_id'=>(int)($profile['membership_id'] ?? 0),
        'job_title'=>isset($profile['job_title']) && $profile['job_title']!==null ? (string)$profile['job_title'] : null,
        'professional_track_id'=>isset($profile['professional_track_id']) && $profile['professional_track_id']!==null ? (int)$profile['professional_track_id'] : null,
        'professional_track'=>$track ? ['id'=>(int)$track['id'],'track_key'=>(string)$track['track_key'],'name'=>(string)$track['name'],'status'=>(string)$track['status']] : null,
        'updated_at'=>isset($profile['updated_at']) ? (string)$profile['updated_at'] : null,
    ];
}

function b2b_professional_profile_payload(int $organizationId,int $membershipId): array {
    $profile=b2b_professional_profile_fetch($organizationId,$membershipId);
    $track=null;
    if ($profile && $profile['professional_track_id']!==null) {
        $track=b2b_professional_track_fetch($organizationId,(int)$profile['professional_track_id']);
    }
    return b2b_professional_profile_format($profile,$track ?: null);
}

// All member profiles of one organization in two scoped reads, keyed by
// membership id. Used by the management list and never exposes another tenant.
function b2b_professional_profile_map(int $organizationId): array {
    $profiles=b2b_read_retry(fn()=>q('SELECT * FROM organization_member_professional_profiles WHERE organization_id=?',[$organizationId])->fetchAll());
    $tracks=[];
    foreach (b2b_read_retry(fn()=>q('SELECT * FROM organization_professional_tracks WHERE organization_id=?',[$organizationId])->fetchAll()) as $track) {
        $tracks[(int)$track['id']]=$track;
    }
    $map=[];
    foreach ($profiles as $profile) {
        $track=$profile['professional_track_id']!==null ? ($tracks[(int)$profile['professional_track_id']] ?? null) : null;
        $map[(int)$profile['membership_id']]=b2b_professional_profile_format($profile,$track);
    }
    return $map;
}

function b2b_professional_profile_get(array $context,int $membershipId): array {
    b2b_authorization_require($context,'members.view');
    $organizationId=(int)$context['organization_id'];
    b2b_require_scoped(b2b_membership_fetch($organizationId,$membershipId),'member_not_found','عضو پیدا نشد.');
    return b2b_professional_profile_payload($organizationId,$membershipId);
}

// The signed-in member's own profile: the learner identity comes only from the
// validated context, never from a request value.
function b2b_professional_profile_me(array $context): array {
    $organizationId=(int)$context['organization_id'];
    $membershipId=(int)$context['membership']['id'];
    return b2b_professional_profile_payload($organizationId,$membershipId);
}

function b2b_professional_profile_update(array $context,int $membershipId,array $input): array {
    b2b_authorization_require($context,'members.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];
    $membership=b2b_require_scoped(b2b_membership_fetch($organizationId,$membershipId),'member_not_found','عضو پیدا نشد.');
    if ((string)$membership['status']==='removed') {
        throw new B2BError(409,'membership_removed','پروفایل عضو حذف‌شده قابل ویرایش نیست.');
    }

    $current=b2b_professional_profile_fetch($organizationId,$membershipId);
    if (array_key_exists('job_title',$input)) {
        $jobTitle=b2b_field_string($input,'job_title',1,120,'عنوان شغلی',false);
    } else {
        $jobTitle=$current && $current['job_title']!==null ? (string)$current['job_title'] : null;
    }
    if (array_key_exists('professional_track_id',$input)) {
        $raw=$input['professional_track_id'];
        if ($raw===null || $raw==='' || $raw===0 || $raw==='0') {
            $trackId=null;
        } else {
            $candidate=b2b_is_int($raw) && (int)$raw>=1 ? (int)$raw : null;
            if ($candidate===null) {
                throw new B2BError(422,'validation_error','تخصص حرفه‌ای معتبر نیست.',['professional_track_id'=>'مقدار معتبر نیست.']);
            }
            // A track from another organization is concealed as not found.
            b2b_professional_track_assignable($organizationId,$candidate);
            $trackId=$candidate;
        }
    } else {
        $trackId=$current && $current['professional_track_id']!==null ? (int)$current['professional_track_id'] : null;
    }

    return b2b_transaction(function() use ($context,$organizationId,$membershipId,$current,$jobTitle,$trackId): array {
        $now=b2b_now();
        if ($current) {
            q('UPDATE organization_member_professional_profiles SET job_title=?,professional_track_id=?,updated_at=? WHERE organization_id=? AND membership_id=?',
                [$jobTitle,$trackId,$now,$organizationId,$membershipId]);
        } else {
            q('INSERT INTO organization_member_professional_profiles (organization_id,membership_id,job_title,professional_track_id,created_at,updated_at) VALUES (?,?,?,?,?,?)',
                [$organizationId,$membershipId,$jobTitle,$trackId,$now,$now]);
        }
        // Change log intentionally records profile fields only — never role_id.
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'professional_profile.updated','membership',$membershipId,[
            'professional_track_id'=>$trackId,
            'job_title_changed'=>$jobTitle!==null && (empty($current) || $jobTitle!==$current['job_title']),
        ]);
        return b2b_professional_profile_payload($organizationId,$membershipId);
    });
}