<?php

namespace App\Shared\Help;

/**
 * WHA-2 · IAR-9 · Ayudante de IA para un canal de conversación. Solo entiende y responde: abre una opción del menú o
 * contesta con la ayuda. Nunca envía solicitudes, marca asistencia ni aprueba. Devuelve null si la persona no lo tiene
 * activo, si no entiende o si el proveedor no responde; el canal sigue entonces con su menú de siempre.
 */
interface ChannelAssistant
{
    /** @param  array<string, string>  $options  clave → qué hace cada opción disponible para la persona */
    public function option(string $text, array $options, string $userId, string $locale): ?string;

    public function answer(string $text, string $userId, string $locale): ?string;
}
