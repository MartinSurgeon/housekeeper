-- Housekeeping checklist for AQ 3 Centre
-- Import this file in phpMyAdmin (Import tab) or run:
--   mysql -u root < database/schema.sql
-- It creates the `housekeeper` database, its tables and the checklist
-- from the paper form. It does not create any staff accounts: the first
-- person to open the app creates the first admin account.

CREATE DATABASE IF NOT EXISTS housekeeper
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE housekeeper;

-- People who use the app. They sign in with the phone number an admin
-- saved for them, plus a PIN. PINs are stored as password hashes.
CREATE TABLE IF NOT EXISTS users (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name            VARCHAR(60)  NOT NULL,
  phone           VARCHAR(20)  NULL,
  role            ENUM('housekeeper','admin') NOT NULL DEFAULT 'housekeeper',
  pin_hash        VARCHAR(255) NOT NULL,
  is_active       TINYINT(1)   NOT NULL DEFAULT 1,
  failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  locked_until    DATETIME NULL,
  created_at      DATETIME NOT NULL,
  UNIQUE KEY uq_users_phone (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Apartments (one paper sheet each).
CREATE TABLE IF NOT EXISTS units (
  id         VARCHAR(20) PRIMARY KEY,
  name       VARCHAR(60) NOT NULL,
  sort_order TINYINT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Rooms of each apartment. code is one of washroom, living, bedroom, kitchen
-- (it picks the room's icon).
CREATE TABLE IF NOT EXISTS rooms (
  id         INT UNSIGNED PRIMARY KEY,
  unit_id    VARCHAR(20) NOT NULL,
  code       VARCHAR(20) NOT NULL,
  name       VARCHAR(60) NOT NULL,
  sort_order TINYINT UNSIGNED NOT NULL,
  UNIQUE KEY uq_rooms_unit_code (unit_id, code),
  CONSTRAINT fk_rooms_unit FOREIGN KEY (unit_id) REFERENCES units(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Checklist lines. is_check = 1 for "check it works" lines, which let
-- staff report a problem. group_name splits long rooms into small groups.
CREATE TABLE IF NOT EXISTS tasks (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  room_id    INT UNSIGNED NOT NULL,
  group_name VARCHAR(60)  NULL,
  label      VARCHAR(160) NOT NULL,
  is_check   TINYINT(1)   NOT NULL DEFAULT 0,
  sort_order TINYINT UNSIGNED NOT NULL,
  KEY ix_tasks_room (room_id),
  CONSTRAINT fk_tasks_room FOREIGN KEY (room_id) REFERENCES rooms(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One checklist per apartment per day (one column of the paper form).
CREATE TABLE IF NOT EXISTS checklists (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  unit_id      VARCHAR(20) NOT NULL,
  work_date    DATE NOT NULL,
  status       ENUM('open','completed','approved') NOT NULL DEFAULT 'open',
  executed_by  INT UNSIGNED NULL,
  completed_at DATETIME NULL,
  checked_by   INT UNSIGNED NULL,
  checked_at   DATETIME NULL,
  return_note  VARCHAR(500) NULL,
  returned_by  INT UNSIGNED NULL,
  returned_at  DATETIME NULL,
  created_at   DATETIME NOT NULL,
  updated_at   DATETIME NOT NULL,
  UNIQUE KEY uq_checklists_unit_date (unit_id, work_date),
  KEY ix_checklists_date (work_date),
  CONSTRAINT fk_checklists_unit     FOREIGN KEY (unit_id)     REFERENCES units(id),
  CONSTRAINT fk_checklists_executed FOREIGN KEY (executed_by) REFERENCES users(id),
  CONSTRAINT fk_checklists_checked  FOREIGN KEY (checked_by)  REFERENCES users(id),
  CONSTRAINT fk_checklists_returned FOREIGN KEY (returned_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A ticked line. state = done, or fault when a problem was reported.
CREATE TABLE IF NOT EXISTS marks (
  checklist_id INT UNSIGNED NOT NULL,
  task_id      INT UNSIGNED NOT NULL,
  state        ENUM('done','fault') NOT NULL,
  fault_type   VARCHAR(30)  NULL,
  note         VARCHAR(300) NULL,
  user_id      INT UNSIGNED NOT NULL,
  marked_at    DATETIME NOT NULL,
  PRIMARY KEY (checklist_id, task_id),
  CONSTRAINT fk_marks_checklist FOREIGN KEY (checklist_id) REFERENCES checklists(id) ON DELETE CASCADE,
  CONSTRAINT fk_marks_task      FOREIGN KEY (task_id)      REFERENCES tasks(id),
  CONSTRAINT fk_marks_user      FOREIGN KEY (user_id)      REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The problems list. A reported problem stays open, with the admin's reply,
-- until an admin marks it fixed; approving the cleaning doesn't close it.
-- task_id is NULL for "something else wrong in the room", which needs a note.
-- status: new (no reply yet), fixing (replied), fixed.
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

-- The tasks an admin sent back to be done again, for the last send-back of a
-- checklist. Kept after it is sent again, so the admin sees what was redone.
CREATE TABLE IF NOT EXISTS returned_tasks (
  checklist_id INT UNSIGNED NOT NULL,
  task_id      INT UNSIGNED NOT NULL,
  PRIMARY KEY (checklist_id, task_id),
  CONSTRAINT fk_returned_checklist FOREIGN KEY (checklist_id) REFERENCES checklists(id) ON DELETE CASCADE,
  CONSTRAINT fk_returned_task      FOREIGN KEY (task_id)      REFERENCES tasks(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who did what and when, for accountability.
CREATE TABLE IF NOT EXISTS activity_log (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  checklist_id INT UNSIGNED NOT NULL,
  user_id      INT UNSIGNED NOT NULL,
  action       VARCHAR(30)  NOT NULL,
  task_id      INT UNSIGNED NULL,
  detail       VARCHAR(500) NULL,
  created_at   DATETIME NOT NULL,
  KEY ix_log_checklist (checklist_id),
  CONSTRAINT fk_log_checklist FOREIGN KEY (checklist_id) REFERENCES checklists(id) ON DELETE CASCADE,
  CONSTRAINT fk_log_user      FOREIGN KEY (user_id)      REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The usual rota: who cleans which room on each weekday (1 = Monday, 7 = Sunday).
-- It repeats every week and continues by itself. A new rota can start on a later
-- date; the one with the latest starts_on that has begun is in effect.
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

-- One-day changes, for example when someone is off. A date listed in
-- assignment_days uses its own rows in assignments instead of the usual rota.
CREATE TABLE IF NOT EXISTS assignment_days (
  work_date  DATE PRIMARY KEY,
  changed_by INT UNSIGNED NOT NULL,
  changed_at DATETIME NOT NULL,
  CONSTRAINT fk_assign_days_by FOREIGN KEY (changed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

-- ---------------------------------------------------------------
-- Checklist content (from "AQ 3 Centre - Cleaning checklist")
-- ---------------------------------------------------------------
INSERT IGNORE INTO units (id, name, sort_order) VALUES
  ('deluxe-a', 'Deluxe A', 1),
  ('deluxe-b', 'Deluxe B', 2),
  ('standard', 'Standard', 3),
  ('executive', 'Executive', 4);

INSERT IGNORE INTO rooms (id, unit_id, code, name, sort_order) VALUES
  (11, 'deluxe-a', 'washroom', 'Washroom', 1),
  (12, 'deluxe-a', 'living', 'Living room', 2),
  (13, 'deluxe-a', 'bedroom', 'Bedroom', 3),
  (14, 'deluxe-a', 'kitchen', 'Kitchen', 4),
  (21, 'deluxe-b', 'washroom', 'Washroom', 1),
  (22, 'deluxe-b', 'living', 'Living room', 2),
  (23, 'deluxe-b', 'bedroom', 'Bedroom', 3),
  (24, 'deluxe-b', 'kitchen', 'Kitchen', 4),
  (31, 'standard', 'washroom', 'Washroom', 1),
  (32, 'standard', 'living', 'Living room', 2),
  (33, 'standard', 'bedroom', 'Bedroom', 3),
  (34, 'standard', 'kitchen', 'Kitchen', 4),
  (41, 'executive', 'washroom', 'Washrooms', 1),
  (42, 'executive', 'living', 'Living room', 2),
  (43, 'executive', 'bedroom', 'Bedrooms', 3),
  (44, 'executive', 'kitchen', 'Kitchen', 4);

-- Only add tasks when the table is empty, so re-importing never duplicates them.
INSERT INTO tasks (room_id, group_name, label, is_check, sort_order)
SELECT * FROM (
  SELECT 11 AS room_id, 'Walls and floor' AS group_name, 'Check walls for cobwebs and scratches' AS label, 1 AS is_check, 1 AS sort_order
  UNION ALL
  SELECT 11 AS room_id, 'Walls and floor' AS group_name, 'Scrub, mop and dry the floor' AS label, 0 AS is_check, 2 AS sort_order
  UNION ALL
  SELECT 11 AS room_id, 'Walls and floor' AS group_name, 'Wipe walls clean of grout marks and stains' AS label, 0 AS is_check, 3 AS sort_order
  UNION ALL
  SELECT 11 AS room_id, 'Bath and shower' AS group_name, 'Clean the bathtub and remove grout marks' AS label, 0 AS is_check, 4 AS sort_order
  UNION ALL
  SELECT 11 AS room_id, 'Bath and shower' AS group_name, 'Clean the towel hanger' AS label, 0 AS is_check, 5 AS sort_order
  UNION ALL
  SELECT 11 AS room_id, 'Bath and shower' AS group_name, 'Check the shower taps work' AS label, 1 AS is_check, 6 AS sort_order
  UNION ALL
  SELECT 11 AS room_id, 'Bath and shower' AS group_name, 'Check the shower heater works' AS label, 1 AS is_check, 7 AS sort_order
  UNION ALL
  SELECT 11 AS room_id, 'Toilet' AS group_name, 'Disinfect and freshen the toilet' AS label, 0 AS is_check, 8 AS sort_order
  UNION ALL
  SELECT 11 AS room_id, 'Toilet' AS group_name, 'Wipe seat, cover, rim, inside and underside' AS label, 0 AS is_check, 9 AS sort_order
  UNION ALL
  SELECT 11 AS room_id, 'Toilet' AS group_name, 'Check the flush works' AS label, 1 AS is_check, 10 AS sort_order
  UNION ALL
  SELECT 11 AS room_id, 'Toilet' AS group_name, 'Empty the tissue bin and refill tissue rolls' AS label, 0 AS is_check, 11 AS sort_order
  UNION ALL
  SELECT 11 AS room_id, 'Sink and mirror' AS group_name, 'Clean the sink and check the tap works' AS label, 1 AS is_check, 12 AS sort_order
  UNION ALL
  SELECT 11 AS room_id, 'Sink and mirror' AS group_name, 'Clean and polish the mirror' AS label, 0 AS is_check, 13 AS sort_order
  UNION ALL
  SELECT 11 AS room_id, 'Sink and mirror' AS group_name, 'Disinfect handles, taps and other high-touch spots' AS label, 0 AS is_check, 14 AS sort_order
  UNION ALL
  SELECT 11 AS room_id, 'Guest supplies' AS group_name, 'Put out a clean towel' AS label, 0 AS is_check, 15 AS sort_order
  UNION ALL
  SELECT 11 AS room_id, 'Guest supplies' AS group_name, 'Put out bathing soap, neatly placed' AS label, 0 AS is_check, 16 AS sort_order
  UNION ALL
  SELECT 12 AS room_id, 'Air and walls' AS group_name, 'Open the windows to air the room' AS label, 0 AS is_check, 1 AS sort_order
  UNION ALL
  SELECT 12 AS room_id, 'Air and walls' AS group_name, 'Check walls for cobwebs and scratches' AS label, 1 AS is_check, 2 AS sort_order
  UNION ALL
  SELECT 12 AS room_id, 'Furniture' AS group_name, 'Clean and straighten the sofa and kapa tables' AS label, 0 AS is_check, 3 AS sort_order
  UNION ALL
  SELECT 12 AS room_id, 'Furniture' AS group_name, 'Straighten throw pillows and chair bags' AS label, 0 AS is_check, 4 AS sort_order
  UNION ALL
  SELECT 12 AS room_id, 'TV and door' AS group_name, 'Clean the TV and decoder' AS label, 0 AS is_check, 5 AS sort_order
  UNION ALL
  SELECT 12 AS room_id, 'TV and door' AS group_name, 'Sanitize the TV and air-con remotes' AS label, 0 AS is_check, 6 AS sort_order
  UNION ALL
  SELECT 12 AS room_id, 'TV and door' AS group_name, 'Clean the door and disinfect the handles' AS label, 0 AS is_check, 7 AS sort_order
  UNION ALL
  SELECT 12 AS room_id, 'Floor and fabrics' AS group_name, 'Sweep and mop the floor with a fresh mop' AS label, 0 AS is_check, 8 AS sort_order
  UNION ALL
  SELECT 12 AS room_id, 'Floor and fabrics' AS group_name, 'Clean the carpet and flowers so the room smells fresh' AS label, 0 AS is_check, 9 AS sort_order
  UNION ALL
  SELECT 12 AS room_id, 'Floor and fabrics' AS group_name, 'Check curtains for stains and tears' AS label, 1 AS is_check, 10 AS sort_order
  UNION ALL
  SELECT 13 AS room_id, NULL AS group_name, 'Replace used bedsheets and pillowcases' AS label, 0 AS is_check, 1 AS sort_order
  UNION ALL
  SELECT 13 AS room_id, NULL AS group_name, 'Clean the bedroom so it smells fresh' AS label, 0 AS is_check, 2 AS sort_order
  UNION ALL
  SELECT 13 AS room_id, NULL AS group_name, 'Check the ironing board and iron work' AS label, 1 AS is_check, 3 AS sort_order
  UNION ALL
  SELECT 14 AS room_id, NULL AS group_name, 'Clean the countertop, sink, stove and cabinets' AS label, 0 AS is_check, 1 AS sort_order
  UNION ALL
  SELECT 14 AS room_id, NULL AS group_name, 'Clean the trash bin' AS label, 0 AS is_check, 2 AS sort_order
  UNION ALL
  SELECT 14 AS room_id, NULL AS group_name, 'Replace the used kitchen napkin' AS label, 0 AS is_check, 3 AS sort_order
  UNION ALL
  SELECT 14 AS room_id, NULL AS group_name, 'Clean the fridge, kettle, microwave and oven' AS label, 0 AS is_check, 4 AS sort_order
  UNION ALL
  SELECT 14 AS room_id, NULL AS group_name, 'Check the sink tap and appliances work' AS label, 1 AS is_check, 5 AS sort_order
  UNION ALL
  SELECT 21 AS room_id, 'Walls and floor' AS group_name, 'Check walls for cobwebs and scratches' AS label, 1 AS is_check, 1 AS sort_order
  UNION ALL
  SELECT 21 AS room_id, 'Walls and floor' AS group_name, 'Scrub, mop and dry the floor' AS label, 0 AS is_check, 2 AS sort_order
  UNION ALL
  SELECT 21 AS room_id, 'Walls and floor' AS group_name, 'Wipe walls clean of grout marks and stains' AS label, 0 AS is_check, 3 AS sort_order
  UNION ALL
  SELECT 21 AS room_id, 'Bath and shower' AS group_name, 'Clean the bathtub and remove grout marks' AS label, 0 AS is_check, 4 AS sort_order
  UNION ALL
  SELECT 21 AS room_id, 'Bath and shower' AS group_name, 'Clean the towel hanger' AS label, 0 AS is_check, 5 AS sort_order
  UNION ALL
  SELECT 21 AS room_id, 'Bath and shower' AS group_name, 'Check the shower taps work' AS label, 1 AS is_check, 6 AS sort_order
  UNION ALL
  SELECT 21 AS room_id, 'Bath and shower' AS group_name, 'Check the shower heater works' AS label, 1 AS is_check, 7 AS sort_order
  UNION ALL
  SELECT 21 AS room_id, 'Toilet' AS group_name, 'Disinfect and freshen the toilet' AS label, 0 AS is_check, 8 AS sort_order
  UNION ALL
  SELECT 21 AS room_id, 'Toilet' AS group_name, 'Wipe seat, cover, rim, inside and underside' AS label, 0 AS is_check, 9 AS sort_order
  UNION ALL
  SELECT 21 AS room_id, 'Toilet' AS group_name, 'Check the flush works' AS label, 1 AS is_check, 10 AS sort_order
  UNION ALL
  SELECT 21 AS room_id, 'Toilet' AS group_name, 'Empty the tissue bin and refill tissue rolls' AS label, 0 AS is_check, 11 AS sort_order
  UNION ALL
  SELECT 21 AS room_id, 'Sink and mirror' AS group_name, 'Clean the sink and check the tap works' AS label, 1 AS is_check, 12 AS sort_order
  UNION ALL
  SELECT 21 AS room_id, 'Sink and mirror' AS group_name, 'Clean and polish the mirror' AS label, 0 AS is_check, 13 AS sort_order
  UNION ALL
  SELECT 21 AS room_id, 'Sink and mirror' AS group_name, 'Disinfect handles, taps and other high-touch spots' AS label, 0 AS is_check, 14 AS sort_order
  UNION ALL
  SELECT 21 AS room_id, 'Guest supplies' AS group_name, 'Put out a clean towel' AS label, 0 AS is_check, 15 AS sort_order
  UNION ALL
  SELECT 21 AS room_id, 'Guest supplies' AS group_name, 'Put out bathing soap, neatly placed' AS label, 0 AS is_check, 16 AS sort_order
  UNION ALL
  SELECT 22 AS room_id, 'Air and walls' AS group_name, 'Open the windows to air the room' AS label, 0 AS is_check, 1 AS sort_order
  UNION ALL
  SELECT 22 AS room_id, 'Air and walls' AS group_name, 'Check walls for cobwebs and scratches' AS label, 1 AS is_check, 2 AS sort_order
  UNION ALL
  SELECT 22 AS room_id, 'Furniture' AS group_name, 'Clean and straighten the sofa and kapa tables' AS label, 0 AS is_check, 3 AS sort_order
  UNION ALL
  SELECT 22 AS room_id, 'Furniture' AS group_name, 'Straighten throw pillows and chair bags' AS label, 0 AS is_check, 4 AS sort_order
  UNION ALL
  SELECT 22 AS room_id, 'TV and door' AS group_name, 'Clean the TV and decoder' AS label, 0 AS is_check, 5 AS sort_order
  UNION ALL
  SELECT 22 AS room_id, 'TV and door' AS group_name, 'Sanitize the TV and air-con remotes' AS label, 0 AS is_check, 6 AS sort_order
  UNION ALL
  SELECT 22 AS room_id, 'TV and door' AS group_name, 'Clean the door and disinfect the handles' AS label, 0 AS is_check, 7 AS sort_order
  UNION ALL
  SELECT 22 AS room_id, 'Floor and fabrics' AS group_name, 'Sweep and mop the floor with a fresh mop' AS label, 0 AS is_check, 8 AS sort_order
  UNION ALL
  SELECT 22 AS room_id, 'Floor and fabrics' AS group_name, 'Clean the carpet and flowers so the room smells fresh' AS label, 0 AS is_check, 9 AS sort_order
  UNION ALL
  SELECT 22 AS room_id, 'Floor and fabrics' AS group_name, 'Check curtains for stains and tears' AS label, 1 AS is_check, 10 AS sort_order
  UNION ALL
  SELECT 23 AS room_id, NULL AS group_name, 'Replace used bedsheets and pillowcases' AS label, 0 AS is_check, 1 AS sort_order
  UNION ALL
  SELECT 23 AS room_id, NULL AS group_name, 'Clean the bedroom so it smells fresh' AS label, 0 AS is_check, 2 AS sort_order
  UNION ALL
  SELECT 23 AS room_id, NULL AS group_name, 'Check the ironing board and iron work' AS label, 1 AS is_check, 3 AS sort_order
  UNION ALL
  SELECT 24 AS room_id, NULL AS group_name, 'Clean the countertop, sink, stove and cabinets' AS label, 0 AS is_check, 1 AS sort_order
  UNION ALL
  SELECT 24 AS room_id, NULL AS group_name, 'Clean the trash bin' AS label, 0 AS is_check, 2 AS sort_order
  UNION ALL
  SELECT 24 AS room_id, NULL AS group_name, 'Replace the used kitchen napkin' AS label, 0 AS is_check, 3 AS sort_order
  UNION ALL
  SELECT 24 AS room_id, NULL AS group_name, 'Clean the fridge, kettle, microwave and oven' AS label, 0 AS is_check, 4 AS sort_order
  UNION ALL
  SELECT 24 AS room_id, NULL AS group_name, 'Check the sink tap and appliances work' AS label, 1 AS is_check, 5 AS sort_order
  UNION ALL
  SELECT 31 AS room_id, 'Walls and floor' AS group_name, 'Check walls for cobwebs and scratches' AS label, 1 AS is_check, 1 AS sort_order
  UNION ALL
  SELECT 31 AS room_id, 'Walls and floor' AS group_name, 'Scrub, mop and dry the floor' AS label, 0 AS is_check, 2 AS sort_order
  UNION ALL
  SELECT 31 AS room_id, 'Walls and floor' AS group_name, 'Wipe walls clean of grout marks and stains' AS label, 0 AS is_check, 3 AS sort_order
  UNION ALL
  SELECT 31 AS room_id, 'Bath and shower' AS group_name, 'Clean the bathtub and remove grout marks' AS label, 0 AS is_check, 4 AS sort_order
  UNION ALL
  SELECT 31 AS room_id, 'Bath and shower' AS group_name, 'Clean the towel hanger' AS label, 0 AS is_check, 5 AS sort_order
  UNION ALL
  SELECT 31 AS room_id, 'Bath and shower' AS group_name, 'Check the shower taps work' AS label, 1 AS is_check, 6 AS sort_order
  UNION ALL
  SELECT 31 AS room_id, 'Bath and shower' AS group_name, 'Check the shower heater works' AS label, 1 AS is_check, 7 AS sort_order
  UNION ALL
  SELECT 31 AS room_id, 'Toilet' AS group_name, 'Disinfect and freshen the toilet' AS label, 0 AS is_check, 8 AS sort_order
  UNION ALL
  SELECT 31 AS room_id, 'Toilet' AS group_name, 'Wipe seat, cover, rim, inside and underside' AS label, 0 AS is_check, 9 AS sort_order
  UNION ALL
  SELECT 31 AS room_id, 'Toilet' AS group_name, 'Check the flush works' AS label, 1 AS is_check, 10 AS sort_order
  UNION ALL
  SELECT 31 AS room_id, 'Toilet' AS group_name, 'Empty the tissue bin and refill tissue rolls' AS label, 0 AS is_check, 11 AS sort_order
  UNION ALL
  SELECT 31 AS room_id, 'Sink and mirror' AS group_name, 'Clean the sink and check the tap works' AS label, 1 AS is_check, 12 AS sort_order
  UNION ALL
  SELECT 31 AS room_id, 'Sink and mirror' AS group_name, 'Clean and polish the mirror' AS label, 0 AS is_check, 13 AS sort_order
  UNION ALL
  SELECT 31 AS room_id, 'Sink and mirror' AS group_name, 'Disinfect handles, taps and other high-touch spots' AS label, 0 AS is_check, 14 AS sort_order
  UNION ALL
  SELECT 31 AS room_id, 'Guest supplies' AS group_name, 'Put out a clean towel' AS label, 0 AS is_check, 15 AS sort_order
  UNION ALL
  SELECT 31 AS room_id, 'Guest supplies' AS group_name, 'Put out bathing soap, neatly placed' AS label, 0 AS is_check, 16 AS sort_order
  UNION ALL
  SELECT 32 AS room_id, 'Air and walls' AS group_name, 'Open the windows to air the room' AS label, 0 AS is_check, 1 AS sort_order
  UNION ALL
  SELECT 32 AS room_id, 'Air and walls' AS group_name, 'Check walls for cobwebs and scratches' AS label, 1 AS is_check, 2 AS sort_order
  UNION ALL
  SELECT 32 AS room_id, 'Furniture' AS group_name, 'Clean and straighten the sofa and kapa tables' AS label, 0 AS is_check, 3 AS sort_order
  UNION ALL
  SELECT 32 AS room_id, 'Furniture' AS group_name, 'Straighten throw pillows and chair bags' AS label, 0 AS is_check, 4 AS sort_order
  UNION ALL
  SELECT 32 AS room_id, 'TV and door' AS group_name, 'Clean the TV and decoder' AS label, 0 AS is_check, 5 AS sort_order
  UNION ALL
  SELECT 32 AS room_id, 'TV and door' AS group_name, 'Sanitize the TV and air-con remotes' AS label, 0 AS is_check, 6 AS sort_order
  UNION ALL
  SELECT 32 AS room_id, 'TV and door' AS group_name, 'Clean the door and disinfect the handles' AS label, 0 AS is_check, 7 AS sort_order
  UNION ALL
  SELECT 32 AS room_id, 'Floor and fabrics' AS group_name, 'Sweep and mop the floor with a fresh mop' AS label, 0 AS is_check, 8 AS sort_order
  UNION ALL
  SELECT 32 AS room_id, 'Floor and fabrics' AS group_name, 'Clean the carpet and flowers so the room smells fresh' AS label, 0 AS is_check, 9 AS sort_order
  UNION ALL
  SELECT 32 AS room_id, 'Floor and fabrics' AS group_name, 'Check curtains for stains and tears' AS label, 1 AS is_check, 10 AS sort_order
  UNION ALL
  SELECT 33 AS room_id, NULL AS group_name, 'Replace used bedsheets and pillowcases' AS label, 0 AS is_check, 1 AS sort_order
  UNION ALL
  SELECT 33 AS room_id, NULL AS group_name, 'Clean the bedroom so it smells fresh' AS label, 0 AS is_check, 2 AS sort_order
  UNION ALL
  SELECT 33 AS room_id, NULL AS group_name, 'Check the ironing board and iron work' AS label, 1 AS is_check, 3 AS sort_order
  UNION ALL
  SELECT 34 AS room_id, NULL AS group_name, 'Clean the countertop, sink, stove and cabinets' AS label, 0 AS is_check, 1 AS sort_order
  UNION ALL
  SELECT 34 AS room_id, NULL AS group_name, 'Clean the trash bin' AS label, 0 AS is_check, 2 AS sort_order
  UNION ALL
  SELECT 34 AS room_id, NULL AS group_name, 'Replace the used kitchen napkin' AS label, 0 AS is_check, 3 AS sort_order
  UNION ALL
  SELECT 34 AS room_id, NULL AS group_name, 'Clean the fridge, kettle and air fryer' AS label, 0 AS is_check, 4 AS sort_order
  UNION ALL
  SELECT 34 AS room_id, NULL AS group_name, 'Check the sink tap and appliances work' AS label, 1 AS is_check, 5 AS sort_order
  UNION ALL
  SELECT 41 AS room_id, 'Walls and floor' AS group_name, 'Check walls for cobwebs and scratches' AS label, 1 AS is_check, 1 AS sort_order
  UNION ALL
  SELECT 41 AS room_id, 'Walls and floor' AS group_name, 'Scrub, mop and dry the floor' AS label, 0 AS is_check, 2 AS sort_order
  UNION ALL
  SELECT 41 AS room_id, 'Walls and floor' AS group_name, 'Wipe walls clean of grout marks and stains' AS label, 0 AS is_check, 3 AS sort_order
  UNION ALL
  SELECT 41 AS room_id, 'Bath and shower' AS group_name, 'Clean the bathtub and remove grout marks' AS label, 0 AS is_check, 4 AS sort_order
  UNION ALL
  SELECT 41 AS room_id, 'Bath and shower' AS group_name, 'Clean the towel hanger' AS label, 0 AS is_check, 5 AS sort_order
  UNION ALL
  SELECT 41 AS room_id, 'Bath and shower' AS group_name, 'Check the shower taps work' AS label, 1 AS is_check, 6 AS sort_order
  UNION ALL
  SELECT 41 AS room_id, 'Bath and shower' AS group_name, 'Check the shower heater works' AS label, 1 AS is_check, 7 AS sort_order
  UNION ALL
  SELECT 41 AS room_id, 'Toilet' AS group_name, 'Disinfect and freshen the toilet' AS label, 0 AS is_check, 8 AS sort_order
  UNION ALL
  SELECT 41 AS room_id, 'Toilet' AS group_name, 'Wipe seat, cover, rim, inside and underside' AS label, 0 AS is_check, 9 AS sort_order
  UNION ALL
  SELECT 41 AS room_id, 'Toilet' AS group_name, 'Check the flush works' AS label, 1 AS is_check, 10 AS sort_order
  UNION ALL
  SELECT 41 AS room_id, 'Toilet' AS group_name, 'Empty the tissue bin and refill tissue rolls' AS label, 0 AS is_check, 11 AS sort_order
  UNION ALL
  SELECT 41 AS room_id, 'Sink and mirror' AS group_name, 'Clean the sink and check the tap works' AS label, 1 AS is_check, 12 AS sort_order
  UNION ALL
  SELECT 41 AS room_id, 'Sink and mirror' AS group_name, 'Clean and polish the mirror' AS label, 0 AS is_check, 13 AS sort_order
  UNION ALL
  SELECT 41 AS room_id, 'Sink and mirror' AS group_name, 'Disinfect handles, taps and other high-touch spots' AS label, 0 AS is_check, 14 AS sort_order
  UNION ALL
  SELECT 41 AS room_id, 'Guest supplies' AS group_name, 'Put out a clean towel' AS label, 0 AS is_check, 15 AS sort_order
  UNION ALL
  SELECT 41 AS room_id, 'Guest supplies' AS group_name, 'Put out bathing soap, neatly placed' AS label, 0 AS is_check, 16 AS sort_order
  UNION ALL
  SELECT 42 AS room_id, 'Air and walls' AS group_name, 'Open the windows to air the room' AS label, 0 AS is_check, 1 AS sort_order
  UNION ALL
  SELECT 42 AS room_id, 'Air and walls' AS group_name, 'Check walls for cobwebs and scratches' AS label, 1 AS is_check, 2 AS sort_order
  UNION ALL
  SELECT 42 AS room_id, 'Furniture' AS group_name, 'Clean and straighten the sofa and kapa tables' AS label, 0 AS is_check, 3 AS sort_order
  UNION ALL
  SELECT 42 AS room_id, 'Furniture' AS group_name, 'Straighten throw pillows and chair bags' AS label, 0 AS is_check, 4 AS sort_order
  UNION ALL
  SELECT 42 AS room_id, 'TV and door' AS group_name, 'Clean the TV and decoder' AS label, 0 AS is_check, 5 AS sort_order
  UNION ALL
  SELECT 42 AS room_id, 'TV and door' AS group_name, 'Sanitize the TV and air-con remotes' AS label, 0 AS is_check, 6 AS sort_order
  UNION ALL
  SELECT 42 AS room_id, 'TV and door' AS group_name, 'Clean the door and disinfect the handles' AS label, 0 AS is_check, 7 AS sort_order
  UNION ALL
  SELECT 42 AS room_id, 'Floor and fabrics' AS group_name, 'Sweep and mop the floor with a fresh mop' AS label, 0 AS is_check, 8 AS sort_order
  UNION ALL
  SELECT 42 AS room_id, 'Floor and fabrics' AS group_name, 'Clean the carpet and flowers so the room smells fresh' AS label, 0 AS is_check, 9 AS sort_order
  UNION ALL
  SELECT 42 AS room_id, 'Floor and fabrics' AS group_name, 'Check curtains for stains and tears' AS label, 1 AS is_check, 10 AS sort_order
  UNION ALL
  SELECT 43 AS room_id, NULL AS group_name, 'Replace used bedsheets and pillowcases' AS label, 0 AS is_check, 1 AS sort_order
  UNION ALL
  SELECT 43 AS room_id, NULL AS group_name, 'Clean the bedroom so it smells fresh' AS label, 0 AS is_check, 2 AS sort_order
  UNION ALL
  SELECT 43 AS room_id, NULL AS group_name, 'Check the ironing board and iron work' AS label, 1 AS is_check, 3 AS sort_order
  UNION ALL
  SELECT 44 AS room_id, NULL AS group_name, 'Clean the countertop, sink, stove and cabinets' AS label, 0 AS is_check, 1 AS sort_order
  UNION ALL
  SELECT 44 AS room_id, NULL AS group_name, 'Clean the trash bin' AS label, 0 AS is_check, 2 AS sort_order
  UNION ALL
  SELECT 44 AS room_id, NULL AS group_name, 'Replace the used kitchen napkin' AS label, 0 AS is_check, 3 AS sort_order
  UNION ALL
  SELECT 44 AS room_id, NULL AS group_name, 'Clean the fridge, kettle, microwave and oven' AS label, 0 AS is_check, 4 AS sort_order
  UNION ALL
  SELECT 44 AS room_id, NULL AS group_name, 'Check the sink tap and appliances work' AS label, 1 AS is_check, 5 AS sort_order
) AS seed
WHERE NOT EXISTS (SELECT 1 FROM tasks);
