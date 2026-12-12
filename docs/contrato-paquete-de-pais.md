# Contrato del paquete de país (PAI-1 a PAI-4)

Un paquete de país es una carpeta `apps/api/packages/country-xx/` con un manifiesto (`data/paquete.php`) y archivos de datos. El núcleo lo instala y lo actualiza sin cambiar su propio código (RN-PAI-01). Este documento sirve para que un equipo construya un paquete nuevo.

## 1. Manifiesto (`data/paquete.php`)

`App\Shared\Setup\CountryPackManifest::errors()` valida el manifiesto antes de instalarlo, y `GET /country-packs` muestra el resultado de esa validación en `contract_errors`.

| Clave | Qué es |
|---|---|
| `code` | Código del paquete, `xx-nombre` (por ejemplo, `pe-base`) |
| `country` | País ISO de dos letras. Debe coincidir con la carpeta |
| `version` | Versión semántica. Cada cambio de contenido sube la versión y agrega su nota en `changelog` |
| `released_on` | Fecha de publicación (AAAA-MM-DD) |
| `payroll` | `true` si el paquete trae la nómina. Con `false`, la planilla de las empresas de ese país no está disponible (RN-PAI-06) |
| `components` | Partes que instala el paquete. Solo se admiten las que conoce el núcleo: `contract_types`, `absence_types`, `holidays`, `document_templates`, `vacation_policies`, `termination_reasons`, `roles` y `payroll_concepts` |
| `norms` | Norma que sustenta cada parte. Es obligatoria para cada parte declarada; si aún no se confirmó, se escribe «por validar» |
| `changelog` | Nota de cada versión. La versión vigente debe tener su nota |
| `por_validar` | Puntos pendientes de validar con un especialista |

## 2. Archivos de datos

Cada archivo es un `.php` que devuelve un arreglo. El núcleo lo lee con `App\Shared\Setup\CountryPackData::file($pais, $nombre)`. Si un archivo falta, la regla correspondiente no se aplica en ese país.

| Archivo | Lo usa |
|---|---|
| `tipos_contrato.php` | Tipos de contrato (CON-1) |
| `tipos_ausencia.php` | Tipos de ausencia y licencias (AUS) |
| `feriados.php` | Calendario nacional (CFG) |
| `documentos_identidad.php` | Tipos y formato de los documentos. Solo valen los tipos que el paquete declara. El tipo neutro `national_id` sirve para el documento nacional de cada país |
| `validaciones.php` | Formatos propios del país, como el ubigeo y el establecimiento de la sede |
| `onboarding.php` | Tareas de cumplimiento de la plantilla de ingreso por defecto |
| `declaraciones.php` | Códigos de los archivos oficiales y `archivos_mensuales` (lote del estudio, EST-3) |
| `vacaciones.php`, `plantillas_documentos.php`, `conceptos_xx.json`, `parametros_legales_xx.json`… | Partes propias de cada módulo |

Ningún número legal vive en el código: tasas, topes y plazos son parámetros legales con vigencia y se marcan «por validar» (regla 4).

## 3. Instalación y versionado

- `POST /setup/country-packs/{code}/apply` (IMP-4): instala el paquete del país de la organización.
- `POST /country-packs/{code}/activate` (PAI-1): instala el paquete en una empresa de su mismo país (RN-PAI-02). Registra la versión por empresa en `tenant_country_packs`.
- La instalación es idempotente: solo crea lo que falta y no pisa lo que la organización editó (RN-PAI-04).
- Publicar una versión nueva no cambia los periodos cerrados (RN-PAI-03).
- Si el paquete trae nómina, debe pasar sus pruebas doradas antes de publicarse (RN-PAI-05).

## 4. Varios países en una organización (PAI-4)

Cada empresa calcula con el paquete de su país. `GET /reports/group-consolidation` devuelve, por empresa:

- el país y el paquete activo;
- la dotación;
- el costo de la última planilla cerrada, en su moneda y convertido a la moneda de reporte con el tipo de cambio de la fecha (CFG-7).

El consolidado indica la moneda de reporte y cada tipo de cambio usado. El costo solo se incluye si quien consulta tiene permiso de planilla.

## 5. Segundo país de prueba (PAI-3)

`packages/country-co` es un esqueleto con `payroll=false`. Trae documentos de identidad, moneda, cuatro tipos de contrato, cuatro tipos de ausencia y los feriados de 2026. Todo está por validar. **El país lo define el negocio: se eligió Colombia solo como ejemplo.**

Brechas del núcleo detectadas y resueltas:

1. Los tipos de contrato, de ausencia y los motivos de cese se sembraban con el país de la organización. Ahora se siembran con el país del paquete que se activa.
2. Los tipos de documento estaban fijos para Perú. Ahora existe el tipo neutro `national_id` y cada paquete declara qué tipos admite.
3. El catálogo no tenía el país, la moneda ni un régimen del segundo país. Se agregaron `CO`, `COP` y `co_general`, este último por validar.
4. El ubigeo y el establecimiento de la sede, las tareas de ingreso y el país por defecto (`'PE'`) estaban en el núcleo. Ahora salen del paquete o del país de la organización o de la empresa.
5. La planilla no avisaba si un país no tenía nómina. Ahora responde 422 `payroll_unavailable_for_country` con un mensaje claro.

## 6. Brechas pendientes (PAI-2, parcial)

La prueba `tests/Architecture/CountryPackBoundaryTest.php` asegura que el núcleo no compara el país con un código fijo ni supone Perú. Quedan fuera de esa prueba, con su motivo:

- **`Modules/Payroll`**: el motor y las declaraciones peruanas (AFP, quinta categoría, PLAME, T-Registro…) aún viven en el módulo y leen parámetros con país `PE`. Moverlos a extensiones del paquete es el trabajo pendiente de PAI-2. Las pruebas doradas siguen pasando.
- **`Modules/Platform`**: la facturación del propio SaaS, que tiene un emisor peruano.
- **`Shared/Integrations/Fake`**: los adaptadores falsos de proveedores de un país concreto.
- **Parámetros legales de módulos no planilla**: hostigamiento, SST, sindical y cumplimiento. Ahora se leen con el país de la organización, no con el de cada empresa. Para grupos con empresas de varios países, deben pasar a leerse con el país de la empresa.
