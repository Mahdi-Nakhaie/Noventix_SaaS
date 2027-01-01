"""Consolidated validation for the B2B organization foundation (task 00-A).

Builds a fresh SQLite database from the deployed schema, applies migration 048
the same way database/connection.php does (one statement at a time, safely
re-runnable) and checks the integrity rules that future modules rely on:

* every new table exists in both schema files and in the migration;
* the plan and permission catalogue is seeded once and stays configurable;
* composite foreign keys keep every tenant relationship inside one organization;
* duplicate memberships, invitations, team rows, entitlements, orders and
  provider transactions are rejected;
* financial and historical rows cannot be removed by a cascade;
* existing B2C tables are untouched.
"""

import pathlib
import re
import sqlite3
import unittest


ROOT = pathlib.Path(__file__).resolve().parent.parent
SQLITE_SCHEMA = (ROOT / "database/schema.sqlite.sql").read_text(encoding="utf-8")
MYSQL_SCHEMA = (ROOT / "database/schema.mysql.sql").read_text(encoding="utf-8")
SQLITE_MIGRATION = (
    ROOT / "database/migrations/048_organizations_b2b_foundation.sqlite.sql"
).read_text(encoding="utf-8")
MYSQL_MIGRATION = (
    ROOT / "database/migrations/048_organizations_b2b_foundation.mysql.sql"
).read_text(encoding="utf-8")
SQLITE_ALIGNMENT = (
    ROOT / "database/migrations/049_b2b_plan_catalogue_alignment.sqlite.sql"
).read_text(encoding="utf-8")
MYSQL_ALIGNMENT = (
    ROOT / "database/migrations/049_b2b_plan_catalogue_alignment.mysql.sql"
).read_text(encoding="utf-8")

NEW_TABLES = {
    "organizations",
    "organization_plans",
    "organization_plan_features",
    "organization_permissions",
    "organization_roles",
    "organization_role_permissions",
    "organization_memberships",
    "organization_invitations",
    "organization_teams",
    "organization_team_members",
    "organization_subscriptions",
    "organization_entitlements",
    "organization_usage",
    "organization_orders",
    "organization_payments",
    "organization_audit_logs",
}


def create_table_names(schema: str) -> set[str]:
    return set(re.findall(r"CREATE TABLE IF NOT EXISTS (\w+)", schema))


def column_names(block: str) -> list[str]:
    names = []
    for line in block.splitlines():
        line = line.strip().rstrip(",;")
        if not line or line.startswith("--") or line.startswith(")"):
            continue
        first = re.split(r"[\s(]", line)[0]
        if first.upper() in {
            "CREATE", "PRIMARY", "UNIQUE", "KEY", "CONSTRAINT", "FOREIGN", "CHECK",
            "INDEX", "ENGINE=",
        }:
            continue
        names.append(first.lower())
    return names


def table_columns(schema: str, table: str) -> list[str]:
    match = re.search(
        rf"CREATE TABLE IF NOT EXISTS {table} \((.*?)\n\)", schema, re.S
    )
    assert match, f"table {table} not found"
    return column_names(match.group(1))


class B2BFoundationTest(unittest.TestCase):
    def setUp(self):
        self.db = sqlite3.connect(":memory:")
        self.db.execute("PRAGMA foreign_keys=ON")
        self.db.executescript(SQLITE_SCHEMA)
        self.apply_migration()
        self.owner_id = self.insert_user("09120000001")
        self.other_user_id = self.insert_user("09120000002")

    def tearDown(self):
        self.db.close()

    def apply_migration(self):
        for statement in re.split(r";\s*\n", SQLITE_MIGRATION):
            statement = statement.strip()
            if not statement:
                continue
            try:
                self.db.execute(statement)
            except sqlite3.OperationalError as error:
                if "already exists" not in str(error):
                    raise
        self.db.commit()

    def apply_alignment(self):
        for statement in re.split(r";\s*\n", SQLITE_ALIGNMENT):
            statement = statement.strip()
            if not statement:
                continue
            self.db.execute(statement)
        self.db.commit()

    def insert_user(self, phone: str) -> int:
        cursor = self.db.execute(
            "INSERT INTO users(phone,name) VALUES (?,?)", (phone, "test")
        )
        return int(cursor.lastrowid)

    def insert_org(self, slug: str, owner: int | None = None) -> int:
        cursor = self.db.execute(
            "INSERT INTO organizations(name,slug,owner_user_id) VALUES (?,?,?)",
            (f"Org {slug}", slug, owner or self.owner_id),
        )
        return int(cursor.lastrowid)

    def insert_role(self, org_id: int, key: str) -> int:
        cursor = self.db.execute(
            "INSERT INTO organization_roles(organization_id,role_key,title,is_system)"
            " VALUES (?,?,?,1)",
            (org_id, key, key.title()),
        )
        return int(cursor.lastrowid)

    def insert_membership(self, org_id: int, user_id: int, role_id: int) -> int:
        cursor = self.db.execute(
            "INSERT INTO organization_memberships"
            "(organization_id,user_id,role_id,status,joined_at)"
            " VALUES (?,?,?,'active',CURRENT_TIMESTAMP)",
            (org_id, user_id, role_id),
        )
        return int(cursor.lastrowid)

    def make_org(self, slug: str) -> dict:
        org_id = self.insert_org(slug)
        role_id = self.insert_role(org_id, "owner")
        membership_id = self.insert_membership(org_id, self.owner_id, role_id)
        return {"id": org_id, "role": role_id, "membership": membership_id}

    def test_tables_match_both_engines_and_migration(self):
        sqlite_tables = create_table_names(SQLITE_SCHEMA)
        mysql_tables = create_table_names(MYSQL_SCHEMA)
        migration_tables = create_table_names(SQLITE_MIGRATION)
        self.assertEqual(sqlite_tables, mysql_tables)
        self.assertEqual(migration_tables, NEW_TABLES)
        self.assertTrue(NEW_TABLES <= sqlite_tables)
        for table in sorted(NEW_TABLES):
            self.assertEqual(
                table_columns(SQLITE_SCHEMA, table),
                table_columns(MYSQL_SCHEMA, table),
                f"column mismatch for {table}",
            )

    def test_migration_creates_foundation_on_existing_database(self):
        legacy = sqlite3.connect(":memory:")
        legacy.execute("PRAGMA foreign_keys=ON")
        legacy_schema = SQLITE_SCHEMA.split(
            "-- Task 00-A — Noventix B2B data foundation (mirrors migration 048)."
        )[0]
        legacy.executescript(legacy_schema)
        self.assertFalse(NEW_TABLES & create_table_names(legacy_schema))
        for statement in re.split(r";\s*\n", SQLITE_MIGRATION):
            statement = statement.strip()
            if statement:
                legacy.execute(statement)
        tables = {
            row[0]
            for row in legacy.execute(
                "SELECT name FROM sqlite_master WHERE type='table'"
            )
        }
        self.assertTrue(NEW_TABLES <= tables)
        self.assertEqual(
            legacy.execute("SELECT COUNT(*) FROM organization_plans").fetchone()[0], 2
        )
        self.assertEqual(
            legacy.execute("SELECT COUNT(*) FROM organization_permissions").fetchone()[0],
            13,
        )
        legacy.close()

    def test_mysql_migration_has_no_sqlite_syntax(self):
        for token in ("AUTOINCREMENT", "INSERT OR IGNORE", "TEXT NOT NULL DEFAULT"):
            self.assertNotIn(token, MYSQL_MIGRATION)
            self.assertNotIn(token, MYSQL_SCHEMA)

    def test_mysql_constraint_names_are_unique(self):
        names = re.findall(r"CONSTRAINT\s+(\w+)", MYSQL_SCHEMA)
        self.assertEqual(len(names), len(set(names)))
        migration_names = re.findall(r"CONSTRAINT\s+(\w+)", MYSQL_MIGRATION)
        self.assertEqual(len(migration_names), len(set(migration_names)))
        self.assertTrue(set(migration_names) <= set(names))

    def test_catalogue_seed_is_idempotent_and_configurable(self):
        plans = dict(
            self.db.execute(
                "SELECT plan_key,code_execution_limit FROM organization_plans"
            ).fetchall()
        )
        self.assertEqual(plans, {"free": 50, "pro": 2000})
        free = self.db.execute(
            "SELECT employee_capacity,manager_capacity,storage_bytes,"
            "code_execution_window_minutes FROM organization_plans WHERE plan_key='free'"
        ).fetchone()
        self.assertEqual(free, (3, 0, 0, 180))
        pro = self.db.execute(
            "SELECT employee_capacity,manager_capacity,storage_bytes,"
            "code_execution_window_minutes FROM organization_plans WHERE plan_key='pro'"
        ).fetchone()
        self.assertEqual(pro, (None, None, None, 180))
        features = {
            row[0]
            for row in self.db.execute(
                "SELECT feature_key FROM organization_plan_features WHERE plan_key='pro'"
            )
        }
        self.assertEqual(
            features, {"data_tools", "chart_tools", "ready_made_tools", "automation"}
        )
        self.assertEqual(
            self.db.execute("SELECT COUNT(*) FROM organization_permissions").fetchone()[0],
            13,
        )
        # Commercial limits are rows, not constants: a later edit must survive a
        # second migration run unchanged.
        self.db.execute(
            "UPDATE organization_plans SET code_execution_limit=60 WHERE plan_key='free'"
        )
        self.db.commit()
        self.apply_migration()
        self.assertEqual(
            self.db.execute(
                "SELECT code_execution_limit FROM organization_plans WHERE plan_key='free'"
            ).fetchone()[0],
            60,
        )

    def test_free_storage_alignment_is_scoped_and_idempotent(self):
        # 048 seeds Free with a zero storage placeholder; 049 replaces only that
        # placeholder with the approved 200 MB.
        self.assertEqual(
            self.db.execute(
                "SELECT storage_bytes FROM organization_plans WHERE plan_key='free'"
            ).fetchone()[0],
            0,
        )
        self.apply_alignment()
        self.assertEqual(
            self.db.execute(
                "SELECT storage_bytes FROM organization_plans WHERE plan_key='free'"
            ).fetchone()[0],
            200 * 1024 * 1024,
        )
        # Pro is untouched: capacities stay customer-chosen (NULL) and the
        # fixed execution quota keeps its value.
        pro = self.db.execute(
            "SELECT employee_capacity,manager_capacity,storage_bytes,"
            "code_execution_limit,code_execution_window_minutes"
            " FROM organization_plans WHERE plan_key='pro'"
        ).fetchone()
        self.assertEqual(pro, (None, None, None, 2000, 180))
        # A rerun is a no-op, and an administrator's later edit is not
        # overwritten because the guard only matches the zero placeholder.
        self.db.execute(
            "UPDATE organization_plans SET storage_bytes=1048576 WHERE plan_key='free'"
        )
        self.db.commit()
        self.apply_alignment()
        self.assertEqual(
            self.db.execute(
                "SELECT storage_bytes FROM organization_plans WHERE plan_key='free'"
            ).fetchone()[0],
            1048576,
        )
        # The MySQL mirror carries the same single guarded UPDATE.
        self.assertEqual(
            MYSQL_ALIGNMENT.strip().splitlines()[-1].strip().rstrip(";"),
            SQLITE_ALIGNMENT.strip().splitlines()[-1].strip().rstrip(";"),
        )

    def test_organization_slug_is_unique(self):
        self.make_org("acme")
        with self.assertRaises(sqlite3.IntegrityError):
            self.insert_org("acme", self.other_user_id)

    def test_cross_organization_role_assignment_is_rejected(self):
        first = self.make_org("first")
        second = self.make_org("second")
        with self.assertRaises(sqlite3.IntegrityError):
            self.insert_membership(first["id"], self.other_user_id, second["role"])

    def test_duplicate_membership_is_rejected(self):
        org = self.make_org("dup")
        with self.assertRaises(sqlite3.IntegrityError):
            self.insert_membership(org["id"], self.owner_id, org["role"])

    def test_membership_status_constraints(self):
        org = self.make_org("status")
        with self.assertRaises(sqlite3.IntegrityError):
            self.db.execute(
                "INSERT INTO organization_memberships(organization_id,user_id,role_id,status)"
                " VALUES (?,?,?,'active')",
                (org["id"], self.other_user_id, org["role"]),
            )
        with self.assertRaises(sqlite3.IntegrityError):
            self.db.execute(
                "UPDATE organization_memberships SET status='removed' WHERE id=?",
                (org["membership"],),
            )
        self.db.execute(
            "UPDATE organization_memberships SET status='removed',removed_at=CURRENT_TIMESTAMP"
            " WHERE id=?",
            (org["membership"],),
        )

    def invitation(self, org: dict, role_id: int, token_hash: str, **extra):
        values = {
            "organization_id": org["id"],
            "role_id": role_id,
            "invited_phone": "09120000009",
            "token_hash": token_hash,
            "status": "pending",
            "invited_by_user_id": self.owner_id,
            "expires_at": "2999-01-01 00:00:00",
        }
        values.update(extra)
        columns = ",".join(values)
        marks = ",".join("?" for _ in values)
        return self.db.execute(
            f"INSERT INTO organization_invitations({columns}) VALUES ({marks})",
            tuple(values.values()),
        )

    def test_invitation_security_and_scope(self):
        first = self.make_org("inv-first")
        second = self.make_org("inv-second")
        token_hash = "a" * 64
        invitation_id = int(
            self.invitation(first, first["role"], token_hash).lastrowid
        )
        with self.assertRaises(sqlite3.IntegrityError):
            self.invitation(first, first["role"], token_hash)
        with self.assertRaises(sqlite3.IntegrityError):
            self.invitation(first, second["role"], "b" * 64)
        with self.assertRaises(sqlite3.IntegrityError):
            self.invitation(first, first["role"], "short")
        with self.assertRaises(sqlite3.IntegrityError):
            self.db.execute(
                "UPDATE organization_invitations SET status='accepted' WHERE id=?",
                (invitation_id,),
            )
        self.db.execute(
            "UPDATE organization_invitations SET status='accepted',accepted_at=CURRENT_TIMESTAMP"
            " WHERE id=?",
            (invitation_id,),
        )

    def test_team_relationships_stay_in_one_organization(self):
        first = self.make_org("team-first")
        second = self.make_org("team-second")
        first_team = int(
            self.db.execute(
                "INSERT INTO organization_teams(organization_id,name,manager_membership_id)"
                " VALUES (?,?,?)",
                (first["id"], "Alpha", first["membership"]),
            ).lastrowid
        )
        second_team = int(
            self.db.execute(
                "INSERT INTO organization_teams(organization_id,name) VALUES (?,?)",
                (second["id"], "Beta"),
            ).lastrowid
        )
        with self.assertRaises(sqlite3.IntegrityError):
            self.db.execute(
                "INSERT INTO organization_teams(organization_id,name,manager_membership_id)"
                " VALUES (?,?,?)",
                (first["id"], "Gamma", second["membership"]),
            )
        with self.assertRaises(sqlite3.IntegrityError):
            self.db.execute(
                "INSERT INTO organization_team_members(organization_id,team_id,membership_id)"
                " VALUES (?,?,?)",
                (first["id"], second_team, first["membership"]),
            )
        team_member = int(
            self.db.execute(
                "INSERT INTO organization_team_members(organization_id,team_id,membership_id)"
                " VALUES (?,?,?)",
                (first["id"], first_team, first["membership"]),
            ).lastrowid
        )
        with self.assertRaises(sqlite3.IntegrityError):
            self.db.execute(
                "INSERT INTO organization_team_members(organization_id,team_id,membership_id)"
                " VALUES (?,?,?)",
                (first["id"], first_team, first["membership"]),
            )
        self.db.execute(
            "UPDATE organization_team_members SET status='removed',removed_at=CURRENT_TIMESTAMP"
            " WHERE id=?",
            (team_member,),
        )

    def subscription(self, org: dict, plan_key: str, **extra) -> int:
        values = {
            "organization_id": org["id"],
            "plan_key": plan_key,
            "status": "active",
            "starts_at": "2026-01-01 00:00:00",
            "expires_at": "2027-01-01 00:00:00",
        }
        values.update(extra)
        columns = ",".join(values)
        marks = ",".join("?" for _ in values)
        return int(
            self.db.execute(
                f"INSERT INTO organization_subscriptions({columns}) VALUES ({marks})",
                tuple(values.values()),
            ).lastrowid
        )

    def test_subscription_and_entitlement_constraints(self):
        org = self.make_org("sub")
        with self.assertRaises(sqlite3.IntegrityError):
            self.subscription(org, "unknown-plan")
        with self.assertRaises(sqlite3.IntegrityError):
            self.subscription(org, "pro", employee_capacity=-1)
        with self.assertRaises(sqlite3.IntegrityError):
            self.subscription(
                org, "pro", starts_at="2026-01-01 00:00:00", expires_at="2025-01-01 00:00:00"
            )
        sub_id = self.subscription(org, "free", employee_capacity=3, code_execution_limit=50)
        other_org = self.make_org("sub-other")
        other_sub = self.subscription(other_org, "pro")
        with self.assertRaises(sqlite3.IntegrityError):
            self.subscription(org, "pro", renewed_from_id=other_sub)
        renewal_id = self.subscription(org, "pro", renewed_from_id=sub_id)
        self.assertGreater(renewal_id, sub_id)
        self.db.execute(
            "INSERT INTO organization_entitlements(organization_id,subscription_id,feature_key)"
            " VALUES (?,?,?)",
            (org["id"], sub_id, "automation"),
        )
        with self.assertRaises(sqlite3.IntegrityError):
            self.db.execute(
                "INSERT INTO organization_entitlements(organization_id,feature_key)"
                " VALUES (?,?)",
                (org["id"], "automation"),
            )
        self.db.execute(
            "INSERT INTO organization_usage(organization_id,metric,bucket_start,bucket_minutes,used_amount)"
            " VALUES (?,?,?,?,?)",
            (org["id"], "code_execution", "2026-01-01 00:00:00", 180, 12),
        )
        with self.assertRaises(sqlite3.IntegrityError):
            self.db.execute(
                "INSERT INTO organization_usage(organization_id,metric,bucket_start,bucket_minutes)"
                " VALUES (?,?,?,?)",
                (org["id"], "code_execution", "2026-01-01 00:00:00", 180),
            )
        with self.assertRaises(sqlite3.IntegrityError):
            self.db.execute(
                "INSERT INTO organization_usage(organization_id,metric,bucket_start,used_amount)"
                " VALUES (?,?,?,?)",
                (org["id"], "storage", "fixed", -1),
            )

    def order(self, org: dict, key: str, **extra) -> int:
        values = {
            "organization_id": org["id"],
            "request_key": key,
            "purchaser_user_id": self.owner_id,
            "plan_key": "pro",
            "amount_rial": 1000000,
            "amount_toman": 100000,
            "status": "pending",
        }
        values.update(extra)
        columns = ",".join(values)
        marks = ",".join("?" for _ in values)
        return int(
            self.db.execute(
                f"INSERT INTO organization_orders({columns}) VALUES ({marks})",
                tuple(values.values()),
            ).lastrowid
        )

    def payment(self, org: dict, order_id: int, **extra) -> int:
        values = {
            "organization_id": org["id"],
            "order_id": order_id,
            "authority": "A" + "0" * 35,
            "amount_rial": 1000000,
            "status": "pending",
        }
        values.update(extra)
        columns = ",".join(values)
        marks = ",".join("?" for _ in values)
        return int(
            self.db.execute(
                f"INSERT INTO organization_payments({columns}) VALUES ({marks})",
                tuple(values.values()),
            ).lastrowid
        )

    def test_order_and_payment_constraints(self):
        org = self.make_org("billing")
        other = self.make_org("billing-other")
        other_sub = self.subscription(other, "pro")
        with self.assertRaises(sqlite3.IntegrityError):
            self.order(org, "cross", subscription_id=other_sub)
        with self.assertRaises(sqlite3.IntegrityError):
            self.order(org, "bad-plan", plan_key="unknown-plan")
        with self.assertRaises(sqlite3.IntegrityError):
            self.order(org, "free-amount", amount_rial=0)
        order_id = self.order(org, "req-1")
        with self.assertRaises(sqlite3.IntegrityError):
            self.order(org, "req-1")
        with self.assertRaises(sqlite3.IntegrityError):
            self.payment(org, order_id, status="paid")
        payment_id = self.payment(org, order_id)
        with self.assertRaises(sqlite3.IntegrityError):
            self.payment(org, order_id)
        with self.assertRaises(sqlite3.IntegrityError):
            self.payment(other, order_id, authority="B" + "0" * 35)
        self.db.execute(
            "UPDATE organization_payments SET status='paid',paid_at=CURRENT_TIMESTAMP,ref_id='9001'"
            " WHERE id=?",
            (payment_id,),
        )
        with self.assertRaises(sqlite3.IntegrityError):
            self.payment(org, order_id, authority="C" + "0" * 35, ref_id="9001")
        sub_id = self.subscription(org, "pro")
        self.db.execute(
            "UPDATE organization_orders SET status='paid',paid_at=CURRENT_TIMESTAMP,subscription_id=?"
            " WHERE id=?",
            (sub_id, order_id),
        )
        with self.assertRaises(sqlite3.IntegrityError):
            self.order(org, "req-2", subscription_id=sub_id)

    def test_cross_organization_role_permission_and_audit_scope(self):
        first = self.make_org("scope-first")
        second = self.make_org("scope-second")
        self.db.execute(
            "INSERT INTO organization_role_permissions(organization_id,role_id,permission_key)"
            " VALUES (?,?,?)",
            (first["id"], first["role"], "organization.view"),
        )
        with self.assertRaises(sqlite3.IntegrityError):
            self.db.execute(
                "INSERT INTO organization_role_permissions(organization_id,role_id,permission_key)"
                " VALUES (?,?,?)",
                (first["id"], second["role"], "organization.view"),
            )
        with self.assertRaises(sqlite3.IntegrityError):
            self.db.execute(
                "INSERT INTO organization_role_permissions(organization_id,role_id,permission_key)"
                " VALUES (?,?,?)",
                (first["id"], first["role"], "unknown.permission"),
            )
        self.db.execute(
            "INSERT INTO organization_audit_logs"
            "(organization_id,actor_type,actor_id,event_type,target_entity_type,target_entity_id,metadata_json)"
            " VALUES (?,'user',?,'organization.created','organization',?,'{\"source\":\"test\"}')",
            (first["id"], self.owner_id, first["id"]),
        )
        with self.assertRaises(sqlite3.IntegrityError):
            self.db.execute(
                "INSERT INTO organization_audit_logs"
                "(organization_id,event_type,target_entity_type,metadata_json)"
                " VALUES (?,'x','y','not json')",
                (first["id"],),
            )

    def test_history_and_finance_are_not_cascade_deleted(self):
        org = self.make_org("history")
        subscription_id = self.subscription(org, "pro")
        order_id = self.order(org, "h-1", status="paid", paid_at="2026-01-02 00:00:00",
                              subscription_id=subscription_id)
        payment_id = self.payment(org, order_id)
        with self.assertRaises(sqlite3.IntegrityError):
            self.db.execute("DELETE FROM organizations WHERE id=?", (org["id"],))
        with self.assertRaises(sqlite3.IntegrityError):
            self.db.execute(
                "DELETE FROM organization_orders WHERE id=?", (order_id,)
            )
        with self.assertRaises(sqlite3.IntegrityError):
            self.db.execute(
                "DELETE FROM organization_subscriptions WHERE id=?", (subscription_id,)
            )
        self.assertIsNotNone(payment_id)
        with self.assertRaises(sqlite3.IntegrityError):
            self.db.execute("DELETE FROM users WHERE id=?", (self.owner_id,))

    def test_existing_b2c_schema_remains_intact(self):
        tables = create_table_names(SQLITE_SCHEMA)
        for table in ("users", "subscriptions", "payment_orders", "course_purchases",
                      "enrollments", "projects", "workspace_usage"):
            self.assertIn(table, tables)
        self.db.execute(
            "INSERT INTO payment_orders(user_id,plan,amount_rial,request_key,status)"
            " VALUES (?,'pro',1000000,'b2c-1','pending')",
            (self.owner_id,),
        )
        self.assertEqual(
            self.db.execute("SELECT COUNT(*) FROM payment_orders").fetchone()[0], 1
        )


if __name__ == "__main__":
    unittest.main()
