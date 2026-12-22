# 0058 · Proveedores de correo, WhatsApp e IA

- **Estado**: Aceptada para correo y WhatsApp; pendiente elegir el proveedor de IA
- **Fecha**: 2026-12-22
- **Decisión de origen**: D-11 (ADR 0034) y A-09 (ADR 0028) en `../13-decisiones-abiertas.md`
- **Quién decide**: el dueño del producto

## Contexto

La empresa es proveedora de Meta y tiene contrato con Elastic Email. Pidió dejar otros proveedores de correo disponibles y la IA lista para conectar.

## Decisión

- **WhatsApp**: API oficial de Meta, sin intermediario.
- **Correo**: Elastic Email como principal. Postmark y cualquier SMTP quedan disponibles, también como respaldo.
- **IA**: un proveedor único de plataforma, como fija el ADR 0028. El código admite Anthropic y las API compatibles con OpenAI. Falta elegir proveedor, modelo y condiciones de datos.

## Consecuencias

- Cambiar de proveedor es cambiar variables del servidor, no código.
- Sin proveedor de IA configurado, en producción la IA no aparece.
- SMS sigue sin proveedor real.

## Comprobación

`EmailProvidersTest`, `MetaCloudTest`, `AiProvidersTest` y las pruebas de los ayudantes usan respuestas simuladas. Falta la prueba con las cuentas reales.
