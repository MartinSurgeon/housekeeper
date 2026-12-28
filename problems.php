<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

/*
 * Problems housekeepers report: a broken tap, a stain, something missing.
 * They stay open until an admin marks them fixed. Approving an apartment's cleaning doesn't close them.
 * Admins reply (the problem then shows as being fixed), mark them fixed, or reopen one.
 * The forms on Today and on an apartment post here too, and come back to where they were.
 */
$user = require_admin();

/** Only pages of this app, so a form can't send anyone elsewhere. */
function safe_back(string $to): string
{
    return preg_match('~^(index|unit|problems)\.php(\?[\w=&%.\-]*)?(#[\w\-]*)?$~', $to) ? $to : 'problems.php';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $back = safe_back((string) ($_POST['back'] ?? ''));
    $action = (string) ($_POST['action'] ?? '');
    $text = mb_substr(trim((string) ($_POST['text'] ?? '')), 0, 300);
    $id = (int) ($_POST['id'] ?? 0);
    $pdo = db();
    $pdo->beginTransaction();
    q('SELECT id FROM problems WHERE id = ? FOR UPDATE', [$id]);
    $p = problems_where('p.id = ?', [$id])[0] ?? null;
    if (!$p) {
        $pdo->rollBack();
        flash('That problem was not found. It may have been removed.', 'error');
        redirect($back);
    }
    $now = now();
    $who = first_name(user_name($p['reported_by']));
    $err = $msg = null;

    switch ($action) {
        case 'reply':
            if ($p['status'] === 'fixed') {
                $err = 'That problem is already marked fixed. Reopen it first.';
            } elseif ($text === '') {
                $err = "Write your reply first, so $who knows what happens next.";
            } else {
                q("UPDATE problems SET status = 'fixing', reply = ?, replied_by = ?, replied_at = ?, updated_at = ? WHERE id = ?",
                    [$text, $user['id'], $now, $now, $p['id']]);
                $msg = "Reply sent. $who sees it, and the problem shows as being fixed.";
            }
            break;

        case 'fix':
            if ($p['status'] === 'fixed') {
                $err = 'That problem is already marked fixed.';
            } else {
                q("UPDATE problems SET status = 'fixed', fixed_by = ?, fixed_at = ?, updated_at = ? WHERE id = ?",
                    [$user['id'], $now, $now, $p['id']]);
                if ($text !== '') {
                    q('UPDATE problems SET reply = ?, replied_by = ?, replied_at = ? WHERE id = ?', [$text, $user['id'], $now, $p['id']]);
                }
                $msg = 'Marked fixed.';
            }
            break;

        case 'reopen':
            if ($p['status'] !== 'fixed') {
                $err = 'That problem is still open.';
            } else {
                q("UPDATE problems SET status = IF(reply IS NULL, 'new', 'fixing'), fixed_by = NULL, fixed_at = NULL, updated_at = ? WHERE id = ?",
                    [$now, $p['id']]);
                $msg = 'The problem is open again.';
            }
            break;

        default:
            $err = 'That action is not recognised.';
    }

    if ($err) {
        $pdo->rollBack();
        flash($err, 'error');
        redirect($back);
    }
    log_activity($p['checklist_id'], $user['id'], 'problem_' . $action, $p['task_id'], $text !== '' ? $text : null);
    $pdo->commit();
    flash($msg);
    redirect($back);
}

$open = open_problems();
$new = array_values(array_filter($open, fn($p) => $p['status'] === 'new'));
$fixing = array_values(array_filter($open, fn($p) => $p['status'] === 'fixing'));
$fixed = problems_where("p.status = 'fixed' AND p.fixed_at >= ?", [add_days(today(), -30) . ' 00:00:00'], 'p.fixed_at DESC');

page_start('Problems', [
    'back' => ['href' => 'index.php', 'label' => 'Today'],
    'live' => ['sig' => day_signature(today()), 'date' => today()],
]);
?>
<div class="page-head">
  <h1 class="page-title">Problems</h1>
</div>
<p class="page-sub">What housekeepers report stays here until you mark it fixed. Approving the cleaning doesn't close a problem.</p>

<?php if (!$open): ?>
  <section class="empty">
    <h2>No open problems</h2>
    <p>When a housekeeper reports one, it shows here and on Today.</p>
  </section>
<?php endif; ?>

<?php foreach ([['new', 'New', $new, 'Reply so they know it\'s being handled, or mark it fixed.'],
                ['fixing', 'Being fixed', $fixing, '']] as [$key, $title, $list, $hint]):
    if (!$list) continue; ?>
  <section class="section" aria-labelledby="pb-<?= $key ?>">
    <h2 id="pb-<?= $key ?>" class="section-title"><?= e($title) ?> <span class="count-badge<?= $key === 'new' ? ' is-bad' : '' ?>"><?= count($list) ?></span></h2>
    <?php if ($hint): ?><p class="hint section-hint"><?= e($hint) ?></p><?php endif; ?>
    <ul class="pcards" role="list">
      <?php foreach ($list as $p) echo problem_card($p, true, 'problems.php'); ?>
    </ul>
  </section>
<?php endforeach; ?>

<?php if ($fixed): ?>
  <section class="section" aria-labelledby="pb-fixed">
    <details class="disclosure">
      <summary id="pb-fixed">Fixed in the last 30 days (<?= count($fixed) ?>)</summary>
      <ul class="pcards" role="list">
        <?php foreach ($fixed as $p) echo problem_card($p, true, 'problems.php'); ?>
      </ul>
    </details>
  </section>
<?php endif;

page_end();
