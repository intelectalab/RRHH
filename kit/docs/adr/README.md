# Registro de decisiones (ADR)

Cada decisión de `../13-decisiones-abiertas.md` que se cierra deja aquí un archivo `NNNN-titulo-corto.md` con la plantilla [`0000-plantilla.md`](0000-plantilla.md), y en el 13 se marca como cerrada con la fecha y la opción elegida. Un ADR no se edita después de aceptado: si la decisión cambia, se escribe otro que lo reemplaza.

Estados: **Propuesta** (redactada, falta aprobarla) · **Aceptada** · **Reemplazada por NNNN**.

## Decisiones que bloquean la fase 0

Claude Code se detiene ante una historia que dependa de una decisión abierta (`CLAUDE.md`, «Antes de escribir código»). Las once quedaron cerradas el 2026-11-05:

| Decisión | Tema | ADR | Estado |
|---|---|---|---|
| A-01 | Stack tecnológico | [0004](0004-stack-tecnologico.md) | Aceptada |
| A-02 | Modelo de aislamiento multiempresa | [0005](0005-aislamiento-multiempresa.md) | Aceptada |
| A-03 | Tipo de identificador | [0001](0001-identificadores-y-particionado.md) | Aceptada |
| A-04 | Sesión y autenticación entre web y API | [0006](0006-sesion-web-y-api.md) | Aceptada |
| A-08 | Región de alojamiento y transferencia internacional | [0007](0007-region-de-alojamiento.md) | Aceptada (falta el visto bueno legal, D-15) |
| D-01 | Composición de planes y módulos | [0008](0008-planes-y-modulos.md) | Aceptada |
| D-03 | Qué cuenta para el límite de colaboradores | [0009](0009-limite-de-colaboradores.md) | Aceptada |
| D-04 | Cobro de la suscripción y comprobantes electrónicos | [0010](0010-cobro-de-la-suscripcion.md) | Aceptada (falta elegir el proveedor de facturación) |
| D-08 | MFA obligatorio: para quién | [0011](0011-verificacion-en-dos-pasos.md) | Aceptada |
| D-13 | Datos al desactivar un módulo o dar de baja una organización | [0012](0012-datos-al-desactivar-o-dar-de-baja.md) | Aceptada (faltan los plazos, con legal) |
| D-29 | Idioma de los códigos de permiso | [0002](0002-codigos-de-permiso.md) | Aceptada |

A-06 (particionado) se cierra antes de la fase 2, pero la parte de auditoría ya está en [0001](0001-identificadores-y-particionado.md).

## Índice

| N.º | Título | Estado | Decisiones |
|---|---|---|---|
| [0001](0001-identificadores-y-particionado.md) | Identificadores UUID v7 y particionado mensual de los registros | Aceptada | A-03, A-06 |
| [0002](0002-codigos-de-permiso.md) | Códigos de permiso en inglés con etiqueta traducida | Aceptada | D-29 |
| [0003](0003-asistente-de-ayuda.md) | Asistente de ayuda documental: activación en tres niveles y búsqueda de texto completo | Propuesta | D-38 |
| [0004](0004-stack-tecnologico.md) | Stack: Laravel 12, Next.js 15, PostgreSQL 17 y Redis | Aceptada | A-01 |
| [0005](0005-aislamiento-multiempresa.md) | Aislamiento multiempresa: esquema compartido con tenant_id y RLS | Aceptada | A-02 |
| [0006](0006-sesion-web-y-api.md) | Sesión: cookie HttpOnly en el mismo dominio, sin tokens en el navegador | Aceptada | A-04 |
| [0007](0007-region-de-alojamiento.md) | Alojamiento en una región fuera del Perú, con garantías de transferencia documentadas | Aceptada | A-08 |
| [0008](0008-planes-y-modulos.md) | Planes con módulos incluidos, más complementos | Aceptada | D-01 |
| [0009](0009-limite-de-colaboradores.md) | Límite de colaboradores: personas únicas con una relación laboral activa | Aceptada | D-03 |
| [0010](0010-cobro-de-la-suscripcion.md) | Cobro registrado en la consola primero y pasarela de pago después, con factura electrónica desde el primer cobro | Aceptada | D-04 |
| [0011](0011-verificacion-en-dos-pasos.md) | Verificación en dos pasos obligatoria para roles con datos sensibles | Aceptada | D-08 |
| [0012](0012-datos-al-desactivar-o-dar-de-baja.md) | Datos al apagar un módulo o dar de baja una organización | Aceptada | D-13 |
| [0013](0013-catalogo-inicial-de-planes.md) | Catálogo inicial de planes y complementos, sin montos | Aceptada | D-01, D-03 |
| [0014](0014-nombre-y-marca.md) | Nombre GestiaHR y logo provisional | Aceptada | D-02 |
| [0015](0015-lenguaje-de-formulas-de-nomina.md) | Lenguaje de fórmulas propio del motor de nómina | Aceptada | A-14 |
| [0016](0016-regimenes-del-primer-lanzamiento.md) | Regímenes del primer lanzamiento: general, micro, pequeña y formativas | Aceptada | D-06 |
| [0017](0017-reapertura-de-planilla-y-retroactivos.md) | Tras declarar o pagar, solo ajustes en el periodo siguiente | Aceptada | D-07 |
| [0018](0018-presentacion-ante-sunat-y-afpnet.md) | Se generan y validan los archivos; la empresa los presenta | Aceptada | D-09 |
| [0019](0019-firma-electronica-por-tipo-de-documento.md) | Firma con evidencia propia por defecto y proveedor con certificado donde legal lo indique | Aceptada | D-10 |
| [0020](0020-bancos-y-erp-del-primer-lanzamiento.md) | Bancos por archivo y formato contable genérico | Aceptada | D-12 |
| [0021](0021-validacion-legal.md) | Todo valor legal entra «por validar» hasta que lo valida el responsable | Aceptada | D-15 |
| [0022](0022-adelanto-de-sueldo.md) | Adelanto solo sobre lo devengado, con tope de la organización | Aceptada | D-25 |
| [0023](0023-actualizacion-de-parametros-legales.md) | Parámetros legales mantenidos por la plataforma con responsable y doble revisión | Aceptada | D-27 |
| [0024](0024-codigos-sunat-derivables.md) | Lo declarado dispara la novedad; códigos derivados como indicador | Aceptada | D-30 |

| [0025](0025-motor-de-busqueda.md) | (a) al inicio, detrás de `SearchProvider`; pasar a (b) solo si las pruebas de carga lo exigen. | Aceptada | A-05 |
| [0026](0026-particionado-de-tablas-grandes.md) | (a) | Aceptada | A-06 |
| [0027](0027-replica-de-lectura-y-almacen-analitico.md) | (a) hasta la fase 8, con las consultas de analítica detrás de una interfaz; (b) cuando el constructor de repor | Aceptada | A-07 |
| [0028](0028-proveedor-de-ia-y-condiciones-de-datos.md) | (a) al inicio, tras el puerto `AiProvider`, con condiciones contractuales de no entrenamiento y retención míni | Aceptada | A-09 |
| [0029](0029-cifrado-de-campo-para-sueldos.md) | (b) | Aceptada | A-10 |
| [0030](0030-generacion-de-pdf.md) | (a) tras el puerto `PdfRenderer`: misma maquetación que la vista previa y buen soporte tipográfico | Aceptada | A-11 |
| [0031](0031-app-movil-web-instalable-o-nativa.md) | (c) | Aceptada | A-12 |
| [0032](0032-objetivos-de-recuperacion-y-restauracion-por-organ.md) | recuperación a un punto en el tiempo + (b) mediante exportación e importación por `tenant_id` desde un entorno | Aceptada | A-13 |
| [0033](0033-politica-no-contratar-sin-posicion-aprobada.md) | (b), apagada por defecto para organizaciones pequeñas; cuando está apagada, el alta crea la posición de forma  | Aceptada | D-05 |
| [0034](0034-proveedor-de-whatsapp-y-alcance-del-autoservicio.md) | notificaciones desde la fase 0 tras el puerto; autoservicio (b) en la fase 9 | Aceptada | D-11 |
| [0035](0035-privacidad-que-va-en-la-base-y-que-en-el-modulo-de.md) | (c) | Aceptada | D-14 |
| [0036](0036-biometria-y-reconocimiento-facial-en-marcacion.md) | (a) al inicio; (b) opcional por organización, con evaluación de impacto aprobada, consentimiento y método alte | Aceptada | D-16 |
| [0037](0037-eventos-publicos-employee-created-frente-a-employe.md) | (c), porque el pedido original nombra ambos y las integraciones suelen esperar `employee.created` | Aceptada | D-17 |
| [0038](0038-politica-de-versiones-y-retirada-de-la-api.md) | publicar la política antes de abrir la API a terceros; avisar con cabeceras `Deprecation` y `Sunset` y por cor | Aceptada | D-18 |
| [0039](0039-limites-de-uso-de-api-por-plan.md) | por plan, como parámetros de plataforma, con límites más estrictos en rutas públicas, autenticación e IA. | Aceptada | D-19 |
| [0040](0040-metodo-del-riesgo-de-rotacion.md) | (a) | Aceptada | D-20 |
| [0041](0041-herramientas-del-servidor-mcp.md) | (b), lista cerrada y versionada; nada de alto impacto. | Aceptada | D-21 |
| [0042](0042-presupuestos-de-rendimiento.md) | fijarlos como umbrales de la prueba de carga (`11` §11) antes de construir la fase 1, para que el diseño de ín | Aceptada | D-22 |
| [0043](0043-acceso-del-colaborador-tras-el-cese.md) | (b), con duración configurable por organización; no cuenta para el límite del plan. | Aceptada | D-23 |
| [0044](0044-certificaciones-de-seguridad-objetivo.md) | diseñar los controles desde la fase 0 conforme a `12` y decidir el calendario de certificación con el negocio. | Aceptada | D-24 |
| [0045](0045-anonimato-umbral-minimo-y-denuncias-anonimas.md) | umbral como parámetro con un mínimo que la organización no puede bajar; denuncias anónimas admitidas, con avis | Aceptada | D-26 |
| [0046](0046-modo-estudio-contable-propiedad-de-los-datos-y-per.md) | (a) | Aceptada | D-28 |
| [0047](0047-hora-en-los-plazos-y-en-el-libro-de-una-denuncia.md) | (a) | Aceptada | D-31 |
| [0048](0048-bitacora-del-caso-de-denuncia-complaint-events-fre.md) | (b) al implementar DEN, para no tener dos bitácoras | Aceptada | D-32 |
| [0049](0049-comites-por-razon-social-o-por-centro-de-trabajo-y.md) | (a), con prueba automática | Aceptada | D-33 |
| [0050](0050-sello-de-tiempo-externo-y-forma-canonica-del-libro.md) | RFC 8785 en la aplicación, ancla diaria y al exportar, proveedor detrás de un adaptador con implementación fal | Aceptada | D-34 |
| [0051](0051-enumerados-ampliados-de-documento-derechohabiente-.md) | (a) mientras Perú sea el único paquete; revisar al diseñar el segundo país. | Aceptada | D-35 |
| [0052](0052-que-fuente-secundaria-basta-para-marcar-un-paramet.md) | (b) antes de producción: el cierre de planilla debería exigir verificación de especialista, no de fuente secun | Aceptada | D-36 |
| [0053](0053-plantillas-de-obligaciones-de-cumplimiento-del-paq.md) | (a) | Aceptada | D-37 |
| [0054](0054-asistente-de-ayuda-estado-por-defecto-proveedor-y-.md) | (a) y (c) | Aceptada | D-38 |
| [0055](0055-que-se-publica-en-el-sitio-al-abrir-la-venta-y-si-.md) | (b) | Aceptada | D-39 |
| [0056](0056-dominio-propio-por-organizacion-wlb-2-en-el-lanzam.md) | (a), salvo que ventas lo pida como condición | Aceptada | D-40 |
| [0057](0057-cms-del-sitio-comercial.md) | (a) | Aceptada | D-41 |
| [0058](0058-proveedores-de-correo-whatsapp-e-ia.md) | Meta directo; Elastic Email con respaldo; IA por elegir | Aceptada en parte | D-11, A-09 |
| [0059](0059-laravel-13.md) | La API pasa de Laravel 12 a Laravel 13 | Propuesta | P-24 |

Las decisiones aceptadas con un pendiente no bloquean el desarrollo: el código usa un parámetro o un adaptador y el valor se completa antes de la salida a producción.
