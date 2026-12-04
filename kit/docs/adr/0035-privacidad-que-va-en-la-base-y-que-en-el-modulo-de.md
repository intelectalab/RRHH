# 0035 · Privacidad: qué va en la base y qué en el módulo de cumplimiento

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: D-14 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

(a) todo en la base; (b) todo en el módulo de cumplimiento; (c) mínimos legales en la base y gestión avanzada en el módulo.

## Decisión

Se acepta la recomendación del kit: (c). Base: avisos, consentimientos, derechos del titular, registro de accesos, retención. Módulo: inventario de tratamientos, evaluaciones de impacto, registro de incidentes con seguimiento, informes.


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de D-14 citan este ADR y sus pruebas cubren el comportamiento elegido.
