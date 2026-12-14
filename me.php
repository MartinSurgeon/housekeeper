<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

$user = require_login();
$admin = is_admin($user);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $current = (string) ($_POST['current'] ?? '');
    $pin = (string) ($_POST['pin'] ?? '');
    $hash = (string) q('SELECT pin_hash FROM users WHERE id = ?', [$user['id']])->fetchColumn();
    if (!password_verify($current, $hash)) {
        $error = 'Your current PIN is wrong.';
    } elseif ($p = pin_problem($pin)) {
        $error = $p;
    } elseif ($pin !== (string) ($_POST['pin2'] ?? '')) {
        $error = 'The two new PINs are different. Type the same PIN twice.';
    } else {
        q('UPDATE users SET pin_hash = ? WHERE id = ?', [password_hash($pin, PASSWORD_DEFAULT), $user['id']]);
        flash('PIN changed. Use it next time you sign in.');
        redirect('me.php');
    }
}

$sentToday = (int) q("SELECT COUNT(*) FROM checklists WHERE executed_by = ? AND work_date = ? AND status IN ('completed', 'approved')",
    [$user['id'], today()])->fetchColumn();
$checkedToday = (int) q("SELECT COUNT(*) FROM checklists WHERE checked_by = ? AND work_date = ? AND status = 'approved'",
    [$user['id'], today()])->fetchColumn();

page_start('Me', $admin ? ['nav' => 'me'] : ['back' => ['href' => 'index.php', 'label' => 'Today'], 'end' => '']);
?>
<div class="profile">
  <span class="avatar avatar-lg" aria-hidden="true"><?= e(initials($user['name'])) ?></span>
  <div>
    <h1 class="page-title"><?= e($user['name']) ?></h1>
    <p class="page-sub"><?= e(role_name($user['role'])) ?>. Signs in with <?= e(fmt_phone($user['phone'])) ?>.</p>
  </div>
</div>

<dl class="stats">
  <?php if ($admin): ?>
    <div><dt>Approved by you today</dt><dd><?= $checkedToday ?></dd></div>
  <?php else: ?>
    <div><dt>Sent by you today</dt><dd><?= $sentToday ?></dd></div>
  <?php endif; ?>
</dl>

<details class="disclosure"<?= $error ? ' open' : '' ?>>
  <summary>Change your PIN</summary>
  <?php if ($error): ?><p class="form-error" role="alert"><?= e($error) ?></p><?php endif; ?>
  <form method="post" class="stack" novalidate>
    <?= csrf_field() ?>
    <label class="field"><span>Current PIN</span>
      <input class="pin-input" name="current" type="password" inputmode="numeric" maxlength="6" autocomplete="current-password" required></label>
    <label class="field"><span>New PIN</span>
      <input class="pin-input" name="pin" type="password" inputmode="numeric" pattern="\d{4,6}" maxlength="6" autocomplete="new-password" required>
      <small>4 to 6 numbers. Avoid easy ones like 1234.</small></label>
    <label class="field"><span>Type the new PIN again</span>
      <input class="pin-input" name="pin2" type="password" inputmode="numeric" pattern="\d{4,6}" maxlength="6" autocomplete="new-password" required></label>
    <button class="btn btn-primary btn-block">Change PIN</button>
  </form>
</details>

<p class="hint">To change your phone number, ask <?= $admin ? 'another admin, or edit yourself on the Staff page' : 'your admin' ?>.</p>

<form method="post" action="logout.php">
  <?= csrf_field() ?>
  <button class="btn btn-secondary btn-block"><?= icon('out') ?>Sign out</button>
</form>
<p class="hint">Sign out before you hand this phone to someone else, so your name isn't on their work.</p>
<?php
page_end();
