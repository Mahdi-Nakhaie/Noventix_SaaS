-- Task 07-G-2: organization-scoped professional learning catalog (SQLite).
-- Mirrors 053_organization_professional_catalog.mysql.sql.
--
-- organization_catalog_resources is a catalog entry owned by exactly one
-- organization. It refers to a public learning source only:
--   course  -> a published global courses row, by its slug
--   project -> a shipped public project catalog key (curriculum/catalog.json)
-- Per-user B2C rows (projects, lesson_progress) are never a catalog source.
--
-- organization_catalog_resource_tracks links one catalog entry to one or more
-- organization-owned professional tracks (Task 07-G-1). The link never touches
-- roles, permissions or memberships: a track is not an authorization object.

CREATE TABLE IF NOT EXISTS organization_catalog_resources (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    organization_id INTEGER NOT NULL,
    resource_type VARCHAR(16) NOT NULL CHECK(resource_type IN ('course','project')),
    resource_ref VARCHAR(120) NOT NULL,
    title VARCHAR(160) NOT NULL,
    description VARCHAR(500) NULL,
    publish_status VARCHAR(16) NOT NULL DEFAULT 'draft' CHECK(publish_status IN ('draft','published')),
    status VARCHAR(16) NOT NULL DEFAULT 'active' CHECK(status IN ('active','archived')),
    created_by_user_id INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (organization_id, id),
    UNIQUE (organization_id, resource_type, resource_ref),
    FOREIGN KEY(organization_id) REFERENCES organizations(id),
    FOREIGN KEY(created_by_user_id) REFERENCES users(id)
);
CREATE INDEX IF NOT EXISTS idx_org_catalog_resources_org_status
    ON organization_catalog_resources(organization_id, status, publish_status);

CREATE TABLE IF NOT EXISTS organization_catalog_resource_tracks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    organization_id INTEGER NOT NULL,
    resource_id INTEGER NOT NULL,
    track_id INTEGER NOT NULL,
    created_by_user_id INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    UNIQUE (organization_id, resource_id, track_id),
    FOREIGN KEY(organization_id) REFERENCES organizations(id),
    FOREIGN KEY(created_by_user_id) REFERENCES users(id),
    FOREIGN KEY(organization_id, resource_id)
        REFERENCES organization_catalog_resources(organization_id, id),
    FOREIGN KEY(organization_id, track_id)
        REFERENCES organization_professional_tracks(organization_id, id)
);
CREATE INDEX IF NOT EXISTS idx_org_catalog_resource_tracks_org_track
    ON organization_catalog_resource_tracks(organization_id, track_id);