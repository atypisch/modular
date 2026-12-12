<?php
/**
 * Content rules shared by every writer of items: validation against the post type's field schema,
 * the audit trail and full revisions. Controllers keep reading the request; this holds the rules.
 */
namespace Modular\API;

use Modular\Fields\FieldRegistry;

class ContentService
{
    /** Keys of `data` that every item may carry besides its schema fields. */
    private const CORE_KEYS = ['featured_image'];

    /** The fields an item of this type has: the type's own plus the shared groups that match it. */
    public static function fieldsForType(\PDO $db, int $postTypeId): array
    {
        $stmt = $db->prepare('SELECT slug FROM post_types WHERE id = ? AND deleted_at IS NULL');
        $stmt->execute([$postTypeId]);
        $slug = $stmt->fetchColumn();
        if (!$slug) {
            return [];
        }
        $resolved = (new ResolveController($db))->resolvedFieldsetPreview($slug);
        $fields = $resolved['schema']['fields'] ?? [];
        $out = [];
        foreach ($fields as $f) {
            if (!is_array($f) || empty($f['name']) || empty($f['type'])) {
                continue;
            }
            if (FieldRegistry::isLayoutType($f['type']) || FieldRegistry::isUtilityType($f['type'])) {
                continue;
            }
            $out[$f['name']] = $f;
        }
        return $out;
    }

    public static function mediaExists(\PDO $db, $id): bool
    {
        if (!is_numeric($id) || (int) $id <= 0) {
            return false;
        }
        $stmt = $db->prepare('SELECT 1 FROM media WHERE id = ? AND deleted_at IS NULL');
        $stmt->execute([(int) $id]);
        return (bool) $stmt->fetchColumn();
    }

    private const MAX_DATA_BYTES = 1048576;
    private const SCALAR_TYPES = ['text', 'textarea', 'email', 'url', 'number', 'range', 'password', 'wysiwyg', 'editor', 'date', 'time', 'datetime'];

    private static function mediaIdOf($value): int
    {
        if (is_array($value)) {
            $value = $value['id'] ?? 0;
        }
        return (is_int($value) || (is_string($value) && ctype_digit($value))) ? (int) $value : 0;
    }

    /**
     * Check `data` against the schema.
     * @return array{data: array, errors: array<int, array{field: string, code: string, message: string}>}
     */
    public static function check(\PDO $db, int $postTypeId, $incoming, ?array $existing, bool $isCreate): array
    {
        $fields = self::fieldsForType($db, $postTypeId);
        $data = is_array($incoming) ? $incoming : [];
        $errors = [];
        $err = static function (string $field, string $code, string $message) use (&$errors): void {
            $errors[] = ['field' => $field, 'code' => $code, 'message' => $message];
        };
        if ($incoming !== null && !is_array($incoming)) {
            $err('data', 'invalid', '"data" must be an object of field values.');
            return ['data' => [], 'errors' => $errors];
        }
        if (strlen((string) json_encode($data)) > self::MAX_DATA_BYTES) {
            $err('data', 'too_large', 'The item holds more than ' . (self::MAX_DATA_BYTES / 1024) . ' KB of values.');
            return ['data' => [], 'errors' => $errors];
        }

        foreach ($data as $name => $value) {
            if (in_array($name, self::CORE_KEYS, true)) {
                if ($value !== null && $value !== '' && $value !== 0 && !self::mediaExists($db, self::mediaIdOf($value))) {
                    $err($name, 'media_not_found', 'The featured image is not a media item on this site.');
                }
                continue;
            }
            if (!isset($fields[$name])) {
                $err((string) $name, 'unknown_field', 'This post type has no field "' . $name . '".');
                continue;
            }
            $schema = $fields[$name];
            if (is_array($value) && in_array($schema['type'], self::SCALAR_TYPES, true)) {
                $err((string) $name, 'invalid', 'Field "' . $name . '" takes a single value, not a list or object.');
                continue;
            }
            $contract = FieldRegistry::getContract($schema['type'], $schema);
            if ($contract) {
                $clean = $contract->sanitize($value);
                $ok = $contract->validate($clean, $schema);
                if ($ok !== true) {
                    $err($name, 'invalid', 'Invalid value' . (is_array($ok) ? ' (' . implode(', ', array_keys($ok)) . ')' : '') . '.');
                    continue;
                }
                $data[$name] = $clean;
            }
            if (in_array($schema['type'], ['image', 'file', 'audio'], true) && $data[$name] !== null && $data[$name] !== '') {
                if (!self::mediaExists($db, self::mediaIdOf($data[$name]))) {
                    $err($name, 'media_not_found', 'Field "' . $name . '" points to a media item that does not exist.');
                }
            }
        }

        // Required fields: all of them on create; on update only the ones this change touches (above).
        if ($isCreate) {
            foreach ($fields as $name => $schema) {
                if (!empty($schema['required']) && !array_key_exists($name, $data)) {
                    $err($name, 'required', 'Field "' . ($schema['label'] ?? $name) . '" is required.');
                }
            }
        }
        return ['data' => $data, 'errors' => $errors];
    }

    /** What an API client needs to know before writing: the site, its types and fields, taxonomies, menus. */
    public static function describeSite(\PDO $db, array $scopes = []): array
    {
        $setting = static function (string $name, $default = '') use ($db) {
            $stmt = $db->prepare('SELECT option_value FROM settings WHERE option_name = ?');
            $stmt->execute([$name]);
            $v = $stmt->fetchColumn();
            return $v === false ? $default : $v;
        };
        $version = '';
        $vf = dirname(__DIR__) . '/version.json';
        if (is_file($vf)) {
            $version = (string) (json_decode((string) file_get_contents($vf), true)['version'] ?? '');
        }
        $types = [];
        foreach ($db->query('SELECT id, name, slug, description, supports, hierarchical FROM post_types WHERE deleted_at IS NULL ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC) as $t) {
            $supports = json_decode((string) $t['supports'], true) ?: [];
            $fields = [];
            foreach (self::fieldsForType($db, (int) $t['id']) as $name => $f) {
                $fields[] = array_filter([
                    'name' => $name, 'type' => $f['type'], 'label' => $f['label'] ?? $name,
                    'required' => !empty($f['required']), 'options' => $f['choices'] ?? ($f['options'] ?? null),
                    'instructions' => $f['instructions'] ?? null,
                ], static fn($v) => $v !== null && $v !== false);
            }
            $types[] = [
                'id' => (int) $t['id'], 'slug' => $t['slug'], 'name' => $t['name'], 'description' => $t['description'],
                'supports' => $supports, 'featured_image' => in_array('thumbnail', $supports, true) || in_array('featured_image', $supports, true),
                'hierarchical' => (bool) $t['hierarchical'], 'fields' => $fields,
            ];
        }
        $tax = [];
        foreach ($db->query('SELECT id, name, slug FROM taxonomies WHERE deleted_at IS NULL ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC) as $x) {
            $stmt = $db->prepare('SELECT id, name, slug FROM terms WHERE taxonomy_id = ? AND deleted_at IS NULL ORDER BY `order`, name LIMIT 200');
            $stmt->execute([$x['id']]);
            $x['terms'] = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $tax[] = $x;
        }
        $menus = [];
        $stmt = $db->query("SELECT option_name FROM settings WHERE option_name LIKE 'site\\_menu\\_%'");
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $n) {
            $menus[] = substr($n, strlen('site_menu_'));
        }
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $origin = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $base = defined('BASE_PATH') ? rtrim((string) BASE_PATH, '/') : '';
        return [
            'name' => (string) $setting('site_name', 'Modular'),
            'url' => $origin . $base,
            'core_version' => $version,
            'post_types' => $types,
            'taxonomies' => $tax,
            'menu_locations' => $menus,
            'scopes' => $scopes,
        ];
    }

    /** A signed preview URL for one item. */
    public static function previewLink(\PDO $db, int $postId, int $ttlSeconds): ?array
    {
        require_once dirname(__DIR__) . '/functions/preview-link.php';
        $stmt = $db->prepare('SELECT p.slug, pt.slug AS type_slug FROM posts p INNER JOIN post_types pt ON pt.id = p.post_type_id WHERE p.id = ? AND p.deleted_at IS NULL');
        $stmt->execute([$postId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $exp = time() + max(60, min(30 * 86400, $ttlSeconds));
        $sig = md_preview_sign($postId, $exp);
        if ($sig === '') {
            return null;
        }
        foreach (['/functions/permalinks.php', '/functions/template-helpers.php'] as $f) {
            if (is_file(dirname(__DIR__) . $f)) {
                require_once dirname(__DIR__) . $f;
            }
        }
        $path = function_exists('get_post_permalink') ? get_post_permalink($row['type_slug'], $row['slug']) : '/' . $row['slug'];
        $site = preg_match('#^https?://#', $path) ? '' : self::describeSiteOrigin();
        $glue = strpos($path, '?') === false ? '?' : '&';
        return ['url' => $site . $path . $glue . http_build_query(['pv_id' => $postId, 'pv_exp' => $exp, 'pv_sig' => $sig]),
                'expires_at' => date('c', $exp)];
    }

    private static function describeSiteOrigin(): string
    {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        return $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
    }

    /** Audit entry (schema.sql activity_log). The token id is recorded, never the token. */
    public static function audit(\PDO $db, string $action, string $modelType, int $modelId, string $description, ?array $new = null): void
    {
        $cu = $GLOBALS['current_user'] ?? [];
        $actor = (int) ($cu['user_id'] ?? 0);
        if (!empty($cu['api_token_id'])) {
            $description .= ' (api token #' . (int) $cu['api_token_id'] . ')';
        }
        try {
            $stmt = $db->prepare('INSERT INTO activity_log (user_id, action, model_type, model_id, description, new_values, ip_address, user_agent, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())');
            $stmt->execute([$actor, $action, $modelType, $modelId, $description, $new ? json_encode($new) : null,
                substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45), substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)]);
        } catch (\PDOException $e) {
            error_log('Audit write failed: ' . $e->getMessage());
        }
    }

    /** Tell modules (search index, activity module) that an item changed. */
    public static function fire(string $hook, ...$args): void
    {
        try {
            if (class_exists('\\Modular\\Hooks')) {
                \Modular\Hooks::doAction($hook, ...$args);
            }
        } catch (\Throwable $e) {
            error_log('Hook ' . $hook . ' failed: ' . $e->getMessage());
        }
    }

    /** A full snapshot of the item as it is now. */
    public static function snapshot(\PDO $db, int $postId, int $userId): void
    {
        $stmt = $db->prepare('SELECT title, slug, status, `data`, `layout`, component_data, meta_data, featured_image FROM posts WHERE id = ?');
        $stmt->execute([$postId]);
        $p = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$p) {
            return;
        }
        $db->prepare('INSERT INTO post_revisions (post_id, title, slug, status, `data`, `layout`, component_data, meta_data, featured_image, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')
            ->execute([$postId, $p['title'], $p['slug'], $p['status'], $p['data'], $p['layout'], $p['component_data'], $p['meta_data'], $p['featured_image'], $userId]);
    }
}
