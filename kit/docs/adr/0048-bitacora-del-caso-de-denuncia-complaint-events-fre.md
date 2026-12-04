# 0048 · Bitácora del caso de denuncia: `complaint_events` frente al libro encadenado

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: D-32 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

(a) mantener ambas: `complaint_events` para accesos y cambios de estado generales, el libro para el procedimiento de hostigamiento (aplicado); (b) migrar todo al libro y dejar `complaint_events` como vista; (c) encadenar `complaint_events`.

## Decisión

Se acepta la recomendación del kit: (b) al implementar DEN, para no tener dos bitácoras. Hasta entonces rige (a).


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de D-32 citan este ADR y sus pruebas cubren el comportamiento elegido.
