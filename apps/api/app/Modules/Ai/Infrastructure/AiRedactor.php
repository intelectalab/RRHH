<?php

namespace App\Modules\Ai\Infrastructure;

/** IAR-3 · Quita correos, teléfonos, documentos y cuentas antes de enviar un texto al proveedor de IA. */
final class AiRedactor
{
    public static function clean(string $text): string
    {
        $text = (string) preg_replace('/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/u', '[correo]', $text);

        // Ocho dígitos o más, aunque lleven espacios o guiones (DNI, RUC, celular, cuenta, CCI). Las fechas se conservan.
        return (string) preg_replace_callback('/(?<![\w.,\/-])\+?\d(?:[ -]?\d){7,}(?![\w\/])/u',
            fn (array $m): string => preg_match('/^\d{4}-\d{2}-\d{2}(?: \d{4}-\d{2}-\d{2})*$/', $m[0]) === 1 ? $m[0] : '[número]', $text);
    }
}
