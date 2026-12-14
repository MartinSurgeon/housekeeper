<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

/*
 * Assign.
 *   assign.php          the usual rota in words, and who is on each of the next 7 days
 *   assign.php?d=DATE   change one day only (someone is off); the rota continues after
 * The rota itself is edited on rota.php.
 */
$user = require_admin();
$today = today();
$lastDay = add_days($today, 27);
$staff = housekeepers();

/** "today", "tomorrow" or "Tue 15 Dec". */
function day_word(string $d): string
{
    return match ($d) {
        today()             => 'today',
        add_days(today(), 1) => 'tomorrow',
        default             => fmt_short($d),
    };
}

$d = (string) ($_GET['d'] ?? $_POST['d'] ?? '');

// ---------- One day ----------
if ($d !== '') {
    if (!is_ymd($d) || $d < $today || $d > $lastDay) {
        flash('Choose a day from today to ' . fmt_short($lastDay) . '.', 'error');
        redirect('assign.php');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        if (($_POST['action'] ?? '') === 'reset') {
            reset_day($d);
            flash(ucfirst(day_word($d)) . ' follows the usual rota again.');
        } else {
            $own = save_day($d, read_assign_fields($_POST['a'] ?? []), $user['id']);
            flash($own
                ? 'Saved. Changed for ' . day_word($d) . ' only. The usual rota continues after.'
                : 'Saved. ' . ucfirst(day_word($d)) . ' follows the usual rota.');
        }
        redirect($d === $today ? 'index.php' : 'assign.php');
    }

    $changed = day_changed($d);
    $map = assignments_for($d);
    $statuses = [];
    if ($d === $today) {
        foreach (day_data($d) as $id => $row) {
            $statuses[$id] = checklist_status($row['cl'], progress(units()[$id], $row['marks'])['done']);
        }
    }
    $title = ucfirst(day_word($d));
    page_start($title, ['nav' => 'assign', 'back' => ['href' => 'assign.php', 'label' => 'Assign'], 'class' => 'has-cta']);
    ?>
    <div class="page-head">
      <h1 class="page-title"><?= e($title) ?><?php if ($d === $today || $d === add_days($today, 1)): ?> <small><?= e(fmt_short($d)) ?></small><?php endif; ?></h1>
    </div>
    <?php if (!$staff): ?>
      <section class="empty">
        <h2>No housekeepers yet</h2>
        <p>Add your housekeepers and their phone numbers first.</p>
        <a class="btn btn-primary" href="staff.php?new=1"><?= icon('plus') ?>Add a person</a>
      </section>
    <?php page_end(); exit; endif; ?>

    <?php if ($changed): ?>
      <div class="note is-changed">
        <p><strong>Changed for this day only.</strong> The usual rota continues the day after.</p>
        <form method="post">
          <?= csrf_field() ?><input type="hidden" name="d" value="<?= e($d) ?>"><input type="hidden" name="action" value="reset">
          <button class="btn btn-secondary btn-sm"><?= icon('undo', 'icon icon-sm') ?>Use the usual rota</button>
        </form>
      </div>
    <?php else: ?>
      <p class="page-sub">This day follows the usual rota. Change it here when someone is off. It changes this day only.</p>
    <?php endif; ?>

    <form method="post" class="assign" data-assign>
      <?= csrf_field() ?>
      <input type="hidden" name="d" value="<?= e($d) ?>">
      <?= assign_fields($staff, $map, 'a', $statuses) ?>
      <div class="cta-bar">
        <button class="btn btn-primary btn-lg btn-block"><?= icon('check') ?>Save for <?= e(day_word($d)) ?></button>
      </div>
    </form>
    <?php
    page_end();
    exit;
}

// ---------- Overview ----------
$rota = rota_on($today);
$planned = rotas_planned($today);
$summary = $rota ? rota_summary(rota_week($rota['id'])) : null;
$days = [];
for ($i = 0; $i < 7; $i++) {
    $day = add_days($today, $i);
    $days[$day] = ['map' => assignments_for($day), 'changed' => day_changed($day)];
}

page_start('Assign', ['nav' => 'assign']);
?>
<div class="page-head">
  <h1 class="page-title">Assign</h1>
</div>
<p class="page-sub">Set the usual rota once. It repeats every week by itself. Change a single day only when someone is off.</p>

<section class="section" aria-labelledby="rota-title">
  <div class="section-head">
    <h2 id="rota-title" class="section-title">Usual rota</h2>
    <?php if ($rota): ?><a class="btn btn-secondary btn-sm" href="rota.php">Change</a><?php endif; ?>
  </div>

  <?php if (!$rota): ?>
    <div class="empty">
      <h2>No usual rota yet</h2>
      <p>Set who cleans what once. It repeats every week, so you don't have to assign every day.</p>
      <a class="btn btn-primary" href="rota.php"><?= icon('assign') ?>Set the usual rota</a>
    </div>
  <?php else: ?>
    <p class="hint">In use since <?= e(fmt_short($rota['starts_on'])) ?>.</p>
    <?php if ($summary['people']): ?>
      <ul class="duty" role="list">
        <?php foreach ($summary['people'] as $uid => $lines): ?>
          <li>
            <span class="duty-name"><?= e(user_name($uid)) ?></span>
            <?php foreach ($lines as $line): ?><span class="duty-what"><?= e($line) ?></span><?php endforeach; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <?php if ($summary['gaps']): ?>
      <div class="gaps">
        <p><strong>No one assigned</strong></p>
        <ul role="list"><?php foreach ($summary['gaps'] as $line): ?><li><?= e($line) ?></li><?php endforeach; ?></ul>
      </div>
    <?php endif; ?>
  <?php endif; ?>

  <?php foreach ($planned as $p): ?>
    <div class="plan">
      <p><strong>New rota from <?= e(fmt_long($p['starts_on'])) ?>.</strong> It takes over by itself that day.</p>
      <div class="plan-actions">
        <a class="btn btn-secondary btn-sm" href="<?= e(url('rota.php', ['plan' => $p['id']])) ?>">Open</a>
        <form method="post" action="rota.php">
          <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $p['id'] ?>">
          <button class="btn btn-quiet btn-danger-text btn-sm">Remove</button>
        </form>
      </div>
    </div>
  <?php endforeach; ?>
  <?php if ($rota && !$planned): ?>
    <p class="hint">Duties change next month? <a href="rota.php?new=1">Plan a new rota</a> with a start date.</p>
  <?php endif; ?>
</section>

<section class="section" aria-labelledby="days-title">
  <h2 id="days-title" class="section-title">Next 7 days</h2>
  <p class="hint">Open a day to change it for that day only.</p>
  <ul class="days" role="list">
    <?php foreach ($days as $day => $info): ?>
      <li>
        <a class="day-row" href="<?= e(url('assign.php', ['d' => $day])) ?>">
          <span class="day-when"><b><?= e(date('D j', strtotime($day))) ?></b>
            <small><?= $day === $today ? 'Today' : ($day === add_days($today, 1) ? 'Tomorrow' : e(date('M', strtotime($day)))) ?></small></span>
          <span class="day-units">
            <?php foreach (units() as $unit):
                $who = names_list(unit_people($unit, $info['map'])); ?>
              <span class="day-unit"><span class="plate plate-sm"><?= e(unit_code($unit)) ?></span><span class="<?= $who === '' ? 'is-none' : '' ?>"><?= e($who !== '' ? $who : 'No one') ?></span></span>
            <?php endforeach; ?>
          </span>
          <?php if ($info['changed']): ?><span class="day-tag">Changed</span><?php endif; ?>
          <?= icon('next', 'icon chevron') ?>
        </a>
      </li>
    <?php endforeach; ?>
  </ul>
  <form method="get" class="day-pick">
    <label class="field"><span>Another day</span>
      <input type="date" name="d" min="<?= e(add_days($today, 7)) ?>" max="<?= e($lastDay) ?>" required></label>
    <button class="btn btn-secondary">Open</button>
  </form>
</section>
<?php
page_end();
