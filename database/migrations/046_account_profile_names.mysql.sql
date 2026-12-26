-- Account settings: first and last name become their own columns so the edit
-- modal can validate each one, and two visibility preferences give the
-- Account Preferences card real behaviour.
--
-- Existing rows are preserved. first_name/last_name start empty and are read
-- lazily from the existing display name (split on the first space) by
-- account_profile_names() until the member saves the modal once, at which
-- point the real columns are written. No backfill is required, and running
-- this file on a database that already has the columns is a tolerated no-op.
ALTER TABLE users ADD COLUMN first_name VARCHAR(50) NOT NULL DEFAULT '';
ALTER TABLE users ADD COLUMN last_name VARCHAR(50) NOT NULL DEFAULT '';
-- 1 = listed in the public learners directory; 0 = hidden from it.
ALTER TABLE users ADD COLUMN directory_visible TINYINT(1) NOT NULL DEFAULT 1;
-- 1 = the public skill profile (/member/{id}) is readable; 0 = owner only.
ALTER TABLE users ADD COLUMN profile_visible TINYINT(1) NOT NULL DEFAULT 1;
