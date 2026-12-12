<?php
/**
 * Full revisions: a revision keeps the item's field values, layout, status and featured image, not
 * only its title. Installs that predate this get the columns here; the definition itself lives in
 * admin/sql/schema.sql (post_revisions).
 */
$db = $GLOBALS['db'] ?? null;
if (!$db instanceof PDO) {
    throw new RuntimeException('Database connection not available.');
}
$has = static function (string $col) use ($db): bool {
    $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'post_revisions' AND COLUMN_NAME = ?");
    $stmt->execute([$col]);
    return (int) $stmt->fetchColumn() > 0;
};
$add = [
    'slug' => "varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL",
    'status' => "varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL",
    'data' => "json DEFAULT NULL",
    'layout' => "json DEFAULT NULL",
    'featured_image' => "int DEFAULT NULL",
];
foreach ($add as $col => $def) {
    if (!$has($col)) {
        $db->exec("ALTER TABLE post_revisions ADD COLUMN `$col` $def");
    }
}
