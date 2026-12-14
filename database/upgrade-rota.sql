-- Upgrade for databases created before the usual rota.
-- Run once in phpMyAdmin (SQL tab) on the `housekeeper` database, or:
--   mysql -u root housekeeper < database/upgrade-rota.sql
-- Run upgrade-assignments.sql first if you haven't.
-- New installs don't need it: schema.sql already has these tables.
--
-- What it does:
--   * adds the usual rota (repeats every week, continues by itself)
--   * adds one-day changes (for example when someone is off)
--   * turns the most recent day you assigned into the usual rota, so it simply continues
--   * keeps any earlier assigned days as they were
-- Nothing that exists is changed or removed.

USE housekeeper;

CREATE TABLE IF NOT EXISTS rotas (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  starts_on  DATE NOT NULL,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_rotas_start (starts_on),
  CONSTRAINT fk_rotas_by FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rota_rooms (
  rota_id INT UNSIGNED NOT NULL,
  weekday TINYINT UNSIGNED NOT NULL,
  room_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (rota_id, weekday, room_id),
  CONSTRAINT fk_rota_rooms_rota FOREIGN KEY (rota_id) REFERENCES rotas(id) ON DELETE CASCADE,
  CONSTRAINT fk_rota_rooms_room FOREIGN KEY (room_id) REFERENCES rooms(id),
  CONSTRAINT fk_rota_rooms_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS assignment_days (
  work_date  DATE PRIMARY KEY,
  changed_by INT UNSIGNED NOT NULL,
  changed_at DATETIME NOT NULL,
  CONSTRAINT fk_assign_days_by FOREIGN KEY (changed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Only when there is no rota yet: the most recent assigned day becomes the usual rota,
-- the same for every day of the week, starting that day.
SET @seed = IF((SELECT COUNT(*) FROM rotas) = 0, (SELECT MAX(work_date) FROM assignments), NULL);

INSERT INTO rotas (starts_on, created_by, created_at)
  SELECT @seed, MIN(assigned_by), NOW() FROM assignments WHERE work_date = @seed HAVING COUNT(*) > 0;

SET @rota = (SELECT id FROM rotas WHERE starts_on = @seed);

INSERT IGNORE INTO rota_rooms (rota_id, weekday, room_id, user_id)
  SELECT @rota, w.n, a.room_id, a.user_id
  FROM assignments a
  CROSS JOIN (SELECT 1 AS n UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7) w
  WHERE @rota IS NOT NULL AND a.work_date = @seed;

-- Earlier assigned days keep their own lists.
INSERT IGNORE INTO assignment_days (work_date, changed_by, changed_at)
  SELECT work_date, MIN(assigned_by), MAX(assigned_at) FROM assignments
  WHERE @seed IS NOT NULL AND work_date < @seed
  GROUP BY work_date;
