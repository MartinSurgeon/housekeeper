<?php
declare(strict_types=1);

const ASSET_VERSION = '9';

/**
 * Opens the page.
 * $o['back']  = ['href' => ..., 'label' => ...]  back link in the top bar (drill-down screens)
 * $o['end']   = HTML for the right side of the top bar (default: your initials, linking to Me)
 * $o['nav']   = 'today' | 'assign' | 'week' | 'staff' | 'me'   admin navigation with that item active
 * $o['bare']  = true   no top bar and no navigation (sign-in, print)
 * $o['live']  = ['sig' => ..., 'date' => ...]   the page refreshes itself when that day changes
 * $o['class'] = extra body classes
 */
function page_start(string $title, array $o = []): void
{
    $user = current_user();
    $nav = !empty($o['nav']) && is_admin($user) ? $o['nav'] : null;
    $classes = trim(($o['class'] ?? '') . ($nav ? ' has-nav' : '') . ($user ? ' role-' . $user['role'] : ''));
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#ffffff" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#0f1113" media="(prefers-color-scheme: dark)">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<title><?= e($title) ?> | AQ 3 Housekeeping</title>
<link rel="icon" href="assets/icon.svg" type="image/svg+xml">
<link rel="manifest" href="manifest.webmanifest">
<link rel="preload" href="assets/fonts/atkinson-next-latin.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="assets/fonts/barlow-condensed-latin-700-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="assets/app.css?v=<?= ASSET_VERSION ?>">
</head>
<body class="<?= e($classes) ?>">
<a class="skip" href="#main">Skip to content</a>
<?php
    if ($nav) {
        admin_nav($nav, $user);
    }
    if (empty($o['bare'])): ?>
<header class="appbar">
  <?php if (!empty($o['back'])): ?>
    <a class="appbar-back" href="<?= e($o['back']['href']) ?>"><?= icon('back') ?><span><?= e($o['back']['label']) ?></span></a>
  <?php else: ?>
    <?= brand() ?>
  <?php endif; ?>
  <div class="appbar-end"><?= $o['end'] ?? ($user && !$nav ? avatar_link($user) : '') ?></div>
</header>
<?php endif; ?>
<main id="main" class="main"<?= isset($o['live']) ? ' data-live="' . e($o['live']['sig']) . '" data-live-date="' . e($o['live']['date']) . '" data-live-every="' . LIVE_SECONDS . '"' : '' ?>>
<?php
}

/** Closes the page: toasts and the script. */
function page_end(): void
{
    $flash = take_flash();
    echo "</main>\n";
    echo '<div class="toast-region" role="status" aria-live="polite">';
    if ($flash) {
        echo '<div class="toast is-' . e($flash['type']) . '">' . e($flash['message']) . '</div>';
    }
    echo "</div>\n";
    echo '<script src="assets/app.js?v=' . ASSET_VERSION . '" defer></script>' . "\n</body>\n</html>\n";
}

/** Admin navigation: a tab bar at the bottom of phones, a side rail on wide screens. */
function admin_nav(string $active, array $user): void
{
    $items = [
        'today'  => ['index.php', 'Today', 'home'],
        'assign' => ['assign.php', 'Assign', 'assign'],
        'week'   => ['week.php', 'Week', 'week'],
        'staff'  => ['staff.php', 'Staff', 'staff'],
        'me'     => ['me.php', 'Me', 'me'],
    ];
    echo '<nav class="nav" aria-label="Main">';
    echo '<div class="nav-brand">' . brand() . '</div>';
    foreach ($items as $key => [$href, $label, $ico]) {
        echo '<a class="nav-item" href="' . e($href) . '"' . ($active === $key ? ' aria-current="page"' : '') . '>'
            . icon($ico) . '<span>' . e($label) . '</span></a>';
    }
    echo '<p class="nav-user">' . e($user['name']) . '<small>Admin</small></p>';
    echo "</nav>\n";
}

/** The door plate and product name. */
function brand(): string
{
    return '<span class="brand"><span class="plate" aria-hidden="true">AQ3</span><span class="brand-name">Housekeeping</span></span>';
}

function avatar_link(array $user): string
{
    return '<a class="avatar" href="me.php" aria-label="Your account, ' . e($user['name']) . '">' . e(initials($user['name'])) . '</a>';
}

/** Status word with its colour swatch (the word is always there, so colour is never the only signal). */
function status_pill(string $status): string
{
    return '<span class="pill"><span class="swatch st-' . e($status) . '" aria-hidden="true">' . status_icon($status) . '</span>'
        . e(status_text($status)) . '</span>';
}

/**
 * One apartment on the Today board: a solid tile in its status colour.
 * $r = ['unit', 'cl', 'marks', 'prog', 'status', 'people' => [user ids], 'mine' => [room names] or null,
 *       'problems' => open problems, 'redo' => tasks sent back, 'redo_left' => of those, not ticked again yet]
 */
function unit_tile(array $r, bool $admin, bool $isNext): string
{
    $unit = $r['unit'];
    $cl = $r['cl'];
    $p = $r['prog'];
    $st = $r['status'];
    $date = today();
    $who = names_list($r['people']);
    $open = $r['problems'] ?? 0;
    $redo = $r['redo'] ?? 0;
    $left = $r['redo_left'] ?? 0;

    $meta = match ($st) {
        'new', 'progress' => $admin
            ? ($who === '' ? 'No one assigned' : ($st === 'progress' ? "$who cleaning" : $who))
            : ($r['mine'] ? 'Your rooms: ' . implode(', ', $r['mine']) : ''),
        'returned' => $admin
            ? 'Sent back ' . fmt_when($cl['returned_at'], $date) . ($left ? ', ' . $left . ' to redo' : '')
            : ($redo === 0 ? 'Read the note, then send again' : ($left ? plural($left, 'task', 'tasks') . ' to redo' : 'Redone. Send it again')),
        'waiting'  => 'Sent ' . fmt_when($cl['completed_at'], $date) . ' by ' . first_name(user_name($cl['executed_by'])),
        'approved' => 'Checked ' . fmt_when($cl['checked_at'], $date) . ' by ' . first_name(user_name($cl['checked_by'])),
        default    => '',
    };
    $pct = $p['total'] > 0 ? round(100 * min(1, $p['done'] / $p['total'])) : 0;
    $label = $unit['name'] . ', ' . status_text($st) . ', ' . $p['done'] . ' of ' . $p['total'] . ' tasks'
        . ($open ? ', ' . plural($open, 'open problem', 'open problems') : '') . ($meta !== '' ? ". $meta" : '');

    return '<li><a class="tile st-' . e($st) . ($isNext ? ' is-next' : '') . '" href="' . e(url('unit.php', ['u' => $unit['id']])) . '" aria-label="' . e($label) . '">'
        . '<span class="tile-top"><span class="plate">' . e(unit_code($unit)) . '</span>'
        . ($open ? '<span class="tile-fault">' . icon('flag', 'icon icon-xs') . $open . '</span>' : '')
        . '</span>'
        . '<span class="tile-name">' . e($unit['name']) . '</span>'
        . '<span class="tile-status">' . e(status_text($st)) . '</span>'
        . '<span class="tile-meta">' . e($meta) . '</span>'
        . '<span class="tile-foot"><span class="tile-count">' . $p['done'] . '<small>/' . $p['total'] . '</small></span>'
        . '<span class="tile-bar"><span style="width:' . $pct . '%"></span></span></span>'
        . '</a></li>';
}

/** A problem's state as a small coloured word: New (red), Being fixed (yellow), Fixed (green). */
function problem_chip(string $state): string
{
    $st = ['new' => 'st-returned', 'fixing' => 'st-progress', 'fixed' => 'st-approved'][$state] ?? 'st-new';
    return '<span class="pchip ' . $st . '">' . e(PROBLEM_STATES[$state] ?? '') . '</span>';
}

/**
 * One problem as a short line in a list, linking to $href.
 * For the person who reported it, their name is left out and the admin's reply is shown.
 */
function problem_row(array $p, string $href, bool $forReporter = false): string
{
    $today = today();
    $by = $forReporter
        ? $p['room']['name'] . ', ' . fmt_when($p['reported_at'], $today)
        : $p['room']['name'] . ', ' . first_name(user_name($p['reported_by'])) . ', ' . fmt_when($p['reported_at'], $today);
    $reply = $forReporter && $p['reply']
        ? '<span class="pb-reply"><strong>' . e(first_name(user_name($p['replied_by']))) . ':</strong> ' . e($p['reply']) . '</span>'
        : '';
    return '<li><a href="' . e($href) . '">'
        . '<span class="plate plate-sm">' . e(unit_code($p['unit'])) . '</span>'
        . '<span class="pb-main">'
        . '<span class="pb-what">' . e(problem_title($p)) . '</span>'
        . ($p['task'] && $p['note'] ? '<span class="pb-note">“' . e($p['note']) . '”</span>' : '')
        . '<span class="pb-by">' . e($by) . '</span>' . $reply
        . '</span>'
        . problem_chip($p['status'])
        . '</a></li>';
}

/**
 * One problem as a card. Admins can reply (it then shows as being fixed) or mark it fixed,
 * and reopen one that was marked fixed. $back is the page to return to after an action.
 */
function problem_card(array $p, bool $admin, string $back, bool $withUnit = true): string
{
    $id = (int) $p['id'];
    $state = $p['status'];
    $today = today();
    $title = problem_title($p);
    $reporter = first_name(user_name($p['reported_by']));
    $out = '<li class="pcard" id="problem-' . $id . '">'
        . '<p class="pcard-head">'
        . ($withUnit ? '<span class="plate plate-sm">' . e(unit_code($p['unit'])) . '</span>' : '')
        . '<span class="pcard-where">' . e(($withUnit ? $p['unit']['name'] . ', ' : '') . $p['room']['name']) . '</span>'
        . problem_chip($state) . '</p>'
        . '<p class="pcard-what">' . e($title) . '</p>';
    if ($p['task'] && $p['note']) {
        $out .= '<p class="pcard-note">“' . e($p['note']) . '”</p>';
    }
    $out .= '<p class="pcard-by">Reported by ' . e($reporter . ', ' . fmt_when($p['reported_at'], $today)) . '</p>';
    if ($p['reply']) {
        $out .= '<p class="pcard-reply"><strong>' . e(first_name(user_name($p['replied_by']))) . ':</strong> ' . e($p['reply'])
            . ' <small>' . e(fmt_when($p['replied_at'], $today)) . '</small></p>';
    }
    if ($state === 'fixed') {
        $out .= '<p class="pcard-by">Marked fixed by ' . e(first_name(user_name($p['fixed_by'])) . ', ' . fmt_when($p['fixed_at'], $today)) . '</p>';
    }
    if (!$admin) {
        return $out . '</li>';
    }

    $hidden = csrf_field() . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="back" value="' . e($back) . '">';
    if ($state === 'fixed') {
        return $out . '<form method="post" action="problems.php" class="pcard-actions">' . $hidden
            . '<input type="hidden" name="action" value="reopen">'
            . '<button class="btn btn-secondary btn-sm">' . icon('undo', 'icon icon-sm') . 'Reopen</button></form></li>';
    }
    return $out . '<div class="pcard-actions">'
        . '<button type="button" class="btn btn-secondary btn-sm" data-open="dlg-reply-' . $id . '">' . ($p['reply'] ? 'Change reply' : 'Reply') . '</button>'
        . '<button type="button" class="btn btn-ok btn-sm" data-open="dlg-fix-' . $id . '">' . icon('check', 'icon icon-sm') . 'Mark fixed</button>'
        . '</div>'
        . '<dialog id="dlg-reply-' . $id . '" class="sheet" aria-labelledby="dlg-reply-' . $id . '-t">'
        . '<form method="post" action="problems.php">' . $hidden . '<input type="hidden" name="action" value="reply">'
        . '<h2 id="dlg-reply-' . $id . '-t">Reply to ' . e($reporter) . '</h2>'
        . '<p class="dlg-task">' . e($title) . '</p>'
        . '<label class="field"><span>Your reply</span><textarea name="text" rows="3" maxlength="300" required'
        . ' placeholder="For example: The artisan comes tomorrow morning.">' . e($p['reply'] ?? '') . '</textarea></label>'
        . '<p class="hint">' . e($reporter) . ' sees your reply. The problem shows as being fixed until you mark it fixed.</p>'
        . '<div class="sheet-actions"><button type="button" class="btn btn-secondary" data-close>Cancel</button>'
        . '<button class="btn btn-primary btn-grow">Send reply</button></div></form></dialog>'
        . '<dialog id="dlg-fix-' . $id . '" class="sheet" aria-labelledby="dlg-fix-' . $id . '-t">'
        . '<form method="post" action="problems.php">' . $hidden . '<input type="hidden" name="action" value="fix">'
        . '<h2 id="dlg-fix-' . $id . '-t">Mark it fixed?</h2>'
        . '<p class="dlg-task">' . e($title) . '</p>'
        . '<label class="field"><span>What was done? (optional)</span><textarea name="text" rows="2" maxlength="300"'
        . ' placeholder="For example: The wall was repainted."></textarea></label>'
        . '<p class="hint">It leaves the open list, and ' . e($reporter) . ' sees that it\'s fixed.</p>'
        . '<div class="sheet-actions"><button type="button" class="btn btn-secondary" data-close>Cancel</button>'
        . '<button class="btn btn-ok btn-grow">' . icon('check') . 'Mark fixed</button></div></form></dialog>'
        . '</li>';
}

/**
 * The bottom of the paper form: who cleaned and sent it, who checked it, and when.
 * An approved apartment gets the checker's stamp.
 */
function sheet_record(?array $cl, string $status, string $date, string $cleaners): string
{
    if (!$cl || !in_array($status, ['waiting', 'approved'], true)) {
        return '';
    }
    $sender = first_name(user_name($cl['executed_by']));
    $sent = fmt_when($cl['completed_at'], $date);
    $cleaned = ($cleaners === '' || $cleaners === $sender)
        ? "$sender, sent $sent"
        : "$cleaners. Sent by $sender at $sent";
    $out = '<section class="record" aria-label="Sign-off"><dl>'
        . '<div><dt>Cleaned by</dt><dd>' . e($cleaned) . '</dd></div>';
    if ($status === 'approved') {
        $out .= '<div><dt>Checked by</dt><dd>' . e(user_name($cl['checked_by'])) . ', ' . e(fmt_when($cl['checked_at'], $date)) . '</dd></div>';
    } else {
        $out .= '<div><dt>Checked by</dt><dd class="record-empty">Not checked yet</dd></div>';
    }
    $out .= '</dl>';
    if ($status === 'approved') {
        $out .= '<div class="stamp" aria-hidden="true"><span class="stamp-word">Checked</span>'
            . '<span class="stamp-line">' . e(initials(user_name($cl['checked_by']))) . ' ' . e(date('j M Y', strtotime((string) $cl['checked_at']))) . '</span></div>';
    }
    return $out . '</section>';
}
