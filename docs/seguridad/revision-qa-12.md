# Revisión de seguridad (QA-12)

Revisión interna del 12 de diciembre de 2026 sobre la rama de la tanda 33. Cubre el análisis estático y de dependencias, el aislamiento entre organizaciones, los permisos por campo, la carga de archivos, la gestión de secretos, las cabeceras HTTP, CORS, los límites de intentos y la concurrencia. Se debe repetir ante cambios mayores de arquitectura.

**Pendiente:** la prueba de penetración por un tercero. Es requisito de la historia y se hace antes de la salida a producción (QA-16).

## Resultado

| Severidad | Hallazgo | Estado |
|---|---|---|
| Alta | La API no enviaba cabeceras de seguridad propias: dependía del proxy, y el proxy de nginx solo ponía `nosniff` y `Referrer-Policy`. | Corregido |
| Alta | Dos acciones simultáneas sobre un periodo de planilla (doble cierre, enviar mientras se recalcula, dos «calcular») podían pasar ambas: doble evento de cierre y doble asiento, o dos corridas. | Corregido |
| Alta | Dos ingresos simultáneos a la misma plaza vacante podían ocuparla dos veces. | Corregido |
| Media | Dos aprobaciones simultáneas de una corrección de marca o de horas extra podían crear dos marcas correctivas o dos registros. | Corregido |
| Media | Dos peticiones simultáneas con la misma `Idempotency-Key` hacían que la segunda fallara con error 500 al chocar con el índice único. | Corregido: responde 409 `request_in_progress` |
| Media | Dependencias de la web con avisos: `next` ≤ 15.5.28 (3 avisos moderados) y `postcss` < 8.5.23 (avisos altos, solo en compilación). | Corregido: `next` 15.5.29 y `postcss` forzado a ≥ 8.5.32 en web y sitio |
| Media | CORS sin configuración propia: quedaba el valor por defecto del framework (cualquier origen, sin credenciales). | Corregido: lista vacía por defecto, configurable con `CORS_ALLOWED_ORIGINS`, nunca con credenciales |
| Media | Los archivos subidos quedan con estado de antivirus «limpio» por defecto (`FILES_VIRUS_SCAN_STATUS`) porque no hay un escáner conectado. El tipo se detecta por el contenido y no por la extensión, y el tamaño tiene límite. | Pendiente: adaptador de antivirus (puerto + implementación falsa + ClamAV) antes de producción |
| Baja | La auditoría de dependencias de PHP (`composer audit`) no se podía ejecutar desde el entorno de desarrollo. | Corregido: se ejecuta en cada corrida de la integración continua |
| Baja | La web publicaba `X-Powered-By: Next.js`. | Corregido |

No queda ningún hallazgo crítico ni alto abierto.

## Controles verificados

- **Aislamiento entre organizaciones.** RLS forzado en las tablas con `tenant_id` (`make test-isolation`, `pruebas_aislamiento.sql`). La prueba `CrossTenantIsolationTest` recorre todas las rutas publicadas en `openapi.yaml` con un usuario de otra organización y exige 404. También falla si una ruta registrada no está en el contrato.
- **Permisos por campo y alcance.** Matriz de permisos con la prueba «administrador que no ve sueldos». Los campos sensibles no viajan en la respuesta sin su permiso, y su lectura queda en `data_access_logs`.
- **Secretos.** Ninguna clave en el repositorio. `APP_KEY`, las claves de cifrado de campos y las claves de los administradores demo y de plataforma llegan por variables de entorno. Los campos sensibles se guardan cifrados (`*_enc`) y las claves rotan (`security:rotate-field-keys`). Las pruebas de extremo a extremo generan sus claves en cada corrida.
- **Autenticación.** Límite de intentos en el ingreso, la recuperación de clave, los códigos y el segundo factor (`throttle:ayni-login`). El TOTP no admite reutilizar el código de la misma ventana. XSRF en las peticiones con sesión. Las sesiones duran lo que indica la configuración.
- **Cabeceras.** La API envía `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, `Cross-Origin-Opener-Policy` y `Cross-Origin-Resource-Policy`. El JSON va con CSP `default-src 'none'; frame-ancestors 'none'` y los archivos con `frame-ancestors 'self'`, para el visor de documentos. HSTS se envía solo por HTTPS. Las respuestas con sesión van con `Cache-Control: no-store`. La web envía sus propias cabeceras, con cámara y ubicación permitidas solo para la propia aplicación.
- **Concurrencia.** `e2e/concurrencia.spec.ts` dispara peticiones simultáneas contra la API real y comprueba que el efecto ocurre una sola vez. Cubre la misma clave de idempotencia, las marcas sin conexión, el consumo de la bolsa de horas, las aprobaciones de vacaciones, la ocupación de una plaza y el cálculo y envío de la planilla.

## Pruebas que sostienen esta revisión

- `apps/api/tests/Feature/Security/SecurityHeadersTest.php`: cabeceras, HSTS, caché, CORS y límite de intentos.
- `apps/api/tests/Feature/Isolation/CrossTenantIsolationTest.php`: todas las rutas del contrato contra otra organización.
- `apps/api/tests/Feature/Security/FieldEncryptionTest.php` y `apps/api/tests/Feature/Privacy/DataProtectionComplianceTest.php`: cifrado y anonimato.
- `apps/web/e2e/concurrencia.spec.ts`: carreras contra el entorno real.
- Integración continua: `composer audit` y `npm audit --omit=dev --audit-level=high` en cada cambio.
