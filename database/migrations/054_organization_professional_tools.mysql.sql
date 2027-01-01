-- Task 07-G-4-A: organization-scoped professional tools catalog (MySQL).
-- Mirrors 054_organization_professional_tools.sqlite.sql.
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
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(120) NOT NULL,
    description VARCHAR(500) NULL,
    category VARCHAR(32) NOT NULL,
    tool_type VARCHAR(32) NOT NULL DEFAULT 'software',
    status VARCHAR(16) NOT NULL DEFAULT 'active',
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_org_professional_tools_org_id (organization_id, id),
    UNIQUE KEY uq_org_professional_tools_org_name (organization_id, name),
    KEY idx_org_professional_tools_org_status (organization_id, status, category),
    CONSTRAINT fk_org_professional_tools_org
        FOREIGN KEY (organization_id) REFERENCES organizations(id),
    CONSTRAINT fk_org_professional_tools_creator
        FOREIGN KEY (created_by_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS organization_professional_tool_tracks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    tool_id BIGINT UNSIGNED NOT NULL,
    track_id BIGINT UNSIGNED NOT NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_org_professional_tool_tracks_tool_track (organization_id, tool_id, track_id),
    KEY idx_org_professional_tool_tracks_org_track (organization_id, track_id),
    CONSTRAINT fk_org_professional_tool_tracks_org
        FOREIGN KEY (organization_id) REFERENCES organizations(id),
    CONSTRAINT fk_org_professional_tool_tracks_creator
        FOREIGN KEY (created_by_user_id) REFERENCES users(id),
    CONSTRAINT fk_org_professional_tool_tracks_tool
        FOREIGN KEY (organization_id, tool_id)
        REFERENCES organization_professional_tools(organization_id, id),
    CONSTRAINT fk_org_professional_tool_tracks_track
        FOREIGN KEY (organization_id, track_id)
        REFERENCES organization_professional_tracks(organization_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;