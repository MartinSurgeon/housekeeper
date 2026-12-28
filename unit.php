<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

/*
 * One apartment on one day.
 * Housekeepers tick the rooms assigned to them and send the apartment for checking.
 * Admins don't tick. They approve the apartment, or tap Redo on the tasks that aren't right
 * and send it back: those tasks are unticked and marked, so the housekeeper knows what to do again.
 * Problems (a broken tap, a stain) are separate from the cleaning. They stay on the apartment
 * until an admin marks them fixed, even after the cleaning is approved.
 */
$user = require_login();
$admin = is_admin($user);
$date = param_date();
$isToday = $date === today();
$unit = unit_or_home($_GET['u'] ?? $_POST['u'] ?? null);
$name = $unit['name'];
$self = url('unit.php', ['u' => $unit['id'], 'd' => $isToday ? null : $date]);
$home = ($admin && !$isToday) ? url('week.php', ['d' => $date]) : 'index.php';
$assign = assignments_for($date);
$people = room_people($unit, $assign);
$mine = $admin ? [] : my_rooms($unit, $assign, $user['id']);

// ---------- Send, take back, approve, send back, undo approval ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    $note = mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 500);
    $pdo = db();
    $pdo->beginTransaction();
    $cl = ensure_checklist($unit['id'], $date);
    $cl = normalise_checklist(q('SELECT * FROM checklists WHERE id = ? FOR UPDATE', [$cl['id']])->fetch());
    $prog = progress($unit, marks_for($cl));
    $now = now();
    $msg = $err = $detail = null;
    $to = $self;

    switch ($action) {
        case 'send':
            if ($cl['status'] !== 'open') {
                $err = "$name was already sent for checking.";
            } elseif (!can_edit($cl, $date, $user)) {
                $err = 'Only housekeepers can send, and only today\'s apartments.';
            } elseif (!$mine) {
                $err = "$name isn't assigned to you, so you can't send it.";
            } elseif ($prog['done'] < $prog['total']) {
                $left = $prog['total'] - $prog['done'];
                $err = plural($left, 'task still needs', 'tasks still need') . ' a tick before it can be sent.';
            } else {
                q("UPDATE checklists SET status = 'completed', executed_by = ?, completed_at = ?,
                   return_note = NULL, returned_by = NULL, returned_at = NULL, updated_at = ? WHERE id = ?",
                    [$user['id'], $now, $now, $cl['id']]);
                $msg = "$name sent for checking.";
                $to = $home;
            }
            break;

        case 'reopen':
            if ($cl['status'] !== 'completed') {
                $err = 'Only an apartment that is waiting for check can be taken back.';
            } elseif ($cl['executed_by'] !== $user['id'] || !$isToday) {
                $err = 'Only ' . first_name(user_name($cl['executed_by'])) . ' can take it back today. An admin can send it back.';
            } else {
                q("UPDATE checklists SET status = 'open', executed_by = NULL, completed_at = NULL, updated_at = ? WHERE id = ?",
                    [$now, $cl['id']]);
                $msg = "$name is open again. Make your changes, then send it again.";
            }
            break;

        case 'approve':
            if (!$admin) {
                $err = 'Only an admin can approve.';
            } elseif ($cl['status'] !== 'completed') {
                $err = "$name isn't waiting for check any more. Reload to see the latest.";
            } else {
                q("UPDATE checklists SET status = 'approved', checked_by = ?, checked_at = ?, updated_at = ? WHERE id = ?",
                    [$user['id'], $now, $now, $cl['id']]);
                $msg = "$name approved.";
                $to = $home;
            }
            break;

        case 'sendback':
            // Only tasks of this apartment, each once.
            $valid = [];
            foreach ($unit['rooms'] as $room) {
                foreach ($room['tasks'] as $t) {
                    $valid[$t['id']] = true;
                }
            }
            $redo = array_values(array_unique(array_filter(
                array_map('intval', is_array($_POST['redo'] ?? null) ? $_POST['redo'] : []),
                fn($id) => isset($valid[$id]))));
            if (!$admin) {
                $err = 'Only an admin can send an apartment back.';
            } elseif ($cl['status'] !== 'completed') {
                $err = "$name isn't waiting for check any more. Reload to see the latest.";
            } elseif (!$isToday) {
                $err = 'This day has passed, so it can\'t be sent back. Approve it, or leave it.';
            } elseif (!$redo && $note === '') {
                $err = 'Tap Redo on each task that needs doing again, or write what needs fixing.';
            } else {
                $who = first_name(user_name($cl['executed_by']));
                q('DELETE FROM returned_tasks WHERE checklist_id = ?', [$cl['id']]);
                if ($redo) {
                    $in = implode(',', array_fill(0, count($redo), '?'));
                    q("DELETE FROM marks WHERE checklist_id = ? AND task_id IN ($in)", array_merge([$cl['id']], $redo));
                    foreach ($redo as $taskId) {
                        q('INSERT INTO returned_tasks (checklist_id, task_id) VALUES (?, ?)', [$cl['id'], $taskId]);
                    }
                }
                q("UPDATE checklists SET status = 'open', return_note = ?, returned_by = ?, returned_at = ?,
                   executed_by = NULL, checked_by = NULL, checked_at = NULL, completed_at = NULL, updated_at = ? WHERE id = ?",
                    [$note === '' ? null : $note, $user['id'], $now, $now, $cl['id']]);
                $msg = "$name sent back" . ($who ? " to $who" : '')
                    . ($redo ? ' with ' . plural(count($redo), 'task', 'tasks') . ' to redo.' : '.');
                $detail = trim(($redo ? 'Redo tasks ' . implode(', ', $redo) . '. ' : '') . $note);
                $to = $home;
            }
            break;

        case 'unapprove':
            if (!$admin) {
                $err = 'Only an admin can undo an approval.';
            } elseif ($cl['status'] !== 'approved') {
                $err = "$name is not approved.";
            } else {
                q("UPDATE checklists SET status = 'completed', checked_by = NULL, checked_at = NULL, updated_at = ? WHERE id = ?",
                    [$now, $cl['id']]);
                $msg = "Approval undone. $name is waiting for check again.";
            }
            break;

        default:
            $err = 'That action is not recognised.';
    }

    if ($err) {
        $pdo->rollBack();
        flash($err, 'error');
        redirect($self);
    }
    log_activity($cl['id'], $user['id'], $action, null, $detail !== '' ? $detail : null);
    $pdo->commit();
    flash($msg);
    redirect($to);
}

// ---------- Page ----------
$cl = checklist_row($unit['id'], $date);
$marks = marks_for($cl);
$prog = progress($unit, $marks);
$status = checklist_status($cl, $prog['done']);
$editable = can_edit($cl, $date, $user) && $mine;
$allDone = $prog['done'] >= $prog['total'];
$crew = unit_people($unit, $assign);
$open = open_problems($unit['id']);
$byTask = problems_by_task($open);
$redoIds = returned_task_ids($cl);
$review = $admin && $status === 'waiting';           // the admin checks it now
$canRedo = $review && $isToday;                       // and can send tasks back (not on a past day)
$showRedo = $status === 'returned' && $redoIds;       // which tasks were sent back
$showRedone = $review && $redoIds;                    // which tasks were done again, when it comes back

$active = (string) ($_GET['r'] ?? '');
if (!isset($unit['rooms'][$active])) {
    $active = first_open_room($unit, $prog, $mine);
}

$executor = $cl ? first_name(user_name($cl['executed_by'])) : '';
$canReopen = $status === 'waiting' && $isToday && $cl['executed_by'] === $user['id'];
$bar = $editable ? 'work' : ($review ? 'review' : null);

/** "Amina: Washroom, Kitchen. Kojo: Living room, Bedroom." or "Amina cleans every room." */
function crew_text(array $unit, array $people): string
{
    $by = [];
    foreach ($people as $code => $uid) {
        $by[$uid ?? 0][] = $unit['rooms'][$code]['name'];
    }
    if (count($by) === 1) {
        $uid = array_key_first($by);
        return $uid ? first_name(user_name($uid)) . ' cleans every room.' : 'No one is assigned.';
    }
    $parts = [];
    foreach ($by as $uid => $rooms) {
        $parts[] = ($uid ? first_name(user_name($uid)) : 'No one') . ': ' . implode(', ', $rooms) . '.';
    }
    return implode(' ', $parts);
}

/** Where a known problem stands, under its line: "Reported Mon 28 Dec. Being fixed. Martin: “The artisan comes tomorrow.”" */
function problem_status_line(array $p, string $date): string
{
    $since = substr((string) $p['reported_at'], 0, 10);
    $out = $since !== $date ? 'Reported ' . fmt_short($since) . '. ' : '';
    if ($p['status'] === 'fixing') {
        $out .= 'Being fixed.' . ($p['reply'] ? ' ' . first_name(user_name($p['replied_by'])) . ': “' . $p['reply'] . '”' : '');
    } elseif ($out !== '') {
        $out .= 'No reply yet.';
    }
    return trim($out);
}

// The band at the top: where the apartment is, and what to do next.
$crewLine = crew_text($unit, $people);
$sentBack = $status === 'returned'
    ? '<p><strong>Sent back by ' . e(user_name($cl['returned_by'])) . ' at ' . e(fmt_when($cl['returned_at'], $date)) . '</strong></p>'
      . ($cl['return_note'] !== null ? '<blockquote>' . nl2br(e($cl['return_note'])) . '</blockquote>' : '')
    : '';
if ($status === 'returned' && !$isToday) {
    $note = $sentBack . '<p>It wasn\'t sent again before the day ended.</p>';
} elseif ($status === 'returned' && $admin) {
    $redoLeft = count(array_filter($redoIds, fn($taskId) => !isset($marks[$taskId])));
    $redoText = !$redoIds ? '' : ($redoLeft
        ? ' ' . plural($redoLeft, 'task', 'tasks') . ' still to redo, marked Redo.'
        : ' The tasks to redo are done.');
    $note = $sentBack . '<p>' . e($crewLine) . $redoText . ' It comes back to you when it\'s sent again.</p>';
} elseif ($status === 'returned') {
    $note = $sentBack . '<p>' . ($redoIds ? 'Redo the tasks marked Redo, then send it again.' : 'Fix what the note says, then send it again.') . '</p>';
} elseif ($status === 'waiting' && $admin) {
    $note = $isToday
        ? '<p>' . ($redoIds ? 'Sent again after it was sent back. The redone tasks are marked. ' : '')
          . 'Check each room. Tap Redo on anything that isn\'t right and send it back, or approve it.</p>'
        : '<p>This day has passed, so it can\'t be sent back. Approve it if the cleaning was fine.</p>';
} elseif ($status === 'waiting') {
    $note = '<p>Locked until an admin checks it.</p>';
} elseif ($status === 'approved') {
    $note = '<p>Checked and approved. Nothing more to do.</p>';
} elseif (!$isToday) {
    $note = '<p>This day has passed and the apartment was never sent for checking. The list can\'t be changed now.</p>';
} elseif ($admin) {
    $note = '<p>' . e($crewLine) . ' You can check it once it\'s sent.</p>';
} elseif (!$mine) {
    $note = '<p>' . ($crew ? 'This apartment is assigned to ' . e(names_list($crew)) . '. You can look, but you can\'t tick it.' : 'No one is assigned to this apartment yet. Ask your admin.') . '</p>';
} elseif (count($mine) < count($unit['rooms'])) {
    $note = '<p>' . e($crewLine) . ' Tick your rooms as you finish each task.</p>';
} else {
    $note = '<p>Tick each task as you finish it. When all ' . $prog['total'] . ' are ticked, send it for checking.</p>';
}

$end = $isToday ? null : '<span class="date-chip">' . e(fmt_short($date)) . '</span>';
page_start($name, [
    'back'  => ['href' => $home, 'label' => ($admin && !$isToday) ? 'Week' : 'Today'],
    'end'   => $end,
    'class' => 'page-unit' . ($bar ? ' has-actionbar' : ''),
    'live'  => $editable ? null : ['sig' => day_signature($date), 'date' => $date],
]);
?>
<div class="unit" data-unit data-d="<?= e($date) ?>" data-u="<?= e($unit['id']) ?>" data-editable="<?= $editable ? '1' : '0' ?>"
     data-room="<?= e($active) ?>" data-self="<?= e($self) ?>">

  <section class="band st-<?= e($status) ?>" data-band>
    <div class="band-in">
      <p class="band-top"><span class="plate"><?= e(unit_code($unit)) ?></span><span><?= e($isToday ? 'Today, ' . date('j F') : fmt_long($date)) ?></span></p>
      <h1 class="band-title"><?= e($name) ?></h1>
      <p class="band-status"><span data-band-status><?= e(status_text($status)) ?></span>
        <span class="band-count"><b data-band-done><?= $prog['done'] ?></b> of <?= $prog['total'] ?> tasks</span></p>
      <div class="band-note">
        <?= $note ?>
        <?php if ($canReopen): ?>
          <form method="post" class="band-action">
            <?= csrf_field() ?><input type="hidden" name="action" value="reopen">
            <button class="btn btn-on-band btn-sm"><?= icon('undo', 'icon icon-sm') ?>Take it back to make changes</button>
          </form>
        <?php elseif ($status === 'approved' && $admin): ?>
          <form method="post" class="band-action">
            <?= csrf_field() ?><input type="hidden" name="action" value="unapprove">
            <button class="btn btn-on-band btn-sm"><?= icon('undo', 'icon icon-sm') ?>Undo approval</button>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <?= sheet_record($cl, $status, $date, names_list(markers($marks))) ?>

  <?php if ($open && !$editable): ?>
    <section class="section" aria-labelledby="problems-title">
      <h2 id="problems-title" class="section-title">Open problems <span class="count-badge is-bad"><?= count($open) ?></span></h2>
      <?php if ($admin): ?><p class="hint section-hint">They stay open until you mark them fixed, even after you approve the cleaning.</p><?php endif; ?>
      <ul class="pcards" role="list">
        <?php foreach ($open as $p) echo problem_card($p, $admin, $self . '#problems-title', false); ?>
      </ul>
    </section>
  <?php endif; ?>

  <div class="rooms" role="tablist" aria-label="Rooms">
    <?php foreach ($unit['rooms'] as $code => $room):
        $rp = $prog['rooms'][$code];
        $complete = $rp['done'] >= $rp['total'];
        $isMine = in_array($code, $mine, true); ?>
      <a class="room-tab<?= $complete ? ' is-complete' : '' ?><?= $rp['faults'] ? ' has-fault' : '' ?><?= $editable && !$isMine ? ' is-other' : '' ?>" role="tab" id="tab-<?= e($code) ?>"
         href="<?= e(url('unit.php', ['u' => $unit['id'], 'd' => $isToday ? null : $date, 'r' => $code])) ?>"
         data-room="<?= e($code) ?>" data-mine="<?= $isMine ? '1' : '0' ?>" data-who="<?= e($people[$code] ? first_name(user_name($people[$code])) : '') ?>"
         aria-controls="panel-<?= e($code) ?>" aria-selected="<?= $code === $active ? 'true' : 'false' ?>" tabindex="<?= $code === $active ? '0' : '-1' ?>">
        <?= icon($code, 'icon room-tab-icon') ?>
        <span class="room-tab-name"><?= e($room['name']) ?></span>
        <span class="room-tab-count" data-room-count><?= $complete ? 'Done' : "{$rp['done']}/{$rp['total']}" ?></span>
      </a>
    <?php endforeach; ?>
  </div>

  <?php foreach ($unit['rooms'] as $code => $room):
      $isMine = in_array($code, $mine, true);
      $tickable = $editable && $isMine;
      $who = $people[$code] ? first_name(user_name($people[$code])) : '';
      $groups = [];
      foreach ($room['tasks'] as $t) {
          $groups[$t['group'] ?? ''][] = $t;
      }
      $roomOnly = $editable ? room_only_problems($open, $room['id']) : []; ?>
    <section class="room-panel" role="tabpanel" id="panel-<?= e($code) ?>" aria-labelledby="tab-<?= e($code) ?>"
             data-room-panel="<?= e($code) ?>" data-room-name="<?= e($room['name']) ?>"<?= $code === $active ? '' : ' hidden' ?>>
      <?php if ($editable && !$isMine): ?>
        <p class="room-who"><?= icon('lock', 'icon icon-sm') ?><?= $who ? e("$who cleans this room. Only $who can tick it.") : 'No one is assigned to this room. Ask your admin.' ?></p>
      <?php elseif ($admin && $isToday && !in_array($status, ['waiting', 'approved'], true)): ?>
        <p class="room-who"><?= $who ? e("$who cleans this room.") : 'No one is assigned to this room. <a href="' . e(url('assign.php', ['d' => $date])) . '">Assign someone</a>' ?></p>
      <?php endif; ?>
      <?php foreach ($groups as $gname => $tasks):
          $gDone = count(array_filter($tasks, fn($t) => isset($marks[$t['id']]))); ?>
        <div class="task-group">
          <?php if ($gname !== ''): ?>
            <h2 class="group-title"><span><?= e($gname) ?></span>
              <span class="group-count" data-group-count><?= $gDone ?>/<?= count($tasks) ?></span></h2>
          <?php endif; ?>
          <ul class="tasks" role="list">
            <?php foreach ($tasks as $t):
                $m = $marks[$t['id']] ?? null;
                $state = $m['state'] ?? null;
                $pb = $byTask[$t['id']] ?? null;
                $known = $pb ? 'Known problem: ' . $pb['fault_type'] . ($pb['note'] ? '. ' . $pb['note'] : '') : '';
                $pbLine = $pb ? problem_status_line($pb, $date) : '';
                $sentBackTask = in_array($t['id'], $redoIds, true); ?>
              <li class="task<?= $state ? ' is-' . $state : '' ?><?= $showRedo && $sentBackTask ? ' is-redo' : '' ?>" data-task="<?= $t['id'] ?>"
                  data-fault-type="<?= e($m['fault_type'] ?? '') ?>" data-fault-note="<?= e($m['note'] ?? '') ?>" data-known="<?= e($known) ?>">
                <label class="task-hit">
                  <input type="checkbox" class="task-check" value="<?= $t['id'] ?>"<?= $state ? ' checked' : '' ?><?= $tickable ? '' : ' disabled' ?>>
                  <span class="tick" aria-hidden="true"><?= icon('check', 'icon tick-done') ?><?= icon('flag', 'icon tick-fault') ?></span>
                  <span class="task-text">
                    <?php if ($showRedo && $sentBackTask): ?><span class="task-tag is-redo">Redo</span><?php elseif ($showRedone && $sentBackTask): ?><span class="task-tag is-redone">Redone</span><?php endif; ?>
                    <span class="task-label"><?= e($t['label']) ?></span>
                    <span class="task-fault"><?= e($state === 'fault' ? 'Problem: ' . $m['fault_type'] . ($m['note'] ? '. ' . $m['note'] : '') : $known) ?></span>
                    <?php if ($pbLine !== ''): ?><span class="task-pstate"><?= e($pbLine) ?></span><?php endif; ?>
                  </span>
                </label>
                <?php if ($t['is_check'] && $tickable): ?>
                  <button type="button" class="task-flag" data-flag aria-label="Report a problem: <?= e($t['label']) ?>"><?= icon('flag') ?><span aria-hidden="true">Problem</span></button>
                <?php endif; ?>
                <?php if ($canRedo): ?>
                  <label class="task-redo"><input type="checkbox" name="redo[]" value="<?= $t['id'] ?>" form="f-sendback" aria-label="Redo: <?= e($t['label']) ?>"><span><?= icon('undo') ?>Redo</span></label>
                <?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endforeach; ?>

      <?php if ($roomOnly || $tickable): ?>
        <div class="room-more">
          <?php if ($roomOnly): ?>
            <h3 class="room-more-title">Other problems in the <?= e(mb_strtolower($room['name'])) ?></h3>
            <ul class="problems" role="list">
              <?php foreach ($roomOnly as $p):
                  $removable = $tickable && $p['reported_by'] === $user['id'] && $p['status'] === 'new'
                      && $p['replied_at'] === null && $cl && $p['checklist_id'] === $cl['id'];
                  $line = problem_status_line($p, $date); ?>
                <li><div>
                  <?= icon('flag', 'icon pb-icon') ?>
                  <span class="pb-main">
                    <span class="pb-what"><?= e(problem_title($p)) ?></span>
                    <span class="pb-by"><?= e(first_name(user_name($p['reported_by'])) . ', ' . fmt_when($p['reported_at'], $date)) ?></span>
                    <?php if ($line !== ''): ?><span class="pb-reply"><?= e($line) ?></span><?php endif; ?>
                  </span>
                  <?php if ($removable): ?>
                    <button type="button" class="btn btn-quiet btn-sm btn-danger-text pb-remove" data-problem-remove="<?= (int) $p['id'] ?>">Remove</button>
                  <?php endif; ?>
                </div></li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
          <?php if ($tickable): ?>
            <button type="button" class="btn btn-secondary btn-sm report-more" data-report-room="<?= e($code) ?>" data-room-label="<?= e(mb_strtolower($room['name'])) ?>">
              <?= icon('flag', 'icon icon-sm') ?>Something else wrong in the <?= e(mb_strtolower($room['name'])) ?>?</button>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </section>
  <?php endforeach; ?>

  <?php if ($bar === 'work'): ?>
    <div class="actionbar" data-actionbar>
      <p class="ab-info" data-ab-info<?= $allDone ? ' hidden' : '' ?>></p>
      <a class="btn btn-secondary" data-ab-next href="#" hidden></a>
      <button type="button" class="btn btn-primary btn-grow btn-lg" data-ab-send data-open="dlg-send"<?= $allDone ? '' : ' hidden' ?>><?= icon('send') ?>Send for checking</button>
    </div>
  <?php elseif ($bar === 'review'): ?>
    <div class="actionbar" data-review>
      <?php if ($canRedo): ?>
        <p class="ab-info" data-redo-info hidden></p>
        <button type="button" class="btn btn-secondary" data-open="dlg-sendback" data-sendback><?= icon('undo') ?><span>Send back</span></button>
      <?php else: ?>
        <p class="ab-info">Too late to send back.</p>
      <?php endif; ?>
      <form method="post" class="btn-grow" data-approve>
        <?= csrf_field() ?><input type="hidden" name="action" value="approve">
        <button class="btn btn-ok btn-block btn-lg"><?= icon('check') ?>Approve</button>
      </form>
    </div>
  <?php endif; ?>
</div>

<?php if ($bar === 'work'): ?>
  <dialog id="dlg-send" class="sheet" aria-labelledby="dlg-send-title">
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action" value="send">
      <h2 id="dlg-send-title">Send <?= e($name) ?> for checking?</h2>
      <p>All <?= $prog['total'] ?> tasks are ticked.<span data-send-faults></span></p>
      <dl class="facts">
        <div><dt>Sent by</dt><dd><?= e($user['name']) ?></dd></div>
        <div><dt>Time</dt><dd>Now</dd></div>
      </dl>
      <p class="hint">The list locks until an admin checks it. You can take it back before then.</p>
      <div class="sheet-actions">
        <button type="button" class="btn btn-secondary" data-close>Not yet</button>
        <button class="btn btn-primary btn-grow"><?= icon('send') ?>Send for checking</button>
      </div>
    </form>
  </dialog>
<?php elseif ($canRedo): ?>
  <dialog id="dlg-sendback" class="sheet" aria-labelledby="dlg-sendback-title">
    <form method="post" id="f-sendback">
      <?= csrf_field() ?><input type="hidden" name="action" value="sendback">
      <h2 id="dlg-sendback-title">Send <?= e($name) ?> back?</h2>
      <p data-redo-none>Tap Redo on each task that isn't right, so <?= e($executor ?: 'the housekeeper') ?> knows exactly what to do again. Or write what needs fixing.</p>
      <div data-redo-some hidden>
        <p><strong data-redo-count></strong> to do again. <?= e($executor ?: 'The housekeeper') ?> sees them unticked and marked Redo.</p>
        <ul class="redo-list" role="list" data-redo-list></ul>
      </div>
      <label class="field"><span data-note-label>What needs fixing?</span>
        <textarea name="note" rows="3" maxlength="500" required placeholder="For example: the mirror still has marks"></textarea></label>
      <div class="sheet-actions">
        <button type="button" class="btn btn-secondary" data-close>Cancel</button>
        <button class="btn btn-danger btn-grow"><?= icon('undo') ?>Send back</button>
      </div>
    </form>
  </dialog>
<?php endif; ?>

<?php if ($editable): ?>
  <dialog id="dlg-fault" class="sheet" aria-labelledby="dlg-fault-title">
    <form data-fault-form>
      <h2 id="dlg-fault-title">Report a problem</h2>
      <p class="dlg-task" data-fault-task></p>
      <fieldset class="chips">
        <legend>What's wrong?</legend>
        <?php foreach (FAULT_TYPES as $ft): ?>
          <label class="chip"><input type="radio" name="fault_type" value="<?= e($ft) ?>"><span><?= e($ft) ?></span></label>
        <?php endforeach; ?>
      </fieldset>
      <label class="field"><span data-fault-note-label>Details (optional)</span>
        <textarea name="note" rows="2" maxlength="300" placeholder="For example: no hot water"></textarea></label>
      <p class="hint" data-fault-hint></p>
      <div class="sheet-actions">
        <button type="button" class="btn btn-quiet btn-danger-text" data-fault-remove hidden>Remove problem</button>
        <button type="button" class="btn btn-secondary" data-close>Cancel</button>
        <button class="btn btn-primary btn-grow" data-fault-save disabled>Save problem</button>
      </div>
    </form>
  </dialog>
<?php endif;

page_end();
