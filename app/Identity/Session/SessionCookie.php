<?php

declare(strict_types=1);

namespace Talyvane\Identity\Session;

final class SessionCookie
{
    public static function name(bool $https): string
    {
        return $https ? '__Host-talyvane' : 'talyvane_session';
    }

    public static function issue(string $token, bool $https): string
    {
        $name = self::name($https);
        $secure = $https ? '; Secure' : '';
        return $name . '=' . rawurlencode($token) . '; Path=/; HttpOnly; SameSite=Lax' . $secure;
    }

    public static function clear(bool $https): string
    {
        $name = self::name($https);
        $secure = $https ? '; Secure' : '';
        return $name . '=; Path=/; HttpOnly; SameSite=Lax; Max-Age=0' . $secure;
    }
}
