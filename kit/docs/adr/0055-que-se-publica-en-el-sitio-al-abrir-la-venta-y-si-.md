# 0055 · Qué se publica en el sitio al abrir la venta y si asistencia (fase 2) entra antes

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: D-39 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

(a) abrir la venta con el MVP y mostrar el resto en «Próximamente» con lista de espera; (b) construir también la fase 2 de asistencia y turnos antes de abrir, para que Gestia Tiempo salga completo; (c) esperar a tener todas las fases.

## Decisión

Se acepta la recomendación del kit: (b). Asistencia es lo que más se compra junto con planilla y vacaciones; las fases 4 a 9 casi nunca son requisito para cambiar de sistema. El sitio se publica antes (blog, SEO, calculadora y lista de espera) porque el posicionamiento tarda en llegar.


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de D-39 citan este ADR y sus pruebas cubren el comportamiento elegido.
