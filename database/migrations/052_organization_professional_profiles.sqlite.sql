-- Task 07-G-1: organization-scoped professional tracks and member profile.
-- Role and permission tables are deliberately untouched: a job title or a
-- professional track never participates in authorization.

CREATE TABLE IF NOT EXISTS organization_professional_tracks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    organization_id INTEGER NOT NULL,
    track_key VARCHAR(64) NOT NULL,
    name VARCHAR(120) NOT NULL,
    description VARCHAR(500) NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'active',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (organization_id, id),
    UNIQUE (organization_id, track_key),
    FOREIGN KEY(organization_id) REFERENCES organizations(id)
);
CREATE INDEX IF NOT EXISTS idx_org_professional_tracks_org_status
    ON organization_professional_tracks(organization_id, status);

CREATE TABLE IF NOT EXISTS organization_member_professional_profiles (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    organization_id INTEGER NOT NULL,
    membership_id INTEGER NOT NULL,
    job_title VARCHAR(120) NULL,
    professional_track_id INTEGER NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (organization_id, membership_id),
    FOREIGN KEY(organization_id) REFERENCES organizations(id),
    FOREIGN KEY(organization_id, membership_id)
        REFERENCES organization_memberships(organization_id, id),
    FOREIGN KEY(organization_id, professional_track_id)
        REFERENCES organization_professional_tracks(organization_id, id)
);
CREATE INDEX IF NOT EXISTS idx_org_member_profiles_org_track
    ON organization_member_professional_profiles(organization_id, professional_track_id);
