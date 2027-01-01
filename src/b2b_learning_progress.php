<?php
declare(strict_types=1);

require_once __DIR__.'/b2b_context.php';
require_once __DIR__.'/b2b_authorization.php';
require_once __DIR__.'/b2b_memberships.php';
require_once __DIR__.'/b2b_professional_profiles.php';
require_once __DIR__.'/b2b_learning_content.php';

// Task 07-G-5 — professional development insights and track-aware progress.
//
// This service derives insights only from records that already exist:
//   - the employee's own validated membership (07-F),
//   - the organization learning events written by the explicit API (07-E),
//   - the employee's Professional Track and profile (07-G-1),
//   - the active, published catalog resources linked to that track (07-G-2),
//   - the resolved track content (07-G-3).
// There is no parallel progress table, no score, no recommendation and no
// trend. A catalog course resource maps to organization events through the
// public course slug -> courses.id -> organization_learning_events.course_id.
// Project resources have no organization event model and are reported as
// available without recorded progress. Personal B2C rows (lesson_progress)
// are never read. Every query starts with organization_id = ? and is also
// bounded to the caller's own membership and user id.

// The employee identity comes only from the validated server-side context,
// re-read against the membership table exactly like the 07-F dashboard.
function b2b_professional_development_employee_guard(array $context): array {
    // Same organization-id resolution as the 07-E/07-F learning guard: only
    // the validated server-side context, never an input field.
    $organizationId=(int)($context['organization_id'] ?? 0);
    if ($organizationId<1) throw new B2BError(404,'organization_not_found','سازمان پیدا نشد.');
    $membershipId=(int)($context['membership']['id'] ?? 0);
    $userId=(int)($context['user_id'] ?? 0);
    if ($membershipId<1 || $userId<1) throw new B2BError(401,'auth_required','برای استفاده از این بخش وارد حساب خود شوید.');
    $membership=b2b_membership_fetch($organizationId,$membershipId);
    if (!$membership || (int)$membership['user_id']!==$userId) {
        throw new B2BError(404,'organization_not_found','سازمان پیدا نشد.');
    }
    if ((string)$membership['status']!=='active') {
        throw new B2BError(403,'membership_inactive','عضویت شما در این سازمان فعال نیست.');
    }
    $role=b2b_role_fetch($organizationId,(int)$membership['role_id']);
    if (!$role || empty($membership['joined_at'])) {
        throw new B2BError(403,'membership_inactive','نقش عضویت شما در این سازمان معتبر نیست.');
    }
    return [$organizationId,$membershipId,$userId];
}

// Same validated event joins the 07-F dashboard and 07-E report already use:
// organization origin, active membership at event, published lesson/course,
// real organization resource relation.
function b2b_professional_development_event_joins(): string {
    return " FROM organization_learning_events e
        INNER JOIN organization_memberships m ON m.organization_id=e.organization_id AND m.id=e.membership_id AND m.user_id=e.member_user_id
        INNER JOIN organization_memberships am ON am.organization_id=e.organization_id AND am.id=e.actor_membership_id AND am.user_id=e.actor_user_id
        INNER JOIN organization_roles r ON r.organization_id=e.organization_id AND r.id=e.role_id
        INNER JOIN organization_learning_resources res ON res.organization_id=e.organization_id AND res.lesson_id=e.lesson_id AND res.course_id=e.course_id
        INNER JOIN lessons l ON l.id=e.lesson_id AND l.course_id=e.course_id AND l.status='published'
        INNER JOIN courses c ON c.id=e.course_id AND c.status='published'
        WHERE e.organization_id=? AND e.membership_id=? AND e.member_user_id=? AND m.user_id=?
          AND e.origin='organization_api' AND e.membership_status_at_event='active' AND e.membership_joined_at IS NOT NULL";
}

function b2b_professional_development_empty(string $state,?array $track): array {
    return [
        'state'=>$state,
        'professional_track'=>$track,
        'summary'=>[
            'resources_total'=>0,
            'completed_resources'=>0,
            'in_progress_resources'=>0,
            'available_without_progress'=>0,
            'gap_resources'=>0,
            'progress_percent'=>null,
            'activities'=>0,
            'completed_activities'=>0,
            'history_available'=>false,
        ],
        'resources'=>[],
        'recent_activities'=>[],
    ];
}

function b2b_professional_development_insights(array $context): array {
    [$organizationId,$membershipId,$userId]=b2b_professional_development_employee_guard($context);
    $profile=b2b_professional_profile_fetch($organizationId,$membershipId);
    $content=b2b_learning_content_resolve($organizationId,$membershipId);
    $track=$content['track'];
    if (!$profile) return b2b_professional_development_empty('no_profile',null);
    if ($profile['professional_track_id']===null || $track===null) return b2b_professional_development_empty('no_track',null);
    if ($content['state']==='track_archived') return b2b_professional_development_empty('track_archived',$track);
    $items=$content['items'];
    if ($items===[]) return b2b_professional_development_empty('empty_catalog',$track);

    // Catalog course slugs -> published course ids, scoped to the resolved
    // items only. A slug that no longer resolves to a published course was
    // already dropped by b2b_learning_content_resolve.
    $slugs=[];
    foreach ($items as $item) {
        if ($item['resource_type']==='course') $slugs[$item['resource_ref']]=true;
    }
    $courseBySlug=[];
    if ($slugs!==[]) {
        $slugs=array_keys($slugs);
        $placeholders=implode(',',array_fill(0,count($slugs),'?'));
        $rows=q('SELECT id,slug FROM courses WHERE status=? AND slug IN ('.$placeholders.')',array_merge(['published'],$slugs))->fetchAll();
        foreach ($rows as $row) $courseBySlug[(string)$row['slug']]=(int)$row['id'];
    }
    $courseById=[];
    foreach ($items as $item) {
        if ($item['resource_type']==='course' && isset($courseBySlug[$item['resource_ref']])) {
            $courseById[$courseBySlug[$item['resource_ref']]]=true;
        }
    }
    $courseIds=array_keys($courseById);
    $stats=[];
    $recent=[];
    $activities=0;
    $completedActivities=0;
    if ($courseIds!==[]) {
        $in=implode(',',array_fill(0,count($courseIds),'?'));
        $args=array_merge([$organizationId,$membershipId,$userId,$userId],$courseIds);
        $joins=b2b_professional_development_event_joins().' AND e.course_id IN ('.$in.')';
        $rows=q('SELECT e.course_id, COUNT(*) AS activities, COALESCE(SUM(e.completed),0) AS completed_activities, COALESCE(AVG(e.progress_percent),0) AS average_progress, MAX(e.occurred_at) AS last_activity_at'.$joins.' GROUP BY e.course_id',$args)->fetchAll();
        foreach ($rows as $row) {
            $stats[(int)$row['course_id']]=[
                'activities'=>(int)$row['activities'],
                'completed_activities'=>(int)$row['completed_activities'],
                'average_progress_percent'=>round((float)$row['average_progress'],2),
                'last_activity_at'=>$row['last_activity_at']===null ? null : (string)$row['last_activity_at'],
            ];
        }
        // A course resource is completed only when the employee's most recent
        // real event on that course was a completion (same ordering as the
        // history below); any other recorded activity is in progress. Nothing
        // is inferred from lessons that were never recorded.
        $latestRows=q('SELECT e.course_id, e.completed'.$joins.' ORDER BY e.occurred_at DESC, e.id DESC',$args)->fetchAll();
        foreach ($latestRows as $row) {
            $latestCourse=(int)$row['course_id'];
            if (!isset($stats[$latestCourse]) || isset($stats[$latestCourse]['latest_completed'])) continue;
            $stats[$latestCourse]['latest_completed']=(int)$row['completed']===1;
        }
        $eventRows=q('SELECT e.id, e.lesson_id, l.title AS lesson_title, e.course_id, c.title AS course_title, e.activity_type, e.progress_percent, e.completed, e.occurred_at'.$joins.' ORDER BY e.occurred_at DESC, e.id DESC LIMIT 10',$args)->fetchAll();
        foreach ($eventRows as $row) {
            $recent[]=[
                'id'=>(int)$row['id'],
                'lesson_id'=>(int)$row['lesson_id'],
                'lesson_title'=>(string)$row['lesson_title'],
                'course_id'=>(int)$row['course_id'],
                'course_title'=>(string)$row['course_title'],
                'activity_type'=>(string)$row['activity_type'],
                'progress_percent'=>round((float)$row['progress_percent'],2),
                'completed'=>(int)$row['completed']===1,
                'occurred_at'=>(string)$row['occurred_at'],
            ];
        }
    }

    $resources=[];
    $counts=['completed'=>0,'in_progress'=>0,'not_started'=>0];
    foreach ($items as $item) {
        $courseId=$item['resource_type']==='course' ? ($courseBySlug[$item['resource_ref']] ?? 0) : 0;
        $stat=$courseId>0 && isset($stats[$courseId]) ? $stats[$courseId] : ['activities'=>0,'completed_activities'=>0,'average_progress_percent'=>0.0,'last_activity_at'=>null,'latest_completed'=>false];
        $status=$stat['activities']===0 ? 'not_started' : (($stat['latest_completed'] ?? false) ? 'completed' : 'in_progress');
        $counts[$status]++;
        $activities+=$stat['activities'];
        $completedActivities+=$stat['completed_activities'];
        $resources[]=[
            'id'=>(int)$item['id'],
            'resource_type'=>(string)$item['resource_type'],
            'resource_ref'=>(string)$item['resource_ref'],
            'title'=>(string)$item['title'],
            'url'=>(string)$item['url'],
            'status'=>$status,
            'activities'=>$stat['activities'],
            'completed_activities'=>$stat['completed_activities'],
            'average_progress_percent'=>$stat['average_progress_percent'],
            'last_activity_at'=>$stat['last_activity_at'],
        ];
    }
    $total=count($resources);
    return [
        'state'=>'ready',
        'professional_track'=>$track,
        'summary'=>[
            'resources_total'=>$total,
            'completed_resources'=>$counts['completed'],
            'in_progress_resources'=>$counts['in_progress'],
            'available_without_progress'=>$counts['not_started'],
            'gap_resources'=>$total-$counts['completed'],
            'progress_percent'=>$total>0 ? round($counts['completed']*100/$total,2) : null,
            'activities'=>$activities,
            'completed_activities'=>$completedActivities,
            'history_available'=>$activities>0,
        ],
        'resources'=>$resources,
        'recent_activities'=>$recent,
    ];
}