# Informe de cumplimiento de protección de datos personales (QA-13)

Verificación del producto frente a la Ley 29733, Ley de Protección de Datos Personales, y su reglamento (DS 016-2024-JUS). La matriz `matriz-ley-29733.json` enlaza cada requisito con su evidencia: tablas del esquema, rutas de la API, pruebas automáticas o procedimientos de este informe. La prueba `apps/api/tests/Feature/Privacy/DataProtectionComplianceTest.php` revisa la matriz en cada cambio: si se quita una tabla, una ruta o una prueba que sirve de evidencia, la integración continua falla.

**Estado.** Las evidencias técnicas están completas. Faltan tres cosas: la validación de las referencias normativas, la aprobación de las evaluaciones de impacto de marcación facial y de IA, y la designación del oficial de datos personales. Las tres le corresponden al especialista en protección de datos y a cada organización cliente. Todas las referencias a artículos y plazos están **por validar**.

## Matriz resumida

| Id | Requisito | Evidencia principal |
|---|---|---|
| LPDP-01 | Consentimiento con finalidad y revocable | `consents`, `consent_texts`, `processing_purposes`; portal «Mis datos personales»; prueba PRI-1 |
| LPDP-02 | Derechos ARCO, información y portabilidad con plazo | `data_subject_requests`; descarga estructurada `/me/privacy/data`; prueba PRI-2 |
| LPDP-03 | Inscripción de bancos de datos | `data_banks`, inventario `/privacy/inventory`; prueba PRI-3 |
| LPDP-04 | Encargados y transferencias | `data_processors` (tipo encargado o transferencia, con país); prueba PRI-3 |
| LPDP-05 | Incidentes con plazo de notificación | `privacy_incidents` con cuenta regresiva por parámetro; prueba PRI-4 |
| LPDP-06 | Evaluación de impacto previa | `impact_assessments`; la marcación facial no se activa sin evaluación aprobada; prueba PRI-5 |
| LPDP-07 | Oficial de datos personales | `/privacy/officers` |
| LPDP-08 | Conservación limitada, anonimización y retención por litigio | `retention_policies`, `retention_runs`, `legal_holds`; prueba PRI-6 |
| LPDP-09 | Confidencialidad de datos sensibles | Cifrado de campos `*_enc` con rotación de claves; permisos por campo; pruebas de cifrado |
| LPDP-10 | Trazabilidad de accesos y auditoría inalterable | `data_access_logs`, `audit_events` de solo inserción; prueba PRI-7 |
| LPDP-11 | Anonimato real en encuestas y denuncias | Las tablas no tienen columnas de identidad ni marcas de hora; umbral mínimo por segmento |
| LPDP-12 | IA con los permisos del usuario y registrada | `ai_interactions`, `/ai/usage-logs`; la IA no ejecuta acciones de alto impacto |
| LPDP-13 | Seguridad de la aplicación | Cabeceras, CORS cerrado, límites de intentos, aislamiento entre organizaciones (QA-12) |

## Procedimientos

### Atención de derechos del titular

1. La solicitud entra por el portal («Mis datos personales») o la registra RR.HH. en nombre del titular. El plazo se calcula con el parámetro `privacidad.plazo_interno_dias_habiles` y el plazo legal está por validar.
2. Quien responde verifica la identidad, resuelve y deja la respuesta en la solicitud. Si se pide portabilidad, el sistema entrega la exportación estructurada y registra la descarga.
3. Cuando la cancelación choca con un plazo laboral de conservación (planilla, asistencia, SST), se informa al titular el motivo y la fecha en que se suprimirá.

### Inscripción de bancos de datos

Cada organización exporta el inventario desde Cumplimiento → Protección de datos y presenta la inscripción ante la autoridad. Luego registra en el banco el número de inscripción y su estado. Cada integración con datos personales aparece como encargado o transferencia en el inventario.

### Alojamiento y transferencias internacionales

La plataforma se aloja en un servidor contratado por GestiaHR, y su ubicación y proveedor se declaran como transferencia en `data_processors` con su país. Los proveedores externos (correo, firma, mensajería) se registran como encargados al activarse su adaptador. El contrato con el cliente debe incluir la cláusula de encargo y las garantías de transferencia: es una tarea legal, no del producto.

### Respuesta a incidentes

1. Quien detecta el incidente lo registra en `/privacy/incidents`. El sistema muestra el tiempo restante para notificar según `privacidad_notificacion_incidente_horas` (por validar).
2. El responsable registra la contención, los datos y titulares afectados y las medidas.
3. Al notificar a la autoridad se archiva el cargo (`mark-notified` y `receipt`) y se cierra el incidente con su informe.

### Evaluaciones de impacto pendientes de aprobación

El producto exige una evaluación aprobada antes de activar la marcación facial o con selfie y el perfilado con IA (riesgo de rotación, selección asistida). La plantilla de cada evaluación está en `/privacy/impact-assessments`. **Pendiente:** la aprobación por el especialista y por cada organización que active esas funciones. Sin ella, las funciones siguen apagadas.

### Oficial de datos personales

Cada organización designa a su oficial en `/privacy/officers`, con vigencia. La obligatoriedad según el tamaño de la organización está por validar.

### Gestión de claves

Los campos sensibles se cifran en la aplicación con claves fuera de la base (`FIELD_ENCRYPTION_KEYS`) y se pueden rotar con `security:rotate-field-keys`. La clave de la aplicación y las de cifrado no se guardan en el repositorio. Su pérdida impide leer esos campos, por eso se respaldan aparte, según `docs/seguridad-cifrado-de-campos.md`.

### Revisión de seguridad

La revisión técnica y sus correcciones están en `docs/seguridad/revision-qa-12.md`. La prueba de penetración por un tercero independiente queda pendiente antes de la salida a producción.

## Pendientes para el especialista

- Validar las referencias normativas y los plazos marcados «por validar» en la matriz y en los parámetros legales.
- Aprobar las evaluaciones de impacto de marcación facial y de IA.
- Confirmar la obligatoriedad del oficial de datos personales y los plazos legales de respuesta a los derechos del titular.
