<?php
/**
 * API tokens for machine clients (an AI assistant, a script, another service).
 *
 * A token is "mdl_" + 48 hex characters. Only its SHA-256 is stored, so a database leak does not
 * leak working tokens; the value is shown once, when it is issued. A token belongs to an
 * administrator and stops working the moment that user is no longer an active admin. It carries
 * scopes, and a route that no scope names is refused (default deny).
 */
namespace Modular\API;

class ApiTokens
{
    public const PREFIX = 'mdl_';
    public const SCOPES = [
        'content:read'    => 'Read items, media and taxonomies',
        'content:write'   => 'Create and change items (drafts)',
        'content:publish' => 'Publish and schedule items',
        'content:delete'  => 'Move items and media to the trash',
        'media:write'     => 'Upload and change media',
        'structure:read'  => 'Read post types, field groups, components, settings',
        'structure:write' => 'Change post types, field groups, components, taxonomies',
    ];
    private const MAX_DAYS = 365;
    private const DEFAULT_DAYS = 90;

    /** [method, route pattern, scopes]. Anything not listed is refused for a token. */
    private const ROUTES = [
        ['GET',    '/api/v1/me', ['content:read']],
        ['GET',    '/api/v1/site', ['content:read']],
        ['GET',    '/api/v1/post-types', ['content:read']],
        ['GET',    '/api/v1/post-types/{id}', ['content:read']],
        ['GET',    '/api/v1/fields', ['content:read']],
        ['POST',   '/api/v1/schema/validate', ['content:read']],
        ['GET',    '/api/v1/posts', ['content:read']],
        ['GET',    '/api/v1/posts/{id}', ['content:read']],
        ['GET',    '/api/v1/posts/{id}/revisions', ['content:read']],
        ['GET',    '/api/v1/posts/{id}/revisions/{rev}', ['content:read']],
        ['GET',    '/api/v1/posts/{id}/preview-link', ['content:read']],
        ['POST',   '/api/v1/posts/{id}/revisions/{rev}/restore', ['content:write']],
        ['GET',    '/api/v1/posts/{id}/resolved-fieldset', ['content:read']],
        ['GET',    '/api/v1/resolved-fieldset', ['content:read']],
        ['GET',    '/api/v1/media', ['content:read']],
        ['GET',    '/api/v1/media/{id}', ['content:read']],
        ['GET',    '/api/v1/search', ['content:read']],
        ['GET',    '/api/v1/search/autocomplete', ['content:read']],
        ['GET',    '/api/v1/taxonomies', ['content:read']],
        ['GET',    '/api/v1/taxonomies/{id}', ['content:read']],
        ['GET',    '/api/v1/taxonomies/{id}/terms', ['content:read']],
        ['POST',   '/api/v1/posts', ['content:write']],
        ['PUT',    '/api/v1/posts/{id}', ['content:write']],
        ['POST',   '/api/v1/posts/reorder', ['content:write']],
        ['POST',   '/api/v1/posts/{id}/restore', ['content:write']],
        ['POST',   '/api/v1/taxonomies/{id}/terms', ['content:write']],
        ['PUT',    '/api/v1/taxonomies/{id}/terms/{termId}', ['content:write']],
        ['DELETE', '/api/v1/posts/{id}', ['content:delete']],
        ['POST',   '/api/v1/media/upload', ['media:write']],
        ['PUT',    '/api/v1/media/{id}', ['media:write']],
        ['POST',   '/api/v1/media/{id}/restore', ['media:write']],
        ['DELETE', '/api/v1/media/{id}', ['content:delete']],
        ['POST',   '/api/v1/media/{id}/delete', ['content:delete']],
        ['GET',    '/api/v1/field-groups', ['structure:read']],
        ['GET',    '/api/v1/field-groups/{id}', ['structure:read']],
        ['GET',    '/api/v1/components', ['structure:read']],
        ['GET',    '/api/v1/components/{id}', ['structure:read']],
        ['GET',    '/api/v1/settings', ['structure:read']],
        ['POST',   '/api/v1/post-types', ['structure:write']],
        ['PUT',    '/api/v1/post-types/{id}', ['structure:write']],
        ['DELETE', '/api/v1/post-types/{id}', ['structure:write']],
        ['POST',   '/api/v1/taxonomies', ['structure:write']],
        ['PUT',    '/api/v1/taxonomies/{id}', ['structure:write']],
        ['DELETE', '/api/v1/taxonomies/{id}', ['structure:write']],
        ['POST',   '/api/v1/field-groups', ['structure:write']],
        ['PUT',    '/api/v1/field-groups/{id}', ['structure:write']],
        ['PUT',    '/api/v1/field-groups/{id}/location', ['structure:write']],
        ['DELETE', '/api/v1/field-groups/{id}', ['structure:write']],
        ['POST',   '/api/v1/components', ['structure:write']],
        ['PUT',    '/api/v1/components/{id}', ['structure:write']],
        ['DELETE', '/api/v1/components/{id}', ['structure:write']],
    ];

    /** Scopes a request needs, or null when no token may call this route. */
    public static function requiredScopes(string $method, string $path, ?array $body = null): ?array
    {
        $path = '/' . trim($path, '/');
        foreach (self::ROUTES as [$m, $pattern, $scopes]) {
            if ($m !== $method) {
                continue;
            }
            $regex = '#^' . preg_replace('/\{(\w+)\}/', '([^/]+)', $pattern) . '$#';
            if (!preg_match($regex, $path)) {
                continue;
            }
            // Publishing is its own permission: a write that sets a live status needs it too.
            $isItemWrite = in_array($scopes, [['content:write']], true) && strpos($pattern, '/posts') !== false;
            if ($isItemWrite && is_array($body) && ((isset($body['status']) && (!is_string($body['status']) || in_array($body['status'], ['published', 'scheduled', 'publish', 'future'], true))) || !empty($body['published_at']))) {
                $scopes[] = 'content:publish';
            }
            return $scopes;
        }
        return null;
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Create a token. Returns the row data plus the one-time `token` value. */
    public static function issue(\PDO $db, int $userId, string $name, array $scopes, ?int $days = null): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) {
            throw new \InvalidArgumentException('Give the token a name (at most 120 characters).');
        }
        $scopes = array_values(array_unique($scopes));
        if (!$scopes) {
            throw new \InvalidArgumentException('Choose at least one scope.');
        }
        foreach ($scopes as $s) {
            if (!isset(self::SCOPES[$s])) {
                throw new \InvalidArgumentException('Unknown scope: ' . $s);
            }
        }
        $days = $days === null ? self::DEFAULT_DAYS : max(1, min(self::MAX_DAYS, $days));
        $token = self::PREFIX . bin2hex(random_bytes(24));
        $expires = date('Y-m-d H:i:s', time() + $days * 86400);
        $stmt = $db->prepare('INSERT INTO api_tokens (user_id, name, token_hash, token_prefix, scopes, expires_at, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())');
        $stmt->execute([$userId, $name, self::hash($token), substr($token, 0, 12), json_encode($scopes), $expires]);
        return [
            'id' => (int) $db->lastInsertId(),
            'name' => $name,
            'token' => $token,
            'token_prefix' => substr($token, 0, 12),
            'scopes' => $scopes,
            'expires_at' => $expires,
        ];
    }

    /** The live token row for this value (not revoked, not expired), or null. */
    public static function find(\PDO $db, string $token): ?array
    {
        if (strpos($token, self::PREFIX) !== 0 || strlen($token) !== 52) {
            return null;
        }
        $stmt = $db->prepare('SELECT * FROM api_tokens WHERE token_hash = ? AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at > NOW()) LIMIT 1');
        $stmt->execute([self::hash($token)]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['scopes'] = json_decode((string) $row['scopes'], true) ?: [];
        return $row;
    }

    public static function touch(\PDO $db, array $row): void
    {
        if (empty($row['last_used_at']) || strtotime($row['last_used_at']) < time() - 60) {
            $db->prepare('UPDATE api_tokens SET last_used_at = NOW() WHERE id = ?')->execute([$row['id']]);
        }
    }

    public static function listFor(\PDO $db, int $userId): array
    {
        $stmt = $db->prepare('SELECT id, name, token_prefix, scopes, expires_at, last_used_at, revoked_at, created_at FROM api_tokens WHERE user_id = ? ORDER BY id DESC');
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['scopes'] = json_decode((string) $r['scopes'], true) ?: [];
        }
        return $rows;
    }

    public static function revoke(\PDO $db, int $userId, int $id): bool
    {
        $stmt = $db->prepare('UPDATE api_tokens SET revoked_at = NOW() WHERE id = ? AND user_id = ? AND revoked_at IS NULL');
        $stmt->execute([$id, $userId]);
        return $stmt->rowCount() > 0;
    }
}
