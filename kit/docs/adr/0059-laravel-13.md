# 0059 · La API pasa de Laravel 12 a Laravel 13

- **Estado**: Propuesta hasta que la integración continua quede en verde
- **Fecha**: 2026-12-31
- **Decisión de origen**: P-24 de la auditoría del equipo; actualiza la versión fijada en el ADR 0004
- **Quién decide**: Dirección del producto

## Contexto

El soporte de seguridad de Laravel 12 termina el 24/02/2027. El resto del stack del ADR 0004 no cambia.

## Decisión

Usar Laravel 13 con PHP 8.4, y Pest 4 y PHPUnit 12 en las pruebas.

## Consecuencias

- La caché no reconstruye objetos (`serializable_classes` en `false`): solo se guardan textos, números y arreglos.
- `brick/math` queda fijada en 0.14: hace los cálculos exactos de planilla y no debe cambiar de versión como efecto de otra actualización.
- Los prefijos de caché y de Redis y los nombres de las cookies ya son propios del proyecto, así que nadie pierde su sesión al actualizar.

## Comprobación

Las cuatro verificaciones de la integración continua en verde con el `composer.lock` nuevo.
