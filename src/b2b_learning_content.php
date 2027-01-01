<?php
declare(strict_types=1);

require_once __DIR__.'/b2b_context.php';
require_once __DIR__.'/b2b_professional_profiles.php';
require_once __DIR__.'/b2b_catalog.php';

// Task 07-G-3 — personalized professional learning content.
//
// A signed-in employee sees only the active catalog resources that their
// organization linked to the one active Professional Track assigned to their
// membership. Every rule below reuses the G-1 profile/track services and the
// G-2 catalog services; there is no parallel content store and no invented
// recommendation algorithm. The employee identity is passed in from the
// already-validated server context, never from a request value.
//
// A track is not an authorization object: resolving content never reads or
// writes role_id, permissions or memberships, and never yes/no-gates a
// permission. Personal B2C rows (lesson_progress, projects, purchases) are not
// read here; a resource link points at the existing public course/project page,
// which keeps applying its own public access policy.

// Catalog resource links map to the shipped public routes only:
//   course  -> /course/{slug}   (published global course)
//   project -> /project/{index} (catalog.json key -> 0-based PROJECTS index)
function b2b_learning_content_url(string $resourceType,string $resourceRef): ?string {
    if ($resourceType==='course') {
        if (preg_match('/^[a-z0-9-]{2,120}$/D',$resourceRef)!==1) return null;
        return url('course/'.$resourceRef);
    }
    if ($resourceType==='project') {
        foreach (PROJECTS as $index=>$item) {
            if ((string)($item['key'] ?? '')===$resourceRef) return url('project/'.(int)$index);
        }
        return null;
    }
    return null;
}

// The employee's own Professional Track, formatted exactly like the G-1
// profile payload, so the dashboard shows one consistent shape. Archived
// tracks stay readable (status is surfaced) but never resolve content.
function b2b_learning_content_track(int $organizationId,int $membershipId): ?array {
    $profile=b2b_professional_profile_fetch($organizationId,$membershipId);
    if (!$profile || $profile['professional_track_id']===null) return null;
    $track=b2b_professional_track_fetch($organizationId,(int)$profile['professional_track_id']);
    if (!$track) return null;
    return b2b_professional_profile_format($profile,$track)['professional_track'];
}

// Resolve the real, active, organization-owned learning content for one
// membership. Returns:
//   track   the assigned Professional Track (id, track_key, name, status) or null
//   state   'no_track' | 'track_archived' | 'ready'
//   items   active + published catalog resources linked to the active track
//           whose public source still exists (b2b_catalog_source_state 'ok')
// The result is fail-closed: anything archived, draft, missing or belonging to
// another organization/track is left out rather than padded with fake entries.
function b2b_learning_content_resolve(int $organizationId,int $membershipId): array {
    $result=['track'=>null,'state'=>'no_track','items'=>[]];
    if ($organizationId<1 || $membershipId<1) return $result;
    $track=b2b_learning_content_track($organizationId,$membershipId);
    if ($track===null) return $result;
    $result['track']=$track;
    if ((string)($track['status'] ?? '')!=='active') {
        $result['state']='track_archived';
        return $result;
    }
    $result['state']='ready';
    $rows=b2b_read_retry(fn()=>q(
        'SELECT r.id,r.organization_id,r.resource_type,r.resource_ref,r.title,r.description,r.publish_status,r.status
         FROM organization_catalog_resource_tracks l
         INNER JOIN organization_catalog_resources r
            ON r.organization_id=l.organization_id AND r.id=l.resource_id
         WHERE l.organization_id=? AND l.track_id=?
           AND r.status=? AND r.publish_status=?
         ORDER BY r.id ASC',
        [$organizationId,(int)$track['id'],'active','published'])->fetchAll());
    $items=[];
    foreach ($rows as $row) {
        $type=(string)$row['resource_type'];
        $ref=(string)$row['resource_ref'];
        // The organization catalog row must still point at a real public
        // source; a course unpublished or a project key removed drops out.
        if (b2b_catalog_source_state($type,$ref)!=='ok') continue;
        $target=b2b_learning_content_url($type,$ref);
        if ($target===null) continue;
        $items[]=[
            'id'=>(int)$row['id'],
            'resource_type'=>$type,
            'resource_ref'=>$ref,
            'title'=>(string)$row['title'],
            'description'=>$row['description']===null ? null : (string)$row['description'],
            'url'=>$target,
        ];
    }
    $result['items']=$items;
    return $result;
}