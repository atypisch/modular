<?php
/**
 * JWT Authentication
 * Handles token generation and validation
 */

namespace Modular\Auth;

class JWT {
    private $secret;
    private $algorithm = 'HS256';
    
    public function __construct($secret = null) {
        $this->secret = $secret ?? $this->getDefaultSecret();
    }
    
    /**
     * The signing secret is per install: JWT_SECRET from config.local.php or the process
     * environment. There is deliberately no built-in default, because the source is public
     * and a shared default would let anyone mint a valid token for any site.
     */
    private function getDefaultSecret() {
        $secret = defined('JWT_SECRET') ? JWT_SECRET : getenv('JWT_SECRET');
        return is_string($secret) ? $secret : '';
    }

    private function hasSecret() {
        return strlen($this->secret) >= 32;
    }
    
    public function encode($payload, $expiration = 3600) {
        if (!$this->hasSecret()) {
            throw new \RuntimeException('JWT secret is not configured');
        }
        $header = [
            'typ' => 'JWT',
            'alg' => $this->algorithm
        ];
        
        $payload['iat'] = time();
        $payload['exp'] = time() + $expiration;
        
        $headerEncoded = $this->base64UrlEncode(json_encode($header));
        $payloadEncoded = $this->base64UrlEncode(json_encode($payload));
        
        $signature = hash_hmac('sha256', "$headerEncoded.$payloadEncoded", $this->secret, true);
        $signatureEncoded = $this->base64UrlEncode($signature);
        
        return "$headerEncoded.$payloadEncoded.$signatureEncoded";
    }
    
    public function decode($token) {
        if (!$this->hasSecret()) {
            return false;
        }
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return false;
        }
        
        list($headerEncoded, $payloadEncoded, $signatureEncoded) = $parts;
        
        $signature = $this->base64UrlDecode($signatureEncoded);
        $expectedSignature = hash_hmac('sha256', "$headerEncoded.$payloadEncoded", $this->secret, true);
        
        if (!hash_equals($signature, $expectedSignature)) {
            return false;
        }
        
        $payload = json_decode($this->base64UrlDecode($payloadEncoded), true);
        
        if (isset($payload['exp']) && $payload['exp'] < time()) {
            return false;
        }
        
        return $payload;
    }
    
    private function base64UrlEncode($data) {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
    
    private function base64UrlDecode($data) {
        return base64_decode(strtr($data, '-_', '+/'));
    }
}


