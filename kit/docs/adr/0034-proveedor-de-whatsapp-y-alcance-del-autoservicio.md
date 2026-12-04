# 0034 · Proveedor de WhatsApp y alcance del autoservicio

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: D-11 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

proveedor (API oficial directa o intermediario); alcance: (a) solo notificaciones; (b) autoservicio completo (boletas, vacaciones, constancias, marcación).

## Decisión

Se acepta la recomendación del kit: notificaciones desde la fase 0 tras el puerto; autoservicio (b) en la fase 9. Elegir proveedor según requisitos de plantilla, alojamiento de datos y condiciones.

Nota del kit: el WhatsApp básico (WHA-1 a WHA-3) pasa a la segunda ola, justo después del MVP; el proveedor debe elegirse antes de empezarla, no en la fase 9.

## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de D-11 citan este ADR y sus pruebas cubren el comportamiento elegido.
