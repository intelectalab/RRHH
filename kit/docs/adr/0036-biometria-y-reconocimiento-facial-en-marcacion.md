# 0036 · Biometría y reconocimiento facial en marcación

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: D-16 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

(a) sin reconocimiento facial: selfie como evidencia; (b) detección de vida por proveedor; (c) reconocimiento facial completo.

## Decisión

Se acepta la recomendación del kit: (a) al inicio; (b) opcional por organización, con evaluación de impacto aprobada, consentimiento y método alternativo. Evitar (c) mientras no haya una necesidad clara.


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de D-16 citan este ADR y sus pruebas cubren el comportamiento elegido.
