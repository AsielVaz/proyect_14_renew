<?php

declare(strict_types=1);

namespace App;

final class ChatIframeTicket
{
    public static function configuredKey(): string
    {
        $key = trim(\env_value('S14_CHAT_IFRAME_API_KEY', ''));
        return strlen($key) >= 32 ? $key : '';
    }

    public static function isOrigin(mixed $origin): bool
    {
        if (!is_string($origin) || strlen($origin) > 300
            || !preg_match('~^(?:https://[a-z0-9]+(?:[.-][a-z0-9]+)*|http://(?:localhost|127\.0\.0\.1))(?::[1-9][0-9]{0,4})?$~D', $origin)) {
            return false;
        }
        return parse_url($origin) !== false;
    }

    public static function issue(string $key, string $origin, int $user, int $wallet, int $now): string
    {
        $payload = rtrim(strtr(base64_encode(json_encode([
            'aud' => 's14-chat-iframe', 'origin' => $origin, 'user_id' => $user, 'wallet_id' => $wallet, 'exp' => $now + 300,
        ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        return $payload . '.' . self::sign($payload, $key);
    }

    public static function verify(string $authorization, string $key, int $now): array
    {
        $invalid = 'La autorización del chat venció o no es válida.';
        if (!preg_match('/^Bearer ([A-Za-z0-9_-]{1,768})\.([a-f0-9]{64})$/D', $authorization, $token)) {
            throw new ChatException($invalid, 401);
        }
        $decoded = base64_decode(strtr($token[1], '-_', '+/'), true);
        $claims = $decoded === false ? null : json_decode($decoded, true, 16);
        $origin = $claims['origin'] ?? null;
        if ($key === '' || !self::isOrigin($origin)
            || !hash_equals(self::sign($token[1], $key), $token[2])
            || ($claims['aud'] ?? null) !== 's14-chat-iframe'
            || !is_int($claims['exp'] ?? null) || $claims['exp'] <= $now || $claims['exp'] > $now + 300
            || !is_int($claims['user_id'] ?? null) || $claims['user_id'] <= 0 || $claims['user_id'] > 4294967295
            || !is_int($claims['wallet_id'] ?? null) || $claims['wallet_id'] <= 0 || $claims['wallet_id'] > 4294967295) {
            throw new ChatException($invalid, 401);
        }
        return $claims;
    }

    private static function sign(string $payload, string $key): string
    {
        return hash_hmac('sha256', 's14-chat-iframe:v2:' . $payload, $key);
    }
}
