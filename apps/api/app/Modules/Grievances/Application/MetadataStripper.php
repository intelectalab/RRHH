<?php

namespace App\Modules\Grievances\Application;

/**
 * DEN-1 · RN-DEN-09 · Limpia los metadatos de la evidencia antes de guardarla, sin librerías externas:
 *  - JPEG: quita los segmentos APP1 a APP15 (EXIF con GPS y equipo, XMP, IPTC) y los comentarios (COM);
 *  - PNG: quita los fragmentos de texto, fecha y EXIF (tEXt, zTXt, iTXt, tIME, eXIf);
 *  - PDF: vacía el diccionario de información (autor, creador, productor, fechas) y el XMP con espacios del mismo largo,
 *    para no romper la tabla de referencias del archivo;
 *  - texto: se guarda tal cual (no tiene metadatos propios).
 * Otros formatos se rechazan: no se puede garantizar su limpieza.
 */
final class MetadataStripper
{
    public const MIMES = ['image/jpeg', 'image/png', 'application/pdf', 'text/plain'];

    public static function strip(string $contents, string $mime): ?string
    {
        return match ($mime) {
            'image/jpeg' => self::jpeg($contents),
            'image/png' => self::png($contents),
            'application/pdf' => self::pdf($contents),
            'text/plain' => $contents,
            default => null,
        };
    }

    private static function jpeg(string $s): ?string
    {
        if (substr($s, 0, 2) !== "\xFF\xD8") {
            return null;
        }
        $out = "\xFF\xD8";
        $i = 2;
        $n = strlen($s);
        while ($i + 4 <= $n) {
            if ($s[$i] !== "\xFF") {
                return null;
            }
            $marker = ord($s[$i + 1]);
            if ($marker === 0xDA) {
                // Inicio de los datos de la imagen: el resto se copia tal cual.
                return $out.substr($s, $i);
            }
            if ($marker === 0xD8 || ($marker >= 0xD0 && $marker <= 0xD7) || $marker === 0x01) {
                $out .= substr($s, $i, 2);
                $i += 2;

                continue;
            }
            $len = (ord($s[$i + 2]) << 8) | ord($s[$i + 3]);
            if ($len < 2 || $i + 2 + $len > $n) {
                return null;
            }
            $isMeta = ($marker >= 0xE1 && $marker <= 0xEF) || $marker === 0xFE;
            if (! $isMeta) {
                $out .= substr($s, $i, 2 + $len);
            }
            $i += 2 + $len;
        }

        return null;
    }

    private static function png(string $s): ?string
    {
        if (substr($s, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            return null;
        }
        $out = substr($s, 0, 8);
        $i = 8;
        $n = strlen($s);
        $drop = ['tEXt', 'zTXt', 'iTXt', 'tIME', 'eXIf'];
        while ($i + 12 <= $n) {
            $len = unpack('N', substr($s, $i, 4));
            $len = is_array($len) ? (int) $len[1] : -1;
            $type = substr($s, $i + 4, 4);
            if ($len < 0 || $i + 12 + $len > $n) {
                return null;
            }
            if (! in_array($type, $drop, true)) {
                $out .= substr($s, $i, 12 + $len);
            }
            $i += 12 + $len;
            if ($type === 'IEND') {
                return $out;
            }
        }

        return null;
    }

    private static function pdf(string $s): ?string
    {
        if (substr($s, 0, 5) !== '%PDF-') {
            return null;
        }
        // Valores del diccionario de información: /Clave (texto) o /Clave <hex>; se reemplazan por espacios del mismo largo.
        $s = (string) preg_replace_callback('#/(Author|Creator|Producer|Title|Subject|Keywords|CreationDate|ModDate)\s*(\((?:\\\\.|[^\\\\)])*\)|<[0-9A-Fa-f\s]*>)#',
            function (array $m): string {
                $value = $m[2];
                $open = $value[0];
                $close = $open === '(' ? ')' : '>';

                return '/'.$m[1].' '.$open.str_repeat(' ', max(0, strlen($m[0]) - strlen($m[1]) - 4)).$close;
            }, $s);
        // Paquete XMP: se blanquea su contenido conservando el largo del flujo.
        $s = (string) preg_replace_callback('#<x:xmpmeta.*?</x:xmpmeta>#s', fn (array $m): string => str_repeat(' ', strlen($m[0])), $s);

        return $s;
    }
}
