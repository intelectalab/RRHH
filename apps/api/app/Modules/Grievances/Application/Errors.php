<?php

namespace App\Modules\Grievances\Application;

use App\Shared\Exceptions\AyniException;

/**
 * Errores controlados del canal de denuncias y de los casos disciplinarios.
 */
final class Errors
{
    public static function invalid(string $field, string $key, string $rule = 'invalid', string $code = 'validation_failed'): AyniException
    {
        $message = (string) trans($key);

        return new AyniException($code, 422, $message, [['field' => $field, 'rule' => $rule, 'message' => $message]]);
    }

    /**
     * Para la persona que no puede saber que el caso existe (RN-DEN-03, RN-DIS-04): mismo 404 que un id inexistente.
     */
    public static function notFound(): AyniException
    {
        return new AyniException('not_found', 404);
    }

    public static function forbidden(string $key): AyniException
    {
        return new AyniException('forbidden', 403, (string) trans($key));
    }

    /**
     * @param  list<string>  $allowed
     */
    public static function transition(string $current, array $allowed, string $key): AyniException
    {
        return new AyniException('invalid_transition', 409, (string) trans($key), [], ['current_status' => $current, 'allowed_actions' => $allowed]);
    }

    public static function text(mixed $v, int $max = 10000): ?string
    {
        if (! is_string($v)) {
            return null;
        }
        $t = trim($v);

        return $t === '' ? null : mb_substr($t, 0, $max);
    }

    public static function date(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) ? $v : null;
    }

    public static function uuid(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v) === 1 ? strtolower($v) : null;
    }
}
