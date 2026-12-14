<?php
declare(strict_types=1);

/*
 * Who cleans what, without assigning every day.
 *
 * The usual rota repeats every week (it can differ by weekday) and continues by itself.
 * A new rota can be planned to start on a later date, for example the 1st of next month;
 * the old one runs until then. Each version is kept, so past days still show who was on.
 *
 * A single day can be changed, for example when someone is off. That day then uses its
 * own list (assignment_days marks it, assignments holds it) and the rota continues the day after.
 */

const WEEKDAY_NAMES = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

/** Ids of housekeepers who can sign in: [id => true]. Anyone else on a rota counts as no one. */
function active_housekeeper_ids(): array
{
    static $ids = null;
    if ($ids === null) {
        $ids = [];
        foreach (housekeepers() as $p) {
            $ids[$p['id']] = true;
        }
    }
    return $ids;
}

function only_active(array $map): array
{
    $ok = active_housekeeper_ids();
    return array_filter($map, fn($uid) => isset($ok[$uid]));
}

/** The rota in effect on a date: ['id', 'starts_on'] or null. */
function rota_on(string $date): ?array
{
    $r = q('SELECT id, starts_on FROM rotas WHERE starts_on <= ? ORDER BY starts_on DESC LIMIT 1', [$date])->fetch();
    return $r ? ['id' => (int) $r['id'], 'starts_on' => (string) $r['starts_on']] : null;
}

/** Rotas planned to start after $date, soonest first. */
function rotas_planned(string $date): array
{
    $out = [];
    foreach (q('SELECT id, starts_on FROM rotas WHERE starts_on > ? ORDER BY starts_on', [$date]) as $r) {
        $out[] = ['id' => (int) $r['id'], 'starts_on' => (string) $r['starts_on']];
    }
    return $out;
}

function rota_by_id(int $id): ?array
{
    $r = q('SELECT id, starts_on FROM rotas WHERE id = ?', [$id])->fetch();
    return $r ? ['id' => (int) $r['id'], 'starts_on' => (string) $r['starts_on']] : null;
}

/** A whole rota: [weekday 1-7 => [room_id => user_id]]. */
function rota_week(int $rotaId): array
{
    $week = array_fill_keys(range(1, 7), []);
    foreach (q('SELECT weekday, room_id, user_id FROM rota_rooms WHERE rota_id = ? ORDER BY room_id', [$rotaId]) as $r) {
        $week[(int) $r['weekday']][(int) $r['room_id']] = (int) $r['user_id'];
    }
    return array_map('only_active', $week);
}

/** What the usual rota says for one date: [room_id => user_id]. */
function rota_for(string $date): array
{
    $rota = rota_on($date);
    if (!$rota) {
        return [];
    }
    $map = [];
    foreach (q('SELECT room_id, user_id FROM rota_rooms WHERE rota_id = ? AND weekday = ? ORDER BY room_id',
        [$rota['id'], (int) date('N', strtotime($date))]) as $r) {
        $map[(int) $r['room_id']] = (int) $r['user_id'];
    }
    return only_active($map);
}

/** True when this day was changed and has its own list. */
function day_changed(string $date): bool
{
    return (bool) q('SELECT 1 FROM assignment_days WHERE work_date = ?', [$date])->fetchColumn();
}

/** Who cleans what on a date: the day's own list if it was changed, else the usual rota. [room_id => user_id] */
function assignments_for(string $date): array
{
    if (!day_changed($date)) {
        return rota_for($date);
    }
    $map = [];
    foreach (q('SELECT room_id, user_id FROM assignments WHERE work_date = ? ORDER BY room_id', [$date]) as $r) {
        $map[(int) $r['room_id']] = (int) $r['user_id'];
    }
    return only_active($map);
}

/**
 * Save one day. If the list is the same as the usual rota, the day simply follows the rota again.
 * Returns true when the day now has its own list.
 */
function save_day(string $date, array $map, int $by): bool
{
    ksort($map);
    $usual = rota_for($date);
    ksort($usual);
    $own = $map !== $usual;
    $pdo = db();
    $pdo->beginTransaction();
    q('DELETE FROM assignments WHERE work_date = ?', [$date]);
    q('DELETE FROM assignment_days WHERE work_date = ?', [$date]);
    if ($own) {
        $now = now();
        q('INSERT INTO assignment_days (work_date, changed_by, changed_at) VALUES (?, ?, ?)', [$date, $by, $now]);
        foreach ($map as $roomId => $uid) {
            q('INSERT INTO assignments (work_date, room_id, user_id, assigned_by, assigned_at) VALUES (?, ?, ?, ?, ?)',
                [$date, $roomId, $uid, $by, $now]);
        }
    }
    $pdo->commit();
    return $own;
}

/** Drop a day's own list, so it follows the usual rota. */
function reset_day(string $date): void
{
    q('DELETE FROM assignments WHERE work_date = ?', [$date]);
    q('DELETE FROM assignment_days WHERE work_date = ?', [$date]);
}

/** Save a rota starting on $startsOn. A rota that starts the same day is replaced. */
function save_rota(string $startsOn, array $week, int $by): void
{
    $pdo = db();
    $pdo->beginTransaction();
    $id = (int) q('SELECT id FROM rotas WHERE starts_on = ?', [$startsOn])->fetchColumn();
    if ($id) {
        q('DELETE FROM rota_rooms WHERE rota_id = ?', [$id]);
        q('UPDATE rotas SET created_by = ?, created_at = ? WHERE id = ?', [$by, now(), $id]);
    } else {
        q('INSERT INTO rotas (starts_on, created_by, created_at) VALUES (?, ?, ?)', [$startsOn, $by, now()]);
        $id = (int) $pdo->lastInsertId();
    }
    foreach ($week as $wd => $map) {
        foreach ($map as $roomId => $uid) {
            q('INSERT INTO rota_rooms (rota_id, weekday, room_id, user_id) VALUES (?, ?, ?, ?)', [$id, $wd, $roomId, $uid]);
        }
    }
    $pdo->commit();
}

/** True when every day of the week has the same list. */
function week_is_uniform(array $week): bool
{
    $first = $week[1] ?? [];
    ksort($first);
    foreach ($week as $map) {
        ksort($map);
        if ($map !== $first) {
            return false;
        }
    }
    return true;
}

/** "every day", "Mon to Fri", "Sat and Sun", "Mon, Wed and Fri". */
function days_text(array $days): string
{
    $days = array_values(array_unique($days));
    sort($days);
    if (count($days) === 7) {
        return 'every day';
    }
    $short = fn(int $d) => substr(WEEKDAY_NAMES[$d], 0, 3);
    $parts = [];
    $run = [];
    foreach (array_merge($days, [99]) as $d) {
        if ($run && $d === end($run) + 1) {
            $run[] = $d;
            continue;
        }
        if ($run) {
            if (count($run) >= 3) {
                $parts[] = $short($run[0]) . ' to ' . $short((int) end($run));
            } else {
                foreach ($run as $r) {
                    $parts[] = $short($r);
                }
            }
        }
        $run = [$d];
    }
    if (count($parts) < 2) {
        return $parts[0] ?? '';
    }
    $last = array_pop($parts);
    return implode(', ', $parts) . ' and ' . $last;
}

/**
 * A rota in plain words.
 * ['people' => [user_id => ['Deluxe A, every day', 'Deluxe B (Washroom, Kitchen), Mon to Fri']],
 *  'gaps'   => ['Executive, Sat and Sun', ...]]   rooms with no one
 */
function rota_summary(array $week): array
{
    $people = [];
    $gaps = [];
    foreach ($week as $wd => $map) {
        foreach (units() as $unit) {
            $by = [];
            foreach ($unit['rooms'] as $room) {
                $by[$map[$room['id']] ?? 0][] = $room['name'];
            }
            foreach ($by as $uid => $rooms) {
                $label = count($rooms) === count($unit['rooms']) ? $unit['name'] : $unit['name'] . ' (' . implode(', ', $rooms) . ')';
                if ($uid) {
                    $people[$uid][$label][] = $wd;
                } else {
                    $gaps[$label][] = $wd;
                }
            }
        }
    }
    $lines = fn(array $byLabel) => array_map(fn($label, $days) => $label . ', ' . days_text($days), array_keys($byLabel), $byLabel);
    $out = ['people' => [], 'gaps' => $lines($gaps)];
    foreach ($people as $uid => $byLabel) {
        $out['people'][$uid] = $lines($byLabel);
    }
    uksort($out['people'], fn($a, $b) => strcmp(user_name($a), user_name($b)));
    return $out;
}

// ---------- The apartment-by-apartment form, used for one day and for each weekday of the rota ----------

function people_options(array $staff, ?int $selected, bool $withSplit = false, bool $isSplit = false): string
{
    $out = '<option value="">No one</option>';
    foreach ($staff as $p) {
        $out .= '<option value="' . $p['id'] . '"' . (!$isSplit && $selected === $p['id'] ? ' selected' : '') . '>' . e($p['name']) . '</option>';
    }
    if ($withSplit) {
        $out .= '<option value="split"' . ($isSplit ? ' selected' : '') . '>Different people per room</option>';
    }
    return $out;
}

/**
 * One select per apartment (a person, no one, or different people per room) with the room selects folded away.
 * Fields are named $name[u][unit id] and $name[r][room id]. $statuses = [unit id => status] shows today's status.
 */
function assign_fields(array $staff, array $map, string $name, array $statuses = []): string
{
    $out = '';
    foreach (units() as $id => $unit) {
        $people = room_people($unit, $map);
        $distinct = array_values(array_unique(array_values($people)));
        $isSplit = count($distinct) > 1;
        $one = $isSplit ? null : $distinct[0];
        $status = $statuses[$id] ?? null;
        $out .= '<fieldset class="assign-unit"><legend><span class="plate">' . e(unit_code($unit)) . '</span>'
            . '<span class="assign-name">' . e($unit['name']) . '</span>'
            . ($status && $status !== 'new' ? status_pill($status) : '') . '</legend>'
            . '<label class="field"><span class="sr-only">Who cleans ' . e($unit['name']) . '?</span>'
            . '<select name="' . e($name) . '[u][' . e($id) . ']" data-assign-unit>' . people_options($staff, $one, true, $isSplit) . '</select></label>'
            . '<details class="assign-split" data-assign-split' . ($isSplit ? ' open' : '') . '><summary>Room by room</summary><div class="assign-rooms">';
        foreach ($unit['rooms'] as $code => $room) {
            $out .= '<label class="assign-room"><span>' . icon($code, 'icon icon-sm') . e($room['name']) . '</span>'
                . '<select name="' . e($name) . '[r][' . (int) $room['id'] . ']" data-assign-room>' . people_options($staff, $people[$code]) . '</select></label>';
        }
        $out .= '</div></details></fieldset>';
    }
    return $out;
}

/** Read the fields back: [room_id => user_id], only housekeepers who can sign in. */
function read_assign_fields(mixed $in): array
{
    $in = is_array($in) ? $in : [];
    $u = is_array($in['u'] ?? null) ? $in['u'] : [];
    $r = is_array($in['r'] ?? null) ? $in['r'] : [];
    $ok = active_housekeeper_ids();
    $map = [];
    foreach (units() as $id => $unit) {
        $pick = (string) ($u[$id] ?? '');
        foreach ($unit['rooms'] as $room) {
            $who = $pick === 'split' ? (string) ($r[$room['id']] ?? '') : $pick;
            if ($who !== '' && ctype_digit($who) && isset($ok[(int) $who])) {
                $map[$room['id']] = (int) $who;
            }
        }
    }
    ksort($map);
    return $map;
}
