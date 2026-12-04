# 0028 · Proveedor de IA y condiciones de datos

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: A-09 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

(a) un proveedor único de plataforma; (b) proveedor elegible por organización; (c) modelo alojado por la propia plataforma.

## Decisión

Se acepta la recomendación del kit: (a) al inicio, tras el puerto `AiProvider`, con condiciones contractuales de no entrenamiento y retención mínima; habilitar (b) para planes altos.


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de A-09 citan este ADR y sus pruebas cubren el comportamiento elegido.
