<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

/*
 * Today: the status board. One tile per apartment, coloured by where it is:
 * not started, cleaning, sent back, waiting for check, approved.
 * Housekeepers see only the apartments assigned to them. Admins see all four.
 */
$user = require_login();
$admin = is_admin($user);
$date = today();
$units = units();
$day = day_data($date);
$assign = assignments_for($date);

$rows = [];
$count = ['new' => 0, 'progress' => 0, 'returned' => 0, 'waiting' => 0, 'approved' => 0];
$problems = [];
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
    $count[$status]++;
    $rows[$id] = [
        'unit'   => $unit,
        'cl'     => $cl,
        'marks'  => $marks,
        'prog'   => $prog,
        'status' => $status,
        'people' => $people,
        // A housekeeper sharing an apartment sees which rooms are theirs.
        'mine'   => (!$admin && count($mine) < count($unit['rooms'])) ? array_map(fn($c) => $unit['rooms'][$c]['name'], $mine) : null,
    ];
    if ($admin) {
        array_push($problems, ...problems_of($unit, $marks));
        if (!$people && !in_array($status, ['waiting', 'approved'], true)) {
            $unassigned[] = $unit['name'];
        }
    }
}
$total = count($rows);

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
    if (!$assign && !rota_on($date)) {
        $summary = 'No usual rota yet. Set it once and it repeats every week, so you don\'t assign every day.';
        $cta = ['rota.php', 'Set the usual rota', 'assign'];
    } elseif (!$assign) {
        $summary = 'No one is assigned today. Housekeepers can start once you assign them.';
        $cta = [url('assign.php', ['d' => $date]), 'Assign today', 'assign'];
    } elseif ($next) {
        $summary = plural($count['waiting'], 'apartment is', 'apartments are') . ' waiting for your check.';
        $cta = [url('unit.php', ['u' => $next]), 'Check ' . $rows[$next]['unit']['name'], 'check'];
    } elseif ($count['approved'] === $total) {
        $summary = "All $total apartments are approved.";
    } else {
        $summary = 'Nothing to check yet. Apartments show here when a housekeeper sends them.';
    }
    if ($unassigned && $assign) {
        $summary .= ' ' . names_list_text($unassigned) . (count($unassigned) === 1 ? ' has' : ' have') . ' no one assigned.';
        $cta ??= [url('assign.php', ['d' => $date]), 'Assign ' . (count($unassigned) === 1 ? $unassigned[0] : count($unassigned) . ' apartments'), 'assign'];
    }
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

<?php if ($problems): ?>
  <section class="section" aria-labelledby="problems-title">
    <h2 id="problems-title" class="section-title">Problems today <span class="count-badge is-bad"><?= count($problems) ?></span></h2>
    <ul class="problems" role="list">
      <?php foreach ($problems as $pb): $m = $pb['mark']; ?>
        <li>
          <a href="<?= e(url('unit.php', ['u' => $pb['unit']['id'], 'r' => $pb['room']['code']])) ?>">
            <span class="plate plate-sm"><?= e(unit_code($pb['unit'])) ?></span>
            <span class="pb-main">
              <span class="pb-what"><?= e($m['fault_type']) ?>: <?= e($pb['task']['label']) ?></span>
              <?php if ($m['note']): ?><span class="pb-note">“<?= e($m['note']) ?>”</span><?php endif; ?>
              <span class="pb-by"><?= e($pb['room']['name'] . ', ' . first_name(user_name($m['user_id'])) . ' at ' . fmt_when($m['marked_at'], $date)) ?></span>
            </span>
          </a>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
<?php endif; ?>

<?php if ($cta): ?>
  <div class="cta-bar">
    <a class="btn btn-primary btn-lg btn-block" href="<?= e($cta[0]) ?>"><?= $cta[2] ? icon($cta[2]) : '' ?><?= e($cta[1]) ?></a>
  </div>
<?php endif;

page_end();
