-- Task 07-G-1: organization-scoped professional tracks and member profile.
-- Role and permission tables are deliberately untouched: a job title or a
-- professional track never participates in authorization.

CREATE TABLE IF NOT EXISTS organization_professional_tracks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    track_key VARCHAR(64) NOT NULL,
    name VARCHAR(120) NOT NULL,
    description VARCHAR(500) NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_org_professional_tracks_org_id (organization_id, id),
    UNIQUE KEY uq_org_professional_tracks_org_key (organization_id, track_key),
    KEY idx_org_professional_tracks_org_status (organization_id, status),
    CONSTRAINT fk_org_professional_tracks_org
        FOREIGN KEY (organization_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS organization_member_professional_profiles (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    membership_id BIGINT UNSIGNED NOT NULL,
    job_title VARCHAR(120) NULL,
    professional_track_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_org_member_profiles_org_membership (organization_id, membership_id),
    KEY idx_org_member_profiles_org_track (organization_id, professional_track_id),
    CONSTRAINT fk_org_member_profiles_org
        FOREIGN KEY (organization_id) REFERENCES organizations(id),
    CONSTRAINT fk_org_member_profiles_membership
        FOREIGN KEY (organization_id, membership_id)
        REFERENCES organization_memberships(organization_id, id),
    CONSTRAINT fk_org_member_profiles_track
        FOREIGN KEY (organization_id, professional_track_id)
        REFERENCES organization_professional_tracks(organization_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
