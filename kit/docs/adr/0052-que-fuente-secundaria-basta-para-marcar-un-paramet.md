# 0052 · Qué fuente secundaria basta para marcar un parámetro legal como verificado

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: D-36 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

(a) un solo indicador más la nota (aplicado); (b) tres niveles en el catálogo y en `legal_parameters`; (c) solo fuente oficial cuenta como verificado.

## Decisión

Se acepta la recomendación del kit: (b) antes de producción: el cierre de planilla debería exigir verificación de especialista, no de fuente secundaria (RN-PAR-03).


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de D-36 citan este ADR y sus pruebas cubren el comportamiento elegido.
