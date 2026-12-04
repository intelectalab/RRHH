# 0049 · Comités por razón social o por centro de trabajo, y paridad

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: D-33 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

(a) validación en aplicación (aplicado); (b) columna propia de paridad en el miembro; (c) restricción diferida en base.

## Decisión

Se acepta la recomendación del kit: (a), con prueba automática. Confirmar con el especialista si el umbral de hostigamiento se evalúa por centro de trabajo o por empresa cuando hay varios centros pequeños.


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de D-33 citan este ADR y sus pruebas cubren el comportamiento elegido.
