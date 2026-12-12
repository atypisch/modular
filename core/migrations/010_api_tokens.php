<?php
/**
 * API tokens table for installs that predate it. The definition lives only in admin/sql/schema.sql
 * (the single core schema); this applies that one statement, so the two cannot drift apart.
 */
$db = $GLOBALS['db'] ?? null;
if (!$db instanceof PDO) {
    throw new RuntimeException('Database connection not available.');
}
$sql = file_get_contents(__DIR__ . '/../../admin/sql/schema.sql');
if (!preg_match('/CREATE TABLE IF NOT EXISTS `api_tokens`.*?;\s*$/ms', $sql, $m)) {
    // fall back to the statement boundary
    if (!preg_match('/CREATE TABLE IF NOT EXISTS `api_tokens` \(.*?\) ENGINE=InnoDB[^;]*;/s', $sql, $m)) {
        throw new RuntimeException('api_tokens definition not found in schema.sql');
    }
}
$db->exec($m[0]);
