<?php
/*
 * JSON endpoint used by assets/app.js.
 *
 * POST (header X-CSRF-Token must carry the page's token):
 *   {"action": "mark",  "d": "2026-12-14", "u": "deluxe-a", "task": 12, "done": true}
 *   {"action": "fault", "d": ..., "u": ..., "task": ..., "fault_type": "Leaking", "note": "..."}
 * GET:
 *   api.php?action=pulse&d=2026-12-14   -> {"sig": "..."}  changes whenever anything on that day changes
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
$units = units();
$unit = $units[(string) ($in['u'] ?? '')] ?? null;
$task = $unit ? find_task($unit, (int) ($in['task'] ?? 0)) : null;

if (is_admin($user)) {
    respond(['error' => 'Admins check apartments. Housekeepers tick the tasks.'], 403);
}
if ($date !== today()) {
    respond(['error' => 'Only today\'s list can be changed. Go back to Today.'], 422);
}
if (!$unit || !$task) {
    respond(['error' => 'That task was not found. Reload the page.'], 422);
}

// Only the person the room is assigned to can tick it. 409 makes the page reload with the latest.
$owner = assignments_for($date)[$unit['rooms'][$task['room']]['id']] ?? null;
if ($owner !== $user['id']) {
    respond(['error' => $owner
        ? 'This room is assigned to ' . first_name(user_name($owner)) . ', so you can\'t tick it.'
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
$upsert = 'INSERT INTO marks (checklist_id, task_id, state, fault_type, note, user_id, marked_at)
           VALUES (?, ?, ?, ?, ?, ?, ?)
           ON DUPLICATE KEY UPDATE state = VALUES(state), fault_type = VALUES(fault_type), note = VALUES(note),
                                   user_id = VALUES(user_id), marked_at = VALUES(marked_at)';

switch ($action) {
    case 'mark':
        if (!empty($in['done'])) {
            q($upsert, [$cl['id'], $task['id'], 'done', null, null, $user['id'], $now]);
            log_activity($cl['id'], $user['id'], 'tick', $task['id']);
        } else {
            q('DELETE FROM marks WHERE checklist_id = ? AND task_id = ?', [$cl['id'], $task['id']]);
            log_activity($cl['id'], $user['id'], 'untick', $task['id']);
        }
        break;

    case 'fault':
        $type = (string) ($in['fault_type'] ?? '');
        if (!in_array($type, FAULT_TYPES, true)) {
            $pdo->rollBack();
            respond(['error' => 'Choose what is wrong.'], 422);
        }
        $note = trim((string) ($in['note'] ?? ''));
        $note = $note === '' ? null : mb_substr($note, 0, 300);
        q($upsert, [$cl['id'], $task['id'], 'fault', $type, $note, $user['id'], $now]);
        log_activity($cl['id'], $user['id'], 'fault', $task['id'], $type . ($note ? ": $note" : ''));
        break;

    default:
        $pdo->rollBack();
        respond(['error' => 'That action is not recognised.'], 400);
}

q('UPDATE checklists SET updated_at = ? WHERE id = ?', [$now, $cl['id']]);
$pdo->commit();

$marks = marks_for($cl);
$prog = progress($unit, $marks);
$m = $marks[$task['id']] ?? null;

respond([
    'ok'   => true,
    'task' => [
        'id'         => $task['id'],
        'state'      => $m['state'] ?? null,
        'fault_type' => $m['fault_type'] ?? null,
        'note'       => $m['note'] ?? null,
    ],
    'room' => $prog['rooms'][$task['room']],
    'unit' => ['done' => $prog['done'], 'total' => $prog['total'], 'faults' => $prog['faults']],
]);
