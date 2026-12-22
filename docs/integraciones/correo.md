# Correo transaccional

Los módulos no conocen al proveedor: escriben un aviso y el puerto de correo lo envía (NOT-3).

## Proveedores

| `EMAIL_PROVIDER` | Servicio | Variables |
|---|---|---|
| `elasticemail` | Elastic Email, por su API v4 | `ELASTICEMAIL_API_KEY`, `ELASTICEMAIL_WEBHOOK_SECRET` |
| `postmark` | Postmark, por su API | `POSTMARK_TOKEN`, `POSTMARK_WEBHOOK_USER`, `POSTMARK_WEBHOOK_PASSWORD` |
| `smtp` | Amazon SES, SendGrid, Brevo, Mailgun u otro con SMTP | `MAIL_HOST`, `MAIL_PORT`, `MAIL_ENCRYPTION`, `MAIL_USERNAME`, `MAIL_PASSWORD` |

Acepta varios, en orden: con `EMAIL_PROVIDER=elasticemail,smtp`, si Elastic Email no responde o rechaza el envío, sale por el SMTP. Si el primero aceptó el correo pero su respuesta se perdió, la persona puede recibirlo dos veces.

En todos los casos se define `MAIL_FROM_ADDRESS` y `MAIL_FROM_NAME`.

## Elastic Email, paso a paso

1. Crear una clave de API que solo permita enviar correos y ponerla en `ELASTICEMAIL_API_KEY`.
2. Verificar el dominio remitente. En el DNS:
   - SPF: agregar `include:_spf.elasticemail.com` al registro TXT que ya exista. Un dominio lleva un solo registro SPF.
   - DKIM: crear el TXT `api._domainkey` con el valor que muestra Elastic Email.
   - DMARC: crear el TXT `_dmarc`. Empezar con `v=DMARC1; p=none; rua=mailto:<buzón>` y endurecerlo cuando los informes salgan limpios.
3. Crear el webhook con la dirección que muestra **Configuración → Mensajes → Remitente**. Activar el envío como **POST JSON** y la **firma**. Copiar el secreto en `ELASTICEMAIL_WEBHOOK_SECRET`.
4. Volver a crear los servicios `api`, `horizon` y `scheduler` para que lean las variables.
5. Comprobar: enviar una invitación a una casilla propia y otra a una dirección que no exista. La segunda debe quedar «rebotó».

Basta un webhook para toda la cuenta: cada aviso se aplica en la organización que envió el correo. Esa relación se guarda 30 días.

Sin `ELASTICEMAIL_WEBHOOK_SECRET` los avisos se rechazan con 401. Es intencional.

## Postmark

El webhook lleva usuario y clave en la dirección: `https://USUARIO:CLAVE@<dominio>/api/v1/webhooks/email`, iguales a `POSTMARK_WEBHOOK_USER` y `POSTMARK_WEBHOOK_PASSWORD`.

## SMTP

Envía, pero no avisa los rebotes. Como proveedor único deja las direcciones inválidas sin marcar.

## Límites

- El logotipo de la organización va incrustado en el correo. Gmail suele ocultar esas imágenes: para que se vea, hay que publicarlo en una dirección y usar un enlace.
- Agregar un proveedor es crear su adaptador en `app/Shared/Integrations/Email/` y registrarlo en `IntegrationManager`.
