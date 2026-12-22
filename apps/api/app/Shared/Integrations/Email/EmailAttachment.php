<?php

namespace App\Shared\Integrations\Email;

/** Detalles comunes a los proveedores de correo por API. */
final class EmailAttachment
{
    private const TYPES = [
        'pdf' => 'application/pdf', 'ics' => 'text/calendar', 'csv' => 'text/csv', 'txt' => 'text/plain', 'zip' => 'application/zip',
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    public static function mime(string $name): string
    {
        return self::TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }

    /** «Nombre <dirección>» con el remitente propio ya verificado o el de la plataforma. */
    public static function sender(?string $from): string
    {
        $name = trim(str_replace(['"', '<', '>', "\r", "\n"], '', (string) config('mail.from.name', 'GestiaHR')));

        return $name.' <'.($from ?? (string) config('mail.from.address')).'>';
    }
}
