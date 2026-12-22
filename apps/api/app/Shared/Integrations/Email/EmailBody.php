<?php

namespace App\Shared\Integrations\Email;

/**
 * NOT-3 · Las dos versiones de un correo transaccional: HTML (con botón y enlace visible) y texto.
 *
 * Quien envía entrega solo texto o, si la organización publicó su marca, un documento HTML ya armado
 * (BrandingResolver::emailHtml). Aquí se completa la versión que falta, igual para todos los proveedores.
 */
final class EmailBody
{
    private const URL = '~https?://[^\s<>"\']+~';

    private function __construct(public readonly string $html, public readonly string $text) {}

    public static function from(string $subject, string $body): self
    {
        if (self::isHtml($body)) {
            return new self($body, self::toText($body));
        }

        return new self(self::wrap($subject, $body), $body);
    }

    public static function isHtml(string $body): bool
    {
        return preg_match('~^\s*(<!doctype html|<html)\b~i', $body) === 1;
    }

    private static function toText(string $html): string
    {
        $body = (string) preg_replace(['~<(head|style|script)\b.*?</\1>~is', '~<br\s*/?>\s*~i', '~</(p|div|h\d|li)>~i'], ['', "\n", "\n"], $html);
        $text = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
    }

    private static function wrap(string $subject, string $body): string
    {
        $button = '';
        $links = preg_match_all(self::URL, $body, $m) ?: 0;
        // Un solo enlace es la acción del correo: se muestra como botón y también escrito, por si el botón no abre.
        if ($links === 1) {
            $url = e(rtrim($m[0][0], '.,;)'));
            $button = '<p style="margin:24px 0"><a href="'.$url.'" style="display:inline-block;background:#0A3A73;color:#ffffff;text-decoration:none;'
                .'font-weight:bold;padding:12px 24px;border-radius:8px">'.e((string) trans('notifications.email.open')).'</a></p>';
        }
        $text = (string) preg_replace_callback(self::URL, function (array $u): string {
            $url = rtrim($u[0], '.,;)');

            return "\u{E000}".$url."\u{E001}".substr($u[0], strlen($url));
        }, $body);
        $text = nl2br(e($text));
        $text = (string) preg_replace('~\x{E000}(.+?)\x{E001}~u', '<a href="$1" style="color:#0A3A73;word-break:break-all">$1</a>', $text);

        return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>'.e($subject).'</title></head>'
            .'<body style="margin:0;background:#F3F5F9;font-family:Arial,sans-serif">'
            .'<div style="max-width:600px;margin:0 auto;background:#ffffff">'
            .'<div style="background:#0A3A73;padding:16px 24px"><strong style="font-size:18px;color:#ffffff">'.e((string) config('mail.from.name', 'GestiaHR')).'</strong></div>'
            .'<div style="padding:24px;color:#15202E;font-size:15px;line-height:1.5"><h1 style="margin:0 0 16px;font-size:20px">'.e($subject).'</h1>'.$text.$button.'</div>'
            .'<div style="padding:16px 24px;color:#5B6678;font-size:12px">'.e((string) trans('notifications.email.footer')).'</div></div></body></html>';
    }
}
