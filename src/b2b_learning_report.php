<?php
declare(strict_types=1);

require_once __DIR__.'/b2b_context.php';
require_once __DIR__.'/b2b_authorization.php';
require_once __DIR__.'/b2b_audit.php';
// Task 07-G-3: professional-track learning content for the employee dashboard.
require_once __DIR__.'/b2b_learning_content.php';
// Task 07-G-5: track-aware professional development insights.
require_once __DIR__.'/b2b_learning_progress.php';
// Task 07-H: employee-scoped professional tools and automations.
require_once __DIR__.'/b2b_employee_resources.php';

// Task 07-E-2 — organization learning reporting backend.
//
// Only events written by this explicit organization operation are reported.
// Every write freezes the organization, actor, learner membership, role and
// membership status at event time, and is committed in the same transaction
// as the real lesson_progress row. Reports are strictly read-only, require
// b2b_context_require + learning.manage, start every query with
// organization_id = ?, and re-validate every origin condition on read so a
// damaged or externally inserted row is excluded (fail-closed).

// The organization id for a learning service comes only from the validated
// server-side context, never from an input field.
function b2b_learning_organization_guard(array $context): int {
    $organizationId=(int)($context['organization_id'] ?? 0);
    if ($organizationId<1) throw new B2BError(404,'organization_not_found','سازمان پیدا نشد.');
    return $organizationId;
}

// Reports remain management-only: reading every learner's activity requires
// the real learning.manage permission from the RBAC data.
function b2b_learning_report_guard(array $context): int {
    b2b_authorization_require($context,'learning.manage');
    return b2b_learning_organization_guard($context);
}

function b2b_learning_bool(mixed $value): bool {
    if (is_bool($value)) return $value;
    if ($value===1 || $value==='1' || $value==='true') return true;
    if ($value===0 || $value==='0' || $value==='false') return false;
    throw new B2BError(422,'validation_error','مقدار تکمیل معتبر نیست.',['completed'=>'مقدار معتبر نیست.']);
}

// Resolve a published lesson/course inside the organization's explicit
// tenant-scoped resource relation. A global lesson id alone is never accepted
// as organization origin: the relation row is created here, in the same
// transaction as the first proven organization activity.
function b2b_learning_resource_require(int $organizationId,int $lessonId,int $actorUserId,string $now): int {
    $lesson=q("SELECT l.id,l.course_id,l.status,c.status AS course_status FROM lessons l INNER JOIN courses c ON c.id=l.course_id WHERE l.id=?",[$lessonId])->fetch();
    if (!$lesson || (string)$lesson['status']!=='published' || (string)$lesson['course_status']!=='published') {
        throw new B2BError(404,'learning_resource_not_found','منبع آموزشی سازمان پیدا نشد.');
    }
    $courseId=(int)$lesson['course_id'];
    $existing=q('SELECT course_id FROM organization_learning_resources WHERE organization_id=? AND lesson_id=?',[$organizationId,$lessonId])->fetch();
    if ($existing) {
        if ((int)$existing['course_id']!==$courseId) throw new B2BError(409,'learning_resource_conflict','منبع آموزشی با پیوند فعلی سازمان سازگار نیست.');
        return $courseId;
    }
    q('INSERT INTO organization_learning_resources(organization_id,course_id,lesson_id,created_by_user_id,created_at) VALUES (?,?,?,?,?)',[$organizationId,$courseId,$lessonId,$actorUserId,$now]);
    b2b_audit_record($organizationId,'user',$actorUserId,'learning.resource_bound','learning_resource',$lessonId,['course_id'=>$courseId]);
    return $courseId;
}

// Record one organization learning activity and the matching real
// lesson_progress write in one transaction.
//
// An active member may record their own learning activity without a management
// permission. Recording on behalf of another member requires the explicit
// learning.manage permission; the target membership is checked in the same
// organization-scoped transaction as the write.
function b2b_learning_activity_record(array $context,array $input): array {
    $organizationId=b2b_learning_organization_guard($context);
    b2b_context_require_writable($context);
    $canManage=b2b_authorization_can($context,'learning.manage');
    $membershipId=b2b_int($input['membership_id'] ?? '');
    $lessonId=b2b_int($input['lesson_id'] ?? '');
    $completed=b2b_learning_bool($input['completed'] ?? false);
    $rawProgress=$input['progress_percent'] ?? ($completed ? 100 : 0);
    if (!is_numeric($rawProgress)) throw new B2BError(422,'validation_error','درصد پیشرفت معتبر نیست.',['progress_percent'=>'مقدار معتبر نیست.']);
    $progress=(float)$rawProgress;
    if ($progress<0 || $progress>100) throw new B2BError(422,'validation_error','درصد پیشرفت باید بین ۰ تا ۱۰۰ باشد.',['progress_percent'=>'مقدار معتبر نیست.']);
    if ($completed) $progress=100.0;
    $actorMembershipId=(int)$context['membership']['id'];
    $actorUserId=(int)$context['user_id'];
    $now=b2b_now();
    return b2b_transaction(function() use ($organizationId,$membershipId,$lessonId,$completed,$progress,$actorMembershipId,$actorUserId,$canManage,$now): array {
        $member=b2b_membership_fetch($organizationId,$membershipId);
        if (!$member || (string)$member['status']!=='active') throw new B2BError(404,'member_not_found','عضو پیدا نشد.');
        $memberUserId=(int)$member['user_id'];
        if (!$canManage && ($memberUserId!==$actorUserId || $membershipId!==$actorMembershipId)) {
            throw new B2BError(403,'forbidden','برای ثبت فعالیت برای این عضو دسترسی لازم را ندارید.');
        }
        $role=b2b_role_fetch($organizationId,(int)$member['role_id']);
        if (!$role || empty($member['joined_at'])) throw new B2BError(409,'invalid_membership','عضویت برای ثبت فعالیت سازمانی معتبر نیست.');
        $courseId=b2b_learning_resource_require($organizationId,$lessonId,$actorUserId,$now);
        $driver=db()->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($completed) {
            if ($driver==='mysql') {
                q("INSERT INTO lesson_progress(user_id,lesson_id,watched_seconds,last_position,percentage,completed,status,completed_at) VALUES (?,?,?,?,100,1,'completed',?) ON DUPLICATE KEY UPDATE completed_at=COALESCE(completed_at,VALUES(completed_at)),completed=1,status='completed',percentage=100,updated_at=CURRENT_TIMESTAMP",[$memberUserId,$lessonId,$progress,$progress,$now]);
            } else {
                q("INSERT INTO lesson_progress(user_id,lesson_id,watched_seconds,last_position,percentage,completed,status,completed_at) VALUES (?,?,?,?,100,1,'completed',?) ON CONFLICT(user_id,lesson_id) DO UPDATE SET completed_at=CASE WHEN lesson_progress.completed=1 AND lesson_progress.completed_at IS NOT NULL THEN lesson_progress.completed_at ELSE excluded.completed_at END,completed=1,status='completed',percentage=100,updated_at=CURRENT_TIMESTAMP",[$memberUserId,$lessonId,$progress,$progress,$now]);
            }
        } else {
            if ($driver==='mysql') {
                q("INSERT INTO lesson_progress(user_id,lesson_id,watched_seconds,last_position,percentage) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE watched_seconds=GREATEST(watched_seconds,VALUES(watched_seconds)),last_position=VALUES(last_position),percentage=GREATEST(percentage,VALUES(percentage)),updated_at=CURRENT_TIMESTAMP",[$memberUserId,$lessonId,$progress,$progress,$progress]);
            } else {
                q("INSERT INTO lesson_progress(user_id,lesson_id,watched_seconds,last_position,percentage) VALUES (?,?,?,?,?) ON CONFLICT(user_id,lesson_id) DO UPDATE SET watched_seconds=MAX(lesson_progress.watched_seconds,excluded.watched_seconds),last_position=excluded.last_position,percentage=MAX(lesson_progress.percentage,excluded.percentage),updated_at=CURRENT_TIMESTAMP",[$memberUserId,$lessonId,$progress,$progress,$progress]);
            }
        }
        $activityType=$completed ? 'lesson_completed' : 'lesson_progress';
        $existing=q('SELECT id,progress_percent,completed,activity_type,occurred_at FROM organization_learning_events WHERE organization_id=? AND membership_id=? AND lesson_id=?',[$organizationId,$membershipId,$lessonId])->fetch();
        if ($existing) {
            $wasCompleted=(int)$existing['completed']===1;
            $finalCompleted=$wasCompleted || $completed;
            $finalProgress=max((float)$existing['progress_percent'],$progress);
            if ($finalCompleted) $finalProgress=100.0;
            $finalType=$finalCompleted ? 'lesson_completed' : 'lesson_progress';
            q('UPDATE organization_learning_events SET actor_membership_id=?,actor_user_id=?,progress_percent=?,completed=?,activity_type=?,occurred_at=? WHERE organization_id=? AND id=?',[$actorMembershipId,$actorUserId,$finalProgress,$finalCompleted ? 1 : 0,$finalType,$now,$organizationId,(int)$existing['id']]);
            $eventId=(int)$existing['id'];
            $occurredAt=$now;
        } else {
            q('INSERT INTO organization_learning_events(organization_id,membership_id,member_user_id,actor_membership_id,actor_user_id,role_id,membership_joined_at,membership_status_at_event,origin,course_id,lesson_id,activity_type,progress_percent,completed,occurred_at,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$organizationId,$membershipId,$memberUserId,$actorMembershipId,$actorUserId,(int)$member['role_id'],(string)$member['joined_at'],'active','organization_api',$courseId,$lessonId,$activityType,$progress,$completed ? 1 : 0,$now,$now]);
            $eventId=(int)db()->lastInsertId();
            $occurredAt=$now;
        }
        b2b_audit_record($organizationId,'user',$actorUserId,'learning.activity_recorded','organization_learning_event',$eventId,['membership_id'=>$membershipId,'lesson_id'=>$lessonId,'completed'=>$completed]);
        return ['id'=>$eventId,'organization_id'=>$organizationId,'membership_id'=>$membershipId,'lesson_id'=>$lessonId,'progress_percent'=>$progress,'completed'=>$completed,'occurred_at'=>$occurredAt];
    });
}

// Task 07-F — employee self-service learning dashboard.
//
// The learner identity is derived exclusively from the validated server-side
// context: the signed-in user's own active membership in the current
// organization. It is never taken from request input and never widened by a
// management permission. Every query starts with organization_id = ? and is
// also constrained to the caller's own membership_id and member_user_id, then
// re-validates origin, resource relation, role and published course/lesson so
// a damaged or externally inserted row is excluded (fail-closed). Personal B2C
// records (lesson_progress, rewards, …) are never read here.
function b2b_employee_learning_dashboard(array $context): array {
    $organizationId=b2b_learning_organization_guard($context);
    $membershipId=(int)($context['membership']['id'] ?? 0);
    $userId=(int)($context['user_id'] ?? 0);
    if ($membershipId<1 || $userId<1) throw new B2BError(401,'auth_required','برای استفاده از این بخش وارد حساب خود شوید.');
    // Re-read the membership in this tenant and confirm it is still the
    // caller's own active membership before any aggregate is computed.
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
    $joins=" FROM organization_learning_events e
        INNER JOIN organization_memberships m ON m.organization_id=e.organization_id AND m.id=e.membership_id AND m.user_id=e.member_user_id
        INNER JOIN organization_memberships am ON am.organization_id=e.organization_id AND am.id=e.actor_membership_id AND am.user_id=e.actor_user_id
        INNER JOIN organization_roles r ON r.organization_id=e.organization_id AND r.id=e.role_id
        INNER JOIN organization_learning_resources res ON res.organization_id=e.organization_id AND res.lesson_id=e.lesson_id AND res.course_id=e.course_id
        INNER JOIN lessons l ON l.id=e.lesson_id AND l.course_id=e.course_id AND l.status='published'
        INNER JOIN courses c ON c.id=e.course_id AND c.status='published'
        WHERE e.organization_id=? AND e.membership_id=? AND e.member_user_id=? AND m.user_id=?
          AND e.origin='organization_api' AND e.membership_status_at_event='active' AND e.membership_joined_at IS NOT NULL";
    $scopeArgs=[$organizationId,$membershipId,$userId,$userId];
    $totals=q('SELECT COUNT(*) AS activities, COALESCE(SUM(e.completed),0) AS completed_activities, COALESCE(AVG(e.progress_percent),0) AS average_progress, MAX(e.occurred_at) AS last_activity_at'.$joins,$scopeArgs)->fetch();
    $activities=(int)($totals['activities'] ?? 0);
    $completed=(int)($totals['completed_activities'] ?? 0);
    $courseRows=q('SELECT e.course_id, c.title AS course_title, COUNT(*) AS activities, COALESCE(SUM(e.completed),0) AS completed_activities, COALESCE(AVG(e.progress_percent),0) AS average_progress'.$joins.' GROUP BY e.course_id, c.title ORDER BY MAX(e.occurred_at) DESC, e.course_id DESC',$scopeArgs)->fetchAll();
    $courses=[];
    foreach ($courseRows as $row) {
        $courseActivities=(int)$row['activities'];
        $courseCompleted=(int)$row['completed_activities'];
        $courses[]=[
            'course_id'=>(int)$row['course_id'],
            'course_title'=>(string)$row['course_title'],
            'activities'=>$courseActivities,
            'completed_activities'=>$courseCompleted,
            'average_progress_percent'=>round((float)$row['average_progress'],2),
            'completion_rate_percent'=>$courseActivities>0 ? round($courseCompleted*100/$courseActivities,2) : 0.0,
        ];
    }
    $eventRows=q('SELECT e.id, e.lesson_id, l.title AS lesson_title, e.course_id, c.title AS course_title, e.activity_type, e.progress_percent, e.completed, e.occurred_at'.$joins.' ORDER BY e.occurred_at DESC, e.id DESC LIMIT 20',$scopeArgs)->fetchAll();
    $timeline=[];
    foreach ($eventRows as $row) {
        $timeline[]=[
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
    // Task 07-G-3: the employee's own active Professional Track and the real
    // catalog resources the organization linked to that track. Same tenant and
    // same membership as the aggregates above; no management permission widens
    // this and no personal B2C progress is consulted.
    $learningContent=b2b_learning_content_resolve($organizationId,$membershipId);
    // Task 07-G-5: insights derived from the same validated events, the
    // employee's own track and the resolved track resources. No new endpoint
    // and no parallel progress store; B2C rows stay out.
    $professionalDevelopment=b2b_professional_development_insights($context);
    // Task 07-H: employee-scoped tools and automations linked to the same
    // active Professional Track. Informational only, read-only, and never
    // widened by a management permission or a request-supplied id.
    $employeeTools=b2b_employee_tools_resolve($organizationId,$membershipId);
    $employeeAutomations=b2b_employee_automations_resolve($organizationId,$membershipId);
    return [
        'organization_id'=>$organizationId,
        'membership_id'=>$membershipId,
        'summary'=>[
            'activities'=>$activities,
            'completed_activities'=>$completed,
            'in_progress_activities'=>$activities-$completed,
            'average_progress_percent'=>round((float)($totals['average_progress'] ?? 0),2),
            'completion_rate_percent'=>$activities>0 ? round($completed*100/$activities,2) : 0.0,
            'last_activity_at'=>$totals && $totals['last_activity_at']!==null ? (string)$totals['last_activity_at'] : null,
        ],
        'courses'=>$courses,
        'activities'=>$timeline,
        'professional_track'=>$learningContent['track'],
        'content'=>[
            'state'=>$learningContent['state'],
            'items'=>$learningContent['items'],
        ],
        'professional_development'=>$professionalDevelopment,
        'tools'=>[
            'state'=>$employeeTools['state'],
            'items'=>$employeeTools['items'],
        ],
        'automations'=>[
            'state'=>$employeeAutomations['state'],
            'items'=>$employeeAutomations['items'],
        ],
    ];
}

// Read-only report over valid organization-origin events only.
function b2b_learning_report(array $context): array {
    $organizationId=b2b_learning_report_guard($context);
    $joins=" FROM organization_learning_events e
        INNER JOIN organization_memberships m ON m.organization_id=e.organization_id AND m.id=e.membership_id AND m.user_id=e.member_user_id
        INNER JOIN organization_memberships am ON am.organization_id=e.organization_id AND am.id=e.actor_membership_id AND am.user_id=e.actor_user_id
        INNER JOIN organization_roles r ON r.organization_id=e.organization_id AND r.id=e.role_id
        INNER JOIN organization_learning_resources res ON res.organization_id=e.organization_id AND res.lesson_id=e.lesson_id AND res.course_id=e.course_id
        INNER JOIN lessons l ON l.id=e.lesson_id AND l.course_id=e.course_id AND l.status='published'
        WHERE e.organization_id=? AND e.origin='organization_api' AND e.membership_status_at_event='active' AND e.membership_joined_at IS NOT NULL";
    $totals=q('SELECT COUNT(*) AS activities, COUNT(DISTINCT e.membership_id) AS learners, COALESCE(SUM(e.completed),0) AS completed_activities, COUNT(DISTINCT CASE WHEN e.completed=1 THEN e.membership_id END) AS completed_learners, COALESCE(AVG(e.progress_percent),0) AS average_progress'.$joins,[$organizationId])->fetch();
    $learnerRows=q('SELECT e.membership_id, COUNT(*) AS activities, COALESCE(SUM(e.completed),0) AS completed_activities, COALESCE(AVG(e.progress_percent),0) AS average_progress'.$joins.' GROUP BY e.membership_id ORDER BY e.membership_id ASC',[$organizationId])->fetchAll();
    $activities=(int)($totals['activities'] ?? 0);
    $completedActivities=(int)($totals['completed_activities'] ?? 0);
    $learners=[];
    foreach ($learnerRows as $row) {
        $learners[]=[
            'membership_id'=>(int)$row['membership_id'],
            'activities'=>(int)$row['activities'],
            'completed_activities'=>(int)$row['completed_activities'],
            'average_progress_percent'=>round((float)$row['average_progress'],2),
        ];
    }
    return [
        'organization_id'=>$organizationId,
        'totals'=>[
            'activities'=>$activities,
            'learners'=>(int)($totals['learners'] ?? 0),
            'completed_activities'=>$completedActivities,
            'completed_learners'=>(int)($totals['completed_learners'] ?? 0),
            'average_progress_percent'=>round((float)($totals['average_progress'] ?? 0),2),
            'completion_rate_percent'=>$activities>0 ? round($completedActivities*100/$activities,2) : 0.0,
        ],
        'learners'=>$learners,
    ];
}
