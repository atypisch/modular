<?php
/**
 * Check if Modular CMS is installed.
 * We consider the system installed once the setup flow has completed
 * and written the installed.php marker file.
 * 
 * @return bool True if installed, false otherwise
 */
function isInstalled() {
    return file_exists(__DIR__ . '/../admin/config/installed.php');
}

/**
 * True once the configured database already has a user. The setup scripts check this
 * so a finished site can never be re-installed, re-pointed at another database or
 * handed a new admin account through them. (installed.php cannot be the test: release
 * packages ship it.)
 */
function installerLocked() {
    if (!isset($GLOBALS['db'])) {
        // No database answer. On a site that was configured (config.local.php exists) that is an
        // outage, not a fresh install: stay closed, or a DB hiccup lets anyone rewrite the config.
        return file_exists(__DIR__ . '/../admin/config/config.local.php');
    }
    try {
        // Locked once an administrator exists. (The placeholder row the first migration seeds has no
        // role, so a half-finished install is not locked out of finishing.)
        return (int) $GLOBALS['db']->query(
            "SELECT COUNT(*) FROM users u
             WHERE u.deleted_at IS NULL AND (u.role = 'admin' OR EXISTS (
                 SELECT 1 FROM user_roles ur INNER JOIN roles r ON r.id = ur.role_id
                 WHERE ur.user_id = u.id AND r.name = 'admin'))"
        )->fetchColumn() > 0;
    } catch (\PDOException $e) {
        return false; // connected, but no users table yet: a fresh database
    }
}

/**
 * Check if all required directories exist and are writable
 * 
 * @return array Array of directory status checks
 */
function checkDirectoryDependencies() {
    $baseDir = __DIR__ . '/../';
    $directories = [
        'admin/config' => false,
        'admin/assets/css' => false,
        'admin/assets/js' => false,
        'public/uploads/media' => false,
        'public/uploads/cache' => false,
        'public/uploads/logs' => false,
    ];
    
    foreach ($directories as $dir => &$status) {
        $fullPath = $baseDir . $dir;
        if (!file_exists($fullPath)) {
            // Try to create the directory if it doesn't exist
            if (@mkdir($fullPath, 0755, true)) {
                $status = is_writable($fullPath);
            }
        } else {
            $status = is_writable($fullPath);
        }
    }
    
    return $directories;
}

/**
 * Get any error messages related to directory permissions
 * 
 * @return array Array of error messages
 */
function getDirectoryErrors() {
    $errors = [];
    $directories = checkDirectoryDependencies();
    
    foreach ($directories as $dir => $status) {
        if (!$status) {
            $errors[] = "Directory '$dir' is not writable or could not be created.";
        }
    }
    
    return $errors;
}

?>