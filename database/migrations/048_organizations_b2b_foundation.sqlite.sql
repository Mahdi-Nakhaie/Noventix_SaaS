-- Task 00-A — Noventix B2B data foundation (SQLite).
--
-- Additive only: new tables, their indexes and the initial plan/permission
-- catalogue rows. No existing table is altered, no row is updated or deleted,
-- and no business flow is wired to these tables yet.
--
-- Tenant rule: every organization-owned row carries organization_id and every
-- relationship between two tenant rows is a composite foreign key on
-- (organization_id, <parent id>) so a row from one organization can never be
-- linked to another organization. Historical and financial rows are never
-- hard-deleted: the foreign keys use the default RESTRICT action.

-- MODULE A — organizations ---------------------------------------------------
CREATE TABLE IF NOT EXISTS organizations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL CHECK(length(trim(name))>0),
    slug TEXT NOT NULL UNIQUE CHECK(length(trim(slug))>0),
    legal_name TEXT,
    status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','active','suspended','closed')),
    contact_email TEXT,
    contact_phone TEXT,
    logo_ref TEXT,
    owner_user_id INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(owner_user_id) REFERENCES users(id)
);
CREATE INDEX IF NOT EXISTS idx_organizations_status ON organizations(status);
CREATE INDEX IF NOT EXISTS idx_organizations_owner ON organizations(owner_user_id);

-- MODULE F — plan catalogue --------------------------------------------------
-- Plans are data, not schema constants: commercial limits are edited as rows.
-- A NULL capacity means the plan is sold with a customer-chosen capacity that
-- is copied onto the subscription at purchase time; a number is the fixed
-- capacity a subscription starts with (still overridable per subscription).
CREATE TABLE IF NOT EXISTS organization_plans (
    plan_key TEXT PRIMARY KEY CHECK(length(trim(plan_key))>0),
    title TEXT NOT NULL CHECK(length(trim(title))>0),
    description TEXT NOT NULL DEFAULT '',
    employee_capacity INTEGER CHECK(employee_capacity IS NULL OR employee_capacity>=0),
    manager_capacity INTEGER CHECK(manager_capacity IS NULL OR manager_capacity>=0),
    storage_bytes INTEGER CHECK(storage_bytes IS NULL OR storage_bytes>=0),
    code_execution_limit INTEGER NOT NULL CHECK(code_execution_limit>=0),
    code_execution_window_minutes INTEGER NOT NULL DEFAULT 180 CHECK(code_execution_window_minutes>0),
    active INTEGER NOT NULL DEFAULT 1 CHECK(active IN (0,1)),
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS organization_plan_features (
    plan_key TEXT NOT NULL,
    feature_key TEXT NOT NULL CHECK(length(trim(feature_key))>0),
    PRIMARY KEY(plan_key, feature_key),
    FOREIGN KEY(plan_key) REFERENCES organization_plans(plan_key) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_org_plan_features_feature ON organization_plan_features(feature_key);
INSERT OR IGNORE INTO organization_plans(plan_key,title,description,employee_capacity,manager_capacity,storage_bytes,code_execution_limit,code_execution_window_minutes,active,sort_order) VALUES
    ('free','Free','draft B2B plan',3,0,0,50,180,1,1),
    ('pro','Pro','draft B2B plan',NULL,NULL,NULL,2000,180,1,2);
INSERT OR IGNORE INTO organization_plan_features(plan_key,feature_key) VALUES
    ('pro','data_tools'),
    ('pro','chart_tools'),
    ('pro','ready_made_tools'),
    ('pro','automation');

-- MODULE D — organization roles and permissions ------------------------------
CREATE TABLE IF NOT EXISTS organization_permissions (
    permission_key TEXT PRIMARY KEY CHECK(length(trim(permission_key))>0),
    title TEXT NOT NULL DEFAULT '',
    description TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
INSERT OR IGNORE INTO organization_permissions(permission_key,title,description) VALUES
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

-- A role belongs to one organization; its key (owner, admin,
-- learning_manager, employee, ...) is an application convention, not an enum.
CREATE TABLE IF NOT EXISTS organization_roles (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    organization_id INTEGER NOT NULL,
    role_key TEXT NOT NULL CHECK(length(trim(role_key))>0),
    title TEXT NOT NULL CHECK(length(trim(title))>0),
    description TEXT NOT NULL DEFAULT '',
    is_system INTEGER NOT NULL DEFAULT 0 CHECK(is_system IN (0,1)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(organization_id, role_key),
    UNIQUE(organization_id, id),
    FOREIGN KEY(organization_id) REFERENCES organizations(id)
);
CREATE TABLE IF NOT EXISTS organization_role_permissions (
    organization_id INTEGER NOT NULL,
    role_id INTEGER NOT NULL,
    permission_key TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(role_id, permission_key),
    FOREIGN KEY(organization_id, role_id) REFERENCES organization_roles(organization_id, id) ON DELETE CASCADE,
    FOREIGN KEY(permission_key) REFERENCES organization_permissions(permission_key)
);
CREATE INDEX IF NOT EXISTS idx_org_role_permissions_role ON organization_role_permissions(organization_id, role_id);
CREATE INDEX IF NOT EXISTS idx_org_role_permissions_permission ON organization_role_permissions(permission_key);

-- MODULE B — organization memberships ---------------------------------------
-- One row per (organization, user). Re-inviting a removed member reactivates
-- the same row, so team and audit references stay stable; the audit log keeps
-- the lifecycle history. The owner is organizations.owner_user_id and is kept
-- as an active membership with the owner role by the application.
CREATE TABLE IF NOT EXISTS organization_memberships (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    organization_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    role_id INTEGER NOT NULL,
    status TEXT NOT NULL DEFAULT 'invited' CHECK(status IN ('invited','active','suspended','removed')),
    joined_at TEXT,
    removed_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(organization_id, user_id),
    UNIQUE(organization_id, id),
    CHECK((status='invited' AND joined_at IS NULL) OR (status<>'invited' AND joined_at IS NOT NULL)),
    CHECK((status='removed' AND removed_at IS NOT NULL) OR (status<>'removed' AND removed_at IS NULL)),
    FOREIGN KEY(organization_id) REFERENCES organizations(id),
    FOREIGN KEY(user_id) REFERENCES users(id),
    FOREIGN KEY(organization_id, role_id) REFERENCES organization_roles(organization_id, id)
);
CREATE INDEX IF NOT EXISTS idx_org_memberships_org_status ON organization_memberships(organization_id, status);
CREATE INDEX IF NOT EXISTS idx_org_memberships_user ON organization_memberships(user_id, status);
CREATE INDEX IF NOT EXISTS idx_org_memberships_role ON organization_memberships(organization_id, role_id);

-- MODULE C — organization invitations ---------------------------------------
-- The raw invitation token is never stored; token_hash holds its SHA-256 hex
-- digest (64 characters). A token is single-use: the unique hash plus the
-- status/accepted_at check make a second acceptance impossible.
CREATE TABLE IF NOT EXISTS organization_invitations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    organization_id INTEGER NOT NULL,
    role_id INTEGER NOT NULL,
    invited_user_id INTEGER,
    invited_phone TEXT,
    invited_email TEXT,
    token_hash TEXT NOT NULL UNIQUE CHECK(length(token_hash)=64),
    status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','accepted','canceled','expired')),
    invited_by_user_id INTEGER,
    expires_at TEXT NOT NULL,
    accepted_at TEXT,
    accepted_membership_id INTEGER,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK(invited_user_id IS NOT NULL
        OR (invited_phone IS NOT NULL AND length(trim(invited_phone))>0)
        OR (invited_email IS NOT NULL AND length(trim(invited_email))>0)),
    CHECK(expires_at > created_at),
    CHECK((status='accepted' AND accepted_at IS NOT NULL) OR (status<>'accepted' AND accepted_at IS NULL)),
    CHECK(accepted_membership_id IS NULL OR status='accepted'),
    FOREIGN KEY(organization_id) REFERENCES organizations(id),
    FOREIGN KEY(organization_id, role_id) REFERENCES organization_roles(organization_id, id),
    FOREIGN KEY(organization_id, accepted_membership_id) REFERENCES organization_memberships(organization_id, id),
    FOREIGN KEY(invited_user_id) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY(invited_by_user_id) REFERENCES users(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_org_invitations_org_status ON organization_invitations(organization_id, status, expires_at);
CREATE INDEX IF NOT EXISTS idx_org_invitations_role ON organization_invitations(organization_id, role_id);
CREATE INDEX IF NOT EXISTS idx_org_invitations_membership ON organization_invitations(organization_id, accepted_membership_id);
CREATE INDEX IF NOT EXISTS idx_org_invitations_user ON organization_invitations(invited_user_id);
CREATE INDEX IF NOT EXISTS idx_org_invitations_phone ON organization_invitations(organization_id, invited_phone);
CREATE INDEX IF NOT EXISTS idx_org_invitations_email ON organization_invitations(organization_id, invited_email);

-- MODULE E — organization teams ---------------------------------------------
CREATE TABLE IF NOT EXISTS organization_teams (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    organization_id INTEGER NOT NULL,
    name TEXT NOT NULL CHECK(length(trim(name))>0),
    description TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'active' CHECK(status IN ('active','archived')),
    manager_membership_id INTEGER,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(organization_id, name),
    UNIQUE(organization_id, id),
    FOREIGN KEY(organization_id) REFERENCES organizations(id),
    FOREIGN KEY(organization_id, manager_membership_id) REFERENCES organization_memberships(organization_id, id)
);
CREATE INDEX IF NOT EXISTS idx_org_teams_org_status ON organization_teams(organization_id, status);
CREATE INDEX IF NOT EXISTS idx_org_teams_manager ON organization_teams(organization_id, manager_membership_id);
CREATE TABLE IF NOT EXISTS organization_team_members (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    organization_id INTEGER NOT NULL,
    team_id INTEGER NOT NULL,
    membership_id INTEGER NOT NULL,
    status TEXT NOT NULL DEFAULT 'active' CHECK(status IN ('active','removed')),
    removed_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(team_id, membership_id),
    CHECK((status='removed' AND removed_at IS NOT NULL) OR (status<>'removed' AND removed_at IS NULL)),
    FOREIGN KEY(organization_id, team_id) REFERENCES organization_teams(organization_id, id),
    FOREIGN KEY(organization_id, membership_id) REFERENCES organization_memberships(organization_id, id)
);
CREATE INDEX IF NOT EXISTS idx_org_team_members_team ON organization_team_members(organization_id, team_id);
CREATE INDEX IF NOT EXISTS idx_org_team_members_status ON organization_team_members(team_id, status);
CREATE INDEX IF NOT EXISTS idx_org_team_members_membership ON organization_team_members(organization_id, membership_id);

-- MODULE F — subscriptions, entitlements and usage ---------------------------
-- Subscription rows are history: a renewal inserts a new row that points at
-- the previous one through renewed_from_id. Capacities are copied from the plan
-- or chosen at purchase, so a later plan-price edit never rewrites history.
CREATE TABLE IF NOT EXISTS organization_subscriptions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    organization_id INTEGER NOT NULL,
    plan_key TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','active','grace','expired','canceled')),
    starts_at TEXT NOT NULL,
    expires_at TEXT,
    auto_renew INTEGER NOT NULL DEFAULT 0 CHECK(auto_renew IN (0,1)),
    renewed_from_id INTEGER,
    employee_capacity INTEGER NOT NULL DEFAULT 0 CHECK(employee_capacity>=0),
    manager_capacity INTEGER NOT NULL DEFAULT 0 CHECK(manager_capacity>=0),
    storage_bytes INTEGER NOT NULL DEFAULT 0 CHECK(storage_bytes>=0),
    code_execution_limit INTEGER NOT NULL DEFAULT 0 CHECK(code_execution_limit>=0),
    code_execution_window_minutes INTEGER NOT NULL DEFAULT 180 CHECK(code_execution_window_minutes>0),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(organization_id, id),
    CHECK(expires_at IS NULL OR expires_at > starts_at),
    FOREIGN KEY(organization_id) REFERENCES organizations(id),
    FOREIGN KEY(plan_key) REFERENCES organization_plans(plan_key),
    FOREIGN KEY(organization_id, renewed_from_id) REFERENCES organization_subscriptions(organization_id, id)
);
CREATE INDEX IF NOT EXISTS idx_org_subscriptions_org_status ON organization_subscriptions(organization_id, status);
CREATE INDEX IF NOT EXISTS idx_org_subscriptions_org_created ON organization_subscriptions(organization_id, created_at);
CREATE INDEX IF NOT EXISTS idx_org_subscriptions_plan ON organization_subscriptions(plan_key);
CREATE INDEX IF NOT EXISTS idx_org_subscriptions_renewed ON organization_subscriptions(renewed_from_id);
-- Feature access per organization. Capacities stay on the subscription; this
-- table only carries feature switches, and keeps the key consistent across
-- organizations with UNIQUE(organization_id, feature_key).
CREATE TABLE IF NOT EXISTS organization_entitlements (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    organization_id INTEGER NOT NULL,
    subscription_id INTEGER,
    feature_key TEXT NOT NULL CHECK(length(trim(feature_key))>0),
    enabled INTEGER NOT NULL DEFAULT 1 CHECK(enabled IN (0,1)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(organization_id, feature_key),
    FOREIGN KEY(organization_id) REFERENCES organizations(id),
    FOREIGN KEY(organization_id, subscription_id) REFERENCES organization_subscriptions(organization_id, id)
);
CREATE INDEX IF NOT EXISTS idx_org_entitlements_subscription ON organization_entitlements(organization_id, subscription_id);
-- Metered usage per organization and metric. A windowed quota (for example
-- code executions per 180 minutes) uses one row per window: bucket_start is the
-- window start and bucket_minutes is the window size. A cumulative snapshot
-- (for example storage bytes) uses bucket_minutes=0 and a fixed bucket_start.
CREATE TABLE IF NOT EXISTS organization_usage (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    organization_id INTEGER NOT NULL,
    metric TEXT NOT NULL CHECK(length(trim(metric))>0),
    bucket_start TEXT NOT NULL CHECK(length(trim(bucket_start))>0),
    bucket_minutes INTEGER NOT NULL DEFAULT 0 CHECK(bucket_minutes>=0),
    used_amount INTEGER NOT NULL DEFAULT 0 CHECK(used_amount>=0),
    reserved_amount INTEGER NOT NULL DEFAULT 0 CHECK(reserved_amount>=0),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(organization_id, metric, bucket_start, bucket_minutes),
    FOREIGN KEY(organization_id) REFERENCES organizations(id)
);

-- MODULE G — organization orders and payments --------------------------------
-- Order rows keep the purchased plan and capacities as a price snapshot.
-- Payment rows are separate attempts: several authorities may belong to one
-- order, but each provider transaction can exist only once.
CREATE TABLE IF NOT EXISTS organization_orders (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    organization_id INTEGER NOT NULL,
    request_key TEXT NOT NULL CHECK(length(trim(request_key))>0),
    purchaser_user_id INTEGER NOT NULL,
    plan_key TEXT NOT NULL,
    employee_capacity INTEGER NOT NULL DEFAULT 0 CHECK(employee_capacity>=0),
    manager_capacity INTEGER NOT NULL DEFAULT 0 CHECK(manager_capacity>=0),
    storage_bytes INTEGER NOT NULL DEFAULT 0 CHECK(storage_bytes>=0),
    amount_rial INTEGER NOT NULL CHECK(amount_rial>0),
    amount_toman INTEGER CHECK(amount_toman IS NULL OR amount_toman>0),
    currency TEXT NOT NULL DEFAULT 'IRR' CHECK(length(currency)=3),
    status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','paid','failed','cancelled')),
    subscription_id INTEGER,
    paid_at TEXT,
    cancelled_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(organization_id, request_key),
    UNIQUE(organization_id, id),
    UNIQUE(organization_id, subscription_id),
    CHECK((status='paid' AND paid_at IS NOT NULL) OR (status<>'paid' AND paid_at IS NULL)),
    CHECK((status='cancelled' AND cancelled_at IS NOT NULL) OR (status<>'cancelled' AND cancelled_at IS NULL)),
    FOREIGN KEY(organization_id) REFERENCES organizations(id),
    FOREIGN KEY(purchaser_user_id) REFERENCES users(id),
    FOREIGN KEY(plan_key) REFERENCES organization_plans(plan_key),
    FOREIGN KEY(organization_id, subscription_id) REFERENCES organization_subscriptions(organization_id, id)
);
CREATE INDEX IF NOT EXISTS idx_org_orders_org_status ON organization_orders(organization_id, status, created_at);
CREATE INDEX IF NOT EXISTS idx_org_orders_plan ON organization_orders(plan_key);
CREATE INDEX IF NOT EXISTS idx_org_orders_subscription ON organization_orders(organization_id, subscription_id);
CREATE INDEX IF NOT EXISTS idx_org_orders_purchaser ON organization_orders(purchaser_user_id);
CREATE TABLE IF NOT EXISTS organization_payments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    organization_id INTEGER NOT NULL,
    order_id INTEGER NOT NULL,
    provider TEXT NOT NULL DEFAULT 'zarinpal' CHECK(length(trim(provider))>0),
    authority TEXT CHECK(authority IS NULL OR length(authority)=36),
    ref_id TEXT CHECK(ref_id IS NULL OR length(trim(ref_id))>0),
    amount_rial INTEGER NOT NULL CHECK(amount_rial>0),
    currency TEXT NOT NULL DEFAULT 'IRR' CHECK(length(currency)=3),
    status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('requesting','pending','request_failed','paid','failed','cancelled')),
    verify_code INTEGER,
    paid_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(provider, authority),
    UNIQUE(provider, ref_id),
    CHECK((status='paid' AND paid_at IS NOT NULL) OR (status<>'paid' AND paid_at IS NULL)),
    FOREIGN KEY(organization_id) REFERENCES organizations(id),
    FOREIGN KEY(organization_id, order_id) REFERENCES organization_orders(organization_id, id)
);
CREATE INDEX IF NOT EXISTS idx_org_payments_org_order ON organization_payments(organization_id, order_id);
CREATE INDEX IF NOT EXISTS idx_org_payments_status ON organization_payments(organization_id, status, created_at);

-- MODULE H — organization audit log ------------------------------------------
-- Organization-scoped history. Global admin and gamification audit tables are
-- not reused: neither is tenant-scoped. No password, token or gateway secret
-- may be written to metadata_json.
CREATE TABLE IF NOT EXISTS organization_audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    organization_id INTEGER NOT NULL,
    actor_type TEXT NOT NULL DEFAULT 'system' CHECK(actor_type IN ('system','user','admin')),
    actor_id INTEGER,
    event_type TEXT NOT NULL CHECK(length(trim(event_type))>0),
    target_entity_type TEXT NOT NULL CHECK(length(trim(target_entity_type))>0),
    target_entity_id INTEGER,
    metadata_json TEXT CHECK(metadata_json IS NULL OR json_valid(metadata_json)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(organization_id) REFERENCES organizations(id)
);
CREATE INDEX IF NOT EXISTS idx_org_audit_org_created ON organization_audit_logs(organization_id, created_at);
CREATE INDEX IF NOT EXISTS idx_org_audit_event ON organization_audit_logs(organization_id, event_type, created_at);
CREATE INDEX IF NOT EXISTS idx_org_audit_target ON organization_audit_logs(organization_id, target_entity_type, target_entity_id);
