<?php

namespace FluentCart\Api\Cookie;

class Cookie
{
    private static string $key = 'fct_cart_hash';

    private static string $instantKey = 'fct_instant_cart_hash';

    public static function getCartHash(string $default = ''): string
    {
        $hash = \FluentCart\Framework\Http\Cookie::get(static::getCartHashKey(), $default);
        return trim($hash);
    }

    public static function getCartHashKey(): string
    {
        return self::$key;
    }

    public static function setCartHash(string $cartHash): void
    {
        static::write(static::getCartHashKey(), $cartHash);
    }

    // The guest's last instant cart, so reloading an instant link reuses it.
    public static function getInstantCartHash(): string
    {
        return trim((string)\FluentCart\Framework\Http\Cookie::get(self::$instantKey, ''));
    }

    public static function setInstantCartHash(string $cartHash): void
    {
        if (!headers_sent()) {
            static::write(self::$instantKey, $cartHash);
        }
    }

    private static function write(string $key, string $value): void
    {
        $expireTime = apply_filters('fluent_cart/cart_cookie_minutes', time() + 24 * 60 * 30);
        setcookie($key, $value, [
            'expires'  => $expireTime,
            'path'     => COOKIEPATH,
            'domain'   => COOKIE_DOMAIN,
            'secure'   => is_ssl(),
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
    }

    public static function deleteCartHash(): void
    {
        \FluentCart\Framework\Http\Cookie::delete(
            static::getCartHashKey(),
            COOKIEPATH,
            COOKIE_DOMAIN
        );
        //setcookie(static::getCartHashKey(), false, time() - 1000, COOKIEPATH, COOKIE_DOMAIN);
    }
}
