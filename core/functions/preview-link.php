<?php
/**
 * Signed, expiring preview links for one item (draft, scheduled or live), usable without a login.
 * The signature covers the item id and the expiry; it cannot be reused for another item, and
 * changing the expiry breaks it. Keyed with JWT_SECRET (the one secret every install must have).
 */
if (!function_exists('md_preview_key')) {
    function md_preview_key(): string
    {
        $secret = defined('JWT_SECRET') ? (string) JWT_SECRET : (string) getenv('JWT_SECRET');
        return strlen($secret) >= 32 ? hash_hmac('sha256', 'item-preview', $secret, true) : '';
    }

    function md_preview_sign(int $postId, int $expires): string
    {
        $key = md_preview_key();
        return $key === '' ? '' : hash_hmac('sha256', $postId . '|' . $expires, $key);
    }

    /** The item id a valid signed preview request is for, or 0. */
    function md_preview_verified_id(array $query): int
    {
        $id = (int) ($query['pv_id'] ?? 0);
        $exp = (int) ($query['pv_exp'] ?? 0);
        $sig = (string) ($query['pv_sig'] ?? '');
        if ($id <= 0 || $exp < time() || $sig === '') {
            return 0;
        }
        $want = md_preview_sign($id, $exp);
        return ($want !== '' && hash_equals($want, $sig)) ? $id : 0;
    }
}
