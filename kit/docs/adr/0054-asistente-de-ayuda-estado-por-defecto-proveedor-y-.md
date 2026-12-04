# 0054 · Asistente de ayuda: estado por defecto, proveedor y forma de búsqueda

- **Estado**: Aceptada
- **Fecha**: 2026-12-04
- **Decisión de origen**: D-38 en `../13-decisiones-abiertas.md`
- **Quién decide**: José Sánchez, aceptando la recomendación del kit

## Contexto

Decisión que el kit pedía cerrar antes de empezar la fase indicada en `13-decisiones-abiertas.md`.

## Opciones consideradas

estado por defecto (a) apagado hasta que el administrador lo encienda, (b) encendido para los planes que lo incluyen; búsqueda (c) texto completo de PostgreSQL en español sobre `help_articles` y `kb_articles` (aplicado en el esquema), (d) además vectores con `pgvector`; proveedor según A-08 (región) y A-09 (sin entrenamiento con datos de clientes).

## Decisión

Se acepta la recomendación del kit: (a) y (c). Apagado por defecto cumple RN-IAR-05 y evita enviar preguntas a un proveedor sin que la organización lo decida; el texto completo basta para cientos de artículos y no agrega infraestructura. Pasar a (d) solo si IAR-11 muestra muchas preguntas sin fuente que sí tenían artículo. Propuesta en [ADR 0003](adr/0003-asistente-de-ayuda.md).


## Consecuencias

- El código sigue esta decisión sin interruptores alternativos; cambiarla exige un ADR nuevo que la reemplace.
- Todo valor legal involucrado entra como parámetro con vigencia en estado «por validar» (regla 4 de `CLAUDE.md`), y lo que la recomendación pide validar con legal o con el negocio queda anotado en la historia.
- Los proveedores externos que la decisión menciona se integran por puerto y adaptador falso hasta elegir el real (regla 8).

## Comprobación

Las historias que dependen de D-38 citan este ADR y sus pruebas cubren el comportamiento elegido.
