# 0053 · Plantillas de obligaciones de cumplimiento del paquete Perú

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: D-37 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

(a) añadirlas al paquete cuando se construya PAI/CUM; (b) sembrarlas en el esquema.

## Decisión

Se acepta la recomendación del kit: (a). Queda pendiente: no hay hoy un catálogo de plantillas en el kit donde aplicarlo.


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de D-37 citan este ADR y sus pruebas cubren el comportamiento elegido.
