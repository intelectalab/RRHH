# 0040 · Método del riesgo de rotación

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: D-20 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

(a) reglas e indicadores visibles con pesos configurables; (b) modelo estadístico entrenado con datos de la organización; (c) no ofrecerlo.

## Decisión

Se acepta la recomendación del kit: (a). Es explicable, no requiere volumen de datos y encaja con la evaluación de impacto. Nunca dispara acciones automáticas.


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de D-20 citan este ADR y sus pruebas cubren el comportamiento elegido.
