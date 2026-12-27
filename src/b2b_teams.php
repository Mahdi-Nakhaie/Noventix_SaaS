<?php
declare(strict_types=1);

require_once __DIR__.'/b2b_authorization.php';
require_once __DIR__.'/b2b_audit.php';

// Task 00-C — Team Service.
//
// Teams and team members are tenant-owned rows over the 00-A schema
// (organization_teams, organization_team_members). Every read and write takes
// the organization id from the context and includes it in the WHERE clause, so
// a team id or membership id from another organization resolves to a concealed
// 404 instead of crossing tenants.
//
// Invariants kept by this service:
//   - a team manager is an active membership of the same organization (the
//     composite foreign key is the second line of defence, the service checks
//     the membership status);
//   - a team member is an active membership of the same organization;
//   - a membership appears at most once per team: removing it flips the row to
//     'removed' (history preserved) and adding it again reactivates that same
//     row instead of inserting a second one;
//   - an archived team keeps its rows readable but rejects member, manager and
//     status changes until it is activated again;
//   - removing a membership from the organization detaches it from every team
//     and clears any team-manager pointer in the same transaction
//     (b2b_teams_on_membership_removed), so a removed member keeps no team
//     access or manager reference.
//
// Authorization uses the existing database-driven permissions: reads require
// `teams.view`, writes require `teams.manage`.

const B2B_TEAM_STATUSES=['active','archived'];
const B2B_TEAM_MEMBER_STATUSES=['active','removed'];

// The joined shape every read returns: the team row plus its manager identity
// and the count of active team members. Both LEFT JOINs are tenant-scoped.
const B2B_TEAM_SELECT='SELECT t.*,
        (SELECT COUNT(*) FROM organization_team_members tm
            WHERE tm.organization_id=t.organization_id AND tm.team_id=t.id AND tm.status=\'active\') AS active_member_count,
        mm.user_id AS manager_user_id, mm.status AS manager_status, mu.name AS manager_name
    FROM organization_teams t
    LEFT JOIN organization_memberships mm ON mm.organization_id=t.organization_id AND mm.id=t.manager_membership_id
    LEFT JOIN users mu ON mu.id=mm.user_id';

function b2b_team_fetch(int $organizationId,int $teamId): ?array {
    $row=q('SELECT * FROM organization_teams WHERE organization_id=? AND id=?',[$organizationId,$teamId])->fetch();
    return $row ?: null;
}

function b2b_team_view_fetch(int $organizationId,int $teamId): ?array {
    $row=q(B2B_TEAM_SELECT.' WHERE t.organization_id=? AND t.id=?',[$organizationId,$teamId])->fetch();
    return $row ?: null;
}

function b2b_team_format(array $row): array {
    $manager=null;
    if ($row['manager_membership_id']!==null) {
        $manager=[
            'membership_id'=>(int)$row['manager_membership_id'],
            'user_id'=>isset($row['manager_user_id']) && $row['manager_user_id']!==null ? (int)$row['manager_user_id'] : null,
            'name'=>(string)($row['manager_name'] ?? ''),
            'membership_status'=>(string)($row['manager_status'] ?? ''),
        ];
    }
    return [
        'id'=>(int)$row['id'],
        'organization_id'=>(int)$row['organization_id'],
        'name'=>(string)$row['name'],
        'description'=>(string)$row['description'],
        'status'=>(string)$row['status'],
        'manager_membership_id'=>$row['manager_membership_id']===null ? null : (int)$row['manager_membership_id'],
        'manager'=>$manager,
        'active_member_count'=>(int)($row['active_member_count'] ?? 0),
        'created_at'=>(string)$row['created_at'],
        'updated_at'=>(string)$row['updated_at'],
    ];
}

// The fully joined team after a write, so every mutating call returns the same
// shape the read endpoints return.
function b2b_team_read(int $organizationId,int $teamId): array {
    $row=b2b_team_view_fetch($organizationId,$teamId);
    if (!$row) throw new B2BError(404,'team_not_found','تیم پیدا نشد.');
    return b2b_team_format($row);
}

function b2b_team_list(array $context,array $filters=[],int $limit=100,?int $beforeId=null): array {
    b2b_authorization_require($context,'teams.view');
    $organizationId=(int)$context['organization_id'];
    $limit=max(1,min(200,$limit));
    $sql=B2B_TEAM_SELECT.' WHERE t.organization_id=?';
    $params=[$organizationId];
    $status=trim((string)($filters['status'] ?? ''));
    if ($status!=='') {
        if (!in_array($status,B2B_TEAM_STATUSES,true)) {
            throw new B2BError(422,'validation_error','وضعیت تیم معتبر نیست.',['status'=>'وضعیت معتبر نیست.']);
        }
        $sql.=' AND t.status=?';
        $params[]=$status;
    }
    if ($beforeId!==null && $beforeId>0) {
        $sql.=' AND t.id<?';
        $params[]=$beforeId;
    }
    $sql.=' ORDER BY t.id DESC LIMIT '.$limit;
    $rows=b2b_read_retry(fn()=>q($sql,$params)->fetchAll());
    $items=[];
    foreach ($rows as $row) $items[]=b2b_team_format($row);
    return $items;
}

function b2b_team_get(array $context,int $teamId): array {
    b2b_authorization_require($context,'teams.view');
    return b2b_team_read((int)$context['organization_id'],$teamId);
}

const B2B_TEAM_PROTECTED_FIELDS=['id','organization_id','status','manager_membership_id','created_at','updated_at'];

// A team manager must be an active membership of this organization. The
// membership lookup is tenant-scoped, so a foreign id is a concealed 404.
function b2b_team_require_manager_membership(int $organizationId,int $managerMembershipId): array {
    $membership=b2b_require_scoped(b2b_membership_fetch($organizationId,$managerMembershipId),'member_not_found','عضو پیدا نشد.');
    if ((string)$membership['status']!=='active') {
        throw new B2BError(409,'member_not_active','مدیر تیم باید عضو فعال همین سازمان باشد.');
    }
    return $membership;
}

function b2b_team_name_taken(int $organizationId,string $name,?int $exceptTeamId=null): bool {
    if ($exceptTeamId===null) {
        return (bool)q('SELECT 1 FROM organization_teams WHERE organization_id=? AND LOWER(name)=LOWER(?)',[$organizationId,$name])->fetchColumn();
    }
    return (bool)q('SELECT 1 FROM organization_teams WHERE organization_id=? AND LOWER(name)=LOWER(?) AND id<>?',[$organizationId,$name,$exceptTeamId])->fetchColumn();
}

function b2b_team_create(array $context,array $input): array {
    b2b_authorization_require($context,'teams.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];

    $name=(string)b2b_field_string($input,'name',1,160,'نام تیم');
    $description=(string)(b2b_field_string($input,'description',0,1000,'توضیح تیم',false) ?? '');
    $managerMembershipId=null;
    if (array_key_exists('manager_membership_id',$input) && $input['manager_membership_id']!==null && $input['manager_membership_id']!=='') {
        $managerMembershipId=b2b_int($input['manager_membership_id']);
        b2b_team_require_manager_membership($organizationId,$managerMembershipId);
    }

    return b2b_transaction(function(PDO $db) use ($context,$organizationId,$name,$description,$managerMembershipId): array {
        if (b2b_team_name_taken($organizationId,$name)) {
            throw new B2BError(409,'team_exists','تیمی با این نام در سازمان وجود دارد.');
        }
        $now=b2b_now();
        try {
            q('INSERT INTO organization_teams(organization_id,name,description,status,manager_membership_id,created_at,updated_at) VALUES (?,?,?,?,?,?,?)',
                [$organizationId,$name,$description,'active',$managerMembershipId,$now,$now]);
        } catch (PDOException $e) {
            if (b2b_is_constraint_violation($e)) throw new B2BError(409,'team_exists','تیمی با این نام در سازمان وجود دارد.');
            throw $e;
        }
        $teamId=(int)$db->lastInsertId();
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'team.created','team',$teamId,[
            'name'=>$name,
            'manager_membership_id'=>$managerMembershipId,
        ]);
        return b2b_team_read($organizationId,$teamId);
    });
}

function b2b_team_update(array $context,int $teamId,array $input): array {
    b2b_authorization_require($context,'teams.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];
    $team=b2b_require_scoped(b2b_team_fetch($organizationId,$teamId),'team_not_found','تیم پیدا نشد.');
    b2b_team_require_active($team);

    foreach (B2B_TEAM_PROTECTED_FIELDS as $field) {
        if (array_key_exists($field,$input)) {
            throw new B2BError(422,'protected_field','این فیلد از این مسیر قابل تغییر نیست.',[$field=>'این فیلد فقط‌خواندنی است.']);
        }
    }
    $changes=[];
    if (array_key_exists('name',$input)) {
        $changes['name']=(string)b2b_field_string($input,'name',1,160,'نام تیم');
    }
    if (array_key_exists('description',$input)) {
        $changes['description']=(string)(b2b_field_string($input,'description',0,1000,'توضیح تیم',false) ?? '');
    }
    if ($changes===[]) {
        throw new B2BError(422,'validation_error','هیچ فیلد قابل تغییری فرستاده نشده است.');
    }

    return b2b_transaction(function() use ($context,$organizationId,$teamId,$changes): array {
        if (isset($changes['name']) && b2b_team_name_taken($organizationId,$changes['name'],$teamId)) {
            throw new B2BError(409,'team_exists','تیمی با این نام در سازمان وجود دارد.');
        }
        $assignments=[];
        $params=[];
        foreach ($changes as $column=>$value) {
            $assignments[]=$column.'=?';
            $params[]=$value;
        }
        $assignments[]='updated_at=?';
        $params[]=b2b_now();
        $params[]=$organizationId;
        $params[]=$teamId;
        try {
            q('UPDATE organization_teams SET '.implode(',',$assignments).' WHERE organization_id=? AND id=?',$params);
        } catch (PDOException $e) {
            if (b2b_is_constraint_violation($e)) throw new B2BError(409,'team_exists','تیمی با این نام در سازمان وجود دارد.');
            throw $e;
        }
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'team.updated','team',$teamId,['fields'=>array_keys($changes)]);
        return b2b_team_read($organizationId,$teamId);
    });
}

function b2b_team_set_status(array $context,int $teamId,string $newStatus): array {
    b2b_authorization_require($context,'teams.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];
    if (!in_array($newStatus,B2B_TEAM_STATUSES,true)) {
        throw new B2BError(422,'validation_error','وضعیت تیم معتبر نیست.',['status'=>'وضعیت معتبر نیست.']);
    }
    $team=b2b_require_scoped(b2b_team_fetch($organizationId,$teamId),'team_not_found','تیم پیدا نشد.');
    $oldStatus=(string)$team['status'];
    if ($oldStatus===$newStatus) return b2b_team_read($organizationId,$teamId);

    return b2b_transaction(function() use ($context,$organizationId,$teamId,$oldStatus,$newStatus): array {
        $statement=q('UPDATE organization_teams SET status=?,updated_at=? WHERE organization_id=? AND id=? AND status=?',
            [$newStatus,b2b_now(),$organizationId,$teamId,$oldStatus]);
        if ($statement->rowCount()!==1) {
            throw new B2BError(409,'invalid_status_transition','وضعیت تیم هم‌زمان تغییر کرد؛ دوباره تلاش کنید.');
        }
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],$newStatus==='archived' ? 'team.archived' : 'team.activated','team',$teamId,[
            'from'=>$oldStatus,
            'to'=>$newStatus,
        ]);
        return b2b_team_read($organizationId,$teamId);
    });
}

// The team-member row with its membership identity. The join keeps the
// organization id on both sides; contact details stay out of this shape
// because `teams.view` is granted to employees who lack `members.view`.
const B2B_TEAM_MEMBER_SELECT='SELECT tm.id, tm.organization_id, tm.team_id, tm.membership_id, tm.status, tm.removed_at, tm.created_at, tm.updated_at,
        m.user_id AS user_id, m.status AS membership_status, r.role_key AS role_key, r.title AS role_title, u.name AS user_name
    FROM organization_team_members tm
    INNER JOIN organization_memberships m ON m.organization_id=tm.organization_id AND m.id=tm.membership_id
    INNER JOIN users u ON u.id=m.user_id
    LEFT JOIN organization_roles r ON r.organization_id=m.organization_id AND r.id=m.role_id';

function b2b_team_member_format(array $row): array {
    return [
        'id'=>(int)$row['id'],
        'organization_id'=>(int)$row['organization_id'],
        'team_id'=>(int)$row['team_id'],
        'membership_id'=>(int)$row['membership_id'],
        'user_id'=>(int)$row['user_id'],
        'name'=>(string)($row['user_name'] ?? ''),
        'role_key'=>$row['role_key']===null ? null : (string)$row['role_key'],
        'role_title'=>$row['role_title']===null ? null : (string)$row['role_title'],
        'membership_status'=>(string)$row['membership_status'],
        'status'=>(string)$row['status'],
        'removed_at'=>$row['removed_at']===null ? null : (string)$row['removed_at'],
        'created_at'=>(string)$row['created_at'],
        'updated_at'=>(string)$row['updated_at'],
    ];
}

function b2b_team_member_fetch(int $organizationId,int $teamId,int $membershipId): ?array {
    $row=q(B2B_TEAM_MEMBER_SELECT.' WHERE tm.organization_id=? AND tm.team_id=? AND tm.membership_id=?',[$organizationId,$teamId,$membershipId])->fetch();
    return $row ?: null;
}

function b2b_team_member_list(array $context,int $teamId,array $filters=[],int $limit=200): array {
    b2b_authorization_require($context,'teams.view');
    $organizationId=(int)$context['organization_id'];
    b2b_require_scoped(b2b_team_fetch($organizationId,$teamId),'team_not_found','تیم پیدا نشد.');

    $limit=max(1,min(200,$limit));
    $sql=B2B_TEAM_MEMBER_SELECT.' WHERE tm.organization_id=? AND tm.team_id=?';
    $params=[$organizationId,$teamId];
    $status=trim((string)($filters['status'] ?? ''));
    if ($status!=='') {
        if (!in_array($status,B2B_TEAM_MEMBER_STATUSES,true)) {
            throw new B2BError(422,'validation_error','وضعیت عضویت تیم معتبر نیست.',['status'=>'وضعیت معتبر نیست.']);
        }
        $sql.=' AND tm.status=?';
        $params[]=$status;
    }
    $sql.=" ORDER BY CASE tm.status WHEN 'active' THEN 0 ELSE 1 END, tm.id ASC LIMIT ".$limit;
    $rows=b2b_read_retry(fn()=>q($sql,$params)->fetchAll());
    $items=[];
    foreach ($rows as $row) $items[]=b2b_team_member_format($row);
    return $items;
}

// Archived teams stay readable and keep their rows, but every structural
// change (members, manager, status re-open) is refused until the team is
// activated again.
function b2b_team_require_active(array $team): void {
    if ((string)$team['status']==='archived') {
        throw new B2BError(409,'team_archived','تیم بایگانی‌شده قابل تغییر نیست؛ ابتدا آن را فعال کنید.');
    }
}

function b2b_team_member_add(array $context,int $teamId,int $membershipId): array {
    b2b_authorization_require($context,'teams.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];

    $team=b2b_require_scoped(b2b_team_fetch($organizationId,$teamId),'team_not_found','تیم پیدا نشد.');
    b2b_team_require_active($team);
    $membership=b2b_require_scoped(b2b_membership_fetch($organizationId,$membershipId),'member_not_found','عضو پیدا نشد.');
    if ((string)$membership['status']!=='active') {
        throw new B2BError(409,'member_not_active','فقط عضو فعال سازمان را می‌توان به تیم افزود.');
    }

    return b2b_transaction(function(PDO $db) use ($context,$organizationId,$teamId,$membershipId,$membership): array {
        $now=b2b_now();
        $existing=q('SELECT id,status FROM organization_team_members WHERE organization_id=? AND team_id=? AND membership_id=?',[$organizationId,$teamId,$membershipId])->fetch();
        if ($existing && (string)$existing['status']==='active') {
            throw new B2BError(409,'team_member_exists','این عضو از قبل در تیم است.');
        }
        if ($existing) {
            // Re-adding a removed member reuses the same row so the unique
            // (team_id, membership_id) key is never duplicated and history stays
            // in one place.
            $statement=q("UPDATE organization_team_members SET status='active',removed_at=NULL,updated_at=? WHERE organization_id=? AND id=? AND status='removed'",
                [$now,$organizationId,(int)$existing['id']]);
            if ($statement->rowCount()!==1) {
                throw new B2BError(409,'team_member_exists','وضعیت عضویت تیم هم‌زمان تغییر کرد؛ دوباره تلاش کنید.');
            }
        } else {
            try {
                q('INSERT INTO organization_team_members(organization_id,team_id,membership_id,status,removed_at,created_at,updated_at) VALUES (?,?,?,?,NULL,?,?)',
                    [$organizationId,$teamId,$membershipId,'active',$now,$now]);
            } catch (PDOException $e) {
                if (b2b_is_constraint_violation($e)) throw new B2BError(409,'team_member_exists','این عضو از قبل در تیم است.');
                throw $e;
            }
        }
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'team.member_added','team',$teamId,[
            'membership_id'=>$membershipId,
            'user_id'=>(int)$membership['user_id'],
        ]);
        $row=b2b_team_member_fetch($organizationId,$teamId,$membershipId);
        return b2b_team_member_format((array)$row);
    });
}

function b2b_team_member_remove(array $context,int $teamId,int $membershipId): array {
    b2b_authorization_require($context,'teams.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];

    $team=b2b_require_scoped(b2b_team_fetch($organizationId,$teamId),'team_not_found','تیم پیدا نشد.');
    b2b_team_require_active($team);
    $member=b2b_require_scoped(b2b_team_member_fetch($organizationId,$teamId,$membershipId),'team_member_not_found','عضو تیم پیدا نشد.');
    if ((string)$member['status']!=='active') {
        throw new B2BError(409,'invalid_status_transition','این عضو از قبل از تیم حذف شده است.');
    }

    return b2b_transaction(function() use ($context,$organizationId,$teamId,$membershipId,$team,$member): array {
        if ($team['manager_membership_id']!==null && (int)$team['manager_membership_id']===$membershipId) {
            throw new B2BError(409,'team_manager_assigned','این عضو مدیر تیم است؛ ابتدا مدیر تیم را تغییر دهید.');
        }
        $statement=q("UPDATE organization_team_members SET status='removed',removed_at=?,updated_at=? WHERE organization_id=? AND team_id=? AND membership_id=? AND status='active'",
            [b2b_now(),b2b_now(),$organizationId,$teamId,$membershipId]);
        if ($statement->rowCount()!==1) {
            throw new B2BError(409,'invalid_status_transition','وضعیت عضویت تیم هم‌زمان تغییر کرد؛ دوباره تلاش کنید.');
        }
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'team.member_removed','team',$teamId,[
            'membership_id'=>$membershipId,
            'user_id'=>(int)$member['user_id'],
        ]);
        $row=b2b_team_member_fetch($organizationId,$teamId,$membershipId);
        return b2b_team_member_format((array)$row);
    });
}

function b2b_team_manager_assign(array $context,int $teamId,int $managerMembershipId): array {
    b2b_authorization_require($context,'teams.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];

    $team=b2b_require_scoped(b2b_team_fetch($organizationId,$teamId),'team_not_found','تیم پیدا نشد.');
    b2b_team_require_active($team);
    $manager=b2b_team_require_manager_membership($organizationId,$managerMembershipId);
    $oldManagerId=$team['manager_membership_id']===null ? null : (int)$team['manager_membership_id'];
    if ($oldManagerId===$managerMembershipId) return b2b_team_read($organizationId,$teamId);

    return b2b_transaction(function() use ($context,$organizationId,$teamId,$managerMembershipId,$oldManagerId,$manager): array {
        $now=b2b_now();
        if ($oldManagerId===null) {
            $statement=q('UPDATE organization_teams SET manager_membership_id=?,updated_at=? WHERE organization_id=? AND id=? AND manager_membership_id IS NULL',
                [$managerMembershipId,$now,$organizationId,$teamId]);
        } else {
            $statement=q('UPDATE organization_teams SET manager_membership_id=?,updated_at=? WHERE organization_id=? AND id=? AND manager_membership_id=?',
                [$managerMembershipId,$now,$organizationId,$teamId,$oldManagerId]);
        }
        if ($statement->rowCount()!==1) {
            throw new B2BError(409,'invalid_status_transition','مدیریت تیم هم‌زمان تغییر کرد؛ دوباره تلاش کنید.');
        }
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],$oldManagerId===null ? 'team.manager_assigned' : 'team.manager_changed','team',$teamId,[
            'from_membership_id'=>$oldManagerId,
            'to_membership_id'=>$managerMembershipId,
            'to_user_id'=>(int)$manager['user_id'],
        ]);
        return b2b_team_read($organizationId,$teamId);
    });
}

// Called by the membership service inside the removal transaction. The removed
// member loses every active team membership and every team they managed is
// left without a manager, so no stale reference or team access survives.
function b2b_teams_on_membership_removed(int $organizationId,int $membershipId,?int $actorUserId): array {
    $now=b2b_now();
    $released=0;
    $memberships=q("SELECT id,team_id FROM organization_team_members WHERE organization_id=? AND membership_id=? AND status='active' ORDER BY id ASC",
        [$organizationId,$membershipId])->fetchAll();
    foreach ($memberships as $row) {
        $statement=q("UPDATE organization_team_members SET status='removed',removed_at=?,updated_at=? WHERE organization_id=? AND id=? AND status='active'",
            [$now,$now,$organizationId,(int)$row['id']]);
        if ($statement->rowCount()!==1) continue;
        $released++;
        b2b_audit_record($organizationId,'user',$actorUserId,'team.member_removed','team',(int)$row['team_id'],[
            'membership_id'=>$membershipId,
            'reason'=>'membership_removed',
        ]);
    }
    $cleared=0;
    $managed=q('SELECT id FROM organization_teams WHERE organization_id=? AND manager_membership_id=? ORDER BY id ASC',
        [$organizationId,$membershipId])->fetchAll(PDO::FETCH_COLUMN);
    foreach ($managed as $teamId) {
        $statement=q('UPDATE organization_teams SET manager_membership_id=NULL,updated_at=? WHERE organization_id=? AND id=? AND manager_membership_id=?',
            [$now,$organizationId,(int)$teamId,$membershipId]);
        if ($statement->rowCount()!==1) continue;
        $cleared++;
        b2b_audit_record($organizationId,'user',$actorUserId,'team.manager_cleared','team',(int)$teamId,[
            'from_membership_id'=>$membershipId,
            'reason'=>'membership_removed',
        ]);
    }
    return ['teams_released'=>$released,'managed_teams_cleared'=>$cleared];
}
