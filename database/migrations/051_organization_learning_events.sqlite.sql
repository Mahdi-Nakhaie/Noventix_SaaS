-- Task 07-E-2 — organization-origin learning source (SQLite).
-- Mirrors 051_organization_learning_events.mysql.sql.
--
-- organization_learning_resources is the explicit tenant-scoped relation
-- between an organization and a learning resource (policy criterion 4): a
-- global course/lesson id alone is never enough.
-- organization_learning_events stores one proven organization learning
-- activity per (organization, learner membership, lesson), written in the same
-- transaction as the real lesson_progress row. Both actor (who performed the
-- organization operation) and learner memberships are frozen with composite
-- organization-scoped foreign keys, along with the status at event time.

CREATE TABLE IF NOT EXISTS organization_learning_resources (
    organization_id INTEGER NOT NULL,
    course_id INTEGER NOT NULL,
    lesson_id INTEGER NOT NULL,
    created_by_user_id INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(organization_id, lesson_id),
    CHECK(course_id>0 AND lesson_id>0),
    FOREIGN KEY(organization_id) REFERENCES organizations(id),
    FOREIGN KEY(course_id) REFERENCES courses(id),
    FOREIGN KEY(lesson_id) REFERENCES lessons(id),
    FOREIGN KEY(created_by_user_id) REFERENCES users(id)
);

CREATE TABLE IF NOT EXISTS organization_learning_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    organization_id INTEGER NOT NULL,
    membership_id INTEGER NOT NULL,
    member_user_id INTEGER NOT NULL,
    actor_membership_id INTEGER NOT NULL,
    actor_user_id INTEGER NOT NULL,
    role_id INTEGER NOT NULL,
    membership_joined_at TEXT NOT NULL,
    membership_status_at_event TEXT NOT NULL DEFAULT 'active' CHECK(membership_status_at_event='active'),
    origin TEXT NOT NULL DEFAULT 'organization_api' CHECK(origin='organization_api'),
    course_id INTEGER NOT NULL,
    lesson_id INTEGER NOT NULL,
    activity_type TEXT NOT NULL CHECK(activity_type IN ('lesson_progress','lesson_completed')),
    progress_percent REAL NOT NULL DEFAULT 0 CHECK(progress_percent BETWEEN 0 AND 100),
    completed INTEGER NOT NULL DEFAULT 0 CHECK(completed IN (0,1)),
    occurred_at TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(organization_id, membership_id, lesson_id),
    CHECK((activity_type='lesson_completed' AND completed=1) OR (activity_type='lesson_progress' AND completed=0)),
    FOREIGN KEY(organization_id) REFERENCES organizations(id),
    FOREIGN KEY(organization_id, membership_id) REFERENCES organization_memberships(organization_id, id),
    FOREIGN KEY(organization_id, actor_membership_id) REFERENCES organization_memberships(organization_id, id),
    FOREIGN KEY(organization_id, role_id) REFERENCES organization_roles(organization_id, id),
    FOREIGN KEY(member_user_id) REFERENCES users(id),
    FOREIGN KEY(actor_user_id) REFERENCES users(id),
    FOREIGN KEY(course_id) REFERENCES courses(id),
    FOREIGN KEY(lesson_id) REFERENCES lessons(id)
);
CREATE INDEX IF NOT EXISTS idx_org_learning_events_org_time ON organization_learning_events(organization_id, occurred_at);
CREATE INDEX IF NOT EXISTS idx_org_learning_events_org_actor ON organization_learning_events(organization_id, member_user_id);
CREATE INDEX IF NOT EXISTS idx_org_learning_events_org_lesson ON organization_learning_events(organization_id, lesson_id);
