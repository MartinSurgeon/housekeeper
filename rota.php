<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

/*
 * The usual rota: who cleans what, every week. It continues by itself.
 *   rota.php           change the rota (from today, or from a later date)
 *   rota.php?new=1     plan a new rota, starting the 1st of next month by default
 *   rota.php?plan=ID   open a planned rota
 */
$user = require_admin();
$today = today();
$staff = housekeepers();
$nextMonday = add_days(monday_of($today), 7);
$nextMonth = date('Y-m-01', strtotime('first day of next month', strtotime($today)));
$maxStart = add_days($today, 366);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'delete') {
        $plan = rota_by_id((int) ($_POST['id'] ?? 0));
        if (!$plan || $plan['starts_on'] <= $today) {
            flash('Only a rota that hasn\'t started yet can be removed.', 'error');
        } else {
            q('DELETE FROM rotas WHERE id = ?', [$plan['id']]);
            flash('Planned rota removed. The current rota continues.');
        }
        redirect('assign.php');
    }

    $starts = (string) ($_POST['starts'] ?? '');
    if (!is_ymd($starts) || $starts < $today || $starts > $maxStart) {
        flash('Choose a start date from today onwards.', 'error');
        redirect('rota.php');
    }
    $week = [];
    $same = ($_POST['mode'] ?? 'same') !== 'days';
    for ($wd = 1; $wd <= 7; $wd++) {
        $week[$wd] = read_assign_fields($_POST['w' . ($same ? 1 : $wd)] ?? []);
    }
    save_rota($starts, $week, $user['id']);
    flash($starts === $today
        ? 'Saved. This rota starts today and repeats every week.'
        : 'Saved. This rota starts ' . fmt_long($starts) . '. Until then, the current rota continues.');
    redirect('assign.php');
}

// What the form starts with.
$plan = isset($_GET['plan']) ? rota_by_id((int) $_GET['plan']) : null;
if ($plan && $plan['starts_on'] <= $today) {
    $plan = null;
}
$current = rota_on($today);
$source = $plan ?? $current;
if ($source) {
    $week = rota_week($source['id']);
} else {
    $week = array_fill_keys(range(1, 7), assignments_for($today));
}
$uniform = week_is_uniform($week);
$starts = $plan['starts_on'] ?? (isset($_GET['new']) ? $nextMonth : $today);
$title = $plan ? 'Planned rota' : (isset($_GET['new']) ? 'New rota' : 'Usual rota');

page_start($title, ['nav' => 'assign', 'back' => ['href' => 'assign.php', 'label' => 'Assign'], 'class' => 'has-cta']);
?>
<div class="page-head">
  <h1 class="page-title"><?= e($title) ?></h1>
</div>
<p class="page-sub">Who cleans what each week. It repeats by itself until you change it.</p>

<?php if (!$staff): ?>
  <section class="empty">
    <h2>No housekeepers yet</h2>
    <p>Add your housekeepers and their phone numbers first. Then come back to set the rota.</p>
    <a class="btn btn-primary" href="staff.php?new=1"><?= icon('plus') ?>Add a person</a>
  </section>
<?php page_end(); exit; endif; ?>

<form method="post" class="rota assign" data-assign data-rota data-uniform="<?= $uniform ? '1' : '0' ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save">

  <div class="field">
    <label for="starts">Starts</label>
    <input id="starts" type="date" name="starts" value="<?= e($starts) ?>" min="<?= e($today) ?>" max="<?= e($maxStart) ?>" required>
    <div class="quick-dates">
      <button type="button" class="chip-btn" data-set-date="<?= e($today) ?>">Today</button>
      <button type="button" class="chip-btn" data-set-date="<?= e($nextMonday) ?>">Next Monday, <?= e(date('j M', strtotime($nextMonday))) ?></button>
      <button type="button" class="chip-btn" data-set-date="<?= e($nextMonth) ?>"><?= e(date('j F', strtotime($nextMonth))) ?></button>
    </div>
    <?php if ($current): ?><small>Until the start date, the current rota continues. Past days keep their own record.</small><?php endif; ?>
  </div>

  <fieldset class="seg-choice">
    <legend>Days of the week</legend>
    <label><input type="radio" name="mode" value="same" id="mode-same"<?= $uniform ? ' checked' : '' ?>><span>Same every day</span></label>
    <label><input type="radio" name="mode" value="days" id="mode-days"<?= $uniform ? '' : ' checked' ?>><span>Different on some days</span></label>
  </fieldset>

  <div class="daytabs" role="tablist" aria-label="Day of the week" hidden>
    <?php foreach (WEEKDAY_NAMES as $wd => $dayName): ?>
      <button type="button" role="tab" data-day="<?= $wd ?>" aria-selected="<?= $wd === 1 ? 'true' : 'false' ?>" aria-label="<?= e($dayName) ?>"><?= e(substr($dayName, 0, 3)) ?></button>
    <?php endforeach; ?>
  </div>

  <?php foreach (WEEKDAY_NAMES as $wd => $dayName): ?>
    <section class="rota-day" data-day="<?= $wd ?>" aria-label="<?= e($dayName) ?>">
      <h2 class="rota-day-title"><?= e($dayName) ?></h2>
      <?= assign_fields($staff, $week[$wd], 'w' . $wd) ?>
    </section>
  <?php endforeach; ?>

  <div class="cta-bar">
    <button class="btn btn-primary btn-lg btn-block"><?= icon('check') ?>Save the rota</button>
  </div>
</form>
<?php
page_end();
