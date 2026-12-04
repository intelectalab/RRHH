# 0051 · Enumerados ampliados de documento, derechohabiente y novedad del registro laboral

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: D-35 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

(a) enumerados en el núcleo (aplicado); (b) catálogo por país.

## Decisión

Se acepta la recomendación del kit: (a) mientras Perú sea el único paquete; revisar al diseñar el segundo país.


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de D-35 citan este ADR y sus pruebas cubren el comportamiento elegido.
