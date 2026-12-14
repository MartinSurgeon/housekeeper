<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

/*
 * The week as the familiar paper sheets: one page per apartment, tasks down the side,
 * Monday to Sunday across, then "Executed by" and "Checked by" with their times.
 */
$user = require_admin();
$monday = monday_of(param_date());
$days = [];
for ($i = 0; $i < 7; $i++) {
    $d = add_days($monday, $i);
    $days[$d] = day_data($d);
}
$units = units();
$sunday = add_days($monday, 6);
$weekText = date('j M', strtotime($monday)) . ' to ' . date('j M Y', strtotime($sunday));

page_start('Weekly sheets ' . $weekText, ['bare' => true, 'class' => 'page-print']);
?>
<div class="print-toolbar">
  <a class="appbar-back" href="<?= e(url('week.php', ['d' => $monday])) ?>"><?= icon('back') ?><span>Week</span></a>
  <button type="button" class="btn btn-primary" data-print><?= icon('print') ?>Print</button>
</div>

<?php foreach ($units as $id => $unit):
    $problems = []; ?>
  <section class="sheet-page">
    <header class="sheet-head">
      <span class="plate" aria-hidden="true">AQ3</span>
      <div>
        <h1>Housekeeper cleaning checklist</h1>
        <p>AQ 3 Centre, <?= e($unit['name']) ?>. Week of <?= e($weekText) ?></p>
      </div>
    </header>
    <table class="sheet-table">
      <thead>
        <tr>
          <th scope="col" class="sheet-task">Task</th>
          <?php foreach ($days as $d => $_): ?>
            <th scope="col"><?= date('D', strtotime($d)) ?><br><?= date('j', strtotime($d)) ?></th>
          <?php endforeach; ?>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($unit['rooms'] as $room): ?>
          <tr class="sheet-room"><th colspan="8" scope="colgroup"><?= e($unit['name'] . ' ' . mb_strtolower($room['name'])) ?></th></tr>
          <?php foreach ($room['tasks'] as $t): ?>
            <tr>
              <td class="sheet-task"><?= e($t['label']) ?></td>
              <?php foreach ($days as $d => $data):
                  $m = $data[$id]['marks'][$t['id']] ?? null;
                  if ($m && $m['state'] === 'fault') {
                      $problems[] = [$d, $room['name'], $t['label'], $m];
                  } ?>
                <td class="sheet-mark"><?= $m ? ($m['state'] === 'fault' ? '<span class="sheet-fault" title="Problem reported">!</span>' : '&#10003;') : '' ?></td>
              <?php endforeach; ?>
            </tr>
          <?php endforeach; ?>
        <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr class="sheet-sign">
          <th scope="row">Executed by</th>
          <?php foreach ($days as $d => $data): $cl = $data[$id]['cl']; ?>
            <td><?= e($cl && $cl['completed_at'] ? first_name(user_name($cl['executed_by'])) : '') ?></td>
          <?php endforeach; ?>
        </tr>
        <tr>
          <th scope="row" class="sheet-sub">Time of completion</th>
          <?php foreach ($days as $d => $data): $cl = $data[$id]['cl']; ?>
            <td><?= e($cl && $cl['completed_at'] ? fmt_when($cl['completed_at'], $d) : '') ?></td>
          <?php endforeach; ?>
        </tr>
        <tr class="sheet-sign">
          <th scope="row">Checked by</th>
          <?php foreach ($days as $d => $data): $cl = $data[$id]['cl']; ?>
            <td><?= e($cl && $cl['checked_at'] ? first_name(user_name($cl['checked_by'])) : '') ?></td>
          <?php endforeach; ?>
        </tr>
        <tr>
          <th scope="row" class="sheet-sub">Time of checking</th>
          <?php foreach ($days as $d => $data): $cl = $data[$id]['cl']; ?>
            <td><?= e($cl && $cl['checked_at'] ? fmt_when($cl['checked_at'], $d) : '') ?></td>
          <?php endforeach; ?>
        </tr>
      </tfoot>
    </table>
    <?php if ($problems): ?>
      <div class="sheet-problems">
        <h2>Problems reported</h2>
        <ul>
          <?php foreach ($problems as [$d, $roomName, $label, $m]): ?>
            <li><strong><?= e(fmt_short($d)) ?>, <?= e($roomName) ?>:</strong> <?= e($label) ?>. <?= e($m['fault_type']) ?><?= $m['note'] ? ', “' . e($m['note']) . '”' : '' ?> (<?= e(first_name(user_name($m['user_id']))) ?>)</li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>
    <p class="sheet-key">&#10003; done &nbsp; ! problem reported</p>
  </section>
<?php endforeach;

page_end();
