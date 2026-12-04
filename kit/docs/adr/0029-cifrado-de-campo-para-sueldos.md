# 0029 · Cifrado de campo para sueldos

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: A-10 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

(a) cifrar sueldos y montos de planilla a nivel de campo (impide agregaciones en SQL); (b) no cifrar a nivel de campo y proteger con RLS, permiso por campo, registro de accesos y cifrado en reposo; (c) cifrar la compensación pactada y dejar en claro los resultados de planilla.

## Decisión

Se acepta la recomendación del kit: (b). La planilla, las provisiones y la analítica necesitan sumar en la base; el control efectivo es el permiso por campo y el registro de accesos. Documento de identidad, cuenta bancaria, salud y denuncias sí van cifrados a nivel de campo.


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de A-10 citan este ADR y sus pruebas cubren el comportamiento elegido.
