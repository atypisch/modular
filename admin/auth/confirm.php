<?php
// Core configuration / DB (uses migrations-based schema)
require_once dirname(__DIR__) . '/config/config.php';
// Session after config: config.php sets the session directory, and login and API must agree on it.
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$token = $_GET['token'] ?? '';

if (empty($token)) {
    $_SESSION['error'] = 'Invalid confirmation link';
    header('Location: ' . (defined('ADMIN_URL') ? ADMIN_URL : '/modular/admin') . '/auth/login.php');
    exit;
}

$userData = new userdata();
$user = $userData->getUserByConfirmationToken($token);

if (!$user) {
    $_SESSION['error'] = 'Invalid or expired confirmation link';
    header('Location: ' . (defined('ADMIN_URL') ? ADMIN_URL : '/modular/admin') . '/auth/login.php');
    exit;
}

if ($userData->confirmUser($token)) {
    $_SESSION['success'] = 'Your account has been confirmed! You can now log in.';
} else {
    $_SESSION['error'] = 'Failed to confirm your account. Please try again or contact support.';
}

header('Location: ' . (defined('ADMIN_URL') ? ADMIN_URL : '/modular/admin') . '/auth/login.php');
exit; 