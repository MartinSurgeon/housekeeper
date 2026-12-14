<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

/*
 * One apartment on one day.
 * Housekeepers tick the rooms assigned to them and send the apartment for checking.
 * Admins don't tick: they approve the apartment or send it back with a note.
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
    $note = trim((string) ($_POST['note'] ?? ''));
    $pdo = db();
    $pdo->beginTransaction();
    $cl = ensure_checklist($unit['id'], $date);
    $cl = normalise_checklist(q('SELECT * FROM checklists WHERE id = ? FOR UPDATE', [$cl['id']])->fetch());
    $prog = progress($unit, marks_for($cl));
    $now = now();
    $msg = $err = null;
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
            if (!$admin) {
                $err = 'Only an admin can send an apartment back.';
            } elseif (!in_array($cl['status'], ['completed', 'approved'], true)) {
                $err = "$name isn't waiting for check any more. Reload to see the latest.";
            } elseif ($note === '') {
                $err = 'Write what needs fixing, so the housekeeper knows what to do.';
            } else {
                $who = first_name(user_name($cl['executed_by']));
                q("UPDATE checklists SET status = 'open', return_note = ?, returned_by = ?, returned_at = ?,
                   executed_by = NULL, checked_by = NULL, checked_at = NULL, completed_at = NULL, updated_at = ? WHERE id = ?",
                    [mb_substr($note, 0, 500), $user['id'], $now, $now, $cl['id']]);
                $msg = "$name sent back" . ($who ? " to $who." : '.');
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
    log_activity($cl['id'], $user['id'], $action, null, $action === 'sendback' ? mb_substr($note, 0, 500) : null);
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
$problems = problems_of($unit, $marks);
$crew = unit_people($unit, $assign);

$active = (string) ($_GET['r'] ?? '');
if (!isset($unit['rooms'][$active])) {
    $active = first_open_room($unit, $prog, $mine);
}

$executor = $cl ? first_name(user_name($cl['executed_by'])) : '';
$canReopen = $status === 'waiting' && $isToday && $cl['executed_by'] === $user['id'];
$bar = $editable ? 'work' : (($status === 'waiting' && $admin) ? 'review' : null);
$hasChecks = false;
foreach ($unit['rooms'] as $code => $r) {
    foreach ($r['tasks'] as $t) {
        $hasChecks = $hasChecks || ($t['is_check'] && in_array($code, $mine, true));
    }
}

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

// The band at the top: where the apartment is, and what to do next.
$crewLine = crew_text($unit, $people);
if ($status === 'returned') {
    $note = '<p><strong>Sent back by ' . e(user_name($cl['returned_by'])) . ' at ' . e(fmt_when($cl['returned_at'], $date)) . '</strong></p>'
        . '<blockquote>' . nl2br(e($cl['return_note'])) . '</blockquote>'
        . '<p>' . ($admin ? e($crewLine) . ' They fix it, then send it again.' : 'Fix this, then send it again.') . '</p>';
} elseif ($status === 'waiting') {
    $note = $admin
        ? '<p>Look through each room, then approve it or send it back with a note.</p>'
        : '<p>Locked until an admin checks it.</p>';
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

  <?php if ($problems && !$editable): ?>
    <section class="section" aria-labelledby="problems-title">
      <h2 id="problems-title" class="section-title"><?= e(plural(count($problems), 'problem', 'problems')) ?> reported</h2>
      <ul class="problems" role="list">
        <?php foreach ($problems as $pb): $m = $pb['mark']; ?>
          <li><div>
            <?= icon('flag', 'icon pb-icon') ?>
            <span class="pb-main">
              <span class="pb-what"><?= e($m['fault_type']) ?>: <?= e($pb['task']['label']) ?></span>
              <?php if ($m['note']): ?><span class="pb-note">“<?= e($m['note']) ?>”</span><?php endif; ?>
              <span class="pb-by"><?= e($pb['room']['name'] . ', ' . first_name(user_name($m['user_id'])) . ' at ' . fmt_when($m['marked_at'], $date)) ?></span>
            </span>
          </div></li>
        <?php endforeach; ?>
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
      } ?>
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
                $state = $m['state'] ?? null; ?>
              <li class="task<?= $state ? ' is-' . $state : '' ?>" data-task="<?= $t['id'] ?>"
                  data-fault-type="<?= e($m['fault_type'] ?? '') ?>" data-fault-note="<?= e($m['note'] ?? '') ?>">
                <label class="task-hit">
                  <input type="checkbox" class="task-check" value="<?= $t['id'] ?>"<?= $state ? ' checked' : '' ?><?= $tickable ? '' : ' disabled' ?>>
                  <span class="tick" aria-hidden="true"><?= icon('check', 'icon tick-done') ?><?= icon('flag', 'icon tick-fault') ?></span>
                  <span class="task-text">
                    <span class="task-label"><?= e($t['label']) ?></span>
                    <span class="task-fault"><?php if ($state === 'fault'): ?>Problem: <?= e($m['fault_type']) ?><?= $m['note'] ? '. ' . e($m['note']) : '' ?><?php endif; ?></span>
                  </span>
                </label>
                <?php if ($t['is_check'] && $tickable): ?>
                  <button type="button" class="task-flag" data-flag aria-label="Report a problem: <?= e($t['label']) ?>"><?= icon('flag') ?><span aria-hidden="true">Problem</span></button>
                <?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endforeach; ?>
    </section>
  <?php endforeach; ?>

  <?php if ($bar === 'work'): ?>
    <div class="actionbar" data-actionbar>
      <p class="ab-info" data-ab-info<?= $allDone ? ' hidden' : '' ?>></p>
      <a class="btn btn-secondary" data-ab-next href="#" hidden></a>
      <button type="button" class="btn btn-primary btn-grow btn-lg" data-ab-send data-open="dlg-send"<?= $allDone ? '' : ' hidden' ?>><?= icon('send') ?>Send for checking</button>
    </div>
  <?php elseif ($bar === 'review'): ?>
    <div class="actionbar">
      <button type="button" class="btn btn-secondary" data-open="dlg-sendback"><?= icon('undo') ?>Send back</button>
      <form method="post" class="btn-grow">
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
<?php elseif ($bar === 'review'): ?>
  <dialog id="dlg-sendback" class="sheet" aria-labelledby="dlg-sendback-title">
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action" value="sendback">
      <h2 id="dlg-sendback-title">Send <?= e($name) ?> back?</h2>
      <p><?= e($executor ?: 'The housekeeper') ?> sees your note at the top of the apartment and fixes it.</p>
      <label class="field"><span>What needs fixing?</span>
        <textarea name="note" rows="3" maxlength="500" required placeholder="For example: the mirror still has marks"></textarea></label>
      <div class="sheet-actions">
        <button type="button" class="btn btn-secondary" data-close>Cancel</button>
        <button class="btn btn-danger btn-grow"><?= icon('undo') ?>Send back</button>
      </div>
    </form>
  </dialog>
<?php endif; ?>

<?php if ($editable && $hasChecks): ?>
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
      <label class="field"><span>Details (optional)</span>
        <textarea name="note" rows="2" maxlength="300" placeholder="For example: no hot water"></textarea></label>
      <p class="hint">The task counts as done. Your admin sees the problem when they check.</p>
      <div class="sheet-actions">
        <button type="button" class="btn btn-quiet btn-danger-text" data-fault-remove hidden>Remove problem</button>
        <button type="button" class="btn btn-secondary" data-close>Cancel</button>
        <button class="btn btn-primary btn-grow" data-fault-save disabled>Save problem</button>
      </div>
    </form>
  </dialog>
<?php endif;

page_end();
