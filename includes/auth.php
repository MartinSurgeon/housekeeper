<?php
declare(strict_types=1);

/** The signed-in person, or null. Re-read each request so a deactivated account is signed out at once. */
function current_user(): ?array
{
    static $user = false;
    if ($user === false) {
        $user = null;
        if (!empty($_SESSION['uid'])) {
            $row = q('SELECT id, name, phone, role FROM users WHERE id = ? AND is_active = 1 AND phone IS NOT NULL',
                [(int) $_SESSION['uid']])->fetch();
            if ($row) {
                $row['id'] = (int) $row['id'];
                $user = $row;
            } else {
                unset($_SESSION['uid']);
            }
        }
    }
    return $user;
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        redirect('login.php');
    }
    return $u;
}

function is_admin(?array $u = null): bool
{
    $u ??= current_user();
    return $u !== null && $u['role'] === 'admin';
}

function require_admin(): array
{
    $u = require_login();
    if ($u['role'] !== 'admin') {
        flash('Only an admin can open that page.', 'error');
        redirect('index.php');
    }
    return $u;
}

function role_name(string $role): string
{
    return $role === 'admin' ? 'Admin' : 'Housekeeper';
}

function login_user(int $id): void
{
    session_regenerate_id(true);
    $_SESSION['uid'] = $id;
}

// ---------- PINs ----------

function valid_pin(string $pin): bool
{
    return (bool) preg_match('/^\d{4,6}$/', $pin);
}

/** PINs anyone could guess: 0000, 1111, 1234, 4321, 123456 ... */
function weak_pin(string $pin): bool
{
    if (preg_match('/^(\d)\1+$/', $pin)) {
        return true;
    }
    return str_contains('0123456789', $pin) || str_contains('9876543210', $pin);
}

/** Problem with a new PIN, or '' when it is fine. */
function pin_problem(string $pin): string
{
    if (!valid_pin($pin)) {
        return 'A PIN is 4 to 6 numbers.';
    }
    if (weak_pin($pin)) {
        return 'That PIN is too easy to guess. Avoid repeated or counting numbers like 1111 or 1234.';
    }
    return '';
}

/** A random PIN of 4 numbers that is not easy to guess. */
function random_pin(): string
{
    do {
        $pin = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    } while (weak_pin($pin));
    return $pin;
}

// ---------- Names and phone numbers ----------

/** Trim and tidy a person's name; '' when unusable. */
function clean_name(string $name): string
{
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
    return mb_strlen($name) <= 60 ? $name : '';
}

/**
 * Store a phone number as digits, with "+" kept when it was typed.
 * "024 123-4567" -> "0241234567", "+233 24 123 4567" -> "+233241234567". '' when unusable.
 */
function clean_phone(string $raw): string
{
    $raw = trim($raw);
    $plus = str_starts_with($raw, '+');
    $digits = preg_replace('/\D+/', '', $raw) ?? '';
    if (str_starts_with($digits, '00')) {
        $digits = substr($digits, 2);
        $plus = true;
    }
    if (strlen($digits) < 7 || strlen($digits) > 15) {
        return '';
    }
    return ($plus ? '+' : '') . $digits;
}

/**
 * The last 9 digits identify a number, so "0241234567", "+233241234567" and
 * "233 24 123 4567" all find the same person, however the admin typed it.
 */
function phone_key(string $phone): string
{
    return substr(preg_replace('/\D+/', '', $phone) ?? '', -9);
}

/** "024 123 4567" for local 10-digit numbers; other numbers as saved. */
function fmt_phone(?string $phone): string
{
    if (!$phone) {
        return '';
    }
    if (preg_match('/^(0\d{2})(\d{3})(\d{4})$/', $phone, $m)) {
        return "$m[1] $m[2] $m[3]";
    }
    return $phone;
}

/** "ending in 4567" style hint that doesn't show the whole number. */
function phone_tail(string $phone): string
{
    return substr(preg_replace('/\D+/', '', $phone) ?? '', -4);
}

const USER_KEY_SQL = "RIGHT(REPLACE(phone, '+', ''), 9)";

function user_by_phone(string $phone): ?array
{
    if ($phone === '') {
        return null;
    }
    $row = q('SELECT id, name, phone, role, pin_hash, is_active, failed_attempts, locked_until FROM users
              WHERE phone IS NOT NULL AND ' . USER_KEY_SQL . ' = ? LIMIT 1', [phone_key($phone)])->fetch();
    return $row ?: null;
}

/** Someone else already uses this number. */
function phone_taken(string $phone, int $exceptId = 0): bool
{
    return (bool) q('SELECT id FROM users WHERE phone IS NOT NULL AND ' . USER_KEY_SQL . ' = ? AND id <> ? LIMIT 1',
        [phone_key($phone), $exceptId])->fetch();
}

// ---------- "Remember this phone" so next time only the PIN is needed ----------

function remember_phone(string $phone): void
{
    setcookie('hk_phone', $phone, [
        'expires'  => time() + REMEMBER_DAYS * 86400,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => is_https(),
    ]);
}

function forget_phone(): void
{
    setcookie('hk_phone', '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => is_https()]);
    unset($_COOKIE['hk_phone']);
}

function remembered_phone(): string
{
    return clean_phone((string) ($_COOKIE['hk_phone'] ?? ''));
}
