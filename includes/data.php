<?php
declare(strict_types=1);

const FAULT_TYPES = ['Not working', 'Leaking', 'Damaged', 'Stained', 'Missing', 'Other'];

/**
 * Every apartment with its rooms and tasks, in checklist order:
 * [unit_id => ['id','name','total','rooms' => [code => ['id','code','name','tasks' => [...]]]]]
 */
function units(): array
{
    static $units = null;
    if ($units !== null) {
        return $units;
    }
    $units = [];
    foreach (q('SELECT id, name FROM units ORDER BY sort_order') as $u) {
        $units[$u['id']] = $u + ['rooms' => [], 'total' => 0];
    }
    $roomById = [];
    foreach (q('SELECT id, unit_id, code, name FROM rooms ORDER BY unit_id, sort_order') as $r) {
        $r['id'] = (int) $r['id'];
        $units[$r['unit_id']]['rooms'][$r['code']] = $r + ['tasks' => []];
        $roomById[$r['id']] = [$r['unit_id'], $r['code']];
    }
    foreach (q('SELECT id, room_id, group_name, label, is_check FROM tasks ORDER BY room_id, sort_order') as $t) {
        [$unitId, $code] = $roomById[(int) $t['room_id']];
        $units[$unitId]['rooms'][$code]['tasks'][] = [
            'id'       => (int) $t['id'],
            'group'    => $t['group_name'],
            'label'    => $t['label'],
            'is_check' => (bool) $t['is_check'],
            'room'     => $code,
        ];
        $units[$unitId]['total']++;
    }
    return $units;
}

function unit_or_home(?string $id): array
{
    $units = units();
    if (!is_string($id) || !isset($units[$id])) {
        flash('That apartment was not found.', 'error');
        redirect('index.php');
    }
    return $units[$id];
}

function find_task(array $unit, int $taskId): ?array
{
    foreach ($unit['rooms'] as $room) {
        foreach ($room['tasks'] as $t) {
            if ($t['id'] === $taskId) {
                return $t;
            }
        }
    }
    return null;
}

/** Display names for everyone, keyed by user id. */
function user_names(): array
{
    static $names = null;
    if ($names === null) {
        $names = [];
        foreach (q('SELECT id, name FROM users') as $r) {
            $names[(int) $r['id']] = $r['name'];
        }
    }
    return $names;
}

function user_name(?int $id): string
{
    return $id ? (user_names()[$id] ?? 'Unknown') : '';
}

// ---------- Checklists (one per apartment per day) ----------

function checklist_row(string $unitId, string $date): ?array
{
    $row = q('SELECT * FROM checklists WHERE unit_id = ? AND work_date = ?', [$unitId, $date])->fetch();
    return $row ? normalise_checklist($row) : null;
}

function ensure_checklist(string $unitId, string $date): array
{
    $now = now();
    q('INSERT IGNORE INTO checklists (unit_id, work_date, created_at, updated_at) VALUES (?, ?, ?, ?)',
        [$unitId, $date, $now, $now]);
    return checklist_row($unitId, $date);
}

function normalise_checklist(array $row): array
{
    foreach (['id', 'executed_by', 'checked_by', 'returned_by'] as $k) {
        $row[$k] = $row[$k] === null ? null : (int) $row[$k];
    }
    return $row;
}

/** Marks of one checklist keyed by task id. */
function marks_for(?array $cl): array
{
    if (!$cl) {
        return [];
    }
    $marks = [];
    foreach (q('SELECT task_id, state, fault_type, note, user_id, marked_at FROM marks WHERE checklist_id = ?', [$cl['id']]) as $m) {
        $m['user_id'] = (int) $m['user_id'];
        $marks[(int) $m['task_id']] = $m;
    }
    return $marks;
}

/**
 * Checklist, marks and sent-back tasks of every apartment for one day:
 * [unit_id => ['cl' => ?array, 'marks' => array, 'redo' => [task ids]]].
 */
function day_data(string $date): array
{
    $out = [];
    foreach (units() as $id => $_) {
        $out[$id] = ['cl' => null, 'marks' => [], 'redo' => []];
    }
    $byId = [];
    foreach (q('SELECT * FROM checklists WHERE work_date = ?', [$date]) as $row) {
        $row = normalise_checklist($row);
        if (isset($out[$row['unit_id']])) {
            $out[$row['unit_id']]['cl'] = $row;
            $byId[$row['id']] = $row['unit_id'];
        }
    }
    if ($byId) {
        $in = implode(',', array_fill(0, count($byId), '?'));
        $st = q("SELECT checklist_id, task_id, state, fault_type, note, user_id, marked_at FROM marks WHERE checklist_id IN ($in)", array_keys($byId));
        foreach ($st as $m) {
            $m['user_id'] = (int) $m['user_id'];
            $out[$byId[(int) $m['checklist_id']]]['marks'][(int) $m['task_id']] = $m;
        }
        foreach (q("SELECT checklist_id, task_id FROM returned_tasks WHERE checklist_id IN ($in)", array_keys($byId)) as $r) {
            $out[$byId[(int) $r['checklist_id']]]['redo'][] = (int) $r['task_id'];
        }
    }
    return $out;
}

/** Tasks an admin sent back to be done again on this list: [task id, ...]. */
function returned_task_ids(?array $cl): array
{
    if (!$cl) {
        return [];
    }
    return array_map('intval', q('SELECT task_id FROM returned_tasks WHERE checklist_id = ?', [$cl['id']])->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Counts for an apartment. A task counts as handled when it is done or has a reported problem.
 * ['done', 'total', 'faults', 'rooms' => [code => ['done', 'total', 'faults']]]
 */
function progress(array $unit, array $marks): array
{
    $p = ['done' => 0, 'total' => 0, 'faults' => 0, 'rooms' => []];
    foreach ($unit['rooms'] as $code => $room) {
        $r = ['done' => 0, 'total' => count($room['tasks']), 'faults' => 0];
        foreach ($room['tasks'] as $t) {
            if (isset($marks[$t['id']])) {
                $r['done']++;
                if ($marks[$t['id']]['state'] === 'fault') {
                    $r['faults']++;
                }
            }
        }
        $p['rooms'][$code] = $r;
        $p['done'] += $r['done'];
        $p['total'] += $r['total'];
        $p['faults'] += $r['faults'];
    }
    return $p;
}

/**
 * The one status word for an apartment on a day:
 * new       nobody has ticked anything yet
 * progress  being cleaned
 * returned  an admin sent it back (tasks to redo and/or a note); being fixed
 * waiting   sent for checking; locked until an admin checks it
 * approved  checked and approved by an admin
 */
function checklist_status(?array $cl, int $done): string
{
    if ($cl === null) {
        return 'new';
    }
    return match ($cl['status']) {
        'approved'  => 'approved',
        'completed' => 'waiting',
        default     => $cl['returned_at'] !== null ? 'returned' : ($done > 0 ? 'progress' : 'new'),
    };
}

function status_text(string $status): string
{
    return match ($status) {
        'new'      => 'Not started',
        'progress' => 'Cleaning',
        'returned' => 'Sent back',
        'waiting'  => 'Waiting for check',
        'approved' => 'Approved',
        default    => '',
    };
}

/**
 * Only housekeepers tick tasks, only on today's list, and only while it is open.
 * Admins check the work: they approve it or send it back.
 */
function can_edit(?array $cl, string $date, array $user): bool
{
    if ($user['role'] !== 'housekeeper' || $date !== today()) {
        return false;
    }
    return $cl === null || $cl['status'] === 'open';
}

/**
 * The room to open first: the first of $mine with tasks left, else the first with tasks left,
 * else the first of $mine, else the first room.
 */
function first_open_room(array $unit, array $prog, array $mine = []): string
{
    $open = array_keys(array_filter($prog['rooms'], fn($r) => $r['done'] < $r['total']));
    foreach ([array_values(array_intersect($open, $mine)), $open, $mine] as $list) {
        if ($list) {
            return (string) $list[0];
        }
    }
    return (string) array_key_first($unit['rooms']);
}

/** The next room after $code (wrapping round) that still has tasks left, only from $only when given, or null. */
function next_open_room(array $unit, array $prog, string $code, ?array $only = null): ?string
{
    $codes = array_keys($unit['rooms']);
    $i = (int) array_search($code, $codes, true);
    $n = count($codes);
    for ($step = 1; $step < $n; $step++) {
        $c = $codes[($i + $step) % $n];
        if (($only === null || in_array($c, $only, true)) && $prog['rooms'][$c]['done'] < $prog['rooms'][$c]['total']) {
            return $c;
        }
    }
    return null;
}

/** Short tag for an apartment, like a room number: Deluxe A -> DA, Standard -> ST. */
function unit_code(array $unit): string
{
    $words = preg_split('/\s+/', trim($unit['name'])) ?: [''];
    $code = count($words) > 1 ? mb_substr($words[0], 0, 1) . mb_substr((string) end($words), 0, 1) : mb_substr($words[0], 0, 2);
    return mb_strtoupper($code);
}

// ---------- Problems: open from the moment they're reported until an admin marks them fixed ----------
// A problem is reported on a "check" line of the list, or as something else in a room.
// It is separate from the cleaning: approving an apartment doesn't close its problems,
// and a problem that isn't fixed shows on the apartment every day until it is.

const PROBLEM_STATES = ['new' => 'New', 'fixing' => 'Being fixed', 'fixed' => 'Fixed'];

/** Every room by its id: [room id => ['unit' => apartment, 'room' => room]]. */
function room_index(): array
{
    static $index = null;
    if ($index === null) {
        $index = [];
        foreach (units() as $unit) {
            foreach ($unit['rooms'] as $room) {
                $index[$room['id']] = ['unit' => $unit, 'room' => $room];
            }
        }
    }
    return $index;
}

/** Problems with their apartment, room and checklist line attached. $where filters the problems table, named p. */
function problems_where(string $where, array $params = [], string $order = 'p.reported_at DESC'): array
{
    $out = [];
    foreach (q("SELECT p.* FROM problems p WHERE $where ORDER BY $order", $params) as $p) {
        foreach (['id', 'room_id', 'task_id', 'checklist_id', 'reported_by', 'replied_by', 'fixed_by'] as $k) {
            $p[$k] = $p[$k] === null ? null : (int) $p[$k];
        }
        $at = room_index()[$p['room_id']] ?? null;
        if ($at === null) {
            continue;
        }
        $p['unit'] = $at['unit'];
        $p['room'] = $at['room'];
        $p['task'] = $p['task_id'] ? find_task($at['unit'], $p['task_id']) : null;
        $out[] = $p;
    }
    return $out;
}

/** Problems not fixed yet: new ones (waiting for a reply) first, then newest first. One apartment's when given. */
function open_problems(?string $unitId = null): array
{
    $order = "p.status = 'new' DESC, p.reported_at DESC";
    return $unitId === null
        ? problems_where("p.status <> 'fixed'", [], $order)
        : problems_where("p.status <> 'fixed' AND p.unit_id = ?", [$unitId], $order);
}

/** The open problem on each checklist line: [task id => problem]. */
function problems_by_task(array $problems): array
{
    $out = [];
    foreach ($problems as $p) {
        if ($p['task_id'] !== null && $p['status'] !== 'fixed') {
            $out[$p['task_id']] ??= $p;
        }
    }
    return $out;
}

/** Open problems in one room that aren't about a line of the list ("something else"). */
function room_only_problems(array $problems, int $roomId): array
{
    return array_values(array_filter($problems,
        fn($p) => $p['task_id'] === null && $p['room_id'] === $roomId && $p['status'] !== 'fixed'));
}

/** Open problems per apartment: [unit id => count]. */
function problem_counts(array $problems): array
{
    $n = [];
    foreach ($problems as $p) {
        $n[$p['unit_id']] = ($n[$p['unit_id']] ?? 0) + 1;
    }
    return $n;
}

/** "Stained: Check walls for cobwebs and scratches", or "Missing: TV remote" for something else in a room. */
function problem_title(array $p): string
{
    return $p['fault_type'] . ': ' . ($p['task'] ? $p['task']['label'] : (string) $p['note']);
}

/** Everyone who ticked tasks on a list, most ticks first. */
function markers(array $marks): array
{
    $n = [];
    foreach ($marks as $m) {
        $n[$m['user_id']] = ($n[$m['user_id']] ?? 0) + 1;
    }
    arsort($n);
    return array_keys($n);
}

/** Changes whenever anything on that day changes. Open screens compare it to know when to refresh. */
function day_signature(string $date): string
{
    $c = q("SELECT COUNT(*) AS n, COALESCE(MAX(updated_at), '') AS u,
                   COALESCE(GROUP_CONCAT(CONCAT(unit_id, status, IF(returned_at IS NULL, 0, 1)) ORDER BY unit_id), '') AS s
            FROM checklists WHERE work_date = ?", [$date])->fetch();
    $m = q("SELECT COUNT(*) AS n, COALESCE(MAX(m.marked_at), '') AS u, COALESCE(SUM(m.state = 'fault'), 0) AS f
            FROM marks m JOIN checklists c ON c.id = m.checklist_id WHERE c.work_date = ?", [$date])->fetch();
    $p = q("SELECT COUNT(*) AS n, COALESCE(MAX(updated_at), '') AS u, COALESCE(SUM(status <> 'fixed'), 0) AS o FROM problems")->fetch();
    $a = json_encode(assignments_for($date));
    return substr(md5(implode('|', [$c['n'], $c['u'], $c['s'], $m['n'], $m['u'], $m['f'], $p['n'], $p['u'], $p['o'], $a])), 0, 16);
}

// ---------- Assignments: who cleans which room (see rota.php for where they come from) ----------


/** Who cleans each room of an apartment: [room code => user id or null]. */
function room_people(array $unit, array $assign): array
{
    $out = [];
    foreach ($unit['rooms'] as $code => $room) {
        $out[$code] = $assign[$room['id']] ?? null;
    }
    return $out;
}

/** Everyone on an apartment, in room order, each once. */
function unit_people(array $unit, array $assign): array
{
    return array_values(array_unique(array_filter(room_people($unit, $assign))));
}

/** Room codes of an apartment that are assigned to this person. */
function my_rooms(array $unit, array $assign, int $userId): array
{
    return array_keys(array_filter(room_people($unit, $assign), fn($id) => $id === $userId));
}

/** "Amina", "Amina and Kojo", "Amina, Kojo and Ama". */
function names_list(array $userIds): string
{
    $names = array_map(fn($id) => first_name(user_name($id)), array_values($userIds));
    if (count($names) < 2) {
        return $names[0] ?? '';
    }
    $last = array_pop($names);
    return implode(', ', $names) . ' and ' . $last;
}

/** Housekeepers who can sign in, by name: [['id', 'name'], ...]. */
function housekeepers(): array
{
    $out = [];
    foreach (q("SELECT id, name FROM users WHERE role = 'housekeeper' AND is_active = 1 AND phone IS NOT NULL ORDER BY name") as $r) {
        $out[] = ['id' => (int) $r['id'], 'name' => $r['name']];
    }
    return $out;
}

/** Status of every apartment for 7 days from $monday: [unit_id => [date => ['status','done','total','faults']]]. */
function week_grid(string $monday): array
{
    $sunday = add_days($monday, 6);
    $rows = q('SELECT c.*,
                      (SELECT COUNT(*) FROM marks m WHERE m.checklist_id = c.id) AS handled,
                      (SELECT COUNT(*) FROM marks m WHERE m.checklist_id = c.id AND m.state = \'fault\') AS faults
               FROM checklists c WHERE c.work_date BETWEEN ? AND ?', [$monday, $sunday])->fetchAll();
    $grid = [];
    foreach (units() as $id => $unit) {
        for ($i = 0; $i < 7; $i++) {
            $grid[$id][add_days($monday, $i)] = ['status' => 'new', 'done' => 0, 'total' => $unit['total'], 'faults' => 0, 'cl' => null];
        }
    }
    foreach ($rows as $row) {
        $row = normalise_checklist($row);
        if (!isset($grid[$row['unit_id']][$row['work_date']])) {
            continue;
        }
        $cell = &$grid[$row['unit_id']][$row['work_date']];
        $cell['done'] = (int) $row['handled'];
        $cell['faults'] = (int) $row['faults'];
        $cell['status'] = checklist_status($row, $cell['done']);
        $cell['cl'] = $row;
        unset($cell);
    }
    return $grid;
}

function log_activity(int $checklistId, int $userId, string $action, ?int $taskId = null, ?string $detail = null): void
{
    q('INSERT INTO activity_log (checklist_id, user_id, action, task_id, detail, created_at) VALUES (?, ?, ?, ?, ?, ?)',
        [$checklistId, $userId, $action, $taskId, $detail, now()]);
}
