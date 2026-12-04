# 0047 · Hora en los plazos y en el libro de una denuncia

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: D-31 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

(a) solo fecha en todo lo que toca a una denuncia (aplicado); (b) guardar la hora solo en denuncias identificadas; (c) guardar siempre la hora.

## Decisión

Se acepta la recomendación del kit: (a). Los plazos del reglamento están en días, no en horas. `compliance_deadlines` conserva sus marcas de tiempo técnicas: definir si para sujetos «denuncia» también deben truncarse.


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de D-31 citan este ADR y sus pruebas cubren el comportamiento elegido.
