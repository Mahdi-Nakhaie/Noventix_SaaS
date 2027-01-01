-- Task 07-G-2: organization-scoped professional learning catalog (MySQL).
-- Mirrors 053_organization_professional_catalog.sqlite.sql.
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
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    resource_type VARCHAR(16) NOT NULL,
    resource_ref VARCHAR(120) NOT NULL,
    title VARCHAR(160) NOT NULL,
    description VARCHAR(500) NULL,
    publish_status VARCHAR(16) NOT NULL DEFAULT 'draft',
    status VARCHAR(16) NOT NULL DEFAULT 'active',
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_org_catalog_resources_org_id (organization_id, id),
    UNIQUE KEY uq_org_catalog_resources_org_type_ref (organization_id, resource_type, resource_ref),
    KEY idx_org_catalog_resources_org_status (organization_id, status, publish_status),
    CONSTRAINT fk_org_catalog_resources_org
        FOREIGN KEY (organization_id) REFERENCES organizations(id),
    CONSTRAINT fk_org_catalog_resources_creator
        FOREIGN KEY (created_by_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS organization_catalog_resource_tracks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    resource_id BIGINT UNSIGNED NOT NULL,
    track_id BIGINT UNSIGNED NOT NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_org_catalog_resource_tracks_res_track (organization_id, resource_id, track_id),
    KEY idx_org_catalog_resource_tracks_org_track (organization_id, track_id),
    CONSTRAINT fk_org_catalog_resource_tracks_org
        FOREIGN KEY (organization_id) REFERENCES organizations(id),
    CONSTRAINT fk_org_catalog_resource_tracks_creator
        FOREIGN KEY (created_by_user_id) REFERENCES users(id),
    CONSTRAINT fk_org_catalog_resource_tracks_resource
        FOREIGN KEY (organization_id, resource_id)
        REFERENCES organization_catalog_resources(organization_id, id),
    CONSTRAINT fk_org_catalog_resource_tracks_track
        FOREIGN KEY (organization_id, track_id)
        REFERENCES organization_professional_tracks(organization_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;