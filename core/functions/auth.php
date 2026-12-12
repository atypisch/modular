<?php
/**
 * Authentication helper functions
 */

if (!function_exists('start_session_safe')) {
    /**
     * Start session safely (only if not already started)
     */
    function start_session_safe() {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }
}

if (!function_exists('require_auth')) {
    /**
     * Check if user is logged in and is admin
     * Redirect to login page if not authenticated
     */
    function require_auth() {
        if (empty($_SESSION['cms_authenticated'])) {
            $_SESSION['redirect_after_login'] = $_SERVER['REQUEST_URI'];
            header('Location: ' . (function_exists('admin_url') ? admin_url('auth/login.php') : (defined('ADMIN_URL') ? ADMIN_URL . '/auth/login.php' : '/modular/admin/auth/login.php')));
            exit;
        }
        
        // For admin-only pages
        if (($_SESSION['cms_user_role'] ?? '') !== 'admin') {
            $_SESSION['error'] = 'You do not have permission to access this page.';
            header('Location: ' . (function_exists('admin_url') ? admin_url('index.php') : (defined('ADMIN_URL') ? ADMIN_URL . '/index.php' : '/modular/admin/index.php')));
            exit;
        }
    }
}

if (!function_exists('is_logged_in')) {
    /**
     * Check if user is logged in
     */
    function is_logged_in() {
        // CMS auth is its own system: only a Modular CMS login (process_login.php, the
        // API relogin, the installer) sets `cms_authenticated`. The SIMEZU front-end
        // login writes user_id/user_role and must never satisfy this.
        return !empty($_SESSION['cms_authenticated']);
    }
}

if (!function_exists('is_admin')) {
    /**
     * Check if logged in user is an admin
     */
    function is_admin() {
        return !empty($_SESSION['cms_authenticated']) && ($_SESSION['cms_user_role'] ?? '') === 'admin';
    }
}

if (!function_exists('get_current_user')) {
    /**
     * Get current user data
     */
    function get_current_user() {
        if (!is_logged_in()) {
            return null;
        }
        
        return [
            'id' => $_SESSION['cms_user_id'] ?? null,
            'email' => $_SESSION['user_email'] ?? '',
            'name' => $_SESSION['user_name'] ?? '',
            'role' => $_SESSION['cms_user_role'] ?? ''
        ];
    }
}
