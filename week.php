<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

$user = require_admin();
$monday = monday_of(param_date());
$sunday = add_days($monday, 6);
$grid = week_grid($monday);
$units = units();
$prev = add_days($monday, -7);
$next = add_days($monday, 7);
$thisWeek = $monday === monday_of(today());

function week_label(string $from, string $to): string
{
    $f = strtotime($from);
    $t = strtotime($to);
    return date('F', $f) === date('F', $t)
        ? date('j', $f) . ' to ' . date('j F', $t)
        : date('j F', $f) . ' to ' . date('j F', $t);
}

// Counts for the summary line.
$approved = $open = 0;
foreach ($grid as $cells) {
    foreach ($cells as $d => $cell) {
        if ($d > today()) {
            continue;
        }
        $cell['status'] === 'approved' ? $approved++ : $open++;
    }
}

page_start('Week', ['nav' => 'week', 'live' => $thisWeek ? ['sig' => day_signature(today()), 'date' => today()] : null]);
?>
<div class="page-head">
  <h1 class="page-title">Week</h1>
  <a class="btn btn-secondary btn-sm" href="<?= e(url('print.php', ['d' => $monday])) ?>"><?= icon('print') ?>Print sheets</a>
</div>

<div class="weeknav">
  <a class="icon-btn" href="<?= e(url('week.php', ['d' => $prev])) ?>" aria-label="Previous week"><?= icon('back') ?></a>
  <p class="weeknav-label"><?= e(week_label($monday, $sunday)) ?><?php if ($thisWeek): ?><small>This week</small><?php endif; ?></p>
  <?php if ($next <= today()): ?>
    <a class="icon-btn" href="<?= e(url('week.php', ['d' => $next])) ?>" aria-label="Next week"><?= icon('next') ?></a>
  <?php else: ?>
    <span class="icon-btn is-disabled" aria-hidden="true"><?= icon('next') ?></span>
  <?php endif; ?>
</div>

<p class="page-sub"><?= $approved ?> of <?= $approved + $open ?> checklists approved so far. Tap a square to open that day.</p>

<div class="grid-wrap">
  <table class="weekgrid">
    <caption class="sr-only">Status of each apartment for each day, <?= e(week_label($monday, $sunday)) ?></caption>
    <thead>
      <tr>
        <th scope="col"><span class="sr-only">Apartment</span></th>
        <?php for ($i = 0; $i < 7; $i++): $d = add_days($monday, $i); ?>
          <th scope="col" class="<?= $d === today() ? 'is-today' : '' ?>">
            <span class="wg-day"><?= date('D', strtotime($d)) ?></span><span class="wg-num"><?= date('j', strtotime($d)) ?></span>
          </th>
        <?php endfor; ?>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($units as $id => $unit): ?>
        <tr>
          <th scope="row"><span class="wg-tag"><?= e(unit_code($unit)) ?></span><span class="wg-name"><?= e($unit['name']) ?></span></th>
          <?php for ($i = 0; $i < 7; $i++):
              $d = add_days($monday, $i);
              $cell = $grid[$id][$d]; ?>
            <td class="<?= $d === today() ? 'is-today' : '' ?>">
              <?php if ($d > today()): ?>
                <span class="wg-cell is-future"><span class="sr-only">Not yet</span></span>
              <?php else:
                  $label = $unit['name'] . ', ' . fmt_long($d) . ': ' . status_text($cell['status'])
                      . ($cell['faults'] ? ', ' . plural($cell['faults'], 'problem', 'problems') : ''); ?>
                <a class="wg-cell st-<?= e($cell['status']) ?>" href="<?= e(url('unit.php', ['d' => $d === today() ? null : $d, 'u' => $id])) ?>" aria-label="<?= e($label) ?>" title="<?= e($label) ?>">
                  <?= status_icon($cell['status']) ?><?php if ($cell['faults']): ?><span class="wg-fault" aria-hidden="true"></span><?php endif; ?>
                </a>
              <?php endif; ?>
            </td>
          <?php endfor; ?>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<ul class="legend" role="list" aria-label="Key">
  <?php foreach (['new', 'progress', 'returned', 'waiting', 'approved'] as $st): ?>
    <li><?= status_pill($st) ?></li>
  <?php endforeach; ?>
  <li><span class="pill st-fault"><span class="wg-fault wg-fault-inline" aria-hidden="true"></span>Problem reported</span></li>
</ul>
<?php
page_end();
