<?php

declare(strict_types=1);

namespace App;

final class ChatIframeTicket
{
    public static function configuredKeys(): array
    {
        $configured = json_decode(\env_value('S14_CHAT_IFRAME_KEYS', ''), true);
        return array_filter(is_array($configured) ? $configured : [], static function ($key, $origin): bool {
            return is_string($key) && strlen($key) >= 32 && is_string($origin)
                && preg_match('~^(?:https://[a-z0-9]+(?:[.-][a-z0-9]+)*|http://(?:localhost|127\.0\.0\.1))(?::[1-9][0-9]{0,4})?$~D', $origin);
        }, ARRAY_FILTER_USE_BOTH);
    }

    public static function verify(string $authorization, array $keys, int $now): array
    {
        $invalid = 'La autorización del chat venció o no es válida.';
        if (!preg_match('/^Bearer ([A-Za-z0-9_-]{1,768})\.([a-f0-9]{64})$/D', $authorization, $token)) {
            throw new ChatException($invalid, 401);
        }
        $decoded = base64_decode(strtr($token[1], '-_', '+/'), true);
        $claims = $decoded === false ? null : json_decode($decoded, true, 16);
        $origin = $claims['origin'] ?? null;
        if (!is_string($origin) || !isset($keys[$origin])
            || !hash_equals(hash_hmac('sha256', $token[1], $keys[$origin]), $token[2])
            || ($claims['aud'] ?? null) !== 's14-chat-iframe'
            || !is_int($claims['exp'] ?? null) || $claims['exp'] <= $now || $claims['exp'] > $now + 600
            || !is_int($claims['user_id'] ?? null) || $claims['user_id'] <= 0 || $claims['user_id'] > 4294967295
            || !is_int($claims['wallet_id'] ?? null) || $claims['wallet_id'] <= 0 || $claims['wallet_id'] > 4294967295) {
            throw new ChatException($invalid, 401);
        }
        return $claims;
    }
}
