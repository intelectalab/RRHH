<?php

namespace App\Shared\Integrations\WhatsApp;

/**
 * NOT-5 · Traduce una plantilla de GestiaHR ({organization}, {code}…) al formato de Meta: nombre estable, variables
 * numeradas y sin variables al inicio ni al final, que Meta rechaza.
 */
final class MetaTemplate
{
    /** Códigos de un solo uso: van en la categoría de autenticación, con el texto fijo de Meta y botón para copiar. */
    private const AUTHENTICATION = ['identity.login_code', 'identity.activation_code'];

    private const PREFIX = ['es' => 'Aviso de ', 'en' => 'Notice from ', 'pt' => 'Aviso de '];

    private const PLACEHOLDER = '/\{([a-z_]+)\}/';

    public static function isAuthentication(string $code): bool
    {
        return in_array($code, self::AUTHENTICATION, true);
    }

    /** Cambia si cambia el texto: una versión nueva se aprueba aparte y la anterior sigue sirviendo mientras tanto. */
    public static function name(string $code, string $body): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($code)), '_');

        return mb_substr('gestiahr_'.$slug, 0, 80).(self::isAuthentication($code) ? '' : '_'.substr(hash('sha256', $body), 0, 8));
    }

    public static function reference(string $name, string $locale): string
    {
        return $name.':'.$locale;
    }

    /** @return array{0: string, 1: string} nombre e idioma */
    public static function parse(string $reference): array
    {
        $parts = explode(':', $reference, 2);

        return [$parts[0], $parts[1] ?? 'es'];
    }

    /** @return list<string> variables en el orden en que aparecen (con repeticiones) */
    public static function variables(string $body): array
    {
        preg_match_all(self::PLACEHOLDER, $body, $m);

        return $m[1];
    }

    public static function body(string $body, string $locale): string
    {
        $n = 0;
        $text = trim((string) preg_replace_callback(self::PLACEHOLDER, function () use (&$n): string {
            $n++;

            return '{{'.$n.'}}';
        }, $body));
        if (str_starts_with($text, '{{')) {
            $text = (self::PREFIX[$locale] ?? self::PREFIX['es']).$text;
        }

        return str_ends_with($text, '}}') ? $text."\nGestiaHR" : $text;
    }

    /** Meta no admite saltos de línea, tabulaciones ni espacios largos dentro de una variable. */
    public static function clean(string $value): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));

        return $value === '' ? '-' : mb_substr($value, 0, 900);
    }
}
