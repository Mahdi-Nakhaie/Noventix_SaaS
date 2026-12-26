-- Retires the «سازنده آینده» / future-builder badge: it leaves the badge
-- catalog entirely. The row stays only if a learner already has history; it is
-- no longer listed, offered or awarded.
UPDATE badge_definitions SET catalog_active=0, active=0, rule_approved=0, updated_at=CURRENT_TIMESTAMP WHERE badge_key='future-builder';
