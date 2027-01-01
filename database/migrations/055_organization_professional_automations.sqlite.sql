-- Task 07-G-4-C: organization-scoped professional automations catalog (SQLite).
-- Mirrors 055_organization_professional_automations.mysql.sql.
--
-- organization_professional_automations is descriptive catalog metadata owned
-- by exactly one organization. Catalog entries are not executable workflows:
-- nothing is executed, scheduled, triggered or orchestrated here, and no
-- script, credential, trigger configuration or action payload is stored.
-- category covers the same professional domains as the tools catalog
-- (finance, hr, sales, marketing, project_management, engineering,
-- programming) plus 'other'.
--
-- organization_professional_automation_tracks links an automation to one or
-- more organization-owned professional tracks (Task 07-G-1). The link never
-- touches roles, permissions or memberships: a track is not an authorization
-- object.

CREATE TABLE IF NOT EXISTS organization_professional_automations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    organization_id INTEGER NOT NULL,
    name VARCHAR(120) NOT NULL,
    description VARCHAR(500) NULL,
    category VARCHAR(32) NOT NULL CHECK(category IN ('finance','hr','sales','marketing','project_management','engineering','programming','other')),
    status VARCHAR(16) NOT NULL DEFAULT 'active' CHECK(status IN ('active','archived')),
    created_by_user_id INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (organization_id, id),
    UNIQUE (organization_id, name),
    FOREIGN KEY(organization_id) REFERENCES organizations(id),
    FOREIGN KEY(created_by_user_id) REFERENCES users(id)
);
CREATE INDEX IF NOT EXISTS idx_org_professional_automations_org_status
    ON organization_professional_automations(organization_id, status, category);

CREATE TABLE IF NOT EXISTS organization_professional_automation_tracks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    organization_id INTEGER NOT NULL,
    automation_id INTEGER NOT NULL,
    track_id INTEGER NOT NULL,
    created_by_user_id INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    UNIQUE (organization_id, automation_id, track_id),
    FOREIGN KEY(organization_id) REFERENCES organizations(id),
    FOREIGN KEY(created_by_user_id) REFERENCES users(id),
    FOREIGN KEY(organization_id, automation_id)
        REFERENCES organization_professional_automations(organization_id, id),
    FOREIGN KEY(organization_id, track_id)
        REFERENCES organization_professional_tracks(organization_id, id)
);
CREATE INDEX IF NOT EXISTS idx_org_professional_automation_tracks_org_track
    ON organization_professional_automation_tracks(organization_id, track_id);
