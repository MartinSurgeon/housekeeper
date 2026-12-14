-- Upgrade for databases created before phone sign-in.
-- Run once in phpMyAdmin (SQL tab) on the `housekeeper` database, or:
--   mysql -u root housekeeper < database/upgrade-phone-login.sql
-- New installs don't need it: schema.sql already has these changes.
--
-- What it does:
--   * adds a phone number to every person (people sign in with it)
--   * renames the "supervisor" role to "admin"
--   * lets two people share a name (the phone number tells them apart)
-- After the upgrade, the first admin to open the app adds their phone
-- number once. They then add phone numbers for everyone else on the
-- Staff page.

USE housekeeper;

ALTER TABLE users
  ADD COLUMN phone VARCHAR(20) NULL AFTER name,
  ADD UNIQUE KEY uq_users_phone (phone),
  DROP INDEX uq_users_name,
  MODIFY role ENUM('housekeeper','supervisor','admin') NOT NULL DEFAULT 'housekeeper';

UPDATE users SET role = 'admin' WHERE role = 'supervisor';

ALTER TABLE users
  MODIFY role ENUM('housekeeper','admin') NOT NULL DEFAULT 'housekeeper';
