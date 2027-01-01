-- Task 07-G-4-A: organization-scoped professional tools catalog (SQLite).
-- Mirrors 054_organization_professional_tools.mysql.sql.
--
-- organization_professional_tools is descriptive catalog metadata owned by
-- exactly one organization. Nothing is executed, scheduled or automated here
-- and no private B2C row is stored. category covers the common professional
-- domains (finance, hr, sales, marketing, project_management, engineering,
-- programming) plus 'other'; tool_type records the descriptive kind of tool
-- (software, service, template, integration, other).
--
-- organization_professional_tool_tracks links a tool to one or more
-- organization-owned professional tracks (Task 07-G-1). The link never touches
-- roles, permissions or memberships: a track is not an authorization object.

CREATE TABLE IF NOT EXISTS organization_professional_tools (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    organization_id INTEGER NOT NULL,
    name VARCHAR(120) NOT NULL,
    description VARCHAR(500) NULL,
    category VARCHAR(32) NOT NULL CHECK(category IN ('finance','hr','sales','marketing','project_management','engineering','programming','other')),
    tool_type VARCHAR(32) NOT NULL DEFAULT 'software' CHECK(tool_type IN ('software','service','template','integration','other')),
    status VARCHAR(16) NOT NULL DEFAULT 'active' CHECK(status IN ('active','archived')),
    created_by_user_id INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (organization_id, id),
    UNIQUE (organization_id, name),
    FOREIGN KEY(organization_id) REFERENCES organizations(id),
    FOREIGN KEY(created_by_user_id) REFERENCES users(id)
);
CREATE INDEX IF NOT EXISTS idx_org_professional_tools_org_status
    ON organization_professional_tools(organization_id, status, category);

CREATE TABLE IF NOT EXISTS organization_professional_tool_tracks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    organization_id INTEGER NOT NULL,
    tool_id INTEGER NOT NULL,
    track_id INTEGER NOT NULL,
    created_by_user_id INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    UNIQUE (organization_id, tool_id, track_id),
    FOREIGN KEY(organization_id) REFERENCES organizations(id),
    FOREIGN KEY(created_by_user_id) REFERENCES users(id),
    FOREIGN KEY(organization_id, tool_id)
        REFERENCES organization_professional_tools(organization_id, id),
    FOREIGN KEY(organization_id, track_id)
        REFERENCES organization_professional_tracks(organization_id, id)
);
CREATE INDEX IF NOT EXISTS idx_org_professional_tool_tracks_org_track
    ON organization_professional_tool_tracks(organization_id, track_id);