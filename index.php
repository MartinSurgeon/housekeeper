<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

/*
 * Today: the status board. One tile per apartment, coloured by where it is:
 * not started, cleaning, sent back, waiting for check, approved.
 * Housekeepers see only the apartments assigned to them, and the problems they reported.
 * Admins see all four, what is still waiting from earlier days, and the open problems.
 */
$user = require_login();
$admin = is_admin($user);
$date = today();
$units = units();
$day = day_data($date);
$assign = assignments_for($date);
$open = open_problems();
$openCount = problem_counts($open);

$rows = [];
$count = ['new' => 0, 'progress' => 0, 'returned' => 0, 'waiting' => 0, 'approved' => 0];
$unassigned = [];
foreach ($units as $id => $unit) {
    $mine = $admin ? [] : my_rooms($unit, $assign, $user['id']);
    if (!$admin && !$mine) {
        continue;
    }
    $cl = $day[$id]['cl'];
    $marks = $day[$id]['marks'];
    $prog = progress($unit, $marks);
    $status = checklist_status($cl, $prog['done']);
    $people = unit_people($unit, $assign);
    $redo = $status === 'returned' ? $day[$id]['redo'] : [];
    $count[$status]++;
    $rows[$id] = [
        'unit'      => $unit,
        'cl'        => $cl,
        'marks'     => $marks,
        'prog'      => $prog,
        'status'    => $status,
        'people'    => $people,
        // A housekeeper sharing an apartment sees which rooms are theirs.
        'mine'      => (!$admin && count($mine) < count($unit['rooms'])) ? array_map(fn($c) => $unit['rooms'][$c]['name'], $mine) : null,
        'problems'  => $openCount[$id] ?? 0,
        'redo'      => count($redo),
        'redo_left' => count(array_filter($redo, fn($taskId) => !isset($marks[$taskId]))),
    ];
    if ($admin && !$people && !in_array($status, ['waiting', 'approved'], true)) {
        $unassigned[] = $unit['name'];
    }
}
$total = count($rows);

// Sent on an earlier day and never checked: it would otherwise get lost.
$earlier = [];
if ($admin) {
    foreach (q("SELECT * FROM checklists WHERE status = 'completed' AND work_date BETWEEN ? AND ? ORDER BY work_date DESC, unit_id",
        [add_days($date, -7), add_days($date, -1)]) as $row) {
        $row = normalise_checklist($row);
        if (isset($units[$row['unit_id']])) {
            $earlier[] = $row;
        }
    }
}
$newProblems = count(array_filter($open, fn($p) => $p['status'] === 'new'));

// The problems a housekeeper reported: open ones, and ones fixed in the last two days.
$myReports = $admin ? [] : problems_where("p.reported_by = ? AND (p.status <> 'fixed' OR p.fixed_at >= ?)",
    [$user['id'], add_days($date, -2) . ' 00:00:00'], "p.status = 'fixed', p.status = 'fixing', p.reported_at DESC");

// The one action that gets the big button.
$next = null;
foreach ($admin ? ['waiting'] : ['returned', 'progress', 'new'] as $want) {
    foreach ($rows as $id => $r) {
        if ($r['status'] === $want) {
            $next = $id;
            break 2;
        }
    }
}
$cta = null;
if ($admin) {
    $parts = [];
    if (!$assign && !rota_on($date)) {
        $parts[] = 'No usual rota yet. Set it once and it repeats every week, so you don\'t assign every day.';
        $cta = ['rota.php', 'Set the usual rota', 'assign'];
    } elseif (!$assign) {
        $parts[] = 'No one is assigned today. Housekeepers can start once you assign them.';
        $cta = [url('assign.php', ['d' => $date]), 'Assign today', 'assign'];
    } elseif ($next) {
        $parts[] = plural($count['waiting'], 'apartment is', 'apartments are') . ' waiting for your check.';
        $cta = [url('unit.php', ['u' => $next]), 'Check ' . $rows[$next]['unit']['name'], 'check'];
    } elseif ($count['approved'] === $total) {
        $parts[] = "All $total apartments are approved.";
    } else {
        $parts[] = 'Nothing to check yet. Apartments show here when a housekeeper sends them.';
    }
    if ($earlier) {
        $parts[] = plural(count($earlier), 'apartment', 'apartments') . ' from earlier days still '
            . (count($earlier) === 1 ? 'needs' : 'need') . ' checking.';
        $first = $earlier[0];
        $cta ??= [url('unit.php', ['u' => $first['unit_id'], 'd' => $first['work_date']]),
            'Check ' . $units[$first['unit_id']]['name'] . ', ' . fmt_short($first['work_date']), 'check'];
    }
    if ($newProblems) {
        $parts[] = plural($newProblems, 'new problem needs', 'new problems need') . ' a reply.';
        $cta ??= ['problems.php', 'Reply to ' . plural($newProblems, 'problem', 'problems'), 'flag'];
    }
    if ($unassigned && $assign) {
        $parts[] = names_list_text($unassigned) . (count($unassigned) === 1 ? ' has' : ' have') . ' no one assigned.';
        $cta ??= [url('assign.php', ['d' => $date]), 'Assign ' . (count($unassigned) === 1 ? $unassigned[0] : count($unassigned) . ' apartments'), 'assign'];
    }
    $summary = implode(' ', $parts);
} elseif ($total === 0) {
    $summary = '';
} else {
    $left = $total - $count['waiting'] - $count['approved'];
    if ($count['returned'] > 0) {
        $summary = $count['returned'] === 1
            ? $rows[$next]['unit']['name'] . ' was sent back. Fix it first.'
            : $count['returned'] . ' apartments were sent back. Fix them first.';
    } elseif ($left > 0) {
        $summary = plural($left, 'apartment', 'apartments') . ' to clean today.';
    } else {
        $summary = 'All your apartments are sent for checking. Well done.';
    }
    if ($next) {
        $verb = ['returned' => 'Fix', 'progress' => 'Continue', 'new' => 'Start'][$rows[$next]['status']];
        $cta = [url('unit.php', ['u' => $next]), $verb . ' ' . $rows[$next]['unit']['name'], null];
    }
}

// Housekeepers see what is coming tomorrow, so they know their duty continues.
$tomorrowText = '';
if (!$admin) {
    $tomorrow = assignments_for(add_days($date, 1));
    $mineTomorrow = [];
    foreach ($units as $unit) {
        if (my_rooms($unit, $tomorrow, $user['id'])) {
            $mineTomorrow[] = $unit['name'];
        }
    }
    if ($mineTomorrow) {
        $tomorrowText = 'Tomorrow you\'re on ' . names_list_text($mineTomorrow) . '.';
    }
}

/** "Standard", "Standard and Executive", "A, B and C" for plain names. */
function names_list_text(array $names): string
{
    if (count($names) < 2) {
        return $names[0] ?? '';
    }
    $last = array_pop($names);
    return implode(', ', $names) . ' and ' . $last;
}

page_start('Today', [
    'nav'   => 'today',
    'class' => $cta ? 'has-cta' : '',
    'live'  => ['sig' => day_signature($date), 'date' => $date],
]);
?>
<h1 class="dayhead"><span class="dayhead-weekday"><?= e(date('l')) ?></span> <?= e(date('j F')) ?></h1>

<?php if (!$admin && $total === 0): ?>
  <section class="empty">
    <h2>No apartments for you yet</h2>
    <p>Your admin hasn't given you any apartments today. This page updates by itself when they do.</p>
  </section>
<?php else: ?>
  <p class="dayhead-sum"><?= e($summary) ?></p>

  <ul class="board" role="list">
    <?php foreach ($rows as $id => $r) echo unit_tile($r, $admin, $id === $next); ?>
  </ul>
<?php endif; ?>
<?php if ($tomorrowText): ?><p class="next-day"><?= icon('week', 'icon icon-sm') ?><?= e($tomorrowText) ?></p><?php endif; ?>

<?php if ($earlier): ?>
  <section class="section" aria-labelledby="earlier-title">
    <h2 id="earlier-title" class="section-title">Still to check <span class="count-badge"><?= count($earlier) ?></span></h2>
    <p class="hint section-hint">Sent on an earlier day and never checked.</p>
    <ul class="rowlist" role="list">
      <?php foreach ($earlier as $row): $u = $units[$row['unit_id']]; ?>
        <li><a href="<?= e(url('unit.php', ['u' => $u['id'], 'd' => $row['work_date']])) ?>">
          <span class="plate plate-sm"><?= e(unit_code($u)) ?></span>
          <span class="pb-main">
            <span class="pb-what"><?= e($u['name'] . ', ' . fmt_short($row['work_date'])) ?></span>
            <span class="pb-by">Sent <?= e(fmt_when($row['completed_at'], $row['work_date'])) ?> by <?= e(first_name(user_name($row['executed_by']))) ?></span>
          </span>
          <?= icon('next', 'icon chevron') ?>
        </a></li>
      <?php endforeach; ?>
    </ul>
  </section>
<?php endif; ?>

<?php if ($admin && $open): ?>
  <section class="section" aria-labelledby="problems-title">
    <div class="section-head">
      <h2 id="problems-title" class="section-title">Problems<?php if ($newProblems): ?> <span class="count-badge is-bad"><?= $newProblems ?> new</span><?php endif; ?></h2>
      <a class="btn btn-secondary btn-sm" href="problems.php">All problems</a>
    </div>
    <ul class="rowlist" role="list">
      <?php foreach ($open as $p) echo problem_row($p, 'problems.php#problem-' . $p['id']); ?>
    </ul>
  </section>
<?php elseif ($admin): ?>
  <p class="hint section-link"><a href="problems.php">No open problems. See the ones fixed lately.</a></p>
<?php endif; ?>

<?php if ($myReports): ?>
  <section class="section" aria-labelledby="reports-title">
    <h2 id="reports-title" class="section-title">Problems you reported</h2>
    <ul class="rowlist" role="list">
      <?php foreach ($myReports as $p) echo problem_row($p, url('unit.php', ['u' => $p['unit_id'], 'r' => $p['room']['code']]), true); ?>
    </ul>
  </section>
<?php endif; ?>

<?php if ($cta): ?>
  <div class="cta-bar">
    <a class="btn btn-primary btn-lg btn-block" href="<?= e($cta[0]) ?>"><?= $cta[2] ? icon($cta[2]) : '' ?><?= e($cta[1]) ?></a>
  </div>
<?php endif;

page_end();
