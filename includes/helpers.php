<?php
declare(strict_types=1);

/** Escape text for HTML. */
function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

function today(): string
{
    return date('Y-m-d');
}

function is_ymd(?string $s): bool
{
    if (!is_string($s) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) {
        return false;
    }
    return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}

/** The working date from the query string. Never in the future. */
function param_date(string $key = 'd'): string
{
    $d = $_GET[$key] ?? $_POST[$key] ?? '';
    if (!is_ymd($d) || $d > today()) {
        return today();
    }
    return $d;
}

function add_days(string $ymd, int $n): string
{
    return date('Y-m-d', strtotime("$ymd $n day"));
}

function monday_of(string $ymd): string
{
    $dow = (int) date('N', strtotime($ymd)); // 1 = Monday
    return add_days($ymd, 1 - $dow);
}

/** "Thursday 11 December" (year added when it is not this year). */
function fmt_long(string $ymd): string
{
    $t = strtotime($ymd);
    return date('Y', $t) === date('Y') ? date('l j F', $t) : date('l j F Y', $t);
}

/** "Thu 11 Dec" */
function fmt_short(string $ymd): string
{
    return date('D j M', strtotime($ymd));
}

/** 12-hour clock: "2:57 PM". */
function fmt_time(string $dt): string
{
    return date('g:i A', strtotime($dt));
}

/** "2:57 PM", or "Fri 12 Dec, 2:57 PM" when it happened on another day. */
function fmt_when(?string $dt, ?string $sameDay = null): string
{
    if (!$dt) {
        return '';
    }
    $t = strtotime($dt);
    if ($sameDay !== null && date('Y-m-d', $t) === $sameDay) {
        return date('g:i A', $t);
    }
    return date('D j M, g:i A', $t);
}

function plural(int $n, string $one, string $many): string
{
    return $n . ' ' . ($n === 1 ? $one : $many);
}

function first_name(string $name): string
{
    return explode(' ', trim($name))[0];
}

/** Build a link: url('unit.php', ['d' => '2026-12-11', 'u' => 'deluxe-a']). */
function url(string $path, array $params = []): string
{
    $params = array_filter($params, fn($v) => $v !== null && $v !== '');
    return $params ? $path . '?' . http_build_query($params) : $path;
}

function redirect(string $to): never
{
    header('Location: ' . $to, true, 303);
    exit;
}

// ---------- One-time messages shown as a toast on the next page ----------

function flash(string $message, string $type = 'ok'): void
{
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}

function take_flash(): ?array
{
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

// ---------- CSRF protection for forms and the JSON API ----------

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_valid(): bool
{
    $sent = $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    return is_string($sent) && $sent !== '' && hash_equals(csrf_token(), $sent);
}

function csrf_check(): void
{
    if (!csrf_valid()) {
        flash('That form had expired, so nothing was saved. Please try again.', 'error');
        redirect($_SERVER['REQUEST_URI'] ?? 'index.php');
    }
}

// ---------- People ----------

/** "Amina Owusu" -> "AO", "Grace" -> "G". */
function initials(string $name): string
{
    $parts = preg_split('/\s+/u', trim($name)) ?: [''];
    $out = mb_substr($parts[0], 0, 1);
    if (count($parts) > 1) {
        $out .= mb_substr((string) end($parts), 0, 1);
    }
    return mb_strtoupper($out);
}


// ---------- Icons (inline SVG, 24px grid, drawn with the text colour) ----------

function icon(string $name, string $class = 'icon'): string
{
    static $paths = [
        'check'    => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
        'back'     => '<path d="M15 5l-7 7 7 7"/>',
        'next'     => '<path d="M9 5l7 7-7 7"/>',
        'flag'     => '<path d="M5.5 21V4"/><path d="M5.5 4.5h12l-2.6 4.3 2.6 4.3h-12"/>',
        'home'     => '<path d="M4 10.5L12 4l8 6.5V19a1.5 1.5 0 0 1-1.5 1.5H15v-6H9v6H5.5A1.5 1.5 0 0 1 4 19z"/>',
        'week'     => '<rect x="3.5" y="5" width="17" height="15.5" rx="2.5"/><path d="M3.5 10h17"/><path d="M8 3v4M16 3v4"/><path d="M8 14h.01M12 14h.01M16 14h.01M8 17.2h.01M12 17.2h.01"/>',
        'staff'    => '<circle cx="9" cy="8.5" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 5.2a3.5 3.5 0 0 1 0 6.6"/><path d="M18 14.3a6.5 6.5 0 0 1 3.5 5.7"/>',
        'me'       => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'print'    => '<path d="M7 9V3.5h10V9"/><rect x="3.5" y="9" width="17" height="8" rx="2"/><path d="M7 14h10v6.5H7z"/>',
        'lock'     => '<rect x="5" y="10.5" width="14" height="10" rx="2"/><path d="M8 10.5v-3a4 4 0 0 1 8 0v3"/>',
        'clock'    => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',
        'undo'     => '<path d="M9 14L4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/>',
        'out'      => '<path d="M14 4h4.5A1.5 1.5 0 0 1 20 5.5v13a1.5 1.5 0 0 1-1.5 1.5H14"/><path d="M9 8l-4 4 4 4"/><path d="M5 12h11"/>',
        'plus'     => '<path d="M12 5v14M5 12h14"/>',
        'send'     => '<path d="M20.5 3.5L10 14"/><path d="M20.5 3.5l-6.5 17-4-6.5-6.5-4z"/>',
        'copy'     => '<rect x="8.5" y="8.5" width="12" height="12" rx="2"/><path d="M15.5 8.5V5A1.5 1.5 0 0 0 14 3.5H5A1.5 1.5 0 0 0 3.5 5v9A1.5 1.5 0 0 0 5 15.5h3.5"/>',
        'phone'    => '<rect x="6.5" y="2.5" width="11" height="19" rx="2.5"/><path d="M10.5 18.5h3"/>',
        'assign'   => '<rect x="4.5" y="4.5" width="15" height="16.5" rx="2"/><path d="M9 4.5V3h6v1.5"/><path d="M8.5 10.5h7M8.5 14h7M8.5 17.5h4"/>',
        'refresh'  =>'<path d="M20 11a8 8 0 0 0-14.6-4.5L4 8"/><path d="M4 3.5V8h4.5"/><path d="M4 13a8 8 0 0 0 14.6 4.5L20 16"/><path d="M20 20.5V16h-4.5"/>',
        // Rooms
        'washroom' => '<path d="M3 12h18v1.5A5.5 5.5 0 0 1 15.5 19h-7A5.5 5.5 0 0 1 3 13.5z"/><path d="M5.5 12V6.2a2.2 2.2 0 0 1 4.1-1.1"/><path d="M8.5 6.5h2.5"/><path d="M7 19l-1 2M17 19l1 2"/>',
        'living'   => '<path d="M5 11V8a3 3 0 0 1 3-3h8a3 3 0 0 1 3 3v3"/><path d="M3 13a2 2 0 0 1 4 0v2h10v-2a2 2 0 0 1 4 0v3.5a1.5 1.5 0 0 1-1.5 1.5h-15A1.5 1.5 0 0 1 3 16.5z"/><path d="M6 18v2M18 18v2"/>',
        'bedroom'  => '<path d="M3 5v15"/><path d="M3 15h18v5"/><path d="M21 15v-2.5A3.5 3.5 0 0 0 17.5 9H11v6"/><circle cx="7" cy="11.5" r="2"/>',
        'kitchen'  => '<path d="M4.5 10.5h15V15a4.5 4.5 0 0 1-4.5 4.5H9A4.5 4.5 0 0 1 4.5 15z"/><path d="M2 10.5h2.5M19.5 10.5H22"/><path d="M9 7.5c0-1.2 1.2-1.2 1.2-2.5M13.5 7.5c0-1.2 1.2-1.2 1.2-2.5"/>',
    ];
    return '<svg class="' . e($class) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
        . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . ($paths[$name] ?? '') . '</svg>';
}

/** Small status mark shown next to status words (status is never shown by colour alone). */
function status_icon(string $status): string
{
    $inner = match ($status) {
        'new'      => '<circle cx="8" cy="8" r="6" fill="none" stroke="currentColor" stroke-width="1.6" stroke-dasharray="2.4 2.2"/>',
        'progress' => '<circle cx="8" cy="8" r="6" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="M8 2a6 6 0 0 1 0 12z" fill="currentColor"/>',
        'returned' => '<circle cx="8" cy="8" r="7" fill="currentColor"/><path class="si-mark" d="M7 4.6L4.6 7 7 9.4M5 7h4.2a2.4 2.4 0 0 1 0 4.8H8"/>',
        'waiting'  => '<circle cx="8" cy="8" r="7" fill="currentColor"/><path class="si-mark" d="M8 4.3V8l2.3 1.6"/>',
        'approved' => '<circle cx="8" cy="8" r="7" fill="currentColor"/><path class="si-mark" d="M4.7 8.2l2.2 2.2 4.4-4.6"/>',
        default    => '',
    };
    return '<svg class="status-icon" viewBox="0 0 16 16" aria-hidden="true" focusable="false">' . $inner . '</svg>';
}
