# WhatsApp por la API oficial de Meta

Proveedor `meta_cloud`, sin intermediario (ADR 0058). Sirve para el autoservicio (WHA) y para los avisos con plantilla (NOT-5).

## Una vez, para toda la plataforma

1. En la app de Meta, copiar la **clave secreta** a `META_APP_SECRET`. Con ella se comprueba la firma de cada mensaje; sin ella se rechazan todos.
2. Suscribir la app al objeto *WhatsApp Business Account*, campos `messages` y `message_template_status_update`.
3. Opcional: `META_SYSTEM_TOKEN`, el token de un usuario del sistema. Se usa solo si la organización no guardó el suyo.

## Por cada organización

En **Configuración → Autoservicio por WhatsApp**:

1. Elegir «WhatsApp oficial (Meta)».
2. Escribir el número, el *Phone number ID* y el *WABA ID*.
3. Escribir un secreto del webhook inventado, largo y distinto por organización. Meta lo usa para verificar la dirección.
4. Guardar el token de acceso, activar el canal y guardar.
5. Pulsar **Conectar con Meta**. Comprueba el número y pide a Meta que envíe sus mensajes a la dirección de esa organización.
6. En **Configuración → Mensajes**, abrir las plantillas de WhatsApp y pedir su aprobación. El resultado llega solo.

La dirección de la organización debe existir en internet con certificado válido. Ver `TENANCY_HOST_SEPARATOR` en `.env.staging.example`.

## Reglas de Meta que afectan al producto

- Fuera de las 24 horas desde el último mensaje de la persona solo se envía una plantilla aprobada.
- Al cambiar el texto de una plantilla se crea otra y vuelve a aprobación; la anterior sigue sirviendo.
- Los códigos de acceso van en la categoría de autenticación, con el texto fijo de Meta.
- Los asistentes de IA de uso general no están permitidos. El ayudante de GestiaHR se limita a trámites y ayuda de RRHH; no ampliarlo a otros temas.
- La persona debe haber aceptado recibir mensajes. Guardar esa aceptación es responsabilidad de la organización.

## Pendiente

- **SMS no tiene proveedor real.** Un aviso cuya plantilla no esté aprobada pasa a SMS y hoy no saldría.
- **Alta en un clic (Embedded Signup).** Como proveedor de Meta se puede ofrecer que cada cliente conecte su número sin copiar identificadores. Es el siguiente paso natural; requiere acceso avanzado y la configuración de inicio de sesión de la app.
