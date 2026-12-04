# 0050 · Sello de tiempo externo y forma canónica del libro de cumplimiento

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: D-34 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

forma canónica RFC 8785 frente a la serialización de PostgreSQL; con o sin proveedor de sellado (RFC 3161); frecuencia del ancla.

## Decisión

Se acepta la recomendación del kit: RFC 8785 en la aplicación, ancla diaria y al exportar, proveedor detrás de un adaptador con implementación falsa. Sin proveedor, el libro prueba orden e integridad, no fecha cierta ante terceros.


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de D-34 citan este ADR y sus pruebas cubren el comportamiento elegido.
