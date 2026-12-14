<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

/*
 * Admins add the people who can sign in: name, phone number, role and PIN.
 * People sign in with that phone number, so only numbers saved here can sign in.
 */
$user = require_admin();
$editId = (int) ($_GET['edit'] ?? $_POST['id'] ?? 0);
$isNew = isset($_GET['new']) || (($_POST['id'] ?? null) === '0');
$person = $editId ? q('SELECT id, name, phone, role, is_active FROM users WHERE id = ?', [$editId])->fetch() : null;
if ($editId && !$person) {
    flash('That person was not found.', 'error');
    redirect('staff.php');
}
$isSelf = $person && (int) $person['id'] === $user['id'];
$error = '';
$form = [
    'name'      => $person['name'] ?? '',
    'phone'     => fmt_phone($person['phone'] ?? ''),
    'role'      => $person['role'] ?? 'housekeeper',
    'is_active' => $person ? (int) $person['is_active'] : 1,
    'pin'       => $isNew ? random_pin() : '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $form['name'] = clean_name((string) ($_POST['name'] ?? ''));
    $form['phone'] = trim((string) ($_POST['phone'] ?? ''));
    $form['role'] = ($_POST['role'] ?? '') === 'admin' ? 'admin' : 'housekeeper';
    $form['is_active'] = isset($_POST['is_active']) ? 1 : 0;
    $form['pin'] = trim((string) ($_POST['pin'] ?? ''));
    $phone = clean_phone($form['phone']);
    if ($isSelf) {
        // You can't lock yourself out or remove your own admin rights.
        $form['role'] = 'admin';
        $form['is_active'] = 1;
    }

    if ($form['name'] === '') {
        $error = 'Enter their name.';
    } elseif ($phone === '') {
        $error = 'Enter their phone number, for example 024 123 4567. They sign in with it.';
    } elseif (phone_taken($phone, $isNew ? 0 : $editId)) {
        $error = 'Someone else already uses that phone number.';
    } elseif ($isNew && ($p = pin_problem($form['pin']))) {
        $error = $p;
    } elseif (!$isNew && $form['pin'] !== '' && ($p = pin_problem($form['pin']))) {
        $error = $p . ' Leave it empty to keep their current PIN.';
    } else {
        if ($isNew) {
            q('INSERT INTO users (name, phone, role, pin_hash, is_active, created_at) VALUES (?, ?, ?, ?, 1, ?)',
                [$form['name'], $phone, $form['role'], password_hash($form['pin'], PASSWORD_DEFAULT), now()]);
            flash(first_name($form['name']) . ' added.');
        } else {
            q('UPDATE users SET name = ?, phone = ?, role = ?, is_active = ? WHERE id = ?',
                [$form['name'], $phone, $form['role'], $form['is_active'], $editId]);
            if ($form['pin'] !== '') {
                q('UPDATE users SET pin_hash = ?, failed_attempts = 0, locked_until = NULL WHERE id = ?',
                    [password_hash($form['pin'], PASSWORD_DEFAULT), $editId]);
            }
            flash('Changes saved.');
        }
        // Show the sign-in details once, so the admin can pass them on.
        if ($form['pin'] !== '' && !$isSelf) {
            $_SESSION['handoff'] = ['name' => $form['name'], 'phone' => fmt_phone($phone), 'pin' => $form['pin']];
        }
        redirect('staff.php');
    }
}

// ---------- Add or edit one person ----------
if ($isNew || $person) {
    $title = $isNew ? 'Add a person' : $person['name'];
    page_start($title, ['back' => ['href' => 'staff.php', 'label' => 'Staff']]);
    ?>
    <h1 class="page-title"><?= e($title) ?></h1>
    <?php if (!$isNew && !$person['phone']): ?>
      <p class="notice notice-wait"><?= icon('phone', 'icon notice-icon') ?><span>Add a phone number so <?= e(first_name($person['name'])) ?> can sign in.</span></p>
    <?php endif; ?>
    <?php if ($error): ?><p class="form-error" role="alert"><?= e($error) ?></p><?php endif; ?>
    <form method="post" class="stack form-card" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= $isNew ? 0 : (int) $person['id'] ?>">
      <label class="field"><span>Name</span>
        <input name="name" value="<?= e($form['name']) ?>" maxlength="60" required autocomplete="off"></label>
      <label class="field"><span>Phone number</span>
        <input name="phone" type="tel" inputmode="tel" value="<?= e($form['phone']) ?>" maxlength="20" required autocomplete="off" placeholder="024 123 4567">
        <small>They sign in with this number.</small></label>

      <fieldset class="choice"<?= $isSelf ? ' disabled' : '' ?>>
        <legend>Role</legend>
        <label class="choice-item"><input type="radio" name="role" value="housekeeper"<?= $form['role'] === 'housekeeper' ? ' checked' : '' ?>>
          <span><strong>Housekeeper</strong><small>Cleans the apartments assigned to them and sends them for checking</small></span></label>
        <label class="choice-item"><input type="radio" name="role" value="admin"<?= $form['role'] === 'admin' ? ' checked' : '' ?>>
          <span><strong>Admin</strong><small>Assigns work, checks and approves apartments, adds staff. Doesn't tick tasks.</small></span></label>
      </fieldset>

      <div class="field">
        <label for="pin"><?= $isNew ? 'PIN' : 'New PIN' ?></label>
        <div class="pin-row">
          <input id="pin" class="pin-input pin-visible" name="pin" type="text" inputmode="numeric" pattern="\d{4,6}" maxlength="6"
                 value="<?= e($form['pin']) ?>" autocomplete="off"<?= $isNew ? ' required' : '' ?> aria-describedby="pin-help">
          <button type="button" class="btn btn-secondary" data-new-pin><?= icon('refresh') ?>New PIN</button>
        </div>
        <small id="pin-help"><?= $isNew ? 'We picked one for you. You\'ll see it again after saving, to pass on.' : 'Leave empty to keep their current PIN.' ?></small>
      </div>

      <?php if (!$isNew && !$isSelf): ?>
        <label class="switch"><input type="checkbox" name="is_active" value="1"<?= $form['is_active'] ? ' checked' : '' ?>>
          <span><strong>Can sign in</strong><small>Turn off when someone leaves. Their past work stays on record.</small></span></label>
      <?php endif; ?>

      <button class="btn btn-primary btn-block btn-lg"><?= $isNew ? 'Add person' : 'Save changes' ?></button>
    </form>
    <?php
    page_end();
    exit;
}

// ---------- Everyone ----------
$handoff = $_SESSION['handoff'] ?? null;
unset($_SESSION['handoff']);
$people = q('SELECT id, name, phone, role, is_active FROM users ORDER BY is_active DESC, role = \'admin\' DESC, name')->fetchAll();
page_start('Staff', ['nav' => 'staff']);
?>
<div class="page-head">
  <h1 class="page-title">Staff</h1>
  <a class="btn btn-primary btn-sm" href="staff.php?new=1"><?= icon('plus') ?>Add a person</a>
</div>
<p class="page-sub">Only the phone numbers saved here can sign in.</p>

<?php if ($handoff):
    $text = "AQ 3 Housekeeping sign-in for {$handoff['name']}\nPhone: {$handoff['phone']}\nPIN: {$handoff['pin']}"; ?>
  <section class="handoff" aria-labelledby="handoff-title">
    <h2 id="handoff-title">Give <?= e(first_name($handoff['name'])) ?> these details</h2>
    <dl class="facts facts-lg">
      <div><dt>Phone number</dt><dd><?= e($handoff['phone']) ?></dd></div>
      <div><dt>PIN</dt><dd class="pin-show"><?= e($handoff['pin']) ?></dd></div>
    </dl>
    <p class="hint">This PIN is shown only now. They can change it on their Me page.</p>
    <button type="button" class="btn btn-secondary btn-sm" data-copy="<?= e($text) ?>"><?= icon('copy') ?>Copy details</button>
  </section>
<?php endif; ?>

<ul class="people" role="list">
  <?php foreach ($people as $p):
      $note = !$p['is_active'] ? 'Can\'t sign in' : (!$p['phone'] ? 'No phone number, can\'t sign in' : ''); ?>
    <li><a class="person<?= $note ? ' is-off' : '' ?>" href="<?= e(url('staff.php', ['edit' => $p['id']])) ?>">
      <span class="avatar" aria-hidden="true"><?= e(initials($p['name'])) ?></span>
      <span class="person-main">
        <span class="person-name"><?= e($p['name']) ?><?php if ((int) $p['id'] === $user['id']): ?> <small>(you)</small><?php endif; ?></span>
        <span class="person-meta"><?= $p['phone'] ? e(fmt_phone($p['phone'])) : '' ?></span>
        <?php if ($note): ?><span class="person-warn"><?= e($note) ?></span><?php endif; ?>
      </span>
      <span class="role-chip role-<?= e($p['role']) ?>"><?= e(role_name($p['role'])) ?></span>
      <?= icon('next', 'icon chevron') ?>
    </a></li>
  <?php endforeach; ?>
</ul>
<?php
page_end();
