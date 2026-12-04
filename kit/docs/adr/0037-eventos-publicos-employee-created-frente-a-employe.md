# 0037 · Eventos públicos: `employee.created` frente a `employee.hired`

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: D-17 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

(a) solo `employee.hired`; (b) `employee.created` (al crear la ficha) y `employee.hired` (al activarse la relación) como eventos distintos; (c) `employee.created` como alias de `employee.hired`.

## Decisión

Se acepta la recomendación del kit: (c), porque el pedido original nombra ambos y las integraciones suelen esperar `employee.created`. Si se necesita reaccionar al pre-ingreso, usar `offer.accepted`.


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de D-17 citan este ADR y sus pruebas cubren el comportamiento elegido.
