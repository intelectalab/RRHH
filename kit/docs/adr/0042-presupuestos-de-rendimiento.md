# 0042 · Presupuestos de rendimiento

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: D-22 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

Ver la decisión de origen.

## Decisión

Se acepta la recomendación del kit: fijarlos como umbrales de la prueba de carga (`11` §11) antes de construir la fase 1, para que el diseño de índices y proyecciones se mida contra ellos.


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de D-22 citan este ADR y sus pruebas cubren el comportamiento elegido.
