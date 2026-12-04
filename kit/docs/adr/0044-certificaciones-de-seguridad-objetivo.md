# 0044 · Certificaciones de seguridad objetivo

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: D-24 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

ninguna al inicio; ISO 27001; ISO 27701; otras. Varios competidores las exhiben (`docs/00-analisis-de-competencia.md` §5).

## Decisión

Se acepta la recomendación del kit: diseñar los controles desde la fase 0 conforme a `12` y decidir el calendario de certificación con el negocio.


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de D-24 citan este ADR y sus pruebas cubren el comportamiento elegido.
