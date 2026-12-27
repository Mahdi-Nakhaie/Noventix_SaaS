-- Task 00-A — Noventix B2B data foundation (MySQL).
-- Mirrors 048_organizations_b2b_foundation.sqlite.sql. Additive only: new
-- tables, their keys/indexes and the initial plan/permission catalogue rows.

-- MODULE A — organizations ---------------------------------------------------
CREATE TABLE IF NOT EXISTS organizations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(200) NOT NULL,
    slug VARCHAR(120) NOT NULL,
    legal_name VARCHAR(255) NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    contact_email VARCHAR(255) NULL,
    contact_phone VARCHAR(32) NULL,
    logo_ref VARCHAR(40) NULL,
    owner_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(id),
    UNIQUE KEY uq_organizations_slug (slug),
    KEY idx_organizations_status (status),
    KEY idx_organizations_owner (owner_user_id),
    CONSTRAINT chk_organizations_name CHECK(CHAR_LENGTH(TRIM(name))>0),
    CONSTRAINT chk_organizations_status CHECK(status IN ('pending','active','suspended','closed')),
    CONSTRAINT fk_organizations_owner FOREIGN KEY (owner_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- MODULE F — plan catalogue --------------------------------------------------
CREATE TABLE IF NOT EXISTS organization_plans (
    plan_key VARCHAR(64) NOT NULL,
    title VARCHAR(120) NOT NULL,
    description VARCHAR(500) NOT NULL DEFAULT '',
    employee_capacity BIGINT NULL,
    manager_capacity BIGINT NULL,
    storage_bytes BIGINT NULL,
    code_execution_limit INT NOT NULL,
    code_execution_window_minutes INT NOT NULL DEFAULT 180,
    active TINYINT(1) NOT NULL DEFAULT 1,
    sort_order INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(plan_key),
    CONSTRAINT chk_org_plans_employee CHECK(employee_capacity IS NULL OR employee_capacity>=0),
    CONSTRAINT chk_org_plans_manager CHECK(manager_capacity IS NULL OR manager_capacity>=0),
    CONSTRAINT chk_org_plans_storage CHECK(storage_bytes IS NULL OR storage_bytes>=0),
    CONSTRAINT chk_org_plans_code CHECK(code_execution_limit>=0),
    CONSTRAINT chk_org_plans_window CHECK(code_execution_window_minutes>0),
    CONSTRAINT chk_org_plans_active CHECK(active IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS organization_plan_features (
    plan_key VARCHAR(64) NOT NULL,
    feature_key VARCHAR(64) NOT NULL,
    PRIMARY KEY(plan_key, feature_key),
    KEY idx_org_plan_features_feature (feature_key),
    CONSTRAINT fk_org_plan_features_plan FOREIGN KEY (plan_key) REFERENCES organization_plans(plan_key) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO organization_plans(plan_key,title,description,employee_capacity,manager_capacity,storage_bytes,code_execution_limit,code_execution_window_minutes,active,sort_order) VALUES
    ('free','Free','draft B2B plan',3,0,0,50,180,1,1),
    ('pro','Pro','draft B2B plan',NULL,NULL,NULL,2000,180,1,2);
INSERT IGNORE INTO organization_plan_features(plan_key,feature_key) VALUES
    ('pro','data_tools'),
    ('pro','chart_tools'),
    ('pro','ready_made_tools'),
    ('pro','automation');

-- MODULE D — organization roles and permissions ------------------------------
CREATE TABLE IF NOT EXISTS organization_permissions (
    permission_key VARCHAR(64) NOT NULL,
    title VARCHAR(120) NOT NULL DEFAULT '',
    description VARCHAR(500) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(permission_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO organization_permissions(permission_key,title,description) VALUES
    ('organization.view','View organization','Read organization profile and status'),
    ('organization.manage','Manage organization','Edit organization profile and lifecycle'),
    ('members.view','View members','List memberships and invitations'),
    ('members.manage','Manage members','Invite, suspend and remove members'),
    ('roles.view','View roles','List roles and role permissions'),
    ('roles.manage','Manage roles','Create roles and assign permissions'),
    ('teams.view','View teams','List teams and team members'),
    ('teams.manage','Manage teams','Create teams and manage team members'),
    ('learning.manage','Manage learning','Manage organization learning content'),
    ('billing.view','View billing','Read orders and payments'),
    ('billing.manage','Manage billing','Purchase plans and manage subscriptions'),
    ('usage.view','View usage','Read organization usage counters'),
    ('audit.view','View audit log','Read the organization audit history');
CREATE TABLE IF NOT EXISTS organization_roles (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    role_key VARCHAR(64) NOT NULL,
    title VARCHAR(120) NOT NULL,
    description VARCHAR(500) NOT NULL DEFAULT '',
    is_system TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(id),
    UNIQUE KEY uq_org_roles_key (organization_id, role_key),
    UNIQUE KEY uq_org_roles_org_id (organization_id, id),
    CONSTRAINT chk_org_roles_key CHECK(CHAR_LENGTH(TRIM(role_key))>0),
    CONSTRAINT chk_org_roles_title CHECK(CHAR_LENGTH(TRIM(title))>0),
    CONSTRAINT chk_org_roles_system CHECK(is_system IN (0,1)),
    CONSTRAINT fk_org_roles_org FOREIGN KEY (organization_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS organization_role_permissions (
    organization_id BIGINT UNSIGNED NOT NULL,
    role_id BIGINT UNSIGNED NOT NULL,
    permission_key VARCHAR(64) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(role_id, permission_key),
    KEY idx_org_role_permissions_role (organization_id, role_id),
    KEY idx_org_role_permissions_permission (permission_key),
    CONSTRAINT fk_org_role_permissions_role FOREIGN KEY (organization_id, role_id) REFERENCES organization_roles(organization_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_org_role_permissions_permission FOREIGN KEY (permission_key) REFERENCES organization_permissions(permission_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- MODULE B — organization memberships ---------------------------------------
CREATE TABLE IF NOT EXISTS organization_memberships (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    role_id BIGINT UNSIGNED NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'invited',
    joined_at DATETIME NULL,
    removed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(id),
    UNIQUE KEY uq_org_memberships_user (organization_id, user_id),
    UNIQUE KEY uq_org_memberships_org_id (organization_id, id),
    KEY idx_org_memberships_org_status (organization_id, status),
    KEY idx_org_memberships_user (user_id, status),
    KEY idx_org_memberships_role (organization_id, role_id),
    CONSTRAINT chk_org_memberships_status CHECK(status IN ('invited','active','suspended','removed')),
    CONSTRAINT chk_org_memberships_joined CHECK((status='invited' AND joined_at IS NULL) OR (status<>'invited' AND joined_at IS NOT NULL)),
    CONSTRAINT chk_org_memberships_removed CHECK((status='removed' AND removed_at IS NOT NULL) OR (status<>'removed' AND removed_at IS NULL)),
    CONSTRAINT fk_org_memberships_org FOREIGN KEY (organization_id) REFERENCES organizations(id),
    CONSTRAINT fk_org_memberships_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_org_memberships_role FOREIGN KEY (organization_id, role_id) REFERENCES organization_roles(organization_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- MODULE C — organization invitations ---------------------------------------
CREATE TABLE IF NOT EXISTS organization_invitations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    role_id BIGINT UNSIGNED NOT NULL,
    invited_user_id BIGINT UNSIGNED NULL,
    invited_phone VARCHAR(32) NULL,
    invited_email VARCHAR(255) NULL,
    token_hash VARCHAR(64) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    invited_by_user_id BIGINT UNSIGNED NULL,
    expires_at DATETIME NOT NULL,
    accepted_at DATETIME NULL,
    accepted_membership_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(id),
    UNIQUE KEY uq_org_invitations_token (token_hash),
    KEY idx_org_invitations_org_status (organization_id, status, expires_at),
    KEY idx_org_invitations_role (organization_id, role_id),
    KEY idx_org_invitations_membership (organization_id, accepted_membership_id),
    KEY idx_org_invitations_user (invited_user_id),
    KEY idx_org_invitations_phone (organization_id, invited_phone),
    KEY idx_org_invitations_email (organization_id, invited_email),
    CONSTRAINT chk_org_invitations_token CHECK(CHAR_LENGTH(token_hash)=64),
    CONSTRAINT chk_org_invitations_status CHECK(status IN ('pending','accepted','canceled','expired')),
    CONSTRAINT chk_org_invitations_target CHECK(invited_user_id IS NOT NULL
        OR (invited_phone IS NOT NULL AND CHAR_LENGTH(TRIM(invited_phone))>0)
        OR (invited_email IS NOT NULL AND CHAR_LENGTH(TRIM(invited_email))>0)),
    CONSTRAINT chk_org_invitations_expiry CHECK(expires_at > created_at),
    CONSTRAINT chk_org_invitations_accepted CHECK((status='accepted' AND accepted_at IS NOT NULL) OR (status<>'accepted' AND accepted_at IS NULL)),
    CONSTRAINT chk_org_invitations_membership CHECK(accepted_membership_id IS NULL OR status='accepted'),
    CONSTRAINT fk_org_invitations_org FOREIGN KEY (organization_id) REFERENCES organizations(id),
    CONSTRAINT fk_org_invitations_role FOREIGN KEY (organization_id, role_id) REFERENCES organization_roles(organization_id, id),
    CONSTRAINT fk_org_invitations_membership FOREIGN KEY (organization_id, accepted_membership_id) REFERENCES organization_memberships(organization_id, id),
    CONSTRAINT fk_org_invitations_user FOREIGN KEY (invited_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_org_invitations_inviter FOREIGN KEY (invited_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- MODULE E — organization teams ---------------------------------------------
CREATE TABLE IF NOT EXISTS organization_teams (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(160) NOT NULL,
    description VARCHAR(1000) NOT NULL DEFAULT '',
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    manager_membership_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(id),
    UNIQUE KEY uq_org_teams_name (organization_id, name),
    UNIQUE KEY uq_org_teams_org_id (organization_id, id),
    KEY idx_org_teams_org_status (organization_id, status),
    KEY idx_org_teams_manager (organization_id, manager_membership_id),
    CONSTRAINT chk_org_teams_name CHECK(CHAR_LENGTH(TRIM(name))>0),
    CONSTRAINT chk_org_teams_status CHECK(status IN ('active','archived')),
    CONSTRAINT fk_org_teams_org FOREIGN KEY (organization_id) REFERENCES organizations(id),
    CONSTRAINT fk_org_teams_manager FOREIGN KEY (organization_id, manager_membership_id) REFERENCES organization_memberships(organization_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS organization_team_members (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    team_id BIGINT UNSIGNED NOT NULL,
    membership_id BIGINT UNSIGNED NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    removed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(id),
    UNIQUE KEY uq_org_team_members (team_id, membership_id),
    KEY idx_org_team_members_team (organization_id, team_id),
    KEY idx_org_team_members_status (team_id, status),
    KEY idx_org_team_members_membership (organization_id, membership_id),
    CONSTRAINT chk_org_team_members_status CHECK(status IN ('active','removed')),
    CONSTRAINT chk_org_team_members_removed CHECK((status='removed' AND removed_at IS NOT NULL) OR (status<>'removed' AND removed_at IS NULL)),
    CONSTRAINT fk_org_team_members_team FOREIGN KEY (organization_id, team_id) REFERENCES organization_teams(organization_id, id),
    CONSTRAINT fk_org_team_members_membership FOREIGN KEY (organization_id, membership_id) REFERENCES organization_memberships(organization_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- MODULE F — subscriptions, entitlements and usage ---------------------------
CREATE TABLE IF NOT EXISTS organization_subscriptions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    plan_key VARCHAR(64) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    starts_at DATETIME NOT NULL,
    expires_at DATETIME NULL,
    auto_renew TINYINT(1) NOT NULL DEFAULT 0,
    renewed_from_id BIGINT UNSIGNED NULL,
    employee_capacity BIGINT NOT NULL DEFAULT 0,
    manager_capacity BIGINT NOT NULL DEFAULT 0,
    storage_bytes BIGINT NOT NULL DEFAULT 0,
    code_execution_limit INT NOT NULL DEFAULT 0,
    code_execution_window_minutes INT NOT NULL DEFAULT 180,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(id),
    UNIQUE KEY uq_org_subscriptions_org_id (organization_id, id),
    KEY idx_org_subscriptions_org_status (organization_id, status),
    KEY idx_org_subscriptions_org_created (organization_id, created_at),
    KEY idx_org_subscriptions_plan (plan_key),
    KEY idx_org_subscriptions_renewed (renewed_from_id),
    CONSTRAINT chk_org_subscriptions_status CHECK(status IN ('pending','active','grace','expired','canceled')),
    CONSTRAINT chk_org_subscriptions_auto_renew CHECK(auto_renew IN (0,1)),
    CONSTRAINT chk_org_subscriptions_employee CHECK(employee_capacity>=0),
    CONSTRAINT chk_org_subscriptions_manager CHECK(manager_capacity>=0),
    CONSTRAINT chk_org_subscriptions_storage CHECK(storage_bytes>=0),
    CONSTRAINT chk_org_subscriptions_code CHECK(code_execution_limit>=0),
    CONSTRAINT chk_org_subscriptions_window CHECK(code_execution_window_minutes>0),
    CONSTRAINT chk_org_subscriptions_expiry CHECK(expires_at IS NULL OR expires_at > starts_at),
    CONSTRAINT fk_org_subscriptions_org FOREIGN KEY (organization_id) REFERENCES organizations(id),
    CONSTRAINT fk_org_subscriptions_plan FOREIGN KEY (plan_key) REFERENCES organization_plans(plan_key),
    CONSTRAINT fk_org_subscriptions_renewed FOREIGN KEY (organization_id, renewed_from_id) REFERENCES organization_subscriptions(organization_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS organization_entitlements (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    subscription_id BIGINT UNSIGNED NULL,
    feature_key VARCHAR(64) NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(id),
    UNIQUE KEY uq_org_entitlements_feature (organization_id, feature_key),
    KEY idx_org_entitlements_subscription (organization_id, subscription_id),
    CONSTRAINT chk_org_entitlements_feature CHECK(CHAR_LENGTH(TRIM(feature_key))>0),
    CONSTRAINT chk_org_entitlements_enabled CHECK(enabled IN (0,1)),
    CONSTRAINT fk_org_entitlements_org FOREIGN KEY (organization_id) REFERENCES organizations(id),
    CONSTRAINT fk_org_entitlements_subscription FOREIGN KEY (organization_id, subscription_id) REFERENCES organization_subscriptions(organization_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS organization_usage (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    metric VARCHAR(64) NOT NULL,
    bucket_start VARCHAR(32) NOT NULL,
    bucket_minutes INT NOT NULL DEFAULT 0,
    used_amount BIGINT NOT NULL DEFAULT 0,
    reserved_amount BIGINT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(id),
    UNIQUE KEY uq_org_usage_bucket (organization_id, metric, bucket_start, bucket_minutes),
    CONSTRAINT chk_org_usage_metric CHECK(CHAR_LENGTH(TRIM(metric))>0),
    CONSTRAINT chk_org_usage_bucket CHECK(CHAR_LENGTH(TRIM(bucket_start))>0),
    CONSTRAINT chk_org_usage_minutes CHECK(bucket_minutes>=0),
    CONSTRAINT chk_org_usage_used CHECK(used_amount>=0),
    CONSTRAINT chk_org_usage_reserved CHECK(reserved_amount>=0),
    CONSTRAINT fk_org_usage_org FOREIGN KEY (organization_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- MODULE G — organization orders and payments --------------------------------
CREATE TABLE IF NOT EXISTS organization_orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    request_key VARCHAR(64) NOT NULL,
    purchaser_user_id BIGINT UNSIGNED NOT NULL,
    plan_key VARCHAR(64) NOT NULL,
    employee_capacity BIGINT NOT NULL DEFAULT 0,
    manager_capacity BIGINT NOT NULL DEFAULT 0,
    storage_bytes BIGINT NOT NULL DEFAULT 0,
    amount_rial BIGINT NOT NULL,
    amount_toman BIGINT NULL,
    currency VARCHAR(3) NOT NULL DEFAULT 'IRR',
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    subscription_id BIGINT UNSIGNED NULL,
    paid_at DATETIME NULL,
    cancelled_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(id),
    UNIQUE KEY uq_org_orders_request (organization_id, request_key),
    UNIQUE KEY uq_org_orders_org_id (organization_id, id),
    UNIQUE KEY uq_org_orders_subscription (organization_id, subscription_id),
    KEY idx_org_orders_org_status (organization_id, status, created_at),
    KEY idx_org_orders_plan (plan_key),
    KEY idx_org_orders_purchaser (purchaser_user_id),
    CONSTRAINT chk_org_orders_request CHECK(CHAR_LENGTH(TRIM(request_key))>0),
    CONSTRAINT chk_org_orders_employee CHECK(employee_capacity>=0),
    CONSTRAINT chk_org_orders_manager CHECK(manager_capacity>=0),
    CONSTRAINT chk_org_orders_storage CHECK(storage_bytes>=0),
    CONSTRAINT chk_org_orders_amount CHECK(amount_rial>0),
    CONSTRAINT chk_org_orders_toman CHECK(amount_toman IS NULL OR amount_toman>0),
    CONSTRAINT chk_org_orders_currency CHECK(CHAR_LENGTH(currency)=3),
    CONSTRAINT chk_org_orders_status CHECK(status IN ('pending','paid','failed','cancelled')),
    CONSTRAINT chk_org_orders_paid CHECK((status='paid' AND paid_at IS NOT NULL) OR (status<>'paid' AND paid_at IS NULL)),
    CONSTRAINT chk_org_orders_cancelled CHECK((status='cancelled' AND cancelled_at IS NOT NULL) OR (status<>'cancelled' AND cancelled_at IS NULL)),
    CONSTRAINT fk_org_orders_org FOREIGN KEY (organization_id) REFERENCES organizations(id),
    CONSTRAINT fk_org_orders_purchaser FOREIGN KEY (purchaser_user_id) REFERENCES users(id),
    CONSTRAINT fk_org_orders_plan FOREIGN KEY (plan_key) REFERENCES organization_plans(plan_key),
    CONSTRAINT fk_org_orders_subscription FOREIGN KEY (organization_id, subscription_id) REFERENCES organization_subscriptions(organization_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS organization_payments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    provider VARCHAR(64) NOT NULL DEFAULT 'zarinpal',
    authority VARCHAR(36) NULL,
    ref_id VARCHAR(64) NULL,
    amount_rial BIGINT NOT NULL,
    currency VARCHAR(3) NOT NULL DEFAULT 'IRR',
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    verify_code INT NULL,
    paid_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(id),
    UNIQUE KEY uq_org_payments_authority (provider, authority),
    UNIQUE KEY uq_org_payments_ref (provider, ref_id),
    KEY idx_org_payments_org_order (organization_id, order_id),
    KEY idx_org_payments_status (organization_id, status, created_at),
    CONSTRAINT chk_org_payments_provider CHECK(CHAR_LENGTH(TRIM(provider))>0),
    CONSTRAINT chk_org_payments_authority CHECK(authority IS NULL OR CHAR_LENGTH(authority)=36),
    CONSTRAINT chk_org_payments_ref CHECK(ref_id IS NULL OR CHAR_LENGTH(TRIM(ref_id))>0),
    CONSTRAINT chk_org_payments_amount CHECK(amount_rial>0),
    CONSTRAINT chk_org_payments_currency CHECK(CHAR_LENGTH(currency)=3),
    CONSTRAINT chk_org_payments_status CHECK(status IN ('requesting','pending','request_failed','paid','failed','cancelled')),
    CONSTRAINT chk_org_payments_paid CHECK((status='paid' AND paid_at IS NOT NULL) OR (status<>'paid' AND paid_at IS NULL)),
    CONSTRAINT fk_org_payments_org FOREIGN KEY (organization_id) REFERENCES organizations(id),
    CONSTRAINT fk_org_payments_order FOREIGN KEY (organization_id, order_id) REFERENCES organization_orders(organization_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- MODULE H — organization audit log ------------------------------------------
CREATE TABLE IF NOT EXISTS organization_audit_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    actor_type VARCHAR(16) NOT NULL DEFAULT 'system',
    actor_id BIGINT UNSIGNED NULL,
    event_type VARCHAR(64) NOT NULL,
    target_entity_type VARCHAR(64) NOT NULL,
    target_entity_id BIGINT UNSIGNED NULL,
    metadata_json JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(id),
    KEY idx_org_audit_org_created (organization_id, created_at),
    KEY idx_org_audit_event (organization_id, event_type, created_at),
    KEY idx_org_audit_target (organization_id, target_entity_type, target_entity_id),
    CONSTRAINT chk_org_audit_actor CHECK(actor_type IN ('system','user','admin')),
    CONSTRAINT chk_org_audit_event CHECK(CHAR_LENGTH(TRIM(event_type))>0),
    CONSTRAINT chk_org_audit_target CHECK(CHAR_LENGTH(TRIM(target_entity_type))>0),
    CONSTRAINT fk_org_audit_org FOREIGN KEY (organization_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
