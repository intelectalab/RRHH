<?php

namespace App\Modules\Attendance\Domain;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Red en notación CIDR (IPv4 o IPv6) para la política de marcación web (ASI-2).
 */
final class Cidr
{
    public static function valid(string $cidr): bool
    {
        $parts = explode('/', trim($cidr));
        if (count($parts) > 2 || filter_var($parts[0], FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if (! isset($parts[1])) {
            return true;
        }
        $max = str_contains($parts[0], ':') ? 128 : 32;

        return ctype_digit($parts[1]) && (int) $parts[1] <= $max;
    }

    public static function contains(string $cidr, ?string $ip): bool
    {
        return $ip !== null && $ip !== '' && self::valid($cidr) && IpUtils::checkIp($ip, trim($cidr));
    }
}
