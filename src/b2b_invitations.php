<?php
declare(strict_types=1);

require_once __DIR__.'/b2b_memberships.php';
require_once __DIR__.'/b2b_invitation_delivery.php';

// Task 00-B — Invitation Service.
//
// The raw invitation token exists only in the response of the create call. The
// database stores its SHA-256 hex digest; a leaked database therefore cannot
// be replayed as an invitation. Acceptance is a single transaction whose first
// statement is a conditional claim (status still 'pending' and not expired), so
// two concurrent acceptance attempts cannot both succeed: the second UPDATE
// affects zero rows and is answered 409.
//
// The schema calls a revoked invitation 'canceled'; that is the state this
// service writes when an administrator revokes a pending invitation.

const B2B_INVITATION_STATUSES=['pending','accepted','canceled','expired'];
const B2B_INVITATION_DEFAULT_TTL_HOURS=168;
const B2B_INVITATION_MAX_TTL_HOURS=720;

function b2b_invitation_token_hash(string $token): string {
    return hash('sha256',$token);
}

function b2b_invitation_format(array $row,?array $role=null): array {
    $status=(string)$row['status'];
    $expired=$status==='pending' && (string)$row['expires_at']<=b2b_now();
    $item=[
        'id'=>(int)$row['id'],
        'organization_id'=>(int)$row['organization_id'],
        'role_id'=>(int)$row['role_id'],
        'invited_user_id'=>$row['invited_user_id']===null ? null : (int)$row['invited_user_id'],
        'invited_phone'=>$row['invited_phone']===null ? null : (string)$row['invited_phone'],
        'invited_email'=>$row['invited_email']===null ? null : (string)$row['invited_email'],
        'status'=>$status,
        'expired'=>$expired,
        'invited_by_user_id'=>$row['invited_by_user_id']===null ? null : (int)$row['invited_by_user_id'],
        'expires_at'=>(string)$row['expires_at'],
        'accepted_at'=>$row['accepted_at']===null ? null : (string)$row['accepted_at'],
        'accepted_membership_id'=>$row['accepted_membership_id']===null ? null : (int)$row['accepted_membership_id'],
        'created_at'=>(string)$row['created_at'],
    ];
    if ($role!==null) {
        $item['role_key']=(string)$role['role_key'];
        $item['role_title']=(string)$role['title'];
    }
    return $item;
}

// Task 00-C — persistent expiration.
//
// A pending invitation past its expires_at becomes 'expired' lazily, on the
// next read or write that touches the organization (list, create, accept,
// delivery retry). There is no scheduler: security never depends on this sweep
// running, because acceptance always re-checks expires_at in its guarded claim.
// Each transition is conditional on the row still being pending, so a
// concurrent accept or revoke wins and is never overwritten; the matching
// audit row is written in the same transaction with the system actor.
function b2b_invitation_expire_due(?int $organizationId=null): int {
    $now=b2b_now();
    $sql='SELECT id,organization_id,role_id,expires_at FROM organization_invitations WHERE status=? AND expires_at<=?';
    $params=['pending',$now];
    if ($organizationId!==null) {
        $sql.=' AND organization_id=?';
        $params[]=$organizationId;
    }
    // Read first: the common case is nothing due, and it should not take a
    // write lock just to discover that.
    $due=b2b_read_retry(fn()=>q($sql.' LIMIT 1',$params)->fetchAll());
    if ($due===[]) return 0;
    return b2b_transaction(function() use ($organizationId,$now): int {
        $sql='SELECT id,organization_id,role_id,expires_at FROM organization_invitations WHERE status=? AND expires_at<=?';
        $params=['pending',$now];
        if ($organizationId!==null) {
            $sql.=' AND organization_id=?';
            $params[]=$organizationId;
        }
        $rows=q($sql,$params)->fetchAll();
        $count=0;
        foreach ($rows as $row) {
            $statement=q('UPDATE organization_invitations SET status=?,updated_at=? WHERE organization_id=? AND id=? AND status=? AND expires_at<=?',
                ['expired',$now,(int)$row['organization_id'],(int)$row['id'],'pending',$now]);
            if ($statement->rowCount()!==1) continue;
            b2b_audit_record((int)$row['organization_id'],'system',null,'invitation.expired','invitation',(int)$row['id'],[
                'role_id'=>(int)$row['role_id'],
                'expires_at'=>(string)$row['expires_at'],
            ]);
            $count++;
        }
        return $count;
    });
}

// Invitations are listed without the token digest; the SELECT never reads it.
const B2B_INVITATION_PUBLIC_COLUMNS='id,organization_id,role_id,invited_user_id,invited_phone,invited_email,status,invited_by_user_id,expires_at,accepted_at,accepted_membership_id,created_at,updated_at';

function b2b_invitation_list(array $context,array $filters=[],int $limit=100): array {
    b2b_authorization_require($context,'members.view');
    $organizationId=(int)$context['organization_id'];
    b2b_invitation_expire_due($organizationId);
    $limit=max(1,min(200,$limit));
    $sql='SELECT '.B2B_INVITATION_PUBLIC_COLUMNS.' FROM organization_invitations WHERE organization_id=?';
    $params=[$organizationId];
    $status=trim((string)($filters['status'] ?? ''));
    if ($status!=='') {
        if (!in_array($status,B2B_INVITATION_STATUSES,true)) throw new B2BError(422,'validation_error','وضعیت دعوت معتبر نیست.',['status'=>'وضعیت معتبر نیست.']);
        $sql.=' AND status=?';
        $params[]=$status;
    }
    $sql.=' ORDER BY id DESC LIMIT '.$limit;
    $rows=b2b_read_retry(fn()=>q($sql,$params)->fetchAll());
    $roles=[];
    foreach (q('SELECT id,role_key,title FROM organization_roles WHERE organization_id=?',[$organizationId])->fetchAll() as $role) {
        $roles[(int)$role['id']]=$role;
    }
    $items=[];
    foreach ($rows as $row) $items[]=b2b_invitation_format($row,$roles[(int)$row['role_id']] ?? null);
    return $items;
}

function b2b_invitation_create(array $context,array $input): array {
    b2b_authorization_require($context,'members.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];
    b2b_invitation_expire_due($organizationId);

    $roleId=b2b_int($input['role_id'] ?? null);
    $role=b2b_require_scoped(b2b_role_fetch($organizationId,$roleId),'role_not_found','نقش پیدا نشد.');
    if ((string)$role['role_key']==='owner') {
        throw new B2BError(409,'owner_role_reserved','نقش مالک فقط از طریق انتقال مالکیت اعطا می‌شود.');
    }
    b2b_authorization_assert_subset($context['permissions'],array_keys(b2b_role_permissions($organizationId,$roleId)));

    $hasUser=array_key_exists('invited_user_id',$input) && $input['invited_user_id']!==null && $input['invited_user_id']!=='';
    $hasPhone=is_scalar($input['invited_phone'] ?? null) && trim((string)$input['invited_phone'])!=='';
    $hasEmail=is_scalar($input['invited_email'] ?? null) && trim((string)$input['invited_email'])!=='';
    if ((int)$hasUser+(int)$hasPhone+(int)$hasEmail!==1) {
        throw new B2BError(422,'validation_error','دقیقاً یکی از شناسهٔ کاربر، شماره یا ایمیل دعوت‌شونده باید فرستاده شود.',['recipient'=>'یکی از شناسهٔ کاربر، شماره یا ایمیل دعوت‌شونده را وارد کنید.']);
    }

    $invitedUserId=null;
    $invitedPhone=null;
    $invitedEmail=null;
    if ($hasUser) {
        $invitedUserId=b2b_int($input['invited_user_id']);
        $exists=q('SELECT id FROM users WHERE id=?',[$invitedUserId])->fetchColumn();
        if (!$exists) throw new B2BError(422,'validation_error','کاربر دعوت‌شونده پیدا نشد.',['invited_user_id'=>'این کاربر پیدا نشد.']);
    } elseif ($hasPhone) {
        $invitedPhone=b2b_normalize_phone((string)$input['invited_phone']);
        if ($invitedPhone===null) throw new B2BError(422,'validation_error','شمارهٔ دعوت معتبر نیست.',['invited_phone'=>'شماره معتبر نیست.']);
    } else {
        $invitedEmail=b2b_normalize_email((string)$input['invited_email']);
        if ($invitedEmail===null) throw new B2BError(422,'validation_error','ایمیل دعوت معتبر نیست.',['invited_email'=>'ایمیل معتبر نیست.']);
    }

    $ttlHours=B2B_INVITATION_DEFAULT_TTL_HOURS;
    if (array_key_exists('expires_in_hours',$input) && $input['expires_in_hours']!==null && $input['expires_in_hours']!=='') {
        if (!b2b_is_int($input['expires_in_hours'])) {
            throw new B2BError(422,'validation_error','مدت اعتبار دعوت معتبر نیست.',['expires_in_hours'=>'مدت اعتبار معتبر نیست.']);
        }
        $ttlHours=(int)$input['expires_in_hours'];
        if ($ttlHours<1 || $ttlHours>B2B_INVITATION_MAX_TTL_HOURS) {
            throw new B2BError(422,'validation_error','مدت اعتبار دعوت باید بین ۱ تا '.B2B_INVITATION_MAX_TTL_HOURS.' ساعت باشد.',['expires_in_hours'=>'مقدار معتبر نیست.']);
        }
    }

    $created=b2b_transaction(function(PDO $db) use ($context,$organizationId,$role,$roleId,$invitedUserId,$invitedPhone,$invitedEmail,$ttlHours): array {
        $createdAt=b2b_now();
        $expiresAt=b2b_now(time()+$ttlHours*3600);
        $duplicate=b2b_invitation_pending_duplicate($organizationId,$invitedUserId,$invitedPhone,$invitedEmail,$createdAt);
        if ($duplicate) throw new B2BError(409,'invitation_exists','برای این فرد یک دعوت فعال وجود دارد.');

        $token=bin2hex(random_bytes(32));
        $tokenHash=b2b_invitation_token_hash($token);
        q('INSERT INTO organization_invitations(organization_id,role_id,invited_user_id,invited_phone,invited_email,token_hash,status,invited_by_user_id,expires_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$organizationId,$roleId,$invitedUserId,$invitedPhone,$invitedEmail,$tokenHash,'pending',(int)$context['user_id'],$expiresAt,$createdAt,$createdAt]);
        $invitationId=(int)$db->lastInsertId();
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'invitation.created','invitation',$invitationId,[
            'role_key'=>(string)$role['role_key'],
            'invited_user_id'=>$invitedUserId,
            'has_phone'=>$invitedPhone!==null,
            'has_email'=>$invitedEmail!==null,
            'expires_at'=>$expiresAt,
        ]);
        $row=q('SELECT '.B2B_INVITATION_PUBLIC_COLUMNS.' FROM organization_invitations WHERE organization_id=? AND id=?',[$organizationId,$invitationId])->fetch();
        $formatted=b2b_invitation_format((array)$row,$role);
        // The raw token is returned exactly once, here, for delivery. It is
        // never stored and can never be read back through the API.
        $formatted['token']=$token;
        return $formatted;
    });
    // Delivery runs after the invitation transaction commits: an external
    // provider call must not hold the write lock, and a delivery failure must
    // never roll back or alter the stored invitation.
    return b2b_invitation_attach_delivery($context,$created,false);
}

function b2b_invitation_pending_duplicate(int $organizationId,?int $userId,?string $phone,?string $email,string $now): bool {
    if ($userId!==null) {
        return (bool)q('SELECT 1 FROM organization_invitations WHERE organization_id=? AND status=? AND expires_at>? AND invited_user_id=?',[$organizationId,'pending',$now,$userId])->fetchColumn();
    }
    if ($phone!==null) {
        return (bool)q('SELECT 1 FROM organization_invitations WHERE organization_id=? AND status=? AND expires_at>? AND invited_phone=?',[$organizationId,'pending',$now,$phone])->fetchColumn();
    }
    if ($email!==null) {
        return (bool)q('SELECT 1 FROM organization_invitations WHERE organization_id=? AND status=? AND expires_at>? AND invited_email=?',[$organizationId,'pending',$now,$email])->fetchColumn();
    }
    return false;
}

function b2b_invitation_revoke(array $context,int $invitationId): array {
    b2b_authorization_require($context,'members.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];

    $invitation=b2b_require_scoped(b2b_invitation_fetch($organizationId,$invitationId),'invitation_not_found','دعوت پیدا نشد.');
    if ($invitation['status']!=='pending') {
        throw new B2BError(409,'invalid_status_transition','فقط دعوت در انتظار را می‌توان لغو کرد.');
    }

    return b2b_transaction(function() use ($context,$organizationId,$invitationId,$invitation): array {
        $now=b2b_now();
        $statement=q('UPDATE organization_invitations SET status=?,updated_at=? WHERE organization_id=? AND id=? AND status=?',['canceled',$now,$organizationId,$invitationId,'pending']);
        if ($statement->rowCount()!==1) {
            throw new B2BError(409,'invalid_status_transition','وضعیت دعوت هم‌زمان تغییر کرد؛ دوباره تلاش کنید.');
        }
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'invitation.revoked','invitation',$invitationId,[
            'role_id'=>(int)$invitation['role_id'],
        ]);
        $row=q('SELECT '.B2B_INVITATION_PUBLIC_COLUMNS.' FROM organization_invitations WHERE organization_id=? AND id=?',[$organizationId,$invitationId])->fetch();
        return b2b_invitation_format((array)$row);
    });
}

function b2b_invitation_accept(array $user,string $token): array {
    $userId=(int)($user['id'] ?? 0);
    if ($userId<1) throw new B2BError(401,'auth_required','برای پذیرش دعوت وارد حساب خود شوید.');
    $token=trim($token);
    if ($token==='' || strlen($token)!==64 || preg_match('/^[a-f0-9]{64}$/D',$token)!==1) {
        throw new B2BError(404,'invitation_not_found','دعوت پیدا نشد.');
    }
    $tokenHash=b2b_invitation_token_hash($token);
    $invitation=q('SELECT * FROM organization_invitations WHERE token_hash=?',[$tokenHash])->fetch();
    if (!$invitation) throw new B2BError(404,'invitation_not_found','دعوت پیدا نشد.');

    $organizationId=(int)$invitation['organization_id'];
    $invitationId=(int)$invitation['id'];
    $status=(string)$invitation['status'];
    if ($status==='accepted') throw new B2BError(409,'invitation_accepted','این دعوت قبلاً پذیرفته شده است.');
    if ($status==='canceled') throw new B2BError(409,'invitation_canceled','این دعوت لغو شده است.');
    if ($status==='expired') {
        throw new B2BError(409,'invitation_expired','مهلت این دعوت به پایان رسیده است.');
    }
    if ((string)$invitation['expires_at']<=b2b_now()) {
        // Persist the transition before answering, so the stored status and the
        // audit trail agree with the refusal. The guarded claim below still
        // enforces the timestamp on its own.
        b2b_invitation_expire_due($organizationId);
        throw new B2BError(409,'invitation_expired','مهلت این دعوت به پایان رسیده است.');
    }

    if (!b2b_invitation_recipient_matches($invitation,$user)) {
        throw new B2BError(403,'invitation_recipient_mismatch','این دعوت برای حساب شما صادر نشده است.');
    }

    $organization=b2b_organization_row($organizationId);
    if (!$organization) throw new B2BError(404,'invitation_not_found','دعوت پیدا نشد.');
    if (!in_array((string)$organization['status'],B2B_WRITABLE_ORGANIZATION_STATUSES,true)) {
        throw new B2BError(409,'organization_not_writable','سازمان در وضعیت فعلی پذیرش عضو نمی‌پذیرد.');
    }
    $role=b2b_role_fetch($organizationId,(int)$invitation['role_id']);
    if (!$role) throw new B2BError(409,'role_not_found','نقش این دعوت معتبر نیست.');

    return b2b_transaction(function(PDO $db) use ($user,$userId,$organizationId,$invitationId,$invitation,$organization,$role): array {
        $now=b2b_now();
        $statement=q("UPDATE organization_invitations SET status='accepted',accepted_at=?,updated_at=?
            WHERE organization_id=? AND id=? AND status='pending' AND expires_at>?",[$now,$now,$organizationId,$invitationId,$now]);
        if ($statement->rowCount()!==1) {
            $fresh=b2b_invitation_fetch($organizationId,$invitationId);
            if ($fresh && $fresh['status']==='accepted') throw new B2BError(409,'invitation_accepted','این دعوت قبلاً پذیرفته شده است.');
            if ($fresh && $fresh['status']==='canceled') throw new B2BError(409,'invitation_canceled','این دعوت لغو شده است.');
            throw new B2BError(409,'invitation_expired','مهلت این دعوت به پایان رسیده است.');
        }

        $membership=b2b_membership_for_user($organizationId,$userId);
        if ($membership && in_array((string)$membership['status'],['active','suspended'],true)) {
            throw new B2BError(409,'membership_exists','شما از قبل عضو این سازمان هستید.');
        }
        $joinedAt=$now;
        if ($membership) {
            $joinedAt=$membership['joined_at']!==null ? (string)$membership['joined_at'] : $now;
            q('UPDATE organization_memberships SET role_id=?,status=?,joined_at=?,removed_at=NULL,updated_at=? WHERE organization_id=? AND id=?',
                [(int)$role['id'],'active',$joinedAt,$now,$organizationId,(int)$membership['id']]);
            $membershipId=(int)$membership['id'];
        } else {
            q('INSERT INTO organization_memberships(organization_id,user_id,role_id,status,joined_at,removed_at,created_at,updated_at) VALUES (?,?,?,?,?,NULL,?,?)',
                [$organizationId,$userId,(int)$role['id'],'active',$joinedAt,$now,$now]);
            $membershipId=(int)$db->lastInsertId();
        }
        b2b_membership_capacity_enforce($organizationId,(string)$role['role_key']);
        q('UPDATE organization_invitations SET accepted_membership_id=?,updated_at=? WHERE organization_id=? AND id=?',[$membershipId,$now,$organizationId,$invitationId]);

        b2b_audit_record($organizationId,'user',$userId,'invitation.accepted','invitation',$invitationId,[
            'membership_id'=>$membershipId,
            'role_key'=>(string)$role['role_key'],
        ]);

        return [
            'organization'=>[
                'id'=>(int)$organization['id'],
                'name'=>(string)$organization['name'],
                'slug'=>(string)$organization['slug'],
                'status'=>(string)$organization['status'],
            ],
            'membership'=>[
                'id'=>$membershipId,
                'user_id'=>$userId,
                'role_id'=>(int)$role['id'],
                'role_key'=>(string)$role['role_key'],
                'role_title'=>(string)$role['title'],
                'status'=>'active',
                'joined_at'=>$joinedAt,
            ],
        ];
    });
}

function b2b_invitation_recipient_matches(array $invitation,array $user): bool {
    $userId=(int)($user['id'] ?? 0);
    if ($invitation['invited_user_id']!==null && (int)$invitation['invited_user_id']===$userId) return true;
    if ($invitation['invited_phone']!==null) {
        $userPhone=b2b_normalize_phone_loose((string)($user['phone'] ?? ''));
        $invitedPhone=b2b_normalize_phone_loose((string)$invitation['invited_phone']);
        if ($userPhone!=='' && $userPhone===$invitedPhone) return true;
    }
    if ($invitation['invited_email']!==null) {
        $userEmail=strtolower(trim((string)($user['email'] ?? '')));
        if ($userEmail!=='' && hash_equals(strtolower(trim((string)$invitation['invited_email'])),$userEmail)) return true;
    }
    return false;
}

// A comparison helper that never throws on an unexpected stored value.
function b2b_normalize_phone_loose(string $phone): string {
    $normalized=preg_replace('/[\s\-()]/u','',trim($phone)) ?? '';
    return preg_match('/^\+?[0-9]{7,15}$/D',$normalized)===1 ? $normalized : '';
}

// Task 00-C — invitation delivery.
//
// A raw token exists only in memory at issuance: when an invitation is created,
// or when a delivery retry rotates the token of the same pending row. Delivery
// is attempted at that moment and the attempt is recorded as
// `invitation.delivery_attempted` (and `invitation.delivery_failed` when the
// outcome is not 'delivered'). Neither the token nor its digest ever enters an
// audit row or a log line.
function b2b_invitation_attach_delivery(array $context,array $invitation,bool $rotated): array {
    $delivery=b2b_invitation_attempt_delivery($context,(int)$invitation['id'],(string)$invitation['token'],$rotated);
    $invitation['delivery']=$delivery;
    return $invitation;
}

function b2b_invitation_attempt_delivery(array $context,int $invitationId,string $token,bool $rotated): array {
    $organizationId=(int)$context['organization_id'];
    $invitation=b2b_invitation_fetch($organizationId,$invitationId);
    $channel=$invitation ? b2b_invitation_delivery_channel_for($invitation) : null;
    $recipient=$invitation ? b2b_invitation_delivery_recipient($invitation) : null;
    // An invitation addressed to an existing user id carries no external
    // channel. There is nothing to deliver, and recording it as a delivery
    // failure would be misleading, so it is reported as not applicable and
    // leaves no audit row. The caller still receives the raw token once.
    if ($channel===null || $recipient===null) {
        return ['channel'=>null,'status'=>'not_applicable','reason'=>'no_recipient'];
    }
    $result=b2b_invitation_delivery_send($channel,$recipient,$token);
    $actorId=(int)$context['user_id'];
    try {
        b2b_transaction(function() use ($organizationId,$actorId,$invitationId,$channel,$result,$rotated): void {
            b2b_audit_record($organizationId,'user',$actorId,'invitation.delivery_attempted','invitation',$invitationId,[
                'channel'=>$channel,
                'status'=>$result['status'],
                'reason'=>$result['reason'],
                'token_rotated'=>$rotated,
            ]);
            if ($result['status']!=='delivered') {
                b2b_audit_record($organizationId,'user',$actorId,'invitation.delivery_failed','invitation',$invitationId,[
                    'channel'=>$channel,
                    'reason'=>$result['reason'],
                ]);
            }
        });
    } catch (Throwable $e) {
        // The invitation and its token are already committed; a failure to
        // record the delivery attempt is logged (never silent) and does not
        // change the reported provider outcome.
        app_error_log('Invitation delivery audit failed',$e);
    }
    return ['channel'=>$channel,'status'=>$result['status'],'reason'=>$result['reason']];
}

// Re-sends a pending invitation. The raw token cannot be recovered from its
// digest, so a retry issues a new token for the same invitation row: the
// previous token stops working immediately, no second pending invitation is
// created, and the invitation keeps its id, recipient role and expiry.
function b2b_invitation_deliver(array $context,int $invitationId): array {
    b2b_authorization_require($context,'members.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];

    $invitation=b2b_require_scoped(b2b_invitation_fetch($organizationId,$invitationId),'invitation_not_found','دعوت پیدا نشد.');
    $status=(string)$invitation['status'];
    if ($status==='accepted') throw new B2BError(409,'invitation_accepted','این دعوت قبلاً پذیرفته شده است.');
    if ($status==='canceled') throw new B2BError(409,'invitation_canceled','این دعوت لغو شده است.');
    if ($status==='expired') throw new B2BError(409,'invitation_expired','مهلت این دعوت به پایان رسیده است.');
    if ((string)$invitation['expires_at']<=b2b_now()) {
        b2b_invitation_expire_due($organizationId);
        throw new B2BError(409,'invitation_expired','مهلت این دعوت به پایان رسیده است.');
    }

    $token=b2b_transaction(function() use ($organizationId,$invitationId): string {
        $now=b2b_now();
        $fresh=bin2hex(random_bytes(32));
        $tokenHash=b2b_invitation_token_hash($fresh);
        $statement=q("UPDATE organization_invitations SET token_hash=?,updated_at=?
            WHERE organization_id=? AND id=? AND status='pending' AND expires_at>?",[$tokenHash,$now,$organizationId,$invitationId,$now]);
        if ($statement->rowCount()!==1) {
            $current=b2b_invitation_fetch($organizationId,$invitationId);
            $currentStatus=(string)($current['status'] ?? '');
            if ($currentStatus==='accepted') throw new B2BError(409,'invitation_accepted','این دعوت قبلاً پذیرفته شده است.');
            if ($currentStatus==='canceled') throw new B2BError(409,'invitation_canceled','این دعوت لغو شده است.');
            throw new B2BError(409,'invitation_expired','مهلت این دعوت به پایان رسیده است.');
        }
        return $fresh;
    });

    $row=(array)q('SELECT '.B2B_INVITATION_PUBLIC_COLUMNS.' FROM organization_invitations WHERE organization_id=? AND id=?',[$organizationId,$invitationId])->fetch();
    $formatted=b2b_invitation_format($row);
    $formatted['token']=$token;
    return b2b_invitation_attach_delivery($context,$formatted,true);
}
