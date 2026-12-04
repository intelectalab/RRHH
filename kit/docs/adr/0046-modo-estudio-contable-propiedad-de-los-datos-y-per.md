# 0046 · Modo estudio contable: propiedad de los datos y permisos del socio

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: D-28 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

(a) cada cliente del estudio es una organización propia y el estudio accede como socio; (b) el estudio es una organización y sus clientes son razones sociales.

## Decisión

Se acepta la recomendación del kit: (a). Mantiene el aislamiento y permite que el cliente conserve sus datos si cambia de estudio. Definir qué permisos tiene el socio por defecto y quién es titular de la suscripción.


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de D-28 citan este ADR y sus pruebas cubren el comportamiento elegido.
