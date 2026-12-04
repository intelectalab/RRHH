# 0027 · Réplica de lectura y almacén analítico

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: A-07 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

(a) tablas de agregados en la misma base; (b) réplica de lectura para reportes; (c) almacén analítico separado.

## Decisión

Se acepta la recomendación del kit: (a) hasta la fase 8, con las consultas de analítica detrás de una interfaz; (b) cuando el constructor de reportes entre en uso; (c) solo con evidencia de carga.


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de A-07 citan este ADR y sus pruebas cubren el comportamiento elegido.
