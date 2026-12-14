-- Upgrade for databases created before the Assign page.
-- Run once in phpMyAdmin (SQL tab) on the `housekeeper` database, or:
--   mysql -u root housekeeper < database/upgrade-assignments.sql
-- New installs don't need it: schema.sql already has this table.
-- It only adds a table. Nothing that exists is changed.

USE housekeeper;

-- Who cleans which room on which day.
CREATE TABLE IF NOT EXISTS assignments (
  work_date   DATE NOT NULL,
  room_id     INT UNSIGNED NOT NULL,
  user_id     INT UNSIGNED NOT NULL,
  assigned_by INT UNSIGNED NOT NULL,
  assigned_at DATETIME NOT NULL,
  PRIMARY KEY (work_date, room_id),
  KEY ix_assign_user (user_id, work_date),
  CONSTRAINT fk_assign_room FOREIGN KEY (room_id)     REFERENCES rooms(id),
  CONSTRAINT fk_assign_user FOREIGN KEY (user_id)     REFERENCES users(id),
  CONSTRAINT fk_assign_by   FOREIGN KEY (assigned_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
