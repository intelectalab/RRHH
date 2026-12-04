# 0045 · Anonimato: umbral mínimo y denuncias anónimas

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: D-26 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

umbral mínimo de respuestas por segmento (valor por defecto y mínimo permitido); si las denuncias anónimas se admiten para todos los tipos de caso.

## Decisión

Se acepta la recomendación del kit: umbral como parámetro con un mínimo que la organización no puede bajar; denuncias anónimas admitidas, con aviso al denunciante de sus límites. Validar con legal (D-15).


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de D-26 citan este ADR y sus pruebas cubren el comportamiento elegido.
