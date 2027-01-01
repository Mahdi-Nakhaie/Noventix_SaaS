-- Task 07-G-4-C: organization-scoped professional automations catalog (MySQL).
-- Mirrors 055_organization_professional_automations.sqlite.sql.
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
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(120) NOT NULL,
    description VARCHAR(500) NULL,
    category VARCHAR(32) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'active',
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_org_professional_automations_org_id (organization_id, id),
    UNIQUE KEY uq_org_professional_automations_org_name (organization_id, name),
    KEY idx_org_professional_automations_org_status (organization_id, status, category),
    CONSTRAINT fk_org_professional_automations_org
        FOREIGN KEY (organization_id) REFERENCES organizations(id),
    CONSTRAINT fk_org_professional_automations_creator
        FOREIGN KEY (created_by_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS organization_professional_automation_tracks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    automation_id BIGINT UNSIGNED NOT NULL,
    track_id BIGINT UNSIGNED NOT NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_org_professional_automation_tracks_auto_track (organization_id, automation_id, track_id),
    KEY idx_org_professional_automation_tracks_org_track (organization_id, track_id),
    CONSTRAINT fk_org_professional_automation_tracks_org
        FOREIGN KEY (organization_id) REFERENCES organizations(id),
    CONSTRAINT fk_org_professional_automation_tracks_creator
        FOREIGN KEY (created_by_user_id) REFERENCES users(id),
    CONSTRAINT fk_org_professional_automation_tracks_automation
        FOREIGN KEY (organization_id, automation_id)
        REFERENCES organization_professional_automations(organization_id, id),
    CONSTRAINT fk_org_professional_automation_tracks_track
        FOREIGN KEY (organization_id, track_id)
        REFERENCES organization_professional_tracks(organization_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
