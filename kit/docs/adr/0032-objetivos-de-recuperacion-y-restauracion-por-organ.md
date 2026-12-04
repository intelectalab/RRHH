# 0032 · Objetivos de recuperación y restauración por organización

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: A-13 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

definir punto y tiempo objetivo de recuperación; restauración (a) solo de plataforma completa, (b) por organización, (c) por recurso puntual.

## Decisión

Se acepta la recomendación del kit: recuperación a un punto en el tiempo + (b) mediante exportación e importación por `tenant_id` desde un entorno aislado. (c) se cubre con papelera e historia con vigencia.


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de A-13 citan este ADR y sus pruebas cubren el comportamiento elegido.
