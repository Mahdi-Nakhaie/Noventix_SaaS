<?php
declare(strict_types=1);

require_once __DIR__.'/b2b_context.php';
require_once __DIR__.'/b2b_authorization.php';
require_once __DIR__.'/b2b_audit.php';
require_once __DIR__.'/b2b_professional_profiles.php';
require_once __DIR__.'/learning_projects.php';

// Task 07-G-2 — organization-scoped professional learning catalog.
//
// A catalog resource belongs to exactly one organization and points only at a
// public learning source that already exists in the product:
//   course  -> a published global courses row, referenced by its slug
//   project -> a shipped public project catalog key (curriculum/catalog.json)
// Per-user B2C rows (projects, lesson_progress) are never a source and are
// never read here. There is no cross-organization sharing of catalog rows.
//
// Linking a resource to a professional track changes only the catalog link
// table; it never writes role_id, permissions or memberships.

const B2B_CATALOG_RESOURCE_TYPES=['course','project'];
const B2B_CATALOG_PUBLISH_STATUSES=['draft','published'];
const B2B_CATALOG_RESOURCE_STATUSES=['active','archived'];

// 'ok' when the public source exists and may be used in an organization
// catalog; 'unpublished' for a draft course; 'missing' for anything else
// (including per-user project ids that are not public catalog keys).
function b2b_catalog_source_state(string $resourceType,string $resourceRef): string {
    if ($resourceType==='course') {
        $row=b2b_read_retry(fn()=>q('SELECT status FROM courses WHERE slug=?',[$resourceRef])->fetch());
        if (!$row) return 'missing';
        return (string)$row['status']==='published' ? 'ok' : 'unpublished';
    }
    if ($resourceType==='project') {
        foreach (lp_catalog() as $item) {
            if ((string)($item['key'] ?? '')===$resourceRef) return 'ok';
        }
        return 'missing';
    }
    return 'missing';
}

function b2b_catalog_source_require(string $resourceType,string $resourceRef): void {
    $state=b2b_catalog_source_state($resourceType,$resourceRef);
    if ($state==='unpublished') {
        throw new B2BError(422,'catalog_source_unpublished','این منبع آموزشی هنوز منتشر نشده و قابل افزودن به کاتالوگ نیست.',['resource_ref'=>'منبع منتشر نشده است.']);
    }
    if ($state!=='ok') {
        throw new B2BError(422,'catalog_source_not_found','منبع آموزشی عمومی با این شناسه پیدا نشد.',['resource_ref'=>'منبع عمومی پیدا نشد.']);
    }
}

function b2b_catalog_resource_enum(array $input,string $field,array $allowed,string $label,?string $default=null): string {
    if (!array_key_exists($field,$input) || $input[$field]===null) {
        if ($default!==null) return $default;
        throw new B2BError(422,'validation_error','مقدار '.$label.' معتبر نیست.',[$field=>'مقدار معتبر نیست.']);
    }
    $value=is_string($input[$field]) ? trim($input[$field]) : '';
    if (!in_array($value,$allowed,true)) {
        throw new B2BError(422,'validation_error','مقدار '.$label.' معتبر نیست.',[$field=>'مقدار معتبر نیست.']);
    }
    return $value;
}

function b2b_catalog_resource_format(array $row,array $tracks=[]): array {
    return [
        'id'=>(int)$row['id'],
        'organization_id'=>(int)$row['organization_id'],
        'resource_type'=>(string)$row['resource_type'],
        'resource_ref'=>(string)$row['resource_ref'],
        'title'=>(string)$row['title'],
        'description'=>$row['description']===null ? null : (string)$row['description'],
        'publish_status'=>(string)$row['publish_status'],
        'status'=>(string)$row['status'],
        'created_by_user_id'=>(int)$row['created_by_user_id'],
        'created_at'=>(string)$row['created_at'],
        'updated_at'=>(string)$row['updated_at'],
        'tracks'=>$tracks,
    ];
}

function b2b_catalog_resource_fetch(int $organizationId,int $resourceId): ?array {
    $row=b2b_read_retry(fn()=>q('SELECT * FROM organization_catalog_resources WHERE organization_id=? AND id=?',[$organizationId,$resourceId])->fetch());
    return $row ?: null;
}

function b2b_catalog_resource_tracks(int $organizationId,int $resourceId): array {
    $rows=b2b_read_retry(fn()=>q(
        'SELECT t.id,t.track_key,t.name,t.status FROM organization_catalog_resource_tracks l INNER JOIN organization_professional_tracks t ON t.organization_id=l.organization_id AND t.id=l.track_id WHERE l.organization_id=? AND l.resource_id=? ORDER BY t.id ASC',
        [$organizationId,$resourceId])->fetchAll());
    return array_map(fn(array $track): array=>[
        'id'=>(int)$track['id'],
        'track_key'=>(string)$track['track_key'],
        'name'=>(string)$track['name'],
        'status'=>(string)$track['status'],
    ],$rows);
}

function b2b_catalog_resource_payload(int $organizationId,int $resourceId): array {
    $row=(array)b2b_catalog_resource_fetch($organizationId,$resourceId);
    return b2b_catalog_resource_format($row,b2b_catalog_resource_tracks($organizationId,$resourceId));
}

// Read path: an active organization member with members.view may list the
// catalog. Archived entries stay readable; the default list hides them.
function b2b_catalog_resource_list(array $context,bool $includeArchived=false): array {
    b2b_authorization_require($context,'members.view');
    $organizationId=(int)$context['organization_id'];
    $sql='SELECT * FROM organization_catalog_resources WHERE organization_id=?';
    $params=[$organizationId];
    if (!$includeArchived) { $sql.=" AND status='active'"; }
    $sql.=' ORDER BY status ASC, id ASC';
    $rows=b2b_read_retry(fn()=>q($sql,$params)->fetchAll());
    $links=b2b_read_retry(fn()=>q(
        'SELECT l.resource_id,t.id,t.track_key,t.name,t.status FROM organization_catalog_resource_tracks l INNER JOIN organization_professional_tracks t ON t.organization_id=l.organization_id AND t.id=l.track_id WHERE l.organization_id=? ORDER BY t.id ASC',
        [$organizationId])->fetchAll());
    $byResource=[];
    foreach ($links as $link) {
        $byResource[(int)$link['resource_id']][]=[
            'id'=>(int)$link['id'],
            'track_key'=>(string)$link['track_key'],
            'name'=>(string)$link['name'],
            'status'=>(string)$link['status'],
        ];
    }
    return array_map(fn(array $row): array=>b2b_catalog_resource_format($row,$byResource[(int)$row['id']] ?? []),$rows);
}

function b2b_catalog_resource_get(array $context,int $resourceId): array {
    b2b_authorization_require($context,'members.view');
    $organizationId=(int)$context['organization_id'];
    b2b_require_scoped(b2b_catalog_resource_fetch($organizationId,$resourceId),'catalog_resource_not_found','منبع کاتالوگ پیدا نشد.');
    return b2b_catalog_resource_payload($organizationId,$resourceId);
}

function b2b_catalog_resource_fields(array $input,bool $creating): array {
    $fields=[];
    if ($creating) {
        $type=is_string($input['resource_type'] ?? null) ? trim($input['resource_type']) : '';
        if (!in_array($type,B2B_CATALOG_RESOURCE_TYPES,true)) {
            throw new B2BError(422,'validation_error','نوع منبع کاتالوگ معتبر نیست.',['resource_type'=>'نوع باید course یا project باشد.']);
        }
        $fields['resource_type']=$type;
        $fields['resource_ref']=(string)b2b_field_string($input,'resource_ref',2,120,'شناسه منبع',true);
        $fields['title']=(string)b2b_field_string($input,'title',2,160,'عنوان منبع',true);
        $fields['description']=b2b_field_string($input,'description',0,500,'توضیح',false);
        $fields['publish_status']=b2b_catalog_resource_enum($input,'publish_status',B2B_CATALOG_PUBLISH_STATUSES,'وضعیت انتشار','draft');
        return $fields;
    }
    if (array_key_exists('title',$input)) {
        $fields['title']=(string)b2b_field_string($input,'title',2,160,'عنوان منبع',true);
    }
    if (array_key_exists('description',$input)) {
        $fields['description']=b2b_field_string($input,'description',0,500,'توضیح',false);
    }
    if (array_key_exists('publish_status',$input) && $input['publish_status']!==null) {
        $fields['publish_status']=b2b_catalog_resource_enum($input,'publish_status',B2B_CATALOG_PUBLISH_STATUSES,'وضعیت انتشار');
    }
    if (array_key_exists('status',$input) && $input['status']!==null) {
        $fields['status']=b2b_catalog_resource_enum($input,'status',B2B_CATALOG_RESOURCE_STATUSES,'وضعیت منبع');
    }
    return $fields;
}

function b2b_catalog_resource_create(array $context,array $input): array {
    b2b_authorization_require($context,'learning.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];
    $fields=b2b_catalog_resource_fields($input,true);
    b2b_catalog_source_require($fields['resource_type'],$fields['resource_ref']);
    return b2b_transaction(function() use ($context,$organizationId,$fields): array {
        $existing=b2b_read_retry(fn()=>q('SELECT id FROM organization_catalog_resources WHERE organization_id=? AND resource_type=? AND resource_ref=?',
            [$organizationId,$fields['resource_type'],$fields['resource_ref']])->fetch());
        if ($existing) {
            throw new B2BError(409,'catalog_resource_exists','این منبع آموزشی قبلاً در کاتالوگ این سازمان ثبت شده است.',['resource_ref'=>'منبع تکراری است.']);
        }
        $now=b2b_now();
        q('INSERT INTO organization_catalog_resources (organization_id,resource_type,resource_ref,title,description,publish_status,status,created_by_user_id,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$organizationId,$fields['resource_type'],$fields['resource_ref'],$fields['title'],$fields['description'],$fields['publish_status'],'active',(int)$context['user_id'],$now,$now]);
        $resourceId=(int)db()->lastInsertId();
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'catalog_resource.created','catalog_resource',$resourceId,[
            'resource_type'=>$fields['resource_type'],
            'publish_status'=>$fields['publish_status'],
        ]);
        return b2b_catalog_resource_payload($organizationId,$resourceId);
    });
}

// resource_type and resource_ref are immutable after creation: the source
// identity is what the per-organization uniqueness key is built on.
function b2b_catalog_resource_update(array $context,int $resourceId,array $input): array {
    b2b_authorization_require($context,'learning.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];
    $fields=b2b_catalog_resource_fields($input,false);
    $replaceDescription=array_key_exists('description',$input);
    return b2b_transaction(function() use ($context,$organizationId,$resourceId,$fields,$replaceDescription): array {
        $resource=b2b_require_scoped(b2b_catalog_resource_fetch($organizationId,$resourceId),'catalog_resource_not_found','منبع کاتالوگ پیدا نشد.');
        $title=$fields['title'] ?? (string)$resource['title'];
        $description=$replaceDescription ? ($fields['description'] ?? null) : $resource['description'];
        $publishStatus=$fields['publish_status'] ?? (string)$resource['publish_status'];
        $status=$fields['status'] ?? (string)$resource['status'];
        q('UPDATE organization_catalog_resources SET title=?,description=?,publish_status=?,status=?,updated_at=? WHERE organization_id=? AND id=?',
            [$title,$description,$publishStatus,$status,b2b_now(),$organizationId,$resourceId]);
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'catalog_resource.updated','catalog_resource',$resourceId,[
            'publish_status'=>$publishStatus,
            'status'=>$status,
        ]);
        return b2b_catalog_resource_payload($organizationId,$resourceId);
    });
}

// Linking only touches the catalog link table. Active resources and active
// tracks qualify; an archived resource or archived track is a 409 conflict.
function b2b_catalog_resource_track_link(array $context,int $resourceId,int $trackId): array {
    b2b_authorization_require($context,'learning.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];
    return b2b_transaction(function() use ($context,$organizationId,$resourceId,$trackId): array {
        $resource=b2b_require_scoped(b2b_catalog_resource_fetch($organizationId,$resourceId),'catalog_resource_not_found','منبع کاتالوگ پیدا نشد.');
        if ((string)$resource['status']!=='active') {
            throw new B2BError(409,'catalog_resource_archived','منبع کاتالوگ بایگانی شده و قابل اتصال به تخصص حرفه‌ای نیست.',['resource_id'=>'منبع بایگانی شده است.']);
        }
        $track=b2b_professional_track_assignable($organizationId,$trackId);
        $existing=b2b_read_retry(fn()=>q('SELECT id FROM organization_catalog_resource_tracks WHERE organization_id=? AND resource_id=? AND track_id=?',
            [$organizationId,$resourceId,$trackId])->fetch());
        if ($existing) {
            throw new B2BError(409,'catalog_track_already_linked','این منبع قبلاً به این تخصص حرفه‌ای متصل شده است.',['track_id'=>'اتصال تکراری است.']);
        }
        q('INSERT INTO organization_catalog_resource_tracks (organization_id,resource_id,track_id,created_by_user_id,created_at) VALUES (?,?,?,?,?)',
            [$organizationId,$resourceId,$trackId,(int)$context['user_id'],b2b_now()]);
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'catalog_resource_track.linked','catalog_resource',$resourceId,[
            'track_id'=>$trackId,
            'track_key'=>(string)$track['track_key'],
        ]);
        return b2b_catalog_resource_payload($organizationId,$resourceId);
    });
}

function b2b_catalog_resource_track_unlink(array $context,int $resourceId,int $trackId): array {
    b2b_authorization_require($context,'learning.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];
    return b2b_transaction(function() use ($context,$organizationId,$resourceId,$trackId): array {
        b2b_require_scoped(b2b_catalog_resource_fetch($organizationId,$resourceId),'catalog_resource_not_found','منبع کاتالوگ پیدا نشد.');
        $link=b2b_require_scoped(b2b_read_retry(fn()=>q('SELECT id FROM organization_catalog_resource_tracks WHERE organization_id=? AND resource_id=? AND track_id=?',
            [$organizationId,$resourceId,$trackId])->fetch() ?: null),'catalog_track_link_not_found','اتصال این منبع به تخصص حرفه‌ای پیدا نشد.');
        q('DELETE FROM organization_catalog_resource_tracks WHERE organization_id=? AND resource_id=? AND track_id=?',[$organizationId,$resourceId,$trackId]);
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'catalog_resource_track.unlinked','catalog_resource',$resourceId,[
            'track_id'=>$trackId,
        ]);
        return b2b_catalog_resource_payload($organizationId,$resourceId);
    });
}