<?php

namespace App\Modules\Attendance\Infrastructure\Connectors;

use App\Modules\Attendance\Domain\ClockFileParser;

/**
 * ASI-7 · Formato abierto «generic_csv» (docs/integraciones/relojes-biometricos.md): primera fila con cabeceras
 * device_user_id, punched_at y, opcional, kind; separador coma o punto y coma; UTF-8.
 */
final class GenericCsvParser implements ClockFileParser
{
    private const KIND_ALIASES = [
        'in' => 'in', 'entrada' => 'in', 'i' => 'in', '0' => 'in',
        'out' => 'out', 'salida' => 'out', 'o' => 'out', '1' => 'out',
        'break_start' => 'break_start', 'inicio_descanso' => 'break_start', '2' => 'break_start',
        'break_end' => 'break_end', 'fin_descanso' => 'break_end', '3' => 'break_end',
    ];

    public function connector(): string
    {
        return 'generic_csv';
    }

    public function parse(string $content): array
    {
        $content = (string) preg_replace('/^\xEF\xBB\xBF/', '', $content);
        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        $header = null;
        $out = [];
        foreach ($lines as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $sep = substr_count($line, ';') > substr_count($line, ',') ? ';' : ',';
            $cells = array_map(fn (?string $c): string => trim((string) $c), str_getcsv($line, $sep, '"', '\\'));
            if ($header === null) {
                $header = array_map(fn (?string $h): string => strtolower(trim((string) $h)), $cells);
                if (! in_array('device_user_id', $header, true) || ! in_array('punched_at', $header, true)) {
                    return [['error' => 'missing_header', 'line' => $i + 1]];
                }

                continue;
            }
            $row = [];
            foreach ($header as $k => $name) {
                $row[$name] = (string) ($cells[$k] ?? '');
            }
            if ($row['device_user_id'] === '' || $row['punched_at'] === '') {
                $out[] = ['error' => 'missing_value', 'line' => $i + 1];

                continue;
            }
            $kindRaw = strtolower($row['kind'] ?? '');
            if ($kindRaw !== '' && ! isset(self::KIND_ALIASES[$kindRaw])) {
                $out[] = ['error' => 'invalid_kind', 'line' => $i + 1];

                continue;
            }
            $out[] = ['device_user_id' => $row['device_user_id'], 'punched_at' => $row['punched_at'], 'kind' => $kindRaw === '' ? null : self::KIND_ALIASES[$kindRaw], 'line' => $i + 1];
        }

        return $out;
    }
}
