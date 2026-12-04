<?php

namespace App\Modules\Attendance\Infrastructure\Connectors;

use App\Modules\Attendance\Domain\ClockFileParser;

/**
 * ASI-7 · Adaptador «zk_attlog»: archivo de registros que exportan los relojes de la familia ZKTeco por USB
 * (attlog.dat). Una marca por línea, separada por tabuladores: identificador del usuario, fecha y hora
 * (AAAA-MM-DD HH:MM:SS, hora local del reloj), modo de verificación, estado y código de trabajo.
 * Estado: 0 entrada, 1 salida, 2 inicio de descanso, 3 fin de descanso, 4 entrada de sobretiempo,
 * 5 salida de sobretiempo; cualquier otro valor se deja sin tipo (se infiere al registrar).
 */
final class ZkAttlogParser implements ClockFileParser
{
    private const STATES = ['0' => 'in', '1' => 'out', '2' => 'break_start', '3' => 'break_end', '4' => 'in', '5' => 'out'];

    public function connector(): string
    {
        return 'zk_attlog';
    }

    public function parse(string $content): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = array_values(array_filter(array_map('trim', preg_split('/\t/', trim($line)) ?: []), fn (string $c): bool => $c !== ''));
            if (count($cells) < 2 || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $cells[1]) !== 1) {
                $out[] = ['error' => 'invalid_line', 'line' => $i + 1];

                continue;
            }
            $state = $cells[3] ?? null;
            $out[] = ['device_user_id' => $cells[0], 'punched_at' => $cells[1], 'kind' => $state === null ? null : (self::STATES[$state] ?? null), 'line' => $i + 1];
        }

        return $out;
    }
}
