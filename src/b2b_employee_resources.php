<?php
declare(strict_types=1);

require_once __DIR__.'/b2b_context.php';
require_once __DIR__.'/b2b_professional_profiles.php';
require_once __DIR__.'/b2b_learning_content.php';

// Task 07-H — employee-scoped professional tools and automations.
//
// The employee identity is the already-validated server context (organization
// id + the signed-in user's own active membership id), never a request value.
// The one Professional Track assigned to that membership is resolved through
// the existing G-1 profile/track services, exactly like the G-3 content and
// G-5 insights resolvers. Only active catalog entries linked (through the
// organization-scoped link table) to that active track are exposed.
//
// Tools and automations are informational only here: this module never
// executes, schedules, triggers or orchestrates anything and never reads or
// writes roles, permissions or memberships. Personal B2C rows are never
// consulted. The result is fail-closed: anything archived, missing or linked
// to another organization or track is left out rather than padded with fake
// entries.

// Resolve the employee's own track and the explicit state that goes with it:
//   'no_profile'     the membership has no professional profile
//   'no_track'       a profile exists but no usable track is assigned
//   'track_archived' the assigned track is archived
//   'ready'          the assigned track is active and may resolve resources
// An invalid organization/membership scope never resolves anything.
function b2b_employee_track_scope(int $organizationId,int $membershipId): array {
    $scope=['state'=>'no_track','track'=>null];
    if ($organizationId<1 || $membershipId<1) return $scope;
    $profile=b2b_professional_profile_fetch($organizationId,$membershipId);
    if (!$profile) { $scope['state']='no_profile'; return $scope; }
    $track=b2b_learning_content_track($organizationId,$membershipId);
    if ($profile['professional_track_id']===null || $track===null) return $scope;
    $scope['track']=$track;
    if ((string)($track['status'] ?? '')!=='active') { $scope['state']='track_archived'; return $scope; }
    $scope['state']='ready';
    return $scope;
}

// Active professional tools linked to the employee's own active track.
// Returns ['state'=>'no_profile|no_track|track_archived|empty_catalog|ready',
// 'items'=>[['id','name','description','category','tool_type'], …]].
function b2b_employee_tools_resolve(int $organizationId,int $membershipId): array {
    $result=['state'=>'no_track','items'=>[]];
    $scope=b2b_employee_track_scope($organizationId,$membershipId);
    $result['state']=$scope['state'];
    if ($scope['state']!=='ready') return $result;
    $trackId=(int)$scope['track']['id'];
    $rows=b2b_read_retry(fn()=>q(
        'SELECT t.id,t.name,t.description,t.category,t.tool_type
         FROM organization_professional_tool_tracks l
         INNER JOIN organization_professional_tools t
            ON t.organization_id=l.organization_id AND t.id=l.tool_id
         WHERE l.organization_id=? AND l.track_id=? AND t.status=?
         ORDER BY t.id ASC',
        [$organizationId,$trackId,'active'])->fetchAll());
    foreach ($rows as $row) {
        $result['items'][]=[
            'id'=>(int)$row['id'],
            'name'=>(string)$row['name'],
            'description'=>$row['description']===null ? null : (string)$row['description'],
            'category'=>(string)$row['category'],
            'tool_type'=>(string)$row['tool_type'],
        ];
    }
    $result['state']=$result['items']===[] ? 'empty_catalog' : 'ready';
    return $result;
}

// Active professional automations linked to the employee's own active track.
// Same informational-only contract and shape as the tools resolver, with no
// tool_type field because automations have no type.
function b2b_employee_automations_resolve(int $organizationId,int $membershipId): array {
    $result=['state'=>'no_track','items'=>[]];
    $scope=b2b_employee_track_scope($organizationId,$membershipId);
    $result['state']=$scope['state'];
    if ($scope['state']!=='ready') return $result;
    $trackId=(int)$scope['track']['id'];
    $rows=b2b_read_retry(fn()=>q(
        'SELECT a.id,a.name,a.description,a.category
         FROM organization_professional_automation_tracks l
         INNER JOIN organization_professional_automations a
            ON a.organization_id=l.organization_id AND a.id=l.automation_id
         WHERE l.organization_id=? AND l.track_id=? AND a.status=?
         ORDER BY a.id ASC',
        [$organizationId,$trackId,'active'])->fetchAll());
    foreach ($rows as $row) {
        $result['items'][]=[
            'id'=>(int)$row['id'],
            'name'=>(string)$row['name'],
            'description'=>$row['description']===null ? null : (string)$row['description'],
            'category'=>(string)$row['category'],
        ];
    }
    $result['state']=$result['items']===[] ? 'empty_catalog' : 'ready';
    return $result;
}
