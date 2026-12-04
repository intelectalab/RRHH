<?php

namespace App\Modules\Attendance\Domain;

/**
 * ASI-7 · Puerto: lee el archivo de marcas de un reloj (formato del fabricante) y devuelve marcas normalizadas.
 * Cada fabricante es un adaptador (generic_csv, zk_attlog…); la ingesta por API usa la misma forma.
 *
 * punched_at: fecha y hora tal como la escribe el reloj (con zona si la trae; sin zona se interpreta en la
 * zona horaria del dispositivo). kind: in|out|break_start|break_end o null si el reloj no lo indica.
 */
interface ClockFileParser
{
    public function connector(): string;

    /**
     * @return list<array{device_user_id: string, punched_at: string, kind: string|null, line: int}|array{error: string, line: int}>
     */
    public function parse(string $content): array;
}
