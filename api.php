<?php
/*
 * JSON endpoint used by assets/app.js.
 *
 * POST (header X-CSRF-Token must carry the page's token):
 *   {"action": "mark",  "d": "2026-12-14", "u": "deluxe-a", "task": 12, "done": true}
 *   {"action": "fault", "d": ..., "u": ..., "task": ..., "fault_type": "Leaking", "note": "..."}
 *   {"action": "problem", "d": ..., "u": ..., "room": "living", "fault_type": "Missing", "note": "TV remote"}
 *   {"action": "problem_remove", "d": ..., "u": ..., "id": 7}
 * GET:
 *   api.php?action=pulse&d=2026-12-14   -> {"sig": "..."}  changes whenever anything on that day changes
 *
 * A problem reported on a line ("fault") also goes on the problems list, where it stays until an
 * admin marks it fixed. A line that already has an open problem isn't added twice.
 */
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

$user = current_user();
if (!$user) {
    respond(['error' => 'You are signed out. Sign in again to keep working.', 'signin' => true], 401);
}

// ---------- Pulse: lets Today, Week and locked apartments refresh themselves ----------
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $d = (string) ($_GET['d'] ?? '');
    if (($_GET['action'] ?? '') !== 'pulse' || !is_ymd($d)) {
        respond(['error' => 'Unknown request.'], 400);
    }
    respond(['sig' => day_signature($d)]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['error' => 'Use POST.'], 405);
}
if (!csrf_valid()) {
    respond(['error' => 'This page has expired. Reload it and try again.'], 403);
}

$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) {
    respond(['error' => 'The request could not be read.'], 400);
}

$action = (string) ($in['action'] ?? '');
$date = (string) ($in['d'] ?? '');
$unit = units()[(string) ($in['u'] ?? '')] ?? null;

if (is_admin($user)) {
    respond(['error' => 'Admins check apartments. Housekeepers tick the tasks.'], 403);
}
if ($date !== today()) {
    respond(['error' => 'Only today\'s list can be changed. Go back to Today.'], 422);
}
if (!$unit) {
    respond(['error' => 'That apartment was not found. Reload the page.'], 422);
}

// Which room this is about: the task's room, the room picked, or the problem's room.
$task = null;
$problem = null;
switch ($action) {
    case 'mark':
    case 'fault':
        $task = find_task($unit, (int) ($in['task'] ?? 0));
        $room = $task ? $unit['rooms'][$task['room']] : null;
        break;
    case 'problem':
        $room = $unit['rooms'][(string) ($in['room'] ?? '')] ?? null;
        break;
    case 'problem_remove':
        $problem = problems_where('p.id = ? AND p.unit_id = ?', [(int) ($in['id'] ?? 0), $unit['id']])[0] ?? null;
        $room = $problem ? $problem['room'] : null;
        break;
    default:
        respond(['error' => 'That action is not recognised.'], 400);
}
if (!$room) {
    respond(['error' => 'That was not found. Reload the page.'], 422);
}

// Only the person the room is assigned to can change it. 409 makes the page reload with the latest.
$owner = assignments_for($date)[$room['id']] ?? null;
if ($owner !== $user['id']) {
    respond(['error' => $owner
        ? 'This room is assigned to ' . first_name(user_name($owner)) . ', so you can\'t change it.'
        : 'This room isn\'t assigned to you. Ask your admin.'], 409);
}

$pdo = db();
$pdo->beginTransaction();
$cl = ensure_checklist($unit['id'], $date);
$cl = normalise_checklist(q('SELECT * FROM checklists WHERE id = ? FOR UPDATE', [$cl['id']])->fetch());

if ($cl['status'] !== 'open') {
    $pdo->rollBack();
    respond(['error' => "{$unit['name']} was sent for checking, so it can't be changed. Reload to see the latest."], 409);
}

$now = now();
$message = null;
$upsert = 'INSERT INTO marks (checklist_id, task_id, state, fault_type, note, user_id, marked_at)
           VALUES (?, ?, ?, ?, ?, ?, ?)
           ON DUPLICATE KEY UPDATE state = VALUES(state), fault_type = VALUES(fault_type), note = VALUES(note),
                                   user_id = VALUES(user_id), marked_at = VALUES(marked_at)';

/** A problem type from the request, or an error. */
function fault_type_in(array $in, PDO $pdo): string
{
    $type = (string) ($in['fault_type'] ?? '');
    if (!in_array($type, FAULT_TYPES, true)) {
        $pdo->rollBack();
        respond(['error' => 'Choose what is wrong.'], 422);
    }
    return $type;
}

switch ($action) {
    case 'mark':
        $before = q('SELECT state FROM marks WHERE checklist_id = ? AND task_id = ?', [$cl['id'], $task['id']])->fetchColumn();
        if (!empty($in['done'])) {
            q($upsert, [$cl['id'], $task['id'], 'done', null, null, $user['id'], $now]);
            log_activity($cl['id'], $user['id'], 'tick', $task['id']);
        } else {
            q('DELETE FROM marks WHERE checklist_id = ? AND task_id = ?', [$cl['id'], $task['id']]);
            log_activity($cl['id'], $user['id'], 'untick', $task['id']);
        }
        // Taking back a problem reported on this list removes it from the problems list,
        // unless an admin has already answered it.
        if ($before === 'fault') {
            q("DELETE FROM problems WHERE checklist_id = ? AND task_id = ? AND status = 'new' AND replied_at IS NULL",
                [$cl['id'], $task['id']]);
        }
        break;

    case 'fault':
        $type = fault_type_in($in, $pdo);
        $note = trim((string) ($in['note'] ?? ''));
        $note = $note === '' ? null : mb_substr($note, 0, 300);
        q($upsert, [$cl['id'], $task['id'], 'fault', $type, $note, $user['id'], $now]);
        log_activity($cl['id'], $user['id'], 'fault', $task['id'], $type . ($note ? ": $note" : ''));

        $known = q("SELECT id, checklist_id, status, replied_at, reported_at FROM problems
                    WHERE task_id = ? AND status <> 'fixed' ORDER BY reported_at LIMIT 1 FOR UPDATE", [$task['id']])->fetch();
        if (!$known) {
            q("INSERT INTO problems (unit_id, room_id, task_id, checklist_id, fault_type, note, status, reported_by, reported_at, updated_at)
               VALUES (?, ?, ?, ?, ?, ?, 'new', ?, ?, ?)",
                [$unit['id'], $room['id'], $task['id'], $cl['id'], $type, $note, $user['id'], $now, $now]);
        } elseif ((int) $known['checklist_id'] === $cl['id']) {
            // Details changed on the list it was reported on: the admin sees the latest.
            q('UPDATE problems SET fault_type = ?, note = ?, updated_at = ? WHERE id = ?', [$type, $note, $now, $known['id']]);
        } else {
            $message = 'Already on the problems list since ' . fmt_short(substr((string) $known['reported_at'], 0, 10)) . '. Your admin can see it.';
        }
        break;

    case 'problem':
        $type = fault_type_in($in, $pdo);
        $note = mb_substr(trim((string) ($in['note'] ?? '')), 0, 300);
        if ($note === '') {
            $pdo->rollBack();
            respond(['error' => 'Say what is wrong, for example: the TV remote is missing.'], 422);
        }
        q("INSERT INTO problems (unit_id, room_id, task_id, checklist_id, fault_type, note, status, reported_by, reported_at, updated_at)
           VALUES (?, ?, NULL, ?, ?, ?, 'new', ?, ?, ?)",
            [$unit['id'], $room['id'], $cl['id'], $type, $note, $user['id'], $now, $now]);
        log_activity($cl['id'], $user['id'], 'problem', null, "{$room['name']}. $type: $note");
        flash('Problem reported. Your admin can see it now.');
        break;

    case 'problem_remove':
        if ($problem['task_id'] !== null || $problem['reported_by'] !== $user['id'] || $problem['status'] !== 'new'
            || $problem['replied_at'] !== null || $problem['checklist_id'] !== $cl['id']) {
            $pdo->rollBack();
            respond(['error' => 'Only a problem you reported today, before anyone answered it, can be removed.'], 422);
        }
        q('DELETE FROM problems WHERE id = ?', [$problem['id']]);
        log_activity($cl['id'], $user['id'], 'problem_removed', null, problem_title($problem));
        flash('Problem removed.');
        break;
}

q('UPDATE checklists SET updated_at = ? WHERE id = ?', [$now, $cl['id']]);
$pdo->commit();

if ($task === null) {
    respond(['ok' => true, 'reload' => true]);
}

$marks = marks_for($cl);
$prog = progress($unit, $marks);
$m = $marks[$task['id']] ?? null;

respond([
    'ok'      => true,
    'message' => $message,
    'task'    => [
        'id'         => $task['id'],
        'state'      => $m['state'] ?? null,
        'fault_type' => $m['fault_type'] ?? null,
        'note'       => $m['note'] ?? null,
    ],
    'room'    => $prog['rooms'][$task['room']],
    'unit'    => ['done' => $prog['done'], 'total' => $prog['total'], 'faults' => $prog['faults']],
]);
