<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

/*
 * Sign in with the phone number an admin saved for you, plus your PIN.
 * Three situations:
 *   setup    no accounts yet: create the first admin
 *   upgrade  accounts exist but no admin has a phone number yet (older install): an admin adds theirs once
 *   sign in  everyone else; a phone that signed in before only asks for the PIN
 */

if (current_user()) {
    redirect('index.php');
}
if (isset($_GET['switch'])) {
    forget_phone();
    redirect('login.php');
}

$userCount = (int) q('SELECT COUNT(*) FROM users')->fetchColumn();
$adminsWithPhone = (int) q("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1 AND phone IS NOT NULL")->fetchColumn();
$mode = $userCount === 0 ? 'setup' : ($adminsWithPhone === 0 ? 'upgrade' : 'signin');
$error = '';
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$f = ['name' => '', 'phone' => ''];

/** Count wrong tries in this browser too, so guessing across many numbers is slowed down. */
function too_many_tries(): bool
{
    $t = $_SESSION['login_tries'] ?? ['n' => 0, 'since' => time()];
    if (time() - $t['since'] > 600) {
        $t = ['n' => 0, 'since' => time()];
        $_SESSION['login_tries'] = $t;
    }
    return $t['n'] >= 10;
}

function count_try(): void
{
    $t = $_SESSION['login_tries'] ?? ['n' => 0, 'since' => time()];
    $t['n']++;
    $_SESSION['login_tries'] = $t;
    usleep(400000);
}

/** Check a PIN with lockout. Returns '' when right, else the message to show. */
function check_pin(array $person, string $pin): string
{
    if ($person['locked_until'] && strtotime($person['locked_until']) > time()) {
        return 'Too many wrong PINs. Try again after ' . fmt_time($person['locked_until']) . ', or ask your admin to reset your PIN.';
    }
    if (password_verify($pin, $person['pin_hash'])) {
        q('UPDATE users SET failed_attempts = 0, locked_until = NULL WHERE id = ?', [$person['id']]);
        return '';
    }
    count_try();
    $fails = (int) $person['failed_attempts'] + 1;
    if ($fails >= MAX_PIN_ATTEMPTS) {
        $until = date('Y-m-d H:i:s', time() + LOCK_MINUTES * 60);
        q('UPDATE users SET failed_attempts = 0, locked_until = ? WHERE id = ?', [$until, $person['id']]);
        return 'Too many wrong PINs. Try again after ' . fmt_time($until) . ', or ask your admin to reset your PIN.';
    }
    q('UPDATE users SET failed_attempts = ? WHERE id = ?', [$fails, $person['id']]);
    return 'That PIN is wrong. ' . plural(MAX_PIN_ATTEMPTS - $fails, 'try', 'tries') . ' left.';
}

// ---------- Setup: the first admin ----------
if ($mode === 'setup' && $post) {
    csrf_check();
    $f['name'] = clean_name((string) ($_POST['name'] ?? ''));
    $f['phone'] = (string) ($_POST['phone'] ?? '');
    $phone = clean_phone($f['phone']);
    $pin = (string) ($_POST['pin'] ?? '');
    if ($f['name'] === '') {
        $error = 'Enter your name.';
    } elseif ($phone === '') {
        $error = 'Enter your phone number, for example 024 123 4567.';
    } elseif ($p = pin_problem($pin)) {
        $error = $p;
    } elseif ($pin !== (string) ($_POST['pin2'] ?? '')) {
        $error = 'The two PINs are different. Type the same PIN twice.';
    } else {
        q('INSERT INTO users (name, phone, role, pin_hash, created_at) VALUES (?, ?, ?, ?, ?)',
            [$f['name'], $phone, 'admin', password_hash($pin, PASSWORD_DEFAULT), now()]);
        login_user((int) db()->lastInsertId());
        remember_phone($phone);
        flash('Welcome, ' . first_name($f['name']) . '. Add your team next.');
        redirect('staff.php');
    }
}

// ---------- Upgrade: an existing admin adds their phone number once ----------
$legacyAdmins = $mode === 'upgrade'
    ? q("SELECT id, name, pin_hash, failed_attempts, locked_until FROM users WHERE role = 'admin' AND is_active = 1 ORDER BY name")->fetchAll()
    : [];
if ($mode === 'upgrade' && $post) {
    csrf_check();
    $uid = (int) ($_POST['uid'] ?? 0);
    $f['phone'] = (string) ($_POST['phone'] ?? '');
    $phone = clean_phone($f['phone']);
    $person = null;
    foreach ($legacyAdmins as $a) {
        if ((int) $a['id'] === $uid) {
            $person = $a;
        }
    }
    if (!$person) {
        $error = 'Choose your name.';
    } elseif ($phone === '') {
        $error = 'Enter your phone number, for example 024 123 4567.';
    } elseif (phone_taken($phone, (int) $person['id'])) {
        $error = 'Someone else already uses that phone number.';
    } elseif ($msg = check_pin($person, (string) ($_POST['pin'] ?? ''))) {
        $error = $msg;
    } else {
        q('UPDATE users SET phone = ? WHERE id = ?', [$phone, $person['id']]);
        login_user((int) $person['id']);
        remember_phone($phone);
        flash('Phone number saved. Next, add phone numbers for your team.');
        redirect('staff.php');
    }
}

// ---------- Sign in ----------
$known = null;
if ($mode === 'signin') {
    $remembered = remembered_phone();
    if ($remembered !== '') {
        $k = user_by_phone($remembered);
        $known = $k && $k['is_active'] ? $k : null;
    }
    if ($post) {
        csrf_check();
        $f['phone'] = (string) ($_POST['phone'] ?? '');
        $phone = clean_phone($f['phone']);
        $person = $phone !== '' ? user_by_phone($phone) : null;
        if (too_many_tries()) {
            $error = 'Too many tries from this phone. Wait 10 minutes, then try again.';
        } elseif ($phone === '') {
            $error = 'Enter your phone number, for example 024 123 4567.';
        } elseif (!$person) {
            count_try();
            $error = 'That phone number isn\'t registered. Check it, or ask your admin to add you.';
        } elseif (!$person['is_active']) {
            $error = 'This account is turned off. Ask your admin.';
        } elseif ($msg = check_pin($person, (string) ($_POST['pin'] ?? ''))) {
            $error = $msg;
        } else {
            login_user((int) $person['id']);
            remember_phone($person['phone']);
            redirect('index.php');
        }
        // A wrong number typed on a remembered phone: show the full form again.
        if ($known && phone_key($phone) !== phone_key($known['phone'])) {
            $known = null;
        }
    }
}

page_start($mode === 'setup' ? 'Set up' : 'Sign in', ['bare' => true, 'class' => 'page-auth']);
?>
<div class="auth">
  <p class="auth-brand"><span class="plate plate-lg" aria-hidden="true">AQ3</span><span>AQ 3 Centre<b>Housekeeping</b></span></p>

  <div class="auth-card">
  <?php if ($mode === 'setup'): ?>
    <h1>Set up the app</h1>
    <p class="lead">Create the admin account. You'll add your team and their phone numbers next.</p>
    <?php if ($error): ?><p class="form-error" role="alert"><?= e($error) ?></p><?php endif; ?>
    <form method="post" class="stack" novalidate>
      <?= csrf_field() ?>
      <label class="field"><span>Your name</span>
        <input name="name" value="<?= e($f['name']) ?>" autocomplete="name" required maxlength="60"></label>
      <label class="field"><span>Your phone number</span>
        <input name="phone" type="tel" inputmode="tel" value="<?= e($f['phone']) ?>" autocomplete="tel" required maxlength="20" placeholder="024 123 4567">
        <small>You'll sign in with this number.</small></label>
      <label class="field"><span>Choose a PIN</span>
        <input class="pin-input" name="pin" type="password" inputmode="numeric" pattern="\d{4,6}" maxlength="6" autocomplete="new-password" required>
        <small>4 to 6 numbers.</small></label>
      <label class="field"><span>Type the PIN again</span>
        <input class="pin-input" name="pin2" type="password" inputmode="numeric" pattern="\d{4,6}" maxlength="6" autocomplete="new-password" required></label>
      <button class="btn btn-primary btn-block btn-lg">Create admin account</button>
    </form>

  <?php elseif ($mode === 'upgrade'): ?>
    <h1>Add your phone number</h1>
    <p class="lead">Everyone now signs in with their phone number. Confirm your admin account once to add yours.</p>
    <?php if ($error): ?><p class="form-error" role="alert"><?= e($error) ?></p><?php endif; ?>
    <form method="post" class="stack" novalidate>
      <?= csrf_field() ?>
      <fieldset class="choice">
        <legend>Your name</legend>
        <?php foreach ($legacyAdmins as $i => $a): ?>
          <label class="choice-item"><input type="radio" name="uid" value="<?= (int) $a['id'] ?>"<?= ((int) ($_POST['uid'] ?? 0) === (int) $a['id'] || (count($legacyAdmins) === 1)) ? ' checked' : '' ?>>
            <span><strong><?= e($a['name']) ?></strong></span></label>
        <?php endforeach; ?>
      </fieldset>
      <label class="field"><span>Your current PIN</span>
        <input class="pin-input" name="pin" type="password" inputmode="numeric" maxlength="6" autocomplete="current-password" required></label>
      <label class="field"><span>Your phone number</span>
        <input name="phone" type="tel" inputmode="tel" value="<?= e($f['phone']) ?>" autocomplete="tel" required maxlength="20" placeholder="024 123 4567"></label>
      <button class="btn btn-primary btn-block btn-lg">Save and sign in</button>
    </form>

  <?php elseif ($known): ?>
    <h1>Welcome back, <?= e(first_name($known['name'])) ?></h1>
    <p class="lead">Signing in with the number ending <?= e(phone_tail($known['phone'])) ?>. <a href="login.php?switch=1">Not you?</a></p>
    <?php if ($error): ?><p class="form-error" role="alert"><?= e($error) ?></p><?php endif; ?>
    <form method="post" class="stack" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="phone" value="<?= e($known['phone']) ?>" autocomplete="username">
      <label class="field"><span>PIN</span>
        <input class="pin-input" name="pin" type="password" inputmode="numeric" pattern="\d{4,6}" maxlength="6"
               autocomplete="current-password" required autofocus></label>
      <button class="btn btn-primary btn-block btn-lg">Sign in</button>
    </form>

  <?php else: ?>
    <h1>Sign in</h1>
    <p class="lead">Use the phone number your admin saved for you.</p>
    <?php if ($error): ?><p class="form-error" role="alert"><?= e($error) ?></p><?php endif; ?>
    <form method="post" class="stack" novalidate>
      <?= csrf_field() ?>
      <label class="field"><span>Phone number</span>
        <input name="phone" type="tel" inputmode="tel" value="<?= e($f['phone']) ?>" autocomplete="tel" required maxlength="20"
               placeholder="024 123 4567"<?= $f['phone'] === '' ? ' autofocus' : '' ?>></label>
      <label class="field"><span>PIN</span>
        <input class="pin-input" name="pin" type="password" inputmode="numeric" pattern="\d{4,6}" maxlength="6"
               autocomplete="current-password" required<?= $f['phone'] !== '' ? ' autofocus' : '' ?>></label>
      <button class="btn btn-primary btn-block btn-lg">Sign in</button>
    </form>
  <?php endif; ?>
  </div>

  <?php if ($mode === 'signin'): ?>
    <p class="auth-foot">No account, or forgot your PIN? Ask your admin.</p>
  <?php endif; ?>
</div>
<?php
page_end();
