<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

// Signing out changes state, so it only happens from the form on the Me page.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_valid()) {
    $_SESSION = [];
    session_regenerate_id(true);
    flash('You are signed out.');
    redirect('login.php');
}
redirect('me.php');
