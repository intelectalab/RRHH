# Ingesta de marcaciones desde relojes y conectores (ASI-7)

Guía para fabricantes, integradores y equipos de TI que envían a GestiaHR las marcas de un reloj biométrico, un lector de tarjetas o cualquier sistema de control de acceso. El contrato formal está en `kit/api/openapi.yaml` (operación `POST /integrations/biometric/{device_id}/punches`).

## 1. Registrar el dispositivo

Recursos Humanos registra el reloj en **Asistencia → Dispositivos**. Indica:

- su código, su nombre y su tipo (`biometric_clock` o `api` para un conector),
- la sede a la que pertenece y, si es distinta de la sede, su zona horaria,
- el conector, es decir, el formato de archivo que exporta el reloj (`generic_csv` o `zk_attlog`).

Al crearlo, la pantalla muestra **una sola vez** la credencial del dispositivo (empieza con `gdt_`). GestiaHR guarda solo su huella (hash): si se pierde, se rota desde la misma pantalla y la anterior deja de funcionar.

## 2. Autenticación

No hay sesión de usuario. Cada llamada lleva:

| Cabecera | Valor |
|---|---|
| `X-Device-Token` | credencial del dispositivo (también se acepta `Authorization: Bearer <credencial>`) |
| `Idempotency-Key` | un UUID nuevo por envío (recomendado) |
| `Content-Type` | `application/json` o `multipart/form-data` |

La organización se resuelve por el dominio (`https://<organización>.gestiahr.com/api/v1/...`).

| Respuesta | Significado |
|---|---|
| 200 | Lote procesado (ver el resumen) |
| 401 | Credencial ausente o inválida |
| 403 | Dispositivo deshabilitado (`device_disabled`) o módulo de asistencia no contratado (`module_not_enabled`) |
| 404 | El dispositivo no existe en esta organización |
| 422 | Cuerpo inválido |
| 429 | Demasiadas solicitudes (límite por minuto) |

## 3. Envío por API (JSON)

```http
POST /api/v1/integrations/biometric/{device_id}/punches
X-Device-Token: gdt_...
Content-Type: application/json

{
  "punches": [
    { "device_user_id": "15", "punched_at": "2026-03-02 07:58:10" },
    { "device_user_id": "15", "punched_at": "2026-03-02T12:01:00-05:00", "kind": "break_start" }
  ]
}
```

- `device_user_id`: identificador del usuario en el reloj (texto).
- `punched_at`: fecha y hora ISO 8601. **Sin zona horaria, se interpreta como hora local del reloj** (zona del dispositivo, de su sede o de la empresa).
- `kind` (opcional): `in`, `out`, `break_start` o `break_end`. Si no se envía, GestiaHR lo alterna con la marca anterior del mismo día del trabajador (entrada, salida, entrada…).
- Hasta 5 000 marcas por envío.

## 4. Envío por archivo

El mismo endpoint acepta el archivo que exporta el reloj en el campo `file` (`multipart/form-data`). Recursos Humanos también puede subirlo desde la pantalla del dispositivo. El formato depende del conector del dispositivo:

**`generic_csv`** — UTF-8, separador coma o punto y coma, primera fila con cabeceras:

```csv
device_user_id;punched_at;kind
15;2026-03-02 07:58:10;entrada
15;2026-03-02 17:31:00;salida
```

`kind` es opcional y admite `in`/`out`/`break_start`/`break_end`, `entrada`/`salida`/`inicio_descanso`/`fin_descanso` o `0`/`1`/`2`/`3`.

**`zk_attlog`** — archivo de registros de los relojes de la familia ZKTeco (`attlog.dat`): una marca por línea, campos separados por tabulador: identificador, fecha y hora (`AAAA-MM-DD HH:MM:SS`, hora local), modo de verificación, estado y código de trabajo. Estado: 0 entrada, 1 salida, 2 inicio de descanso, 3 fin de descanso, 4 entrada de sobretiempo, 5 salida de sobretiempo.

## 5. Resultado

```json
{ "data": { "received": 4, "recorded": 2, "already_received": 0, "duplicates": 0, "unmatched": 1,
            "rejected": [ { "line": 4, "error": "invalid_value" } ] } }
```

| Campo | Significado |
|---|---|
| `recorded` | marcas nuevas registradas |
| `already_received` | marcas que ya habían llegado antes (por API o por archivo) |
| `duplicates` | marcas registradas como duplicadas (otra del mismo tipo dentro de la ventana de duplicado; no entran al cálculo) |
| `unmatched` | marcas de identificadores sin mapear: quedan en la bandeja de Recursos Humanos |
| `rejected` | líneas o posiciones no procesadas, con el motivo (`invalid_value`, `invalid_kind`, `future`, `invalid_line`, `missing_header`, `missing_value`) |

## 6. Garantías

- **Idempotencia.** Cada marca se identifica por dispositivo, identificador y hora (al segundo). Reenviar un lote, o subir el archivo con marcas que ya llegaron por API, no duplica: el resultado es el mismo por cualquiera de los dos caminos.
- **Inalterabilidad.** Las marcas no se editan ni se borran; una corrección de Recursos Humanos es otra marca enlazada a la original, con motivo y autor (DS 004-2006-TR).
- **Mapeo.** Recursos Humanos asocia cada identificador del reloj a un trabajador (pantalla del dispositivo) o lo resuelve desde la bandeja de marcas sin mapear; al resolver con «recordar», las demás marcas pendientes de ese identificador se registran solas.
- **Hora.** GestiaHR guarda la hora en UTC y la muestra en la zona horaria de la sede.
