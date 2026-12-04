# 0056 · Dominio propio por organización (WLB-2) en el lanzamiento

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: D-40 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

(a) dejar WLB-2 en la fase 9; (b) pasarlo al MVP y venderlo como complemento desde el lanzamiento.

## Decisión

Se acepta la recomendación del kit: (a), salvo que ventas lo pida como condición. El subdominio cubre el lanzamiento y WLB-2 exige verificación de dominio y certificados por organización.


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de D-40 citan este ADR y sus pruebas cubren el comportamiento elegido.
