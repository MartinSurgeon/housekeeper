-- Upgrade for databases created before the problems list.
-- Run once in phpMyAdmin (SQL tab) on the `housekeeper` database, or:
--   mysql -u root housekeeper < database/upgrade-problems.sql
-- New installs don't need it: schema.sql already has these tables.
--
-- What it does:
--   * adds the problems list: a reported problem stays open, with the admin's
--     reply, until an admin marks it fixed (approving the cleaning doesn't close it)
--   * adds the tasks an admin sends back to be done again
--   * puts problems already reported on the checklists on the list, waiting for a reply
-- Nothing that exists is changed or removed. Running it twice is safe.

USE housekeeper;

CREATE TABLE IF NOT EXISTS problems (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  unit_id      VARCHAR(20)  NOT NULL,
  room_id      INT UNSIGNED NOT NULL,
  task_id      INT UNSIGNED NULL,
  checklist_id INT UNSIGNED NOT NULL,
  fault_type   VARCHAR(30)  NOT NULL,
  note         VARCHAR(300) NULL,
  status       ENUM('new','fixing','fixed') NOT NULL DEFAULT 'new',
  reported_by  INT UNSIGNED NOT NULL,
  reported_at  DATETIME NOT NULL,
  reply        VARCHAR(300) NULL,
  replied_by   INT UNSIGNED NULL,
  replied_at   DATETIME NULL,
  fixed_by     INT UNSIGNED NULL,
  fixed_at     DATETIME NULL,
  updated_at   DATETIME NOT NULL,
  KEY ix_problems_status (status, unit_id),
  KEY ix_problems_task (task_id, status),
  CONSTRAINT fk_problems_unit      FOREIGN KEY (unit_id)      REFERENCES units(id),
  CONSTRAINT fk_problems_room      FOREIGN KEY (room_id)      REFERENCES rooms(id),
  CONSTRAINT fk_problems_task      FOREIGN KEY (task_id)      REFERENCES tasks(id),
  CONSTRAINT fk_problems_checklist FOREIGN KEY (checklist_id) REFERENCES checklists(id) ON DELETE CASCADE,
  CONSTRAINT fk_problems_reporter  FOREIGN KEY (reported_by)  REFERENCES users(id),
  CONSTRAINT fk_problems_replier   FOREIGN KEY (replied_by)   REFERENCES users(id),
  CONSTRAINT fk_problems_fixer     FOREIGN KEY (fixed_by)     REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS returned_tasks (
  checklist_id INT UNSIGNED NOT NULL,
  task_id      INT UNSIGNED NOT NULL,
  PRIMARY KEY (checklist_id, task_id),
  CONSTRAINT fk_returned_checklist FOREIGN KEY (checklist_id) REFERENCES checklists(id) ON DELETE CASCADE,
  CONSTRAINT fk_returned_task      FOREIGN KEY (task_id)      REFERENCES tasks(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Problems reported before this upgrade: one per checklist line (the first report),
-- waiting for a reply. Only while the list is still empty.
SET @empty = (SELECT COUNT(*) = 0 FROM problems);

INSERT INTO problems (unit_id, room_id, task_id, checklist_id, fault_type, note, status, reported_by, reported_at, updated_at)
  SELECT c.unit_id, t.room_id, f.task_id, f.checklist_id, COALESCE(f.fault_type, 'Other'), f.note, 'new', f.user_id, f.marked_at, f.marked_at
  FROM (
    SELECT m.*, ROW_NUMBER() OVER (PARTITION BY m.task_id ORDER BY m.marked_at) AS n
    FROM marks m WHERE m.state = 'fault'
  ) f
  JOIN checklists c ON c.id = f.checklist_id
  JOIN tasks t ON t.id = f.task_id
  WHERE f.n = 1 AND @empty = 1;
