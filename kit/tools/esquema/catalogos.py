# -*- coding: utf-8 -*-
"""Catálogos de GestiaHR: una sola fuente para los JSON y para los INSERT de schema.sql.

Módulos comerciales  <- docs/01-vision-y-fases.md §4
Permisos y matriz    <- docs/07-permisos-y-roles.md §5
Parámetros, parámetros legales de Perú y conceptos de planilla: definidos en este archivo.
"""
import os, re
KIT = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..'))

def _modules_from_doc():
    out = []
    for line in open(f'{KIT}/docs/01-vision-y-fases.md', encoding='utf-8'):
        m = re.match(r'^\| \*{0,2}([^|*]+?)\*{0,2}(?: \(([^)]*)\))? \| `([a-z_]+)` \| ([A-Z ]+) \| (\d) \| ([^|]*) \|', line)
        if not m: continue
        name, paren, key, epics, phase, req = m.groups()
        required, recommended = [], []
        for part in req.replace('—', '').split(';'):
            part = part.strip()
            if not part: continue
            rec = 'recomendado' in part
            for k in part.replace('recomendado', '').split(','):
                k = k.strip()
                if k: (recommended if rec else required).append(k)
        out.append([key, name.strip(), int(phase), bool(paren and 'siempre' in paren), epics.split(), required, recommended, ''])
    assert len(out) >= 20, len(out)
    return out

MODULES = _modules_from_doc()
_DESC = {
 'base': 'Cimientos: multiempresa, identidad, permisos, auditoría, aprobaciones, notificaciones y configuración.',
 'core': 'Estructura, posiciones, colaboradores y ficha 360, historia con vigencia, contratos, documentos y firma, portales e importador.',
}
for _m in MODULES:
    _m[7] = _DESC.get(_m[0], f'Épicas: {", ".join(_m[4])}.')
MODULES = [tuple(m) for m in MODULES]
# WEB-2 · módulos publicados (a la venta) en la carga inicial; Planilla se publica desde la consola cuando su motor esté listo.
PUBLISHED_MODULES = ('base', 'core', 'time_off', 'payroll')  # QA-17 · planilla del régimen general y MYPE terminada en el primer corte
EPIC_MODULE = {e: m[0] for m in MODULES for e in m[4]}
EPIC_MODULE.setdefault('SAS', 'base')   # la consola SaaS no es un módulo contratable
EPIC_MODULE.setdefault('PAI', 'base')   # si el documento 01 no asigna PAI, sus permisos van a la base
EPIC_MODULE.setdefault('WEB', 'base')   # el sitio comercial no es un módulo contratable


def _products_from_doc():
    """Productos de la web  <- docs/01-vision-y-fases.md §4.1: (clave, nombre, ruta, módulos, se vende solo, es suite, sigla)."""
    out = []
    for line in open(f'{KIT}/docs/01-vision-y-fases.md', encoding='utf-8'):
        m = re.match(r'^\| \*{0,2}((?:Gestia|Suite) [^|*]+?)\*{0,2} \| `([a-z]+)` \| `(/[a-z]+)` \| ([a-z_, ]+) \| ([^|]*) \| ([A-Z]{2,5}) \|', line)
        if m:
            name, key, path, mods, alone, acr = m.groups()
            out.append((key, name.strip(), path, [x.strip() for x in mods.split(',')], alone.strip().startswith('Sí'), key == 'suite', acr))
    keys = {m[0] for m in MODULES}
    assert len(out) == 6 and all(x in keys for p in out for x in p[3]), out
    return out


PRODUCTS = _products_from_doc()


def _plans_from_doc():
    """Planes y complementos iniciales  <- docs/01-vision-y-fases.md §4.2. Sin montos: el precio se fija en la consola.
    Plan: (clave, nombre, tope o None si es a la medida, módulos, funciones, público).
    Complemento: (clave, nombre, producto, módulos)."""
    plans, addons = [], []
    keys = [m[0] for m in MODULES]
    prods = {p[0] for p in PRODUCTS}
    sec = open(f'{KIT}/docs/01-vision-y-fases.md', encoding='utf-8').read().split('### 4.2', 1)[1].split('\n## ', 1)[0]
    for line in sec.splitlines():
        m = re.match(r'^\| ([^|]+?) \| `([a-z_]+)` \| (\d+|a la medida) \| ([^|]+?) \| ([^|]+?) \| (Sí|No) \|$', line)
        if m:
            name, key, lim, mods, feats, pub = m.groups()
            if mods == 'todos': mods = list(keys)
            elif mods == 'según contrato': mods = ['base', 'core']
            else: mods = [x.strip() for x in mods.split(',')]
            feats = [] if feats in ('—', 'según contrato') else [x.strip() for x in feats.split(',')]
            plans.append((key, name, None if lim == 'a la medida' else int(lim), mods, feats, pub == 'Sí'))
            continue
        m = re.match(r'^\| ([^|]+?) \| `([a-z_]+)` \| ([a-z]+) \| ([a-z_, ]+) \| [^|]+ \|$', line)
        if m:
            name, key, prod, mods = m.groups()
            addons.append((key, name, prod, [x.strip() for x in mods.split(',')]))
    deps = {m[0]: m[5] for m in MODULES}
    assert len(plans) == 4 and len(addons) == 4, (plans, addons)
    for key, name, lim, mods, feats, pub in plans:
        assert all(x in keys for x in mods), (key, mods)
        for x in mods:   # un plan no puede romper module_dependencies (ADR 0008)
            assert all(d in mods for d in deps[x]), f'plan {key}: {x} exige {deps[x]}'
    for key, name, prod, mods in addons:
        assert prod in prods and all(x in keys for x in mods), (key, prod, mods)
    return plans, addons


PLANS, ADDONS = _plans_from_doc()

SCOPES = [
 ('platform', 'Consola SaaS (fuera de toda organización)'),
 ('organization', 'Organización: todas las empresas del grupo'),
 ('legal_entity', 'Empresa: una o varias razones sociales'),
 ('site', 'Sede: una o varias sedes'),
 ('org_unit', 'Unidad organizativa y sus descendientes'),
 ('team', 'Equipo: quienes le reportan, directa o indirectamente'),
 ('own', 'Propio: solo las relaciones laborales de la propia persona'),
 ('assigned', 'Asignado: solo los registros asignados al usuario (casos, solicitudes, tareas, vacantes)'),
]

# columna de la matriz, código, nombre, ámbito, alcance por defecto, descripción
ROLE_COLS = [
 ('SA', 'superadmin_saas', 'Superadmin SaaS', 'platform', 'platform', 'Propietario del SaaS. Opera en una consola aparte; no es un rol de organización y no ve datos de RRHH salvo acceso de soporte autorizado.'),
 ('AD', 'admin_empresa', 'Administrador empresa', 'tenant', 'organization', 'Administra la organización completa. Por defecto no accede a denuncias ni a datos médicos: esos permisos se asignan aparte.'),
 ('RH', 'rrhh', 'RRHH', 'tenant', 'organization', 'Gestión de personas en toda la organización. No procesa ni cierra planilla y no ve diagnósticos médicos ni denuncias.'),
 ('PY', 'payroll', 'Payroll', 'tenant', 'organization', 'Responsable de planilla: conceptos, periodos, cálculo, boletas, beneficios sociales, declaraciones, préstamos y locadores.'),
 ('RC', 'recruiter', 'Recruiter', 'tenant', 'organization', 'Reclutamiento y selección. No ve sueldos de colaboradores.'),
 ('MG', 'manager', 'Manager', 'tenant', 'team', 'Jefe de equipo: ve y aprueba lo de quienes le reportan. Por defecto no ve sueldos (C-10). Se combina con el rol Empleado.'),
 ('EM', 'empleado', 'Empleado', 'tenant', 'own', 'Autoservicio: cada colaborador ve y gestiona solo lo propio. Sirve para personal sin correo corporativo (C-09).'),
 ('AU', 'auditor', 'Auditor', 'tenant', 'organization', 'Solo lectura sobre la organización, incluida la auditoría.'),
 ('ST', 'sst', 'SST', 'tenant', 'organization', 'Seguridad y salud en el trabajo, equipos de protección y capacitación obligatoria.'),
 ('IV', 'investigador_denuncias', 'Investigador de denuncias', 'tenant', 'assigned', 'Acceso restringido al canal de denuncias: solo los casos que tiene asignados (complaint_assignments).'),
 ('CT', 'contador', 'Contador', 'tenant', 'organization', 'Solo lectura de planilla y asientos; puede exportar asientos contables.'),
]
ROLES = [(code, name, realm, desc, None, None) for col, code, name, realm, scope, desc in ROLE_COLS]
# SEG-3 · RN-SEG-08 · ADR 0011: roles con acceso a datos sensibles que traen el segundo factor obligatorio.
MFA_REQUIRED_ROLES = {'superadmin_saas', 'admin_empresa', 'payroll', 'investigador_denuncias'}

# Permisos que valen para toda la organización aunque el rol tenga otro alcance por defecto.
ORG_WIDE_PERMS = {'people.directory.view'}
# EST-2 · EST-5: lo que hace la empresa cliente de un estudio no exige que ella contrate el módulo del estudio
# («partner» es de la organización del estudio): delegar es de la base y aprobar la planilla, de la planilla.
PERM_MODULE = {'partner.clients.grant_access': 'base', 'partner.portal.approve_payroll': 'payroll'}

def _parse_perm_doc():
    perms, grants, seen = [], {c[1]: {} for c in ROLE_COLS}, {}
    epic = None
    for line in open(f'{KIT}/docs/07-permisos-y-roles.md', encoding='utf-8'):
        h = re.match(r'^#### ([A-Z]+) · ', line)
        if h: epic = h.group(1); continue
        m = re.match(r'^\| `([a-z0-9_]+(?:\.[a-z0-9_]+){2,})`((?: \*\*\([S+]\)\*\*)*) \| (.*?) \|((?:[^|]*\|){11})\s*$', line)
        if not m: continue
        code, marks, desc, cells = m.groups()
        cells = [c.strip() for c in cells.split('|')[:11]]
        parts = code.split('.')
        only_platform = bool(cells[0]) and not any(cells[1:])
        realm = 'plataforma' if (epic == 'SAS' or only_platform) else 'organizacion'
        if code not in seen:
            seen[code] = dict(codigo=code, epica=epic, modulo=PERM_MODULE.get(code, EPIC_MODULE[epic]), recurso='.'.join(parts[1:-1]), accion=parts[-1],
                              tipo='campo' if len(parts) > 3 else 'accion', sensible='(S)' in marks,
                              en_contrato_api='(+)' not in marks, ambito=realm, descripcion=desc.strip())
            perms.append(seen[code])
        for (col, rcode, rname, rrealm, rscope, rdesc), cell in zip(ROLE_COLS, cells):
            if not cell: continue
            assert cell in ('✓', '○'), (code, cell)
            if rrealm == 'tenant' and seen[code]['ambito'] == 'plataforma': continue
            # «○» = solo lo propio o lo asignado: «own» en Empleado y Manager, «assigned» en los demás roles.
            scope = rscope if cell == '✓' else ('own' if rcode in ('empleado', 'manager') else 'assigned')
            # ORG-7 · RN-ORG-08: el directorio y el organigrama son de toda la organización para quien los ve;
            # lo que se limita son los campos (contacto laboral publicado), no las personas.
            if code in ORG_WIDE_PERMS and cell == '✓': scope = 'organization'
            grants[rcode][code] = scope
    assert len(perms) > 300, len(perms)
    return perms, grants

_PERMS, _GRANTS = _parse_perm_doc()
def permissions(): return _PERMS
def role_matrix():
    return [dict(codigo=code, nombre=name, ambito=realm, alcance_por_defecto=scope, descripcion=desc,
                 permisos=[dict(codigo=p['codigo'], alcance=_GRANTS[code][p['codigo']]) for p in _PERMS if p['codigo'] in _GRANTS[code]])
            for col, code, name, realm, scope, desc in ROLE_COLS]

# codigo, modulo, nombre, tipo, defecto, alcances, descripcion, opciones
O, E, S, U = 'organization', 'legal_entity', 'site', 'org_unit'
PARAMS = [
 ('org.idioma_defecto', 'base', 'Idioma por defecto', 'select', 'es', [O, E], 'Idioma de la interfaz y de los documentos.', ['es', 'en', 'pt']),
 ('org.zona_horaria', 'base', 'Zona horaria', 'text', 'America/Lima', [O, E, S], 'Zona horaria para fechas, marcaciones y vencimientos.', None),
 ('org.moneda_defecto', 'base', 'Moneda por defecto', 'text', 'PEN', [O, E], 'Moneda ISO 4217 de los montos nuevos.', None),
 ('org.tipo_cambio_faltante', 'base', 'Sin tipo de cambio de la fecha', 'select', 'use_previous', [O], 'RN-CFG-07 · Si falta el tipo de cambio de la fecha al convertir o consolidar: usar el último anterior disponible (el resultado se marca como «tipo de cambio referencial») o bloquear la conversión.', ['use_previous', 'block']),
 ('org.inicio_semana', 'base', 'Primer día de la semana', 'select', 'lunes', [O], 'Día en que empieza la semana en calendarios.', ['lunes', 'domingo']),
 ('seguridad.acceso_con_documento', 'base', 'Acceso con documento de identidad', 'boolean', True, [O], 'Permite ingresar con documento y clave u OTP, sin correo (C-09).', None),
 ('seguridad.canal_otp', 'base', 'Canal de clave temporal', 'select', 'sms', [O], 'Canal para enviar la clave temporal.', ['sms', 'whatsapp', 'email']),
 ('seguridad.clave_longitud_minima', 'base', 'Longitud mínima de la clave', 'integer', 12, [O], 'Cantidad mínima de caracteres de una clave nueva.', {'min': 10, 'max': 64}),
 ('seguridad.clave_historial', 'base', 'Claves anteriores que no se pueden repetir', 'integer', 5, [O], 'Cuántas claves anteriores se recuerdan para impedir reutilizarlas. 0: no se controla.', {'min': 0, 'max': 24}),
 ('seguridad.clave_vencimiento_dias', 'base', 'Vencimiento de la clave (días)', 'integer', 0, [O], 'Días tras los cuales se pide cambiar la clave. 0: no vence.', {'min': 0, 'max': 365}),
 ('seguridad.intentos_maximos', 'base', 'Intentos fallidos antes del bloqueo', 'integer', 5, [O], 'Ingresos fallidos seguidos que bloquean la cuenta temporalmente.', {'min': 3, 'max': 10}),
 ('seguridad.bloqueo_minutos', 'base', 'Duración del bloqueo (minutos)', 'integer', 15, [O], 'Tiempo que la cuenta queda bloqueada tras superar los intentos.', {'min': 5, 'max': 1440}),
 ('seguridad.sesion_duracion_minutos', 'base', 'Duración máxima de la sesión (minutos)', 'integer', 480, [O], 'Tiempo tras el cual hay que volver a ingresar aunque se esté usando.', {'min': 30, 'max': 1440}),
 ('seguridad.inactividad_minutos', 'base', 'Cierre por inactividad (minutos)', 'integer', 30, [O], 'Minutos sin uso tras los cuales la sesión se cierra.', {'min': 5, 'max': 240}),
 ('seguridad.mfa_todos', 'base', 'Verificación en dos pasos para todos', 'boolean', False, [O], 'Exige el segundo factor a todos los usuarios, además de los roles que ya lo exigen.', None),
 ('seguridad.otp_minutos', 'base', 'Vigencia del código por mensaje (minutos)', 'integer', 5, [O], 'Minutos que dura el código de ingreso o de activación enviado por SMS o WhatsApp.', {'min': 2, 'max': 15}),
 ('seguridad.otp_intentos', 'base', 'Intentos por código', 'integer', 5, [O], 'Intentos fallidos que admite un código antes de anularse.', {'min': 3, 'max': 10}),
 ('seguridad.otp_reenvio_segundos', 'base', 'Espera para pedir otro código (segundos)', 'integer', 60, [O], 'Tiempo mínimo entre dos envíos de código al mismo usuario.', {'min': 30, 'max': 600}),
 ('seguridad.marca_agua_descargas', 'base', 'Marca de agua en exportaciones', 'boolean', False, [O], 'Agrega a cada archivo exportado el nombre de quien lo descargó y la fecha.', None),
 ('seguridad.pin_dias_vigencia', 'base', 'Vigencia del PIN de reingreso (días)', 'integer', 30, [O], 'ESS-6 · Días que dura el reingreso rápido con PIN en un teléfono; al vencer se vuelve a ingresar con clave o código. 0: el PIN no se ofrece.', {'min': 0, 'max': 180}),
 ('seguridad.pin_intentos', 'base', 'Intentos de PIN antes de olvidarlo', 'integer', 5, [O], 'ESS-6 · PIN incorrectos seguidos tras los cuales el teléfono olvida el reingreso rápido.', {'min': 3, 'max': 10}),
 ('exportaciones.umbral_segundo_plano', 'base', 'Filas para exportar en segundo plano', 'integer', 1000, [O], 'UI-11 · RN-UI-08: una exportación con más filas que este número se genera en segundo plano y avisa con un enlace cuando está lista; las más chicas se descargan al instante.', {'min': 100, 'max': 50000}),
 ('seguridad.acceso_soporte', 'base', 'Acceso del soporte de GestiaHR', 'boolean', True, [O], 'Permite que el soporte de GestiaHR entre a la organización con motivo registrado y por tiempo limitado (RN-SAS-08). Desactivado, ninguna sesión de soporte puede abrirse.', None),
 ('seguridad.registrar_acceso_sensible', 'base', 'Registrar accesos a datos sensibles', 'boolean', True, [O], 'Deja constancia de cada consulta de sueldo, salud, denuncias, sanciones o biometría.', None),
 ('importacion.politica_errores', 'core', 'Filas con error al importar', 'select', 'only_valid', [O], 'Si una importación tiene filas con error: importar solo las válidas (las demás se descargan con su motivo) o exigir que se corrija todo antes (RN-IMP-02).', ['only_valid', 'fix_all']),
 ('importacion.tamano_lote', 'core', 'Filas por lote de importación', 'integer', 500, [O], 'Filas que se confirman juntas en una transacción; si un lote falla, se deshace la importación completa.', {'min': 50, 'max': 5000}),
 ('importacion.max_filas', 'core', 'Filas máximas por archivo', 'integer', 50000, [O], 'Filas que admite un archivo de importación; los archivos más grandes se dividen.', {'min': 100, 'max': 200000}),
 ('papelera.dias_restauracion', 'base', 'Días en papelera', 'integer', 30, [O], 'Días durante los que un registro eliminado puede restaurarse desde la papelera.', None),
 ('aprobaciones.recordatorio_horas', 'base', 'Recordatorio de aprobación', 'integer', 24, [O], 'Horas tras las que se recuerda una aprobación pendiente.', None),
 ('aprobaciones.escalar_horas', 'base', 'Escalamiento de aprobación', 'integer', 72, [O], 'Horas tras las que una aprobación pendiente sube al siguiente nivel.', None),
 ('aprobaciones.permitir_masivas', 'base', 'Aprobaciones masivas', 'boolean', True, [O], 'Permite aprobar varias solicitudes a la vez cuando el tipo lo admite.', None),
 ('automatizaciones.max_ejecuciones_hora', 'base', 'Ejecuciones por hora de una regla', 'integer', 100, [O], 'Ejecuciones de una misma regla en una hora a partir de las cuales se pausa sola y se avisa al administrador (protección contra bucles, RN-WFL-11).', {'min': 10, 'max': 10000}),
 ('automatizaciones.reintentos', 'base', 'Reintentos de una acción fallida', 'integer', 3, [O], 'Veces que se reintenta automáticamente una ejecución fallida antes de dejarla para revisión manual (RN-WFL-10).', {'min': 0, 'max': 10}),
 ('automatizaciones.errores_seguidos', 'base', 'Fallas seguidas para avisar', 'integer', 3, [O], 'WFL-7 · Ejecuciones fallidas seguidas de una regla a partir de las cuales se marca «con errores» y se avisa una vez a su responsable.', {'min': 1, 'max': 50}),
 ('notificaciones.canales_activos', 'base', 'Canales de notificación', 'list', ['in_app', 'email', 'push'], [O], 'Canales habilitados para la organización.', ['in_app', 'email', 'push', 'whatsapp', 'sms']),
 ('notificaciones.silencio_desde', 'base', 'Inicio del horario de silencio', 'time', None, [O], 'Hora local desde la que los avisos no urgentes por correo se envían al terminar el silencio. Vacío: sin silencio.', None),
 ('notificaciones.silencio_hasta', 'base', 'Fin del horario de silencio', 'time', None, [O], 'Hora local en que se entregan los avisos que esperaron por el silencio.', None),
 ('jornada.hora_inicio', 'core', 'Inicio de la jornada', 'time', None, [O, E, S], 'AUS-5 · Hora local de inicio de la jornada. Con el fin de la jornada define la desconexión digital del teletrabajador (los avisos no urgentes esperan al inicio de la siguiente jornada) hasta que el módulo de turnos asigne un horario por trabajador. Vacío: no se difieren avisos.', None),
 ('jornada.hora_fin', 'core', 'Fin de la jornada', 'time', None, [O, E, S], 'AUS-5 · Hora local de fin de la jornada. Desde aquí corre la desconexión mínima (la mayor entre la del acuerdo de teletrabajo y el parámetro legal teletrabajo_desconexion_horas).', None),
 ('notificaciones.obligatorias', 'base', 'Avisos obligatorios', 'list', [], [O], 'Tipos de aviso que el usuario no puede desactivar en la aplicación, además de los del producto.', ['approval.pending', 'approval.reminder', 'approval.escalated', 'approval.approved', 'approval.rejected', 'task.assigned', 'task.overdue']),
 ('notificaciones.canal_sin_correo', 'base', 'Canal para quien no tiene correo', 'select', 'sms', [O], 'Canal externo por el que salen los avisos a quien no tiene correo válido (RN-NOT-07): un mensaje corto con el enlace, sin datos sensibles. none: solo en la aplicación.', ['sms', 'whatsapp', 'none']),
 ('directorio.campos_contacto', 'core', 'Contacto visible en el directorio', 'list', ['work_email', 'work_phone'], [O], 'Datos de contacto laboral que todos ven en el directorio y el organigrama (RN-ORG-08). Nunca incluye correo ni celular personal ni datos sensibles.', ['work_email', 'work_phone', 'work_phone_ext']),
 ('limites.porcentaje_alerta', 'base', 'Aviso de consumo del plan (%)', 'integer', 80, [O], 'Porcentaje de un límite del plan (colaboradores, administradores, empresas, almacenamiento) a partir del cual se avisa a los administradores (RN-SAS-02); al 100 % se bloquean las nuevas altas y subidas.', {'min': 50, 'max': 99}),
 ('notificaciones.retencion_dias', 'base', 'Retención de avisos leídos (días)', 'integer', 180, [O], 'Días que un aviso leído se muestra en el centro de notificaciones antes de archivarse.', None),
 ('colaboradores.codigo_automatico', 'core', 'Código de colaborador automático', 'boolean', True, [O, E], 'Genera el código con el correlativo de la empresa.', None),
 ('colaboradores.registrar_sexo', 'core', 'Registrar sexo', 'boolean', True, [O, E], 'Activa el campo cuando la norma lo exige (planilla, igualdad salarial).', None),
 ('colaboradores.cambios_perfil_requieren_aprobacion', 'core', 'Cambios de perfil con aprobación', 'boolean', True, [O], 'Los cambios que pide el colaborador pasan por RRHH antes de aplicarse.', None),
 ('compensacion.cambio_requiere_aprobacion', 'core', 'Cambios de sueldo con aprobación', 'boolean', True, [O, E], 'HIS-3 · Un cambio de sueldo o de componentes fijos pasa por el flujo de aprobación publicado para salary_change antes de registrarse; con falso se registra en el acto (siempre con motivo y auditoría).', None),
 ('colaboradores.cese_bloquea_pendientes', 'core', 'Bloquear el cese con pendientes', 'boolean', False, [O, E], 'Si el cese se registra con activos sin devolver, préstamos o adelantos con saldo o vacaciones aprobadas posteriores a la fecha de cese, se rechaza en lugar de solo advertir (RN-COL-10).', None),
 ('colaboradores.relaciones_simultaneas', 'core', 'Relaciones simultáneas en empresas del grupo', 'boolean', True, [O], 'Permite que una persona tenga a la vez relaciones laborales abiertas con distintas empresas de la organización (COL-10). Con la misma empresa nunca se permite (RN-COL-02).', None),
 ('colaboradores.campos_requieren_aprobacion', 'core', 'Datos que el colaborador cambia con aprobación', 'list', ['first_names', 'paternal_surname', 'maternal_surname', 'birth_date', 'sex', 'marital_status', 'nationality_code', 'address'], [O], 'RN-COL-06 · Datos personales que, propuestos por el propio colaborador, esperan a RRHH; los demás (nombre preferido, correo y celular personales) se aplican en el acto.', ['first_names', 'paternal_surname', 'maternal_surname', 'preferred_name', 'birth_date', 'sex', 'marital_status', 'nationality_code', 'personal_email', 'mobile_phone', 'address']),
 ('colaboradores.campos_editables_portal', 'core', 'Datos que el colaborador cambia desde el portal', 'list', ['preferred_name', 'birth_date', 'marital_status', 'nationality_code', 'personal_email', 'mobile_phone', 'address'], [O], 'ESS-2 · Datos personales que el colaborador puede proponer cambiar desde su perfil; los demás solo los cambia RRHH (con sustento). Los de colaboradores.campos_requieren_aprobacion esperan a RRHH.', ['first_names', 'paternal_surname', 'maternal_surname', 'preferred_name', 'birth_date', 'sex', 'marital_status', 'nationality_code', 'personal_email', 'mobile_phone', 'address']),
 ('contratos.requiere_aprobacion', 'core', 'Contratos con aprobación antes de la firma', 'boolean', True, [O, E], 'CON-2 · ME-11: con «sí», el contrato y la renovación pasan por aprobación (Borrador → En aprobación → En firma); con «no», al enviarlos se genera el documento y quedan listos para firmar.', None),
 ('contratos.aviso_fin_prueba_dias', 'core', 'Aviso del fin del periodo de prueba (días)', 'integer', 7, [O, E], 'CON-2: días antes del fin del periodo de prueba en que se avisa al jefe y a RRHH. 0: el mismo día.', {'min': 0, 'max': 60}),
 ('celebraciones.mostrar_cumpleanos', 'core', 'Mostrar cumpleaños', 'boolean', True, [O], 'MSS-4 · RN-CIN-04: con «no», los cumpleaños no aparecen en ningún tablero, en las fechas clave del equipo ni en los recordatorios. Cuando se muestran, solo viaja el día (nunca el año ni la edad).', None),
 ('puesta_en_marcha.omitida', 'core', 'Ocultar el asistente de primeros pasos', 'boolean', False, [O], 'IMP-3: con «sí», el asistente de primeros pasos deja de mostrarse en el inicio aunque falten pasos; se vuelve a mostrar desde Primeros pasos. Se oculta solo cuando todos los pasos están hechos u omitidos.', None),
 ('equipo.aviso_fechas_clave_dias', 'core', 'Recordatorio de cumpleaños y aniversarios (días)', 'integer', 1, [O], 'MSS-4: días antes de un cumpleaños o aniversario de ingreso en que se avisa al jefe. 0: el mismo día. El fin del periodo de prueba y el vencimiento de contrato se avisan con sus propios parámetros.', {'min': 0, 'max': 30}),
 ('colaboradores.cuenta_bancaria_requiere_aprobacion', 'core', 'Cambio de cuenta de pago con aprobación', 'boolean', True, [O, E], 'COL-8 · RN-COL-11: una cuenta nueva o cambiada queda pendiente hasta que otra persona con permiso la aprueba; sin aprobación la registra activa quien la carga.', None),
 ('movimientos.tipos_con_aprobacion', 'core', 'Movimientos que pasan por aprobación', 'list', ['promotion'], [O, E], 'HIS-2: tipos de movimiento de personal que, aunque los registre RRHH, esperan el flujo de aprobación publicado para «personnel_action» antes de aplicarse. Lo que propone un jefe siempre pasa por aprobación.', ['promotion', 'transfer', 'manager_change', 'cost_center_change', 'data_correction']),
 ('posiciones.factor_carga_pct', 'core', 'Cargas del empleador para el costo proyectado (%)', 'decimal', 0, [O, E], 'Porcentaje que se suma al sueldo vigente o al punto medio de la banda para estimar el costo mensual de una posición (aportes del empleador, gratificaciones, CTS). Es una estimación de la organización, por validar con planilla; 0: el costo proyectado es solo el sueldo (RN-POS-07).', {'min': 0, 'max': 200}),
 ('posiciones.contratar_solo_con_posicion', 'core', 'Contratar solo contra posición aprobada', 'boolean', False, [O, E], 'POS-6 · RN-POS-01 · Activa: un ingreso sin una posición aprobada y libre se rechaza. Desactivada: el ingreso sin posición crea una posición implícita para la persona, así la dotación siempre cuenta plazas.', None),
 ('contratos.alerta_vencimiento_dias', 'core', 'Aviso de vencimiento de contrato', 'list', [60, 30, 15], [O, E], 'Días de anticipación con que se avisa el vencimiento.', None),
 ('teletrabajo.aviso_respuesta_dias', 'core', 'Aviso antes del plazo de respuesta a una solicitud de teletrabajo (días)', 'integer', 2, [O, E], 'CON-6: días antes de que venza el plazo legal de respuesta (parámetro legal teletrabajo_respuesta_dias_habiles) en que se avisa a RRHH de una solicitud de teletrabajo sin responder. 0: el mismo día del vencimiento.', {'min': 0, 'max': 10}),
 ('contratos.alerta_tope_acumulado_dias', 'core', 'Aviso de tope acumulado', 'integer', 90, [O, E], 'Días de anticipación con que se avisa que un contrato a modalidad se acerca a su plazo máximo.', None),
 ('documentos.firma_nivel_defecto', 'core', 'Nivel de firma por defecto', 'select', 'simple', [O, E], 'Nivel de firma electrónica para documentos laborales.', ['simple', 'advanced', 'digital_certificate']),
 ('documentos.firma_otp_obligatorio', 'core', 'OTP al firmar', 'boolean', True, [O], 'Exige clave temporal como parte de la evidencia de firma.', None),
 ('documentos.tamano_maximo_mb', 'core', 'Tamaño máximo de archivo (MB)', 'integer', 20, [O], 'Tamaño máximo por archivo subido.', None),
 ('constancias.emision_automatica', 'core', 'Constancias de emisión automática', 'list', ['employment_certificate'], [O], 'ESS-4 · Constancias que el colaborador obtiene al instante desde el portal, sin intervención de RRHH; las demás pasan por el flujo de aprobación de constancias o las emite RRHH.', ['employment_certificate', 'income_certificate', 'vacation_certificate']),
 ('firma.tipos_con_certificado', 'core', 'Tipos documentales que se firman con certificado', 'list', ['contracts'], [O], 'DOC-8 · ADR 0019 (D-10): códigos de tipo o carpeta documental que se firman con proveedor y certificado digital; el resto usa la firma electrónica propia con evidencia (OTP, IP, huella, sello de tiempo). Por defecto los contratos, sus adendas y acuerdos de teletrabajo (carpeta contracts). Por validar con el área legal (D-15).', None),
 ('firma.vigencia_dias', 'core', 'Días para firmar', 'integer', 15, [O], 'DOC-6 · Días que tiene un envío a firma antes de vencer; vencido, se reenvía como un envío nuevo.', None),
 ('firma.recordatorio_dias', 'core', 'Recordatorio de firma pendiente', 'integer', 3, [O], 'DOC-6 · Cada cuántos días se recuerda al firmante de turno que tiene un documento por firmar (0: sin recordatorios automáticos).', None),
 ('documentos.aviso_vencimiento_dias', 'core', 'Aviso de vencimiento de documentos', 'integer', 30, [O, E], 'DOC-2 · RN-DOC-09: días de anticipación con que se avisa al responsable y al titular que un documento vence, cuando su tipo no fija los suyos.', None),
 ('asistencia.metodos_permitidos', 'attendance', 'Métodos de marcación', 'list', ['web', 'app'], [O, E, S, U], 'Métodos de marcación habilitados (whatsapp: WHA-5, con ubicación compartida).', ['web', 'app', 'qr', 'kiosk', 'pin', 'biometric', 'crew', 'api', 'whatsapp']),
 ('asistencia.tolerancia_minutos', 'attendance', 'Tolerancia de ingreso (min)', 'integer', 5, [O, E, S, U], 'Minutos de tolerancia antes de contar tardanza.', None),
 ('asistencia.exigir_geocerca', 'attendance', 'Exigir geocerca', 'boolean', False, [O, E, S, U], 'Solo acepta marcaciones de la app dentro de una geocerca.', None),
 ('asistencia.exigir_selfie', 'attendance', 'Exigir selfie', 'boolean', False, [O, E, S, U], 'Pide foto al marcar desde la app. Requiere evaluación de impacto aprobada.', None),
 ('asistencia.geocerca_fuera', 'attendance', 'Marca fuera de la geocerca', 'select', 'observe', [O, E, S], 'ASI-3 · RN-ASI-07: una marca de la app fuera de la geocerca se acepta observada (y avisa al jefe) o se rechaza.', ['observe', 'reject']),
 ('asistencia.verificacion_facial', 'attendance', 'Detección de vida en la selfie', 'boolean', False, [O], 'ASI-3 · ADR 0036 (D-16): comprueba con el proveedor que la selfie es de una persona presente. Solo actúa con evaluación de impacto biométrica aprobada y consentimiento vigente del colaborador; sin consentimiento la selfie queda solo como evidencia.', None),
 ('asistencia.umbral_deteccion_vida', 'attendance', 'Umbral de detección de vida', 'decimal', 0.8, [O], 'ASI-3 · Puntaje mínimo (0 a 1) del proveedor de detección de vida; por debajo, la marca queda observada.', None),
 ('asistencia.selfie_retencion_dias', 'attendance', 'Conservación de la selfie de marcación (días)', 'integer', 90, [O], 'ASI-3 · Días que se conserva la foto de evidencia de una marca; luego se elimina por la política de retención. Por validar con el especialista en datos personales.', None),
 ('asistencia.modo_sin_conexion', 'attendance', 'Marcación sin conexión', 'boolean', True, [O, E, S], 'El dispositivo guarda y sincroniza después.', None),
 ('asistencia.redondeo_minutos', 'attendance', 'Redondeo (min)', 'integer', 0, [O, E], 'Redondeo del tiempo trabajado; 0 = sin redondeo.', None),
 ('asistencia.ventana_duplicado_segundos', 'attendance', 'Ventana de marca duplicada (s)', 'integer', 60, [O, E], 'Dos marcas del mismo tipo dentro de esta ventana: la segunda queda como duplicada y no entra al cálculo (RN-ASI-14).', None),
 ('asistencia.tolerancia_reloj_minutos', 'attendance', 'Tolerancia del reloj del dispositivo (min)', 'integer', 5, [O, E], 'Diferencia máxima entre la hora del dispositivo y la del servidor; si se supera, la marca queda observada.', None),
 ('asistencia.margen_turno_minutos', 'attendance', 'Margen para asociar marcas al turno (min)', 'integer', 240, [O, E], 'ASI-8 · Minutos después del fin de una jornada que cruza la medianoche durante los que las marcas del día siguiente aún pertenecen a esa jornada (se imputan al día de inicio).', None),
 ('asistencia.qr_vigencia_segundos', 'attendance', 'Vigencia del QR personal (s)', 'integer', 30, [O], 'Segundos que dura el QR personal para marcar en el kiosko; cada código sirve una sola vez.', None),
 ('asistencia.pin_intentos_maximos', 'attendance', 'Intentos de PIN antes del bloqueo', 'integer', 5, [O], 'PIN incorrectos seguidos antes de bloquear la marcación con PIN en el kiosko.', None),
 ('asistencia.pin_bloqueo_minutos', 'attendance', 'Bloqueo del PIN (min)', 'integer', 15, [O], 'Minutos que el PIN queda bloqueado tras superar los intentos.', None),
 ('vacaciones.anticipacion_minima_dias', 'time_off', 'Anticipación mínima', 'integer', 7, [O, E], 'Días de anticipación para solicitar vacaciones.', None),
 ('vacaciones.valida_rrhh', 'time_off', 'Validación de RRHH', 'boolean', False, [O, E], 'Tras el jefe, RRHH valida la solicitud.', None),
 ('vacaciones.maximo_ausentes_simultaneos', 'time_off', 'Máximo de ausentes simultáneos por unidad', 'integer', 0, [O, E], 'VAC-4 · Si más personas de una misma unidad estarán ausentes el mismo día (vacaciones y ausencias aprobadas o pendientes), el calendario del equipo y la aprobación lo alertan. 0 = sin límite.', None),
 ('vacaciones.alerta_acumulacion_dias', 'time_off', 'Aviso de vacaciones acumuladas', 'integer', 30, [O, E], 'Saldo desde el que se alerta acumulación.', None),
 ('vacaciones.aviso_vencimiento_dias', 'time_off', 'Aviso de periodos por vencer', 'integer', 60, [O, E], 'VAC-5 · Días de anticipación con que se alerta al jefe y a RRHH que un periodo vacacional ganado vence sin gozarse (fecha límite de goce). Política de la organización, no valor legal.', None),
 ('ausencias.dias_descanso_semanal', 'time_off', 'Días de descanso semanal (cómputo en días hábiles)', 'list', ['saturday', 'sunday'], [O, E, S], 'AUS-2 · Días de la semana que no cuentan cuando un tipo de ausencia se computa en días hábiles (además de los feriados del calendario de la sede). Se reemplaza por el horario del trabajador cuando exista el módulo de Tiempo.', ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday']),
 ('horas_extra.requiere_autorizacion', 'attendance', 'Autorización previa', 'boolean', True, [O, E, S, U], 'El sobretiempo solo se reconoce si fue autorizado.', None),
 ('horas_extra.compensacion', 'attendance', 'Compensación del sobretiempo', 'select', 'pay', [O, E], 'Pago, bolsa de horas o a elección.', ['pay', 'time_bank', 'choice']),
 ('horas_extra.vencimiento_bolsa_dias', 'attendance', 'Vencimiento de la bolsa (días)', 'integer', None, [O, E], 'Días tras los que vence un abono en bolsa; vacío = según acuerdo.', None),
 ('horas_extra.equivalencia_bolsa', 'attendance', 'Equivalencia de la bolsa de horas', 'decimal', 1, [O, E], 'BHO-3 · RN-BHO-03: minutos de descanso que se acreditan en la bolsa por cada minuto de sobretiempo aprobado para compensación. Política de la organización (por validar con el área legal si el acuerdo fija otra equivalencia).', {'min': 0.1, 'max': 5}),
 ('hojas_tiempo.tolerancia_minutos', 'timesheets', 'Tolerancia entre la hoja de tiempo y la asistencia (min)', 'integer', 30, [O, E], 'TSH-2 · RN-TSH-01: si lo imputado en un día difiere de lo trabajado según asistencia por más de estos minutos, la hoja se advierte y no se envía sin justificación.', {'min': 0, 'max': 600}),
 ('hojas_tiempo.horas_mes_costeo', 'timesheets', 'Horas del mes para el costo por hora', 'decimal', 240, [O, E], 'TSH-4 · RN-TSH-04: divisor del sueldo mensual vigente para obtener el costo por hora de una persona cuando el proyecto no le fija una tarifa. Estimación de la organización, por validar con planilla.', {'min': 1, 'max': 744}),
 ('nomina.variacion_neto_alerta_pct', 'payroll', 'Variación de neto para alertar (%)', 'decimal', 20, [O, E], 'Variación frente al periodo anterior que genera una anomalía a revisar.', None),
 ('nomina.publicar_boletas_al_cerrar', 'payroll', 'Publicar boletas al cerrar', 'boolean', True, [O, E], 'Publica las boletas en el portal al cerrar el periodo.', None),
 ('nomina.exigir_acuse_boleta', 'payroll', 'Exigir acuse de boleta', 'boolean', False, [O, E], 'El trabajador confirma la recepción de su boleta.', None),
 ('boletas.publicar_al_cerrar', 'payroll', 'Publicar boletas al cerrar el periodo', 'boolean', True, [O, E], 'BOL-1 · BOL-2 · RN-BOL-01: al cerrar el periodo las boletas generadas se publican solas en el portal y se avisa a cada trabajador; sin esto quedan generadas hasta que Payroll las publique.', None),
 ('boletas.exige_acuse', 'payroll', 'Exigir acuse de recibo de la boleta', 'boolean', False, [O, E], 'BOL-2 · RN-BOL-03: la boleta publicada queda pendiente de acuse del trabajador y se le recuerda cada día hasta que lo dé. Política de la empresa.', None),
 ('boletas.tolerancia_explicacion', 'payroll', 'Diferencia de neto que se explica en la boleta', 'decimal', 0, [O, E], 'BOL-5: una diferencia de neto frente a la boleta anterior mayor que este monto lleva al menos un motivo explicado. 0: se explica toda diferencia. Política de la organización, no valor legal.', {'min': 0}),
 ('nomina.paralelo_tolerancia', 'payroll', 'Tolerancia de redondeo en la planilla en paralelo', 'decimal', 0.10, [O, E], 'PER-13 · Una diferencia con el sistema anterior igual o menor que este monto se clasifica sola como redondeo.', {'min': 0, 'max': 100}),
 ('cumplimiento.aviso_dias', 'payroll', 'Aviso previo de vencimientos de planilla (días)', 'integer', 5, [O, E], 'CUM-9 · Días antes del vencimiento en que se avisa al responsable de cada obligación de planilla. 0: solo al vencer.', {'min': 0, 'max': 60}),
 ('nomina.incidencia_monto_visto_bueno', 'payroll', 'Monto de incidencia que requiere visto bueno', 'decimal', 0, [O, E], 'PER-2 · RN-PER-10: una incidencia manual cuyo monto supera este valor necesita el visto bueno de alguien con payroll.incidents.approve antes de entrar al cálculo. 0: sin visto bueno. Política de la organización, no valor legal.', {'min': 0}),
 ('nomina.doble_aprobacion_cierre', 'payroll', 'Doble aprobación de cierre', 'boolean', True, [O, E], 'Quien procesa no puede aprobar ni cerrar.', None),
 ('nomina.doble_control_conceptos', 'payroll', 'Doble control de conceptos', 'boolean', True, [O], 'CPT-2 · RN-CPT-07 · Quien edita un concepto no puede publicarlo: lo publica otra persona con permiso de publicar.', None),
 ('locadores.indicio_continuidad_meses', 'contractors', 'Continuidad que cuenta como indicio de laboralidad (meses)', 'integer', 12, [O, E], 'LOC-4 · RN-LOC-05: meses seguidos de servicio con la misma empresa desde los que la continuidad cuenta como indicio. La decisión es humana.', None),
 ('locadores.indicio_exclusividad', 'contractors', 'Contar la exclusividad como indicio', 'boolean', True, [O, E], 'LOC-4 · RN-LOC-05: el contrato de servicios marcado como exclusivo cuenta como indicio de relación laboral.', None),
 ('locadores.indicio_horario_fijo', 'contractors', 'Contar el horario fijo como indicio', 'boolean', True, [O, E], 'LOC-4 · RN-LOC-05: el contrato de servicios con horario fijo cuenta como indicio de relación laboral.', None),
 ('locadores.indicio_pagos_mensuales_seguidos', 'contractors', 'Pagos mensuales seguidos que cuentan como indicio', 'integer', 6, [O, E], 'LOC-4 · RN-LOC-05: recibos pagados en meses consecutivos por montos similares (remuneración encubierta); 0 = no se evalúa.', None),
 ('locadores.indicios_para_alertar', 'contractors', 'Indicios para alertar', 'integer', 2, [O, E], 'LOC-4 · RN-LOC-05: cantidad de indicios desde la que el reporte alerta a RRHH con su explicación.', None),
 ('prestamos.adelanto_tope_pct_devengado', 'advances', 'Tope de adelanto sobre lo devengado (%)', 'decimal', 50, [O, E], 'Porcentaje máximo de lo ya devengado que puede adelantarse (E-09).', None),
 ('prestamos.adelantos_por_periodo', 'advances', 'Adelantos por periodo', 'integer', 2, [O, E], 'Número máximo de adelantos por periodo de planilla.', None),
 ('prestamos.adelanto_aprobacion_automatica', 'advances', 'Aprobar solos los adelantos dentro del tope', 'boolean', True, [O, E], 'PRE-4 · El adelanto de sueldo que el colaborador pide desde su portal dentro del tope y de la frecuencia de la política se aprueba sin revisión manual. Apagado: queda solicitado hasta que Payroll lo apruebe.', None),
 ('reclutamiento.retencion_candidatos_meses', 'recruiting', 'Retención de candidatos (meses)', 'integer', 24, [O], 'Meses que se conservan los datos de candidatos no contratados, según el consentimiento.', None),
 ('reclutamiento.mostrar_rango_salarial', 'recruiting', 'Mostrar rango salarial', 'boolean', False, [O, E], 'Publica el rango salarial en el portal de empleos.', None),
 ('reclutamiento.aviso_jefe_postulacion_interna', 'recruiting', 'Aviso al jefe actual por una postulación interna', 'select', 'offer', [O, E], 'ATS-8 · Etapa desde la que se avisa al jefe actual de un colaborador que postuló a una vacante interna; antes, la postulación es confidencial frente a él. «never» = no se le avisa.', ['screening', 'interview', 'assessment', 'references', 'offer', 'hired', 'never']),
 ('reclutamiento.recompensa_referido', 'recruiting', 'Reconocimiento por referido contratado', 'text', None, [O, E], 'ATS-8 · Regla de reconocimiento que se muestra al colaborador al referir (p. ej. el bono o el beneficio que entrega la empresa). Vacío = sin reconocimiento publicado.', None),
 ('reclutamiento.oferta_vencimiento_dias', 'recruiting', 'Vencimiento de la oferta (días)', 'integer', 7, [O, E], 'ENT-5 · RN-ENT-05 · Días que tiene el candidato para responder la oferta desde su envío; sin respuesta, la oferta pasa a «Vencida» y la posición queda libre. Valor del producto, ajustable por la organización.', None),
 ('reclutamiento.comunicacion_cierre', 'recruiting', 'Aviso de cierre a los demás candidatos', 'select', 'email', [O, E], 'ENT-6 · Al contratar, qué reciben los demás candidatos activos de la vacante: un correo de cierre o ningún aviso.', ['email', 'none']),
 ('onboarding.dias_preingreso', 'onboarding', 'Inicio del pre-ingreso (días)', 'integer', 7, [O, E], 'Días antes del ingreso en que empieza el pre-onboarding.', None),
 ('onboarding.preingreso_vigencia_dias', 'onboarding', 'Vigencia del enlace de pre-ingreso (días)', 'integer', 30, [O], 'ONB-1 · Días que dura el enlace personal de pre-ingreso; vencido, RRHH lo reenvía.', None),
 ('onboarding.codigo_verificacion_minutos', 'onboarding', 'Vigencia del código de verificación (minutos)', 'integer', 15, [O], 'ONB-1 · Minutos que dura el código que recibe el futuro colaborador para entrar a su pre-ingreso.', None),
 ('onboarding.hitos_seguimiento_dias', 'onboarding', 'Hitos de seguimiento del onboarding (días)', 'list', [30, 60, 90], [O, E], 'ONB-5 · Días desde el ingreso en que el jefe o RRHH registra el seguimiento formal del nuevo colaborador (por defecto 30, 60 y 90). Valor de la organización.', None),
 ('onboarding.escalamiento_dias', 'onboarding', 'Escalamiento de tareas vencidas (días)', 'integer', 3, [O, E], 'ONB-5 · RN-ONB-08: días después del vencimiento de una tarea de onboarding sin completar en que se avisa al jefe del nuevo colaborador y a RRHH; al responsable se le recuerda desde el día siguiente al vencimiento. Valor de la organización.', {'min': 1, 'max': 60}),
 ('onboarding.evaluacion_prueba_anticipacion_dias', 'onboarding', 'Aviso de la evaluación del periodo de prueba (días antes)', 'integer', 15, [O, E], 'ONB-6 · RN-ONB-10: días antes del fin del periodo de prueba en que se crea la evaluación para el jefe y se le avisa. Valor de la organización.', {'min': 1, 'max': 90}),
 ('offboarding.acceso_ex_colaborador_dias', 'onboarding', 'Acceso del ex colaborador (días)', 'integer', 365, [O], 'OFF-4 · RN-OFF-02: días desde el cese en que el ex colaborador puede ingresar solo para descargar sus boletas y documentos de cese.', None),
 ('offboarding.encuesta_salida_dias_antes', 'onboarding', 'Envío de la encuesta de salida (días antes)', 'integer', 3, [O, E], 'OFF-3 · RN-OFF-09: días antes del último día de labores en que se envía la encuesta de salida cuando la plantilla no fija otra anticipación.', None),
 ('objetivos.frecuencia_actualizacion_dias', 'performance', 'Frecuencia de actualización de objetivos (días)', 'integer', 14, [O, E], 'OKR-4 · RN-OKR-06: días sin registrar avance tras los cuales un objetivo activo se marca «sin actualizar» y se recuerda a su dueño, cuando el ciclo no fija su propia frecuencia. Valor de la organización.', {'min': 1, 'max': 180}),
 ('habilidades.vigencia_validacion_meses', 'performance', 'Vigencia de la validación de una habilidad (meses)', 'integer', 24, [O], 'CMP-3 · RN-CMP-06: meses tras los cuales una habilidad validada pasa a «por revalidar», cuando la habilidad no fija su propia vigencia. Valor de la organización.', {'min': 1, 'max': 120}),
 ('habilidades.aviso_vencimiento_dias', 'performance', 'Aviso de certificación por vencer (días)', 'integer', 30, [O], 'CMP-3 · Días de anticipación con que se avisa al colaborador y a su jefe que una certificación registrada vence.', {'min': 1, 'max': 365}),
 ('carrera.nine_box_corte_bajo_pct', 'careers', 'Matriz 9-box: corte de desempeño bajo (%)', 'integer', 40, [O], 'CAR-6 · Posición del resultado publicado dentro de su escala (0 % = mínimo, 100 % = máximo) por debajo de la cual el eje de desempeño es «bajo». Criterio de la organización, no legal; por validar con RRHH.', {'min': 1, 'max': 99}),
 ('carrera.nine_box_corte_alto_pct', 'careers', 'Matriz 9-box: corte de desempeño alto (%)', 'integer', 75, [O], 'CAR-6 · Posición del resultado publicado dentro de su escala desde la cual el eje de desempeño es «alto»; entre ambos cortes es «medio». Criterio de la organización, no legal; por validar con RRHH.', {'min': 1, 'max': 100}),
 ('desempeno.minimo_respuestas_anonimas', 'performance', 'Mínimo de respuestas de pares', 'integer', 3, [O], 'Menos respuestas que este mínimo no se muestran, para proteger el anonimato de pares.', None),
 ('desempeno.uno_a_uno_tolerancia_dias', 'performance', 'Tolerancia para recordar un 1:1 (días)', 'integer', 3, [O], 'FBK-1 · RN-FBK-06: días, además de la frecuencia de la serie, sin una reunión 1:1 realizada tras los cuales se recuerda al jefe y al colaborador. Valor de la organización.', {'min': 0, 'max': 60}),
 ('desempeno.feedback_anonimo', 'performance', 'Feedback anónimo permitido', 'boolean', False, [O], 'FBK-3 · Si es verdadero, quien da feedback puede ocultar su nombre a quien lo recibe y a su jefe (el registro guarda el autor para su propia consulta). Por defecto, quien recibe feedback sabe quién lo dio.', None),
 ('desempeno.dias_gracia', 'performance', 'Días de gracia de una evaluación vencida', 'integer', 7, [O], 'RN-DES-08 · Días después de la fecha límite en que se sigue recordando al evaluador; pasado el plazo, RRHH puede pasar a calibración sin esa respuesta.', None),
 ('desempeno.meses_minimos_jefe', 'performance', 'Meses mínimos como jefe para evaluar solo', 'integer', 3, [O], 'RN-DES-10 · Si el jefe del evaluado lo es desde hace menos meses que este mínimo, se propone al jefe anterior como evaluador adicional.', None),
 ('aprendizaje.aviso_vencimiento_dias', 'learning', 'Aviso de curso por vencer', 'integer', 7, [O], 'Días de anticipación del recordatorio.', None),
 ('aprendizaje.recertificacion_anticipacion_dias', 'learning', 'Anticipación de la recertificación (días)', 'integer', 30, [O], 'LMS-4 · RN-LMS-03: días antes del vencimiento de un certificado en que se avisa a la persona y a su jefe y se crea la nueva inscripción del curso. Valor de la organización.', {'min': 1, 'max': 365}),
 ('compensaciones.tamano_minimo_grupo', 'compensation', 'Tamaño mínimo de grupo', 'integer', 3, [O], 'Grupo mínimo para mostrar promedios salariales en el reporte de brecha.', None),
 ('compensaciones.umbral_brecha_pct', 'compensation', 'Umbral de revisión de brecha salarial (%)', 'decimal', 5, [O, E], 'COM-8 · RN-COM-09: si la brecha entre sexos de una categoría supera este porcentaje, se exige justificación con criterios objetivos o un plan de corrección. Es una política de la organización, no un valor legal; por validar.', {'min': 0, 'max': 100}),
 ('compensaciones.exceso_presupuesto', 'compensation', 'Propuestas que exceden el presupuesto', 'select', 'justify', [O], 'COM-5 · RN-COM-02: justify permite enviar con justificación (la propuesta queda marcada); block impide enviar hasta ajustar.', ['justify', 'block']),
 ('compensaciones.fuera_de_banda_nivel_adicional', 'compensation', 'Fuera de banda exige confirmación de dirección', 'boolean', True, [O], 'COM-4 · RN-COM-03: una propuesta que deja el sueldo fuera de banda exige justificación y, con verdadero, la confirmación expresa de dirección al aprobar.', None),
 ('compensaciones.colaborador_ve_compensacion_total', 'compensation', 'El colaborador ve su compensación total', 'boolean', False, [O, E], 'COM-1: con verdadero, el colaborador ve en su portal su compensación total con historia.', None),
 ('compensaciones.dias_mes_equivalente', 'compensation', 'Días para llevar un jornal a mensual', 'integer', 30, [O], 'COM-3 · COM-8: días por los que se multiplica un sueldo diario para compararlo con bandas o en el reporte de brecha. Convención de la organización; por validar.', {'min': 1, 'max': 31}),
 ('comunicaciones.roles_con_aprobacion', 'engagement', 'Publicaciones que requieren aprobación', 'list', ['manager'], [O], 'CIN-1 · RN-CIN-05: roles de sistema cuyas publicaciones no salen hasta que RRHH o comunicaciones las aprueba (pasan por «en revisión»). Política de la organización.', None),
 ('comunicaciones.plazo_confirmacion_dias', 'engagement', 'Plazo para confirmar la lectura (días)', 'integer', 5, [O, E], 'CIN-3 · RN-CIN-07: días desde la publicación de un comunicado con lectura obligatoria en que se recuerda al destinatario que aún no confirma. Política de la organización.', {'min': 1, 'max': 60}),
 ('comunicaciones.escalar_jefe_dias', 'engagement', 'Aviso al jefe por lectura pendiente (días)', 'integer', 3, [O, E], 'CIN-3 · RN-CIN-07: días después del recordatorio al destinatario en que, si sigue sin confirmar, se avisa a su jefe. Política de la organización.', {'min': 1, 'max': 60}),
 ('comunicaciones.publicar_celebraciones', 'engagement', 'Publicar cumpleaños y aniversarios', 'boolean', True, [O, E], 'CIN-4: con «sí», cada día se publican de forma automática los cumpleaños (solo de quienes los muestran) y los aniversarios de ingreso, con las plantillas editables.', None),
 ('celebraciones.cumpleanos_visible_por_defecto', 'engagement', 'Cumpleaños visible por defecto', 'boolean', True, [O], 'CIN-4 · RN-CIN-04: preferencia por defecto de quien no eligió si muestra su cumpleaños. Cada colaborador puede cambiarla desde su portal; solo se muestra el día, nunca el año ni la edad.', None),
 ('encuestas.umbral_anonimato', 'engagement', 'Umbral de anonimato', 'integer', 5, [O], 'Mínimo de respuestas por segmento para mostrar resultados (C-06). RN-ENC-02: no puede fijarse por debajo del mínimo de la plataforma (3).', {'min': 3, 'max': 50}),
 ('encuestas.participacion_minima_pct', 'engagement', 'Participación mínima para dar por válida la medición (%)', 'decimal', 50, [O], 'ENC · RN-ENC-09: si la participación de la encuesta no alcanza este porcentaje de invitados, publicar los resultados exige confirmarlo con una nota. Valor de la organización.', {'min': 0, 'max': 100}),
 ('encuestas.recordatorio_dias', 'engagement', 'Recordatorio a quienes no respondieron (días)', 'integer', 3, [O], 'ENC-3: cada cuántos días se recuerda la encuesta abierta a los invitados que aún no responden, si la encuesta no fija otro intervalo.', {'min': 1, 'max': 30}),
 ('encuestas.recordatorios_maximos', 'engagement', 'Recordatorios por invitado', 'integer', 3, [O], 'ENC-3: máximo de recordatorios que recibe un invitado por encuesta.', {'min': 0, 'max': 10}),
 ('beneficios.inscripcion_exige_ventana', 'benefits', 'La inscripción a beneficios se pide en una ventana', 'boolean', False, [O, E], 'BNF-3 · RN-BNF-03: con verdadero, una inscripción pedida fuera de una ventana activa necesita la excepción de RRHH, salvo evento de vida (ingreso, nacimiento, matrimonio).', None),
 ('beneficios.colaborador_ve_valor', 'benefits', 'El colaborador ve el valor de sus beneficios', 'boolean', True, [O, E], 'BNF-4: con verdadero, el portal muestra el costo para la empresa de los beneficios que lo permiten (show_value); con falso solo muestra lo que paga el trabajador.', None),
 ('reconocimientos.muro_activo', 'engagement', 'Muro de reconocimientos activo', 'boolean', True, [O], 'REC-3 · RN-REC-04: con falso no hay muro y cada reconocimiento lo ven solo quien lo da, los reconocidos y sus jefes.', None),
 ('reconocimientos.muro_por_empresa', 'engagement', 'Muro segmentado por empresa', 'boolean', False, [O], 'REC-3: con verdadero, cada colaborador ve en el muro solo los reconocimientos de su empresa.', None),
 ('ayuda.revision_anticipacion_dias', 'core', 'Aviso de revisión de artículos (días)', 'integer', 7, [O], 'AYU-4 · RN-AYU-04: días antes de la fecha de revisión de un artículo de la organización en que se avisa a su responsable y el artículo pasa a «por revisar» (sigue visible).', {'min': 0, 'max': 90}),
 ('ia.retencion_bitacora_dias', 'core', 'Retención del contenido de la bitácora de IA (días)', 'integer', 365, [O], 'IAR-2 · RN-IAR: días que se conserva el texto cifrado de la pregunta y la respuesta de cada uso de IA. Pasado el plazo se vacía el contenido; la fila (quién, cuándo, propósito, consumo) se conserva.', {'min': 30, 'max': 3650}),
 ('mesa_ayuda.sla_respuesta_horas', 'helpdesk', 'Primera respuesta (horas)', 'integer', 8, [O], 'Plazo por defecto de primera respuesta.', None),
 ('mesa_ayuda.sla_resolucion_horas', 'helpdesk', 'Resolución (horas)', 'integer', 48, [O], 'Plazo por defecto de resolución.', None),
 ('mesa_ayuda.cierre_sin_respuesta_dias', 'helpdesk', 'Cierre por falta de respuesta (días hábiles)', 'integer', 5, [O], 'HSD-2 · RN-HSD-03: días hábiles en «esperando información» sin respuesta del solicitante tras los cuales la solicitud se cierra sola con aviso. Valor de la organización, por validar.', None),
 ('mesa_ayuda.cierre_resuelto_dias', 'helpdesk', 'Cierre de resueltas (días hábiles)', 'integer', 3, [O], 'HSD-2 · RN-HSD-06: días hábiles en «resuelto» sin reapertura tras los cuales la solicitud pasa a «cerrado» y ya no admite reapertura. Valor de la organización, por validar.', None),
 ('mesa_ayuda.horario_inicio', 'helpdesk', 'Inicio del horario de atención', 'time', '09:00', [O, E], 'HSD-3 · RN-HSD-01: hora de inicio del horario hábil (zona horaria de la empresa) sobre el que corre el reloj del SLA; los días de descanso y feriados salen del calendario de la empresa (CFG-8).', None),
 ('mesa_ayuda.horario_fin', 'helpdesk', 'Fin del horario de atención', 'time', '18:00', [O, E], 'HSD-3 · RN-HSD-01: hora de fin del horario hábil sobre el que corre el reloj del SLA.', None),
 ('mesa_ayuda.aviso_sla_pct', 'helpdesk', 'Aviso de SLA por vencer (% consumido)', 'integer', 80, [O], 'HSD-3 · RN-HSD-04: porcentaje del plazo consumido desde el cual se avisa al responsable y al supervisor de la cola, si la política de SLA no define otro.', None),
 ('sst.aviso_examen_dias', 'sst', 'Aviso de examen médico', 'integer', 30, [O, E], 'Días de anticipación del aviso de examen ocupacional por vencer.', None),
 ('sst.aviso_epp_dias', 'sst', 'Aviso de equipo por vencer', 'integer', 15, [O, E], 'Días de anticipación del aviso de vencimiento de equipo de protección.', None),
 ('sst.iperc_niveles', 'sst', 'IPERC: nivel de riesgo por índice', 'list', ['4:trivial', '8:tolerable', '16:moderate', '24:important', '36:intolerable'], [O, E], 'SST-2 · Metodología de la matriz IPERC: el índice es probabilidad × severidad y cada elemento «tope:nivel» asigna el nivel hasta ese tope. Valores de la tabla referencial de la RM 050-2013-TR (por validar con el especialista).', None),
 ('sst.iperc_probabilidad_max', 'sst', 'IPERC: índice de probabilidad máximo', 'integer', 12, [O], 'SST-2 · Valor máximo del índice de probabilidad (suma de personas expuestas, procedimientos, capacitación y exposición en la tabla referencial). Por validar.', {'min': 1, 'max': 100}),
 ('sst.iperc_severidad_max', 'sst', 'IPERC: índice de severidad máximo', 'integer', 3, [O], 'SST-2 · Valor máximo del índice de severidad. Por validar.', {'min': 1, 'max': 100}),
 ('sst.examen_periodicidad_meses', 'sst', 'Periodicidad del examen ocupacional (meses)', 'integer', 24, [O, E], 'SST-5 · RN-SST-05: meses hasta el siguiente examen periódico cuando el examen no fija otra fecha. Por validar según el protocolo de cada puesto.', {'min': 1, 'max': 120}),
 ('sst.guardar_detalle_clinico', 'sst', 'Guardar detalle clínico del examen', 'boolean', False, [O], 'SST-5: con falso (recomendado) solo se guardan la aptitud y las restricciones; el detalle clínico lo custodia el servicio médico. Con verdadero se admite una nota clínica cifrada, visible solo con sst.medical_exams.view.', None),
 ('sst.medida_escalar_dias', 'sst', 'Escalamiento de medidas vencidas (días)', 'integer', 3, [O, E], 'SST-4 · RN-SST-06: días después del vencimiento de una medida correctiva en que, si sigue pendiente, se avisa al jefe del responsable y a SST.', {'min': 0, 'max': 60}),
 ('sst.indice_horas_base', 'sst', 'Base de horas de los índices de SST', 'integer', 1000000, [O], 'SST-9: horas-hombre de referencia de los índices de frecuencia y gravedad (registro de estadísticas de la RM 050-2013-TR). Por validar.', {'min': 1}),
 ('sst.indice_accidentabilidad_divisor', 'sst', 'Divisor del índice de accidentabilidad', 'integer', 1000, [O], 'SST-9: el índice de accidentabilidad es el índice de frecuencia por el de gravedad entre este divisor (registro de estadísticas de la RM 050-2013-TR). Por validar.', {'min': 1}),
 ('denuncias.permitir_anonimas', 'grievances', 'Permitir denuncias anónimas', 'boolean', True, [O, E], 'Acepta denuncias sin identificar al denunciante.', None),
 ('denuncias.alerta_dias_antes', 'grievances', 'Alerta de plazo por vencer en denuncias (días)', 'integer', 1, [O], 'DEN-6 · RN-DEN-07: días antes del vencimiento de cada plazo del procedimiento en que se alerta a los asignados al caso. Política de la organización.', {'min': 0, 'max': 10}),
 ('denuncias.estadistica_minimo_casos', 'grievances', 'Mínimo de casos para mostrar una categoría en las estadísticas', 'integer', 3, [O], 'DEN · RN-DEN-11: las categorías con menos casos se agrupan en «otras» para no identificar a nadie.', {'min': 2, 'max': 20}),
 ('hostigamiento.capacitacion_vigencia_meses', 'grievances', 'Vigencia de la capacitación de prevención (meses)', 'integer', 12, [O], 'DEN-7 · RN-DEN-17: meses durante los que una capacitación de prevención completada se considera al día (capacitación anual). Por validar con el especialista.', {'min': 1, 'max': 36}),
 ('hostigamiento.capacitacion_ingreso_dias', 'grievances', 'Plazo para la capacitación de prevención al ingreso (días)', 'integer', 30, [O], 'DEN-7 · RN-DEN-17: días desde el ingreso en que el colaborador nuevo debe completar la capacitación de prevención. Política de la organización, por validar.', {'min': 1, 'max': 180}),
 ('disciplina.aviso_descargos_dias_antes', 'grievances', 'Aviso de plazo de descargos por vencer (días)', 'integer', 1, [O], 'DIS-2: días antes del vencimiento del plazo de descargos en que se avisa al trabajador y a quien conduce el caso.', {'min': 0, 'max': 10}),
 ('disciplina.vigencia_amonestacion_verbal_meses', 'grievances', 'Vigencia como antecedente de la amonestación verbal (meses)', 'integer', 6, [O], 'DIS-4 · RN-DIS-07: meses en que la medida cuenta para reincidencia; luego queda histórica. Política de la organización, por validar.', {'min': 1, 'max': 120}),
 ('disciplina.vigencia_amonestacion_escrita_meses', 'grievances', 'Vigencia como antecedente de la amonestación escrita (meses)', 'integer', 12, [O], 'DIS-4 · RN-DIS-07: meses en que la medida cuenta para reincidencia; luego queda histórica. Política de la organización, por validar.', {'min': 1, 'max': 120}),
 ('disciplina.vigencia_suspension_meses', 'grievances', 'Vigencia como antecedente de la suspensión (meses)', 'integer', 24, [O], 'DIS-4 · RN-DIS-07: meses en que la medida cuenta para reincidencia; luego queda histórica. Política de la organización, por validar.', {'min': 1, 'max': 120}),
 ('disciplina.vigencia_otra_medida_meses', 'grievances', 'Vigencia como antecedente de otras medidas (meses)', 'integer', 12, [O], 'DIS-4 · RN-DIS-07: meses en que una medida de otro tipo cuenta para reincidencia. Política de la organización, por validar.', {'min': 1, 'max': 120}),
 ('gastos.dias_para_rendir', 'expenses', 'Días para rendir', 'integer', 10, [O, E], 'Días para rendir un anticipo tras el viaje.', None),
 ('gastos.descontar_no_rendido', 'expenses', 'Descontar lo no rendido', 'boolean', False, [O, E], 'El saldo no rendido se descuenta por planilla, con autorización del trabajador.', None),
 ('gastos.bloquear_anticipos_vencidos', 'expenses', 'Bloquear anticipos con rendiciones vencidas', 'boolean', True, [O, E], 'GAS-4 · RN-GAS-05: con «sí», quien tiene un anticipo vencido sin rendir no puede pedir otro hasta rendirlo. Política de la organización.', None),
 ('gastos.cuenta_por_pagar_personal', 'expenses', 'Cuenta contable por pagar al personal (gastos)', 'text', None, [O, E], 'GAS-6: código de la cuenta del haber en el asiento de reembolsos de gastos (el debe es la cuenta de cada categoría). Sin valor, el asiento queda con regla faltante. Plan contable de la organización.', None),
 ('gastos.tope_viatico_diario_referencial', 'expenses', 'Tope diario referencial de viáticos (tributario)', 'decimal', None, [O, E], 'GAS-4 · Por validar: monto diario que la norma tributaria admite como gasto de viaje sustentado (se compara la sugerencia de la política y se avisa si la supera). Sin valor no se compara. No es un tope de la política interna.', {'min': 0}),
 ('activos.aviso_reposicion_epp_dias', 'assets', 'Aviso de reposición de EPP (días antes)', 'integer', 15, [O, E], 'ACT-5 · RN-ACT-06: días antes del fin de la vida útil en que se crea la tarea de reposición del EPP entregado. Política de la organización.', {'min': 0, 'max': 180}),
 ('estudio.max_clientes', 'partner', 'Clientes que puede vincular el estudio', 'integer', 25, [O], 'RN-EST-07 · Organizaciones cliente que el estudio puede tener vinculadas a la vez según su plan. Superado, no puede vincular otra.', {'min': 1, 'max': 2000}),
 ('estudio.ingreso_minutos', 'partner', 'Duración del enlace de ingreso del estudio (minutos)', 'integer', 10, [O], 'EST-1 · Minutos que vale el enlace de un solo uso con el que una persona del estudio entra a una organización cliente.', {'min': 1, 'max': 60}),
 ('estudio.sesion_horas', 'partner', 'Duración de la sesión del estudio en el cliente (horas)', 'integer', 8, [O], 'EST-1 · Horas que dura la sesión de una persona del estudio dentro de una organización cliente; vence sola y termina al revocar la delegación.', {'min': 1, 'max': 24}),
 ('estudio.aprobacion_cliente_obligatoria', 'partner', 'Aprobación de la empresa cliente antes del cierre', 'boolean', True, [O], 'EST-5 · Con un estudio vinculado, el periodo de planilla no se cierra sin la aprobación registrada de la empresa cliente.', None),
 ('cumplimiento.aviso_vencimiento_dias', 'compliance', 'Aviso de obligación por vencer', 'integer', 15, [O, E], 'Días de anticipación del semáforo en ámbar.', None),
 ('cumplimiento.casilla_aviso_dias_habiles', 'compliance', 'Aviso previo al vencimiento de un requerimiento (días hábiles)', 'integer', 2, [O, E], 'CUM-7 · RN-CUM-08 · Días hábiles antes del vencimiento de un requerimiento de la casilla en que se alerta al responsable. Política de la organización.', {'min': 0, 'max': 30}),
 ('cumplimiento.casilla_plazo_respuesta_dias_habiles', 'compliance', 'Plazo de respuesta por defecto de un requerimiento (días hábiles)', 'integer', 3, [O, E], 'CUM-7 · RN-CUM-15 · Plazo por defecto cuando el documento de la autoridad no fija otro; el que fija el documento prevalece. Por validar con el especialista.', {'min': 1, 'max': 60}),
 ('sindicatos.aviso_vencimiento_convenio_dias', 'compliance', 'Aviso de vencimiento de un convenio colectivo (días)', 'integer', 60, [O, E], 'SIN-4 · Días de anticipación con que se avisa a RRHH el vencimiento de un convenio colectivo.', {'min': 1, 'max': 365}),
 ('privacidad.retencion_actividad_dias', 'base', 'Conservación de la actividad de usuarios (días)', 'integer', 365, [O], 'Días que se conserva la actividad de los usuarios (ingresos, vistas, descargas, búsquedas). No afecta la auditoría ni los logs técnicos.', None),
 ('privacidad.retencion_auditoria_anios', 'compliance', 'Conservación de auditoría (años)', 'integer', 5, [O], 'Años de conservación de la auditoría de negocio.', None),
 ('analitica.tamano_minimo_segmento', 'analytics', 'Tamaño mínimo de segmento', 'integer', 5, [O], 'ANA-6 · RN-ANA-03 · Mínimo de confidencialidad: un segmento con menos personas no muestra indicadores sensibles (costo, distribución salarial, diversidad); se agrupa en «otros».', None),
 ('analitica.meses_historia', 'analytics', 'Meses de historia de la capa analítica', 'integer', 24, [O], 'ANA-1 · Meses hacia atrás que la carga completa reconstruye con la estructura vigente a cada cierre de mes (RN-ANA-05).', {'min': 3, 'max': 120}),
 ('reportes.limite_filas', 'analytics', 'Límite de filas de un reporte en línea', 'integer', 2000, [O], 'RPT-2 · RN-RPT-07 · Un reporte con más filas se ejecuta en segundo plano y avisa con un enlace cuando termina.', {'min': 100, 'max': 100000}),
 ('privacidad.plazo_interno_dias_habiles', 'compliance', 'Plazo interno de respuesta a solicitudes de derechos (días hábiles)', 'integer', 10, [O], 'PRI-2 · RN-PRI-03 · Plazo que se usa mientras el plazo legal del tipo de derecho no esté confirmado en el paquete de país. Por validar con el especialista en datos personales.', None),
 ('privacidad.aviso_vencimiento_dias', 'compliance', 'Aviso antes del vencimiento de una solicitud de derechos (días)', 'integer', 3, [O], 'PRI-2 · Días antes de la fecha límite en que se avisa al responsable de la solicitud.', None),
 ('privacidad.incidente_aviso_horas', 'compliance', 'Aviso antes del plazo de notificación de un incidente (horas)', 'integer', 12, [O], 'PRI-4 · Horas antes del vencimiento del plazo de notificación a la autoridad en que se alerta al responsable.', None),
 ('privacidad.retencion_excolaboradores_anios', 'compliance', 'Conservación de datos de contacto de ex colaboradores (años)', 'integer', 5, [O], 'PRI-6 · Años desde el cese tras los que se anonimizan los datos de contacto que no exige la ley (dirección, teléfono, correo personal). No toca planilla, asistencia ni SST, que se conservan por su plazo legal. Por validar con el especialista en datos personales.', None),
 ('marca.contraste_minimo', 'white_label', 'Contraste mínimo del color de marca', 'decimal', 4.5, [O], 'WLB-1 · RN-WLB-02 · Relación de contraste mínima (WCAG 2.1 AA) del color principal frente al texto blanco del armazón y al fondo oscuro. Valor de accesibilidad, no legal.', None),
 # API-1 · API-3 · API-4 · API-5 · API pública, webhooks y MCP: valores técnicos de la organización (no legales).
 ('api.limite_por_minuto', 'integrations', 'Llamadas por minuto de un token de API', 'integer', 120, [O], 'API-3 · RN-API-03: llamadas por minuto que admite cada token cuando el plan no fija su propio límite; al superarlo la API responde 429 con el tiempo de espera.', {'min': 10, 'max': 10000}),
 ('api.dias_sin_uso_revision', 'integrations', 'Días sin uso para revisar un token', 'integer', 90, [O], 'API-1 · RN-API-08: un token activo sin llamadas durante estos días se marca «para revisión» (no se revoca solo).', {'min': 7, 'max': 730}),
 ('webhooks.intentos_maximos', 'integrations', 'Intentos de entrega de un webhook', 'integer', 8, [O], 'API-4 · RN-API-05: intentos de cada entrega antes de darla por agotada; al agotarse, la suscripción queda con error y se avisa a los administradores.', {'min': 1, 'max': 20}),
 ('webhooks.espera_base_segundos', 'integrations', 'Espera base entre intentos de un webhook (segundos)', 'integer', 60, [O], 'API-4 · RN-API-05: espera antes del segundo intento; cada intento siguiente la duplica (hasta 6 horas).', {'min': 10, 'max': 3600}),
 ('webhooks.tiempo_espera_segundos', 'integrations', 'Tiempo máximo de respuesta del receptor (segundos)', 'integer', 10, [O], 'API-4 · Segundos que se espera la respuesta del receptor en cada intento antes de darlo por fallido.', {'min': 1, 'max': 30}),
 ('mcp.dias_vigencia_token', 'ai', 'Vigencia de la conexión de un asistente por MCP (días)', 'integer', 90, [O], 'API-5 · Días que dura la autorización de un asistente de IA externo; al vencer, el usuario la vuelve a autorizar.', {'min': 1, 'max': 365}),
 ('ia.habilitada', 'ai', 'Asistente de IA habilitado', 'boolean', False, [O], 'Activa la capa de IA; requiere evaluación de impacto aprobada.', None),
 ('ia.casos_de_uso', 'ai', 'Casos de uso de IA', 'list', [], [O], 'Casos de uso permitidos (redacción, resumen, consulta en lenguaje natural...).', None),
 # ALE-1 a ALE-4 · IAR-7 · Alertas explicadas: umbrales de las reglas del catálogo y pesos del riesgo de rotación (política de la organización, no valores legales).
 ('alertas.max_posposiciones', 'analytics', 'Máximo de posposiciones de una alerta', 'integer', 3, [O], 'ALE-3 · RN-ALE-04: cuántas veces se puede posponer una misma alerta; después solo se resuelve o se descarta con motivo.', {'min': 0, 'max': 20}),
 ('alertas.firma_pendiente_dias', 'analytics', 'Documentos por firmar: días de espera', 'integer', 5, [O, E], 'ALE-2 · Días desde el envío a firma a partir de los cuales un documento pendiente genera alerta.', {'min': 1, 'max': 90}),
 ('alertas.rotacion_aumento_pct', 'analytics', 'Aumento de rotación de un área (%)', 'decimal', 25, [O], 'ALE-2 · Aumento de las salidas de una unidad en los últimos 90 días frente a los 90 anteriores que genera alerta.', {'min': 1, 'max': 500}),
 ('alertas.ausentismo_aumento_pct', 'analytics', 'Anomalía de ausentismo (%)', 'decimal', 50, [O], 'IAR-7 · Aumento de los días de ausencia de una unidad en el último mes frente al promedio de los tres anteriores que se señala como anomalía a revisar.', {'min': 1, 'max': 1000}),
 ('alertas.gastos_aumento_pct', 'analytics', 'Anomalía de gastos (%)', 'decimal', 50, [O], 'IAR-7 · Aumento del gasto aprobado de una unidad en el último mes frente al promedio de los tres anteriores que se señala como anomalía a revisar.', {'min': 1, 'max': 1000}),
 ('alertas.rotacion_meses_sin_aumento', 'careers', 'Riesgo de rotación: meses sin aumento', 'integer', 18, [O], 'ALE-4 · Meses sin cambio de sueldo desde los que el factor «tiempo sin aumento» alcanza su peso completo.', {'min': 1, 'max': 120}),
 ('alertas.rotacion_peso_sin_aumento', 'careers', 'Riesgo de rotación: peso del tiempo sin aumento', 'integer', 30, [O], 'ALE-4 · Peso del factor (los pesos de los cinco factores se normalizan para sumar 100).', {'min': 0, 'max': 100}),
 ('alertas.rotacion_peso_banda', 'careers', 'Riesgo de rotación: peso de la posición en banda', 'integer', 20, [O], 'ALE-4 · Peso del factor «sueldo por debajo del punto medio de su banda».', {'min': 0, 'max': 100}),
 ('alertas.rotacion_peso_ausentismo', 'careers', 'Riesgo de rotación: peso del ausentismo', 'integer', 20, [O], 'ALE-4 · Peso del factor «días de ausencia en los últimos 90 días».', {'min': 0, 'max': 100}),
 ('alertas.rotacion_peso_clima', 'careers', 'Riesgo de rotación: peso del clima del área', 'integer', 15, [O], 'ALE-4 · Peso del factor «eNPS bajo en la última medición del área» (solo con respuestas sobre el umbral de anonimato).', {'min': 0, 'max': 100}),
 ('alertas.rotacion_peso_cambio_jefe', 'careers', 'Riesgo de rotación: peso de los cambios de jefe', 'integer', 15, [O], 'ALE-4 · Peso del factor «cambios de jefe en los últimos 12 meses».', {'min': 0, 'max': 100}),
 ('integraciones.fallos_para_pausar', 'integrations', 'Fallos seguidos antes de pausar una integración', 'integer', 5, [O], 'RN-INT-06 · Número de sincronizaciones fallidas seguidas tras el cual la integración se pausa y se avisa al administrador.', {'min': 1, 'max': 50}),
 ('whatsapp.acciones_permitidas', 'whatsapp', 'Acciones por WhatsApp', 'list', ['boleta', 'vacaciones', 'constancia'], [O], 'Trámites habilitados en el canal.', ['boleta', 'vacaciones', 'constancia', 'marcacion']),
 ('whatsapp.reverificacion_minutos', 'whatsapp', 'Reverificación por WhatsApp (minutos)', 'integer', 15, [O], 'WHA-1 · RN-WHA-02 · Minutos que vale la última verificación con código: pasado ese tiempo se pide un código nuevo antes de entregar una boleta o constancia, crear una solicitud o aprobar.', {'min': 1, 'max': 1440}),
 ('whatsapp.sesion_minutos', 'whatsapp', 'Sesión de conversación por WhatsApp (minutos)', 'integer', 30, [O], 'WHA-1 · Minutos sin mensajes tras los que se olvida el paso en curso del menú (fechas por confirmar, tipo de marca) y se vuelve al menú.', {'min': 5, 'max': 1440}),
 ('whatsapp.entrega_documentos', 'whatsapp', 'Entrega de boletas y constancias por WhatsApp', 'select', 'link', [O], 'WHA-3 · RN-WHA-03 · link: enlace de un solo uso que caduca; portal: solo se indica que el documento está en el portal, sin enlace. Nunca se envían montos ni el archivo en el chat.', ['link', 'portal']),
 ('whatsapp.enlace_minutos', 'whatsapp', 'Caducidad del enlace de documentos (minutos)', 'integer', 30, [O], 'WHA-3 · Minutos que dura el enlace de un solo uso a una boleta o constancia.', {'min': 5, 'max': 1440}),
]

PE = 'docs/00-analisis-de-competencia.md §5.4'
# Parámetros que no cambiaron entre 2025 y 2026: su vigencia se extiende al 1-1-2025 para poder recalcular,
# liquidar y calcular CTS y quinta con periodos de 2025. La fecha real de inicio es anterior y no se fija aquí.
DESDE_2025 = {
    'asignacion_familiar_pct_rmv', 'onp_aporte_pct', 'afp_aporte_obligatorio_pct', 'essalud_aporte_pct',
    'gratificacion_bonificacion_extraordinaria_pct', 'gratificacion_meses', 'cts_meses_deposito', 'cts_fraccion_gratificacion',
    'quinta_deduccion_uit', 'quinta_tasa_minima_pct', 'quinta_tasa_maxima_pct', 'quinta_escala', 'quinta_divisores',
    'quinta_cortes_retenciones', 'quinta_no_domiciliado_tasa_pct', 'utilidades_minimo_trabajadores', 'utilidades_pct_por_dias', 'utilidades_pct_industria',
    'utilidades_pct_comercio_restaurantes', 'utilidades_pct_otras_actividades', 'vacaciones_dias', 'cts_dias_por_anio',
    'cts_aplica', 'gratificacion_aplica', 'gratificacion_factor', 'cts_tope_dias', 'indemnizacion_dias_por_anio',
    'indemnizacion_tope_dias', 'asignacion_familiar_aplica', 'dias_base_mes', 'indemnizacion_plazo_fijo_dias_por_mes', 'indemnizacion_vacacional_aplica',
    'vacaciones_plazo_goce_meses',
}
NOTA_2025 = 'Vigencia extendida al 1-1-2025 para periodos de 2025: el valor no cambió entre 2025 y 2026; su fecha real de inicio es anterior.'
def lp(code, name, unit, value, verified, source, note='', regime=None, vfrom='2026-01-01', vfrom_ok=False, json_value=None, vto=None):
    if code in DESDE_2025 and verified and vfrom == '2026-01-01':
        vfrom = '2025-01-01'
        note = (note + ' ' if note else '') + NOTA_2025
    return dict(codigo=code, nombre=name, pais='PE', regimen=regime, unidad=unit,
                valor=value if verified else None, valor_json=json_value if verified else None,
                vigente_desde=vfrom, vigente_hasta=vto, inicio_vigencia_verificado=vfrom_ok,
                verificado=verified, base_legal=source, nota=note)

LEGAL_PE = [
 lp('uit', 'Unidad Impositiva Tributaria', 'amount', 5350, True, 'DS 260-2024-EF', 'Moneda PEN. Ejercicio 2025 (historial para recálculos, liquidaciones y CTS).', vfrom='2025-01-01', vto='2025-12-31', vfrom_ok=True),
 lp('uit', 'Unidad Impositiva Tributaria', 'amount', 5500, True, 'DS 301-2025-EF', 'Moneda PEN. Ejercicio 2026 (historial para recálculos, liquidaciones y CTS).', vto='2026-12-31', vfrom_ok=True),
 lp('uit', 'Unidad Impositiva Tributaria', 'amount', 5700, True, 'DS 325-2026-EF', 'Moneda PEN. Ejercicio 2027.', vfrom='2027-01-01', vfrom_ok=True),
 lp('rmv', 'Remuneración mínima vital', 'amount', 1130, True, 'DS 006-2024-TR', 'Moneda PEN. Vigente del 1 de enero de 2025 al 30 de setiembre de 2026 (historial para recálculos).', vfrom='2025-01-01', vto='2026-09-30', vfrom_ok=True),
 lp('rmv', 'Remuneración mínima vital', 'amount', 1230, True, 'DS 015-2026-TR', 'Moneda PEN. Primer tramo del aumento. El segundo tramo, a 1300, lo fija otro decreto supremo durante el primer semestre de 2027: cargarlo cuando se publique.', vfrom='2026-10-01', vfrom_ok=True),
 lp('asignacion_familiar_pct_rmv', 'Asignación familiar (% de la RMV)', 'percent', 10, True, 'Ley 25129', 'Tomar el 10 % de la RMV vigente; una fuente citaba un monto que no cuadra.'),
 lp('asignacion_familiar_aplica', 'Corresponde asignación familiar', 'count', 1, True, 'Ley 25129', 'Valor general; el régimen lo reemplaza con 0 si no corresponde.'),
 lp('asignacion_familiar_aplica', 'Corresponde asignación familiar', 'count', 0, True, 'DS 013-2013-PRODUCE', 'Fuente secundaria; confirmar con el especialista.', regime='pe_micro'),
 lp('asignacion_familiar_aplica', 'Corresponde asignación familiar', 'count', 0, True, 'DS 013-2013-PRODUCE', 'Fuente secundaria; confirmar con el especialista.', regime='pe_pequena'),
 lp('dias_base_mes', 'Días de la base mensual para prorratear y calcular truncos', 'days', 30, True, 'DS 001-97-TR', 'Remuneración diaria = mensual ÷ 30; el mes completo cuenta 30 días. Confirmar con el especialista.'),
 lp('libro_reclamaciones_plazo_respuesta_dias', 'Libro de reclamaciones: plazo para responder un reclamo o queja', 'business_days', 15, True, 'DS 011-2011-PCM, modificado por DS 101-2022-PCM', 'WEB-12: días hábiles desde el registro de la hoja (se descuentan sábados, domingos y los feriados nacionales del catálogo). Valor aprobado el 2026-12-04 (ADR 0021): por validar con el asesor legal antes de producción.'),
 lp('onp_aporte_pct', 'Aporte al sistema nacional de pensiones', 'percent', 13, True, 'Fuentes secundarias 2026'),
 lp('asignacion_familiar_edad_max_estudios', 'Asignación familiar: edad máxima del hijo que cursa estudios superiores', 'years', None, False, 'Ley 25129 art. 2', 'Hijos mayores de edad que cursan estudios superiores hasta los 24 años; por confirmar. Sin valor, los hijos mayores que estudian no dan asignación familiar.'),
lp('mayoria_edad_anios', 'Edad en que un hijo derechohabiente pasa a revisión', 'count', 18, True, 'Código Civil, art. 42', 'COL-6: al cumplirla, RRHH revisa si el hijo sigue como derechohabiente (estudios o incapacidad) y su efecto en la asignación familiar.'),
 lp('afp_aporte_obligatorio_pct', 'Aporte obligatorio al fondo (AFP)', 'percent', 10, True, 'Fuentes secundarias 2026'),
 lp('afp_comision_flujo_pct', 'Comisión sobre flujo por AFP', 'percent', None, False, 'SBS', 'Varía por AFP; cargar en pension_fund_rates cada periodo.'),
 lp('afp_comision_mixta_pct', 'Comisión mixta por AFP', 'percent', None, False, 'SBS', 'Varía por AFP; cargar en pension_fund_rates cada periodo.'),
 lp('afp_prima_seguro_pct', 'Prima de seguro previsional', 'percent', None, False, 'SBS', 'Cargar desde la fuente oficial cada periodo.'),
 lp('afp_remuneracion_maxima_asegurable', 'Remuneración máxima asegurable', 'amount', None, False, 'SBS', 'Cargar desde la fuente oficial cada periodo.'),
 lp('essalud_aporte_pct', 'Aporte del empleador a EsSalud', 'percent', 9, True, 'Ley 26790'),
 lp('eps_credito_pct', 'Crédito por EPS contra el aporte de salud', 'percent', None, False, 'Ley 26790', 'Porcentaje no verificado.'),
 lp('gratificacion_bonificacion_extraordinaria_pct', 'Bonificación extraordinaria sobre la gratificación', 'percent', 9, True, 'Ley 30334'),
 lp('gratificacion_bonificacion_extraordinaria_eps_pct', 'Bonificación extraordinaria para afiliados a EPS', 'percent', None, False, 'Ley 30334', 'Porcentaje no verificado.'),
 lp('gratificacion_meses', 'Meses de pago de gratificaciones', 'text', None, True, 'Ley 27735', 'Julio y diciembre; proporcional por meses completos.', json_value=[7, 12]),
 lp('cts_meses_deposito', 'Meses de depósito de CTS', 'text', None, True, 'DS 001-97-TR', 'Primera quincena de mayo y de noviembre.', json_value=[5, 11]),
 lp('cts_fraccion_gratificacion', 'Fracción de la gratificación en la remuneración computable de CTS', 'multiple', 0.166667, True, 'DS 001-97-TR', 'Un sexto de la última gratificación.'),
 lp('quinta_deduccion_uit', 'Deducción para renta de quinta categoría (en UIT)', 'multiple', 7, True, 'Ley del Impuesto a la Renta'),
 lp('quinta_tasa_minima_pct', 'Tasa mínima de la escala de quinta categoría', 'percent', 8, True, 'Ley del Impuesto a la Renta'),
 lp('quinta_tasa_maxima_pct', 'Tasa máxima de la escala de quinta categoría', 'percent', 30, True, 'Ley del Impuesto a la Renta'),
 lp('quinta_escala', 'Escala progresiva acumulativa de quinta categoría (tramos en UIT)', 'scale', None, True, 'LIR art. 53; SUNAT, Tasas del impuesto', 'hasta_uit null = sin tope.', json_value=[{'hasta_uit': 5, 'tasa': 8}, {'hasta_uit': 20, 'tasa': 14}, {'hasta_uit': 35, 'tasa': 17}, {'hasta_uit': 45, 'tasa': 20}, {'hasta_uit': None, 'tasa': 30}]),
 lp('quinta_divisores', 'Divisor de la retención de quinta por mes', 'scale', None, True, 'Reglamento LIR art. 40; SUNAT, Cálculo del impuesto', 'Diciembre regulariza (divisor 1).', json_value={'1': 12, '2': 12, '3': 12, '4': 9, '5': 8, '6': 8, '7': 8, '8': 5, '9': 4, '10': 4, '11': 4, '12': 1}),
 lp('quinta_cortes_retenciones', 'Último mes cuyas retenciones se deducen, por mes de cálculo', 'scale', None, True, 'Reglamento LIR art. 40; SUNAT, Cálculo del impuesto', json_value={'1': 0, '2': 0, '3': 0, '4': 3, '5': 4, '6': 4, '7': 4, '8': 7, '9': 8, '10': 8, '11': 8, '12': 11}),
 lp('quinta_no_domiciliado_tasa_pct', 'Retención de quinta a no domiciliados (sobre el total, sin deducción)', 'percent', 30, True, 'SUNAT, Obligaciones por las rentas de quinta categoría'),
 lp('quinta_previas_sin_detalle', 'Tratamiento de retenciones de empleadores anteriores declaradas sin detalle mensual', 'text', None, False, 'Reglamento LIR art. 40 y 41', 'total o prorrateo; criterio por confirmar.'),
 lp('quinta_fraccionamiento_semanal', 'Fraccionamiento de la retención en pagos semanales o quincenales', 'text', None, False, 'Reglamento LIR art. 40', 'proporcional o ultimo_pago; por confirmar.'),
 lp('cuarta_retencion_tasa_pct', 'Retención de renta de cuarta categoría sobre el recibo por honorarios (%)', 'percent', None, False, 'LIR art. 71 y 74; SUNAT, Rentas de cuarta categoría', 'LOC-3 · RN-LOC-02 · Por cargar y validar con el especialista tributario antes del primer pago (referencia publicada: 8 %). Sin valor, el pago de recibos responde 422.'),
 lp('cuarta_monto_minimo_retencion', 'Monto del recibo por honorarios hasta el que no se retiene cuarta categoría', 'amount', None, False, 'LIR art. 74; SUNAT, Rentas de cuarta categoría', 'LOC-3 · RN-LOC-02 · Moneda PEN; se retiene solo si el recibo lo supera. Por cargar y validar (referencia publicada: 1 500).'),
 lp('cuarta_no_domiciliado_tasa_pct', 'Retención a prestadores no domiciliados por servicios en el país (%)', 'percent', None, False, 'LIR art. 54 y 76', 'LOC-3 · Sin monto mínimo ni suspensión. Por cargar y validar (referencia publicada: 30 %; convenios para evitar la doble imposición).'),
 lp('cuarta_suspension_ingreso_anual_max', 'Ingreso anual proyectado hasta el que el prestador puede pedir la suspensión de retenciones', 'amount', None, False, 'Resolución de Superintendencia anual de SUNAT', 'LOC-3 · Referencial: la suspensión la concede SUNAT y aquí solo se registra la constancia. Por cargar cada ejercicio.'),
 lp('utilidades_minimo_trabajadores', 'Trabajadores a partir de los cuales hay participación en utilidades (más de)', 'count', 20, True, 'DL 892'),
 lp('utilidades_pct_industria', 'Participación en utilidades: industria', 'percent', 10, True, 'DL 892', 'Fuente secundaria.'),
 lp('utilidades_pct_comercio_restaurantes', 'Participación en utilidades: comercio y restaurantes', 'percent', 8, True, 'DL 892', 'Fuente secundaria.'),
 lp('utilidades_pct_otras_actividades', 'Participación en utilidades: otras actividades', 'percent', 5, True, 'DL 892', 'Fuente secundaria.'),
 lp('utilidades_pct_otros_sectores', 'Participación en utilidades: demás sectores de la norma', 'scale', None, False, 'DL 892', 'La norma tiene más sectores que los citados; verificar.'),
 lp('utilidades_pct_por_dias', 'Parte de la participación en utilidades que se reparte por días laborados', 'percent', 50, True, 'DL 892 art. 2', 'La otra parte se reparte en proporción a las remuneraciones.'),
 lp('utilidades_tope_remuneraciones', 'Tope individual de la participación en utilidades (remuneraciones mensuales)', 'count', None, False, 'DL 892 art. 5', 'Sin valor validado no se aplica tope y el cálculo lo advierte.'),
 lp('vacaciones_dias', 'Días de vacaciones por año', 'days', 30, True, 'DL 713 art. 10', 'Régimen general: 30 días calendario por año completo de servicios.'+' Valor aprobado el 2026-11-20 (ADR 0021): por validar con el asesor legal antes de producción.', regime='pe_general'),
 lp('vacaciones_dias', 'Días de vacaciones por año', 'days', 15, True, 'DS 013-2013-PRODUCE', regime='pe_micro'),
 lp('vacaciones_dias', 'Días de vacaciones por año', 'days', 15, True, 'DS 013-2013-PRODUCE', regime='pe_pequena'),
 lp('vacaciones_dias', 'Días de vacaciones por año', 'days', 30, True, 'Ley 31110 art. 3', 'NOM-12 · Mismo valor que agr_vacaciones_dias, para el libro de vacaciones y los conceptos generales.', regime='pe_agrario', vfrom='2021-01-01'),
 # VAC-1 · VAC-2: plazo de goce, récord y límites de venta, fraccionamiento y adelanto (RN-VAC-04, 05, 09).
 lp('vacaciones_plazo_goce_meses', 'Plazo para gozar un periodo vacacional ganado', 'months', 12, True, 'DL 713 art. 23', 'Las vacaciones se gozan dentro del año siguiente a aquel en que se generó el derecho; vencido ese plazo, el periodo queda «vencido».'),
 lp('vacaciones_record_dias_jornada_6', 'Récord vacacional: días efectivos con jornada de 6 días a la semana', 'days', None, False, 'DL 713 art. 10', 'Se espera 260 días de labor efectiva; por confirmar.'),
 lp('vacaciones_record_dias_jornada_5', 'Récord vacacional: días efectivos con jornada de 5 días a la semana', 'days', None, False, 'DL 713 art. 10', 'Se espera 210 días de labor efectiva; por confirmar.'),
 lp('vacaciones_venta_max_dias', 'Días de vacaciones que se pueden vender (reducción del descanso)', 'days', None, False, 'DL 713 art. 19 · DL 1405', 'Tope de la reducción por acuerdo escrito; por confirmar por régimen.'),
 lp('vacaciones_fraccion_minima_dias', 'Bloque mínimo al fraccionar las vacaciones', 'days', None, False, 'DL 1405 art. 2 · DS 013-2019-TR', 'Fraccionamiento del descanso en bloques; por confirmar.'),
 lp('vacaciones_adelanto_max_dias', 'Días de vacaciones que se pueden adelantar antes de cumplir el récord', 'days', None, False, 'DL 1405 art. 3 · DS 013-2019-TR', 'Adelanto a cuenta de días generados en proporción al tiempo trabajado; por confirmar.'),
 lp('cts_dias_por_anio', 'Días de remuneración de CTS por año', 'days', 30, True, 'DS 001-97-TR', 'Valor general: una remuneración computable por año. La calculadora divide el valor del régimen entre este para obtener su proporción.'),
 lp('cts_aplica', 'Corresponde CTS', 'count', 1, True, 'DS 001-97-TR', 'Valor general; el régimen lo reemplaza con 0 si no corresponde.'),
 lp('gratificacion_aplica', 'Corresponde gratificación', 'count', 1, True, 'Ley 27735', 'Valor general; el régimen lo reemplaza con 0 si no corresponde.'),
 lp('gratificacion_factor', 'Factor de gratificación', 'multiple', 1, True, 'Ley 27735', 'Valor general: una remuneración por gratificación.'),
 lp('cts_dias_por_anio', 'Días de remuneración de CTS por año', 'days', 15, True, 'DS 013-2013-PRODUCE', regime='pe_pequena'),
 lp('cts_aplica', 'Corresponde CTS', 'count', 0, True, 'DS 013-2013-PRODUCE', '0 = no corresponde.', regime='pe_micro'),
 lp('gratificacion_aplica', 'Corresponde gratificación', 'count', 0, True, 'DS 013-2013-PRODUCE', '0 = no corresponde.', regime='pe_micro'),
 lp('gratificacion_factor', 'Factor de gratificación', 'multiple', 0.5, True, 'DS 013-2013-PRODUCE', 'Media gratificación.', regime='pe_pequena'),
 lp('mype_ventas_max_uit', 'Ventas anuales máximas (en UIT)', 'multiple', 150, True, 'DS 013-2013-PRODUCE', regime='pe_micro'),
 lp('mype_ventas_max_uit', 'Ventas anuales máximas (en UIT)', 'multiple', 1700, True, 'DS 013-2013-PRODUCE', regime='pe_pequena'),
 lp('sobretiempo_tasa_tramo1_pct', 'Sobretasa de las dos primeras horas extra', 'percent', None, False, 'DS 007-2002-TR', 'No consta en la investigación.'),
 lp('sobretiempo_tasa_tramo2_pct', 'Sobretasa de las horas extra siguientes', 'percent', None, False, 'DS 007-2002-TR', 'No consta en la investigación.'),
 lp('sobretiempo_tramo1_horas', 'Horas extra del día que llevan la sobretasa del primer tramo', 'hours', None, False, 'DS 007-2002-TR art. 10', 'BHO-2 · RN-BHO-02 · Se esperan las dos primeras horas; por validar. Sin valor, todo el sobretiempo del día se califica en el primer tramo y el cálculo lo advierte.'),
 lp('jornada_nocturna_franja', 'Franja horaria del trabajo nocturno (inicio y fin, hora local)', 'text', None, False, 'DS 007-2002-TR art. 8', 'ASI-8 · RN-ASI-12 · Se espera de 22:00 a 06:00; por validar. La política de tiempo puede fijar su propia franja; sin ninguna, no se cuentan horas nocturnas y el cálculo lo advierte.'),
 lp('nocturnidad_sobretasa_pct', 'Sobretasa por trabajo nocturno', 'percent', None, False, 'DS 007-2002-TR', 'No consta en la investigación.'),
 lp('jornada_maxima_semanal_horas', 'Jornada máxima semanal', 'hours', None, False, 'DS 007-2002-TR', 'No consta en la investigación.'),
 lp('jornada_maxima_diaria_horas', 'Jornada máxima diaria', 'hours', None, False, 'DS 007-2002-TR', 'TUR-1 · RN-TUR-01 · No consta en la investigación; por validar.'),
 lp('descanso_minimo_entre_jornadas_horas', 'Descanso mínimo entre el fin de una jornada y el inicio de la siguiente', 'hours', None, False, 'DS 007-2002-TR', 'TUR-4 · RN-TUR-02 · No consta en la investigación; por validar.'),
 lp('periodo_prueba_meses', 'Periodo de prueba por tipo de puesto', 'scale', None, False, 'DS 003-97-TR', 'No verificado.'),
 lp('contrato_inicio_actividad_max_anios', 'Plazo máximo: contrato por inicio de actividad', 'years', 3, True, 'DS 003-97-TR'),
 lp('contrato_necesidad_mercado_max_anios', 'Plazo máximo: contrato por necesidad de mercado', 'years', 5, True, 'DS 003-97-TR'),
 lp('contrato_reconversion_max_anios', 'Plazo máximo: contrato por reconversión empresarial', 'years', 2, True, 'DS 003-97-TR'),
 lp('contrato_ocasional_max_meses_por_anio', 'Plazo máximo: contrato ocasional (meses por año)', 'months', 6, True, 'DS 003-97-TR'),
 lp('contrato_modalidad_tope_acumulado_anios', 'Tope acumulado de contratos a modalidad', 'years', None, False, 'DS 003-97-TR', 'El tope general no consta en la investigación.'),
 lp('renuncia_preaviso_dias', 'Preaviso de renuncia (días naturales)', 'days', None, False, 'DS 003-97-TR art. 18', 'Se cita un preaviso de 30 días naturales que el empleador puede exonerar; no verificado. El cese solo advierte si el preaviso registrado es menor (COL-11).'),
 lp('liquidacion_plazo_pago_horas', 'Plazo de pago de la liquidación', 'hours', None, False, 'DS 001-97-TR', 'Las 48 horas no fueron verificadas. LIQ-3 · Mientras no tenga valor (o la organización no fije el suyo) la liquidación no muestra plazo y lo advierte.'),
 lp('liquidacion_descuento_tope_pct', 'Tope de descuentos de préstamos y adelantos en la liquidación', 'percent', None, False, 'DS 001-97-TR · DL 650', 'LIQ-1 · RN-LIQ-05 · Porcentaje del neto de la liquidación que pueden absorber los saldos de préstamos y adelantos (el remanente se documenta); por confirmar. Sin valor, el descuento llega como máximo al neto y se advierte.'),
 lp('planilla_descuento_tope_pct', 'Tope de descuentos de préstamos y adelantos sobre el neto del periodo', 'percent', None, False, 'DS 001-97-TR · Ley 9463 (descuentos autorizados)', 'PRE-3 · RN-PRE-03 · RN-PRE-04 · Porcentaje máximo del neto del periodo que pueden absorber las cuotas de préstamos y los adelantos; lo que excede se reprograma. Por validar con el asesor legal. Sin valor, el descuento llega como máximo al neto y se advierte.'),
 lp('asistencia_conservacion_anios', 'Conservación del registro de asistencia', 'years', 5, True, 'DS 004-2006-TR'),
 lp('boletas_conservacion_anios', 'Conservación de documentos de pago', 'years', None, False, 'DL 1310', 'Citado de memoria en la investigación; validar con el texto vigente.'),
 lp('legajo_conservacion_anios', 'Conservación del legajo después del cese', 'years', 5, True, 'DS 001-98-TR art. 21 (conservación de planillas y boletas por 5 años)', 'DOC-1 · DOC-2: plazo durante el que un documento del legajo no se depura de la papelera.'+' Valor aprobado el 2026-11-20 (ADR 0021): por validar con el asesor legal antes de producción.'),
 lp('sst_conservacion_accidentes_anios', 'Conservación: accidentes e incidentes peligrosos', 'years', 10, True, 'DS 005-2012-TR'),
 lp('sst_conservacion_enfermedades_anios', 'Conservación: enfermedades ocupacionales', 'years', 20, True, 'DS 005-2012-TR'),
 lp('sst_conservacion_otros_anios', 'Conservación: demás registros de SST', 'years', 5, True, 'DS 005-2012-TR'),
 lp('sst_comite_minimo_trabajadores', 'Trabajadores desde los que se exige comité de SST (20 o más)', 'count', 20, True, 'Ley 29783 art. 29', 'Comparación mayor o igual; con menos, supervisor. Fuente secundaria.'),
 lp('disciplina_descargos_falta_grave_dias', 'Plazo mínimo de descargos ante una falta grave (días naturales)', 'days', 6, False, 'TUO DL 728 (DS 003-97-TR) art. 31', 'DIS-2 · RN-DIS-02: el empleador otorga un plazo razonable no menor de seis días naturales para los descargos antes del despido por falta grave. Por validar con el especialista.'),
 lp('disciplina_descargos_falta_leve_dias', 'Plazo de descargos ante una falta leve (días naturales)', 'days', None, False, 'Reglamento interno de trabajo', 'DIS-2 · RN-DIS-02: la norma no fija un plazo para faltas leves; lo define el reglamento interno o el tipo de falta. Por confirmar.'),
 lp('hostigamiento_comite_minimo_trabajadores', 'Trabajadores por centro de trabajo desde los que se exige comité de intervención (20 o más)', 'count', 20, True, 'DS 014-2019-MIMP art. 27.1', 'Con menos, delegado.'),
 lp('hostigamiento_comite_representantes_empleador', 'Comité de intervención: representantes del empleador (uno de ellos de Recursos Humanos)', 'count', 2, False, 'DS 014-2019-MIMP art. 27.1', 'DEN-7 · RN-DEN-08: con paridad de género entre todos los miembros. Por validar con el especialista.'),
 lp('hostigamiento_comite_representantes_trabajadores', 'Comité de intervención: representantes de los trabajadores', 'count', 2, False, 'DS 014-2019-MIMP art. 27.1', 'DEN-7 · RN-DEN-08: elegidos por los trabajadores. Por validar con el especialista.'),
 lp('host_atencion_dias_habiles', 'Hostigamiento: plazo para ofrecer atención médica y psicológica', 'business_days', 1, True, 'DS 014-2019-MIMP art. 17 y 29.1', 'Desde la recepción de la queja.', vfrom='2019-07-23'),
 lp('host_medidas_proteccion_dias_habiles', 'Hostigamiento: plazo para dictar y ejecutar medidas de protección', 'business_days', 3, True, 'DS 014-2019-MIMP art. 18 y 29.2', 'Desde la recepción de la queja.', vfrom='2019-07-23'),
 lp('host_traslado_comite_dias_habiles', 'Hostigamiento: plazo para trasladar la queja al comité', 'business_days', 1, True, 'DS 014-2019-MIMP art. 29.4', 'Desde la recepción de la queja.', vfrom='2019-07-23'),
 lp('host_comunicacion_mtpe_queja_dias_habiles', 'Hostigamiento: plazo para comunicar al MTPE la queja y las medidas', 'business_days', 6, True, 'DS 014-2019-MIMP art. 29.3', 'Desde la recepción de la queja.', vfrom='2019-07-23'),
 lp('host_informe_comite_dias_calendario', 'Hostigamiento: plazo del informe del comité', 'days', 15, True, 'DS 014-2019-MIMP art. 29.5', 'Días calendario desde la recepción de la queja.', vfrom='2019-07-23'),
 lp('host_decision_dias_calendario', 'Hostigamiento: plazo de la decisión de Recursos Humanos', 'days', 10, True, 'DS 014-2019-MIMP art. 29.6', 'Días calendario desde la recepción del informe.', vfrom='2019-07-23'),
 lp('host_comunicacion_mtpe_decision_dias_habiles', 'Hostigamiento: plazo para comunicar la decisión al MTPE', 'business_days', 6, True, 'DS 014-2019-MIMP art. 29.6', 'Desde la emisión de la decisión.', vfrom='2019-07-23'),
 lp('host_descargos_dias', 'Hostigamiento: plazo interno de descargos', 'days', None, False, 'DS 014-2019-MIMP art. 29.5', 'Lo fija el comité dentro de sus 15 días; por confirmar.'),
 lp('host_alegatos_dias', 'Hostigamiento: plazo interno de alegatos', 'days', None, False, 'DS 014-2019-MIMP art. 29.6', 'Dentro de los 10 días de la decisión; por confirmar.'),
 lp('vida_ley_registro_poliza_dias', 'Plazo para registrar la póliza de vida', 'days', 30, True, 'DS 009-2020-TR'),
 # AUS-1 · Duración de licencias de ley que proponen los tipos de ausencia (RN-AUS-04). Sin valor hasta validarlas.
 lp('licencia_maternidad_dias', 'Licencia por maternidad (días naturales, prenatal y postnatal)', 'days', None, False, 'Ley 26644', 'Por confirmar la duración vigente y las extensiones (parto múltiple, discapacidad).'),
 lp('licencia_paternidad_dias', 'Licencia por paternidad (días naturales consecutivos)', 'days', None, False, 'Ley 29409 y Ley 30807', 'Por confirmar la duración vigente y los supuestos con más días.'),
 lp('licencia_fallecimiento_familiar_dias', 'Licencia por fallecimiento de un familiar directo (días)', 'days', None, False, 'Por confirmar', 'Por confirmar si existe licencia general en el régimen privado o solo por convenio.'),
 # AUS-4 · Ampliaciones de las licencias de ley por causal (RN-AUS-04). Sin valor hasta validarlas.
 lp('licencia_maternidad_dias_adicionales_parto_multiple', 'Licencia por maternidad: días adicionales por parto múltiple', 'days', None, False, 'Ley 26644 modificada por Ley 27606', 'Por confirmar los días que se suman al descanso postnatal.'),
 lp('licencia_maternidad_dias_adicionales_discapacidad', 'Licencia por maternidad: días adicionales por nacimiento de un hijo con discapacidad', 'days', None, False, 'Ley 26644 modificada por Ley 30367', 'Por confirmar los días que se suman al descanso postnatal.'),
 lp('licencia_paternidad_dias_prematuro_multiple', 'Licencia por paternidad: duración por parto prematuro o múltiple', 'days', None, False, 'Ley 29409 modificada por Ley 30807', 'Duración total (no se suma a la general); por confirmar.'),
 lp('licencia_paternidad_dias_complicaciones', 'Licencia por paternidad: duración por enfermedad grave, discapacidad del hijo o complicaciones de la madre', 'days', None, False, 'Ley 29409 modificada por Ley 30807', 'Duración total (no se suma a la general); por confirmar.'),
 # AUS-3 · Descansos médicos: días del año a cargo del empleador antes del subsidio (RN-AUS-03) y plazo del reembolso.
 lp('descanso_medico_dias_cargo_empleador', 'Días de incapacidad temporal del año a cargo del empleador antes del subsidio', 'days', 20, True, 'Ley 26790 art. 12 · DS 009-97-SA', 'Primeros 20 días de incapacidad temporal del año calendario a cargo del empleador; desde el día 21 corre el subsidio de EsSalud.'+' Valor aprobado el 2026-11-20 (ADR 0021): por validar con el asesor legal antes de producción.'),
 lp('subsidio_reembolso_plazo_meses', 'Plazo para solicitar el reembolso de un subsidio a la seguridad social', 'months', None, False, 'Ley 26790 · Acuerdo de EsSalud', 'Por confirmar el plazo vigente y desde cuándo se cuenta (fin del descanso).'),
 # SAS-11 · ADR 0010 · Impuesto del comprobante del SaaS: tasa con vigencia, por validar con el contador (incluye o no el IPM).
 lp('igv_tasa_pct', 'Tasa del impuesto general a las ventas del comprobante del SaaS (%)', 'percent', None, False, 'TUO de la Ley del IGV (DS 055-99-EF) art. 17', 'SAS-11: tasa total que se aplica al emitir el comprobante del SaaS a una organización peruana. Por confirmar con el contador (IGV más IPM) antes del primer cobro real; sin valor validado no se emite ningún comprobante.'),
 lp('teletrabajo_respuesta_dias_habiles', 'Plazo de respuesta a solicitudes de teletrabajo (días hábiles)', 'business_days', 10, True, 'Ley 31572'),
 lp('teletrabajo_desconexion_horas', 'Desconexión digital mínima continua', 'hours', 12, True, 'Ley 31572'),
 lp('privacidad_notificacion_incidente_horas', 'Plazo para notificar un incidente de datos personales', 'hours', 48, True, 'DS 016-2024-JUS', vfrom='2025-03-30', vfrom_ok=True),
 # PRI-2 · RN-PRI-03 · Plazos legales de respuesta a solicitudes de derechos (Ley 29733 y DS 016-2024-JUS): sin confirmar.
 lp('arco_plazo_informacion_dias_habiles', 'Plazo de respuesta al derecho de información (días hábiles)', 'business_days', None, False, 'Ley 29733 · DS 016-2024-JUS', 'PRI-2 · Por confirmar con el texto vigente del reglamento.'),
 lp('arco_plazo_acceso_dias_habiles', 'Plazo de respuesta al derecho de acceso (días hábiles)', 'business_days', None, False, 'Ley 29733 · DS 016-2024-JUS', 'PRI-2 · Por confirmar con el texto vigente del reglamento.'),
 lp('arco_plazo_otros_dias_habiles', 'Plazo de respuesta a rectificación, cancelación, oposición y portabilidad (días hábiles)', 'business_days', None, False, 'Ley 29733 · DS 016-2024-JUS', 'PRI-2 · Por confirmar con el texto vigente del reglamento.'),
 lp('discapacidad_cuota_pct', 'Cuota de empleo de personas con discapacidad', 'percent', None, False, 'Ley 29973', 'No confirmado en el texto.'),
 lp('discapacidad_cuota_minimo_trabajadores', 'Trabajadores desde los que aplica la cuota', 'count', None, False, 'Ley 29973', 'No confirmado en el texto.'),
 lp('lactario_minimo_mujeres_edad_fertil', 'Mujeres en edad fértil por centro de trabajo que obligan a lactario', 'count', None, False, 'Ley 29896', 'Umbral no verificado.'),
 lp('lactario_edad_fertil_min_anios', 'Edad fértil: edad mínima para el indicador de lactario', 'years', None, False, 'DS 001-2016-MIMP', 'CUM-5 · Rango de edad fértil por confirmar con la norma vigente.'),
 lp('lactario_edad_fertil_max_anios', 'Edad fértil: edad máxima para el indicador de lactario', 'years', None, False, 'DS 001-2016-MIMP', 'CUM-5 · Rango de edad fértil por confirmar con la norma vigente.'),
 lp('rit_minimo_trabajadores', 'Trabajadores desde los que se exige reglamento interno de trabajo', 'count', None, False, 'DS 039-91-TR', 'CUM-1 · Umbral por confirmar con la norma vigente.'),
 lp('sindical_licencia_dias_anio', 'Licencia sindical: días al año por dirigente (salvo convenio más favorable)', 'days', None, False, 'TUO LRCT (DS 010-2003-TR) art. 32', 'SIN-3 · Tope por confirmar; el convenio puede mejorarlo.'),
 # ---- T-Registro y AFPnet (docs/18 §1.3 y §3.5)
 lp('treg_alta_trabajador_dias', 'T-Registro: alta del trabajador (0 = dentro del día del ingreso)', 'days', 0, True, 'DS 018-2007-TR art. 4-A; SUNAT, Obligaciones del empleador'),
 lp('treg_modificacion_dias_habiles', 'T-Registro: modificación o actualización de datos', 'business_days', 5, True, 'DS 018-2007-TR art. 4-A; SUNAT'),
 lp('treg_baja_dias', 'T-Registro: baja', 'days', None, False, 'DS 018-2007-TR art. 4-A', 'SUNAT: al día siguiente; otras fuentes: primer día hábil siguiente. Tipo de día por confirmar; alertar con día calendario.'),
 lp('treg_constancia_alta_dias_habiles', 'T-Registro: entrega de la constancia de alta', 'business_days', 1, True, 'SUNAT, Obligaciones del empleador'),
 lp('treg_constancia_modificacion_dias', 'T-Registro: entrega de la constancia de modificación', 'days', 15, True, 'SUNAT, Obligaciones del empleador'),
 lp('treg_constancia_baja_dias', 'T-Registro: entrega de la constancia de baja (a solicitud)', 'days', 2, True, 'SUNAT, Obligaciones del empleador'),
 lp('treg_alta_derechohabiente_dias_habiles', 'T-Registro: alta de derechohabiente desde la comunicación', 'business_days', 1, True, 'SUNAT, cartilla de derechohabientes (2012)', 'Confirmar vigencia.'),
 lp('treg_modificacion_derechohabiente_dias_habiles', 'T-Registro: modificación de derechohabiente', 'business_days', 5, True, 'SUNAT, cartilla de derechohabientes (2012)', 'Confirmar vigencia.'),
 lp('cts_deposito_dia_limite', 'CTS: último día del mes de depósito', 'days', 15, True, 'DS 001-97-TR art. 22', 'Depósito dentro de la primera quincena de mayo y de noviembre (cts_meses_deposito).'),
 lp('gratificacion_pago_dia_limite', 'Gratificación: último día del mes de pago', 'days', 15, True, 'Ley 27735 art. 5', 'Pago a más tardar el 15 de julio y el 15 de diciembre (gratificacion_meses).'),
 lp('plame_vencimiento_dia_habil', 'PLAME: día hábil de vencimiento del mes siguiente', 'business_days', None, False, 'Cronograma de obligaciones mensuales SUNAT', 'Depende del último dígito del RUC según el cronograma anual de SUNAT; por cargar.'),
 lp('afpnet_plazo_dias_habiles', 'AFPnet: declaración y pago, días hábiles del mes siguiente', 'business_days', 5, True, 'TUO del SPP; Profuturo AFP', 'Fuente secundaria.'),
 lp('planilla_semanal_criterio_mes', 'Criterio para asignar una semana de pago al mes tributario', 'text', None, False, 'R.S. 183-2011/SUNAT', 'fecha_pago, fin_periodo o dividir; por confirmar.'),
 # ---- MYPE (docs/18 §4.2)
 lp('mype_permanencia_anios', 'Permanencia en el régimen tras superar el tope de ventas', 'years', 1, True, 'DS 013-2013-PRODUCE art. 42; guía MTPE', regime='pe_micro'),
 lp('mype_permanencia_anios', 'Permanencia en el régimen tras superar el tope de ventas', 'years', 3, True, 'DS 013-2013-PRODUCE art. 42; guía MTPE', regime='pe_pequena'),
 lp('mype_anios_consecutivos_exceso', 'Años consecutivos de exceso de ventas que inician la permanencia', 'years', 2, True, 'DS 013-2013-PRODUCE art. 42; guía MTPE'),
 lp('mype_permite_retorno', 'Se permite volver a la categoría anterior (0 = no)', 'count', 0, True, 'Guía MTPE', 'La Ley 32353 lo permitiría cuando se reglamente.'),
 lp('mype_recontratacion_meses', 'Meses sin recontratación para aplicar el régimen especial a un extrabajador', 'months', None, False, 'Ley 32353', 'Por confirmar con el TUO vigente.'),
 lp('remype_acreditacion_dias_habiles', 'REMYPE: plazo de emisión de la acreditación', 'business_days', 7, True, 'Guía MTPE'),
 lp('mype_sis_aporte', 'Aporte al SIS de la microempresa', 'amount', None, False, 'DS 013-2013-PRODUCE', 'Lo fija el SIS; por confirmar.', regime='pe_micro'),
 lp('cts_tope_dias', 'Tope de CTS en remuneraciones diarias', 'days', 90, True, 'DS 013-2013-PRODUCE; guía MTPE', regime='pe_pequena'),
 lp('indemnizacion_dias_por_anio', 'Indemnización por despido: remuneraciones diarias por año', 'days', 10, True, 'DS 013-2013-PRODUCE; guía MTPE', regime='pe_micro'),
 lp('indemnizacion_tope_dias', 'Indemnización por despido: tope en remuneraciones diarias', 'days', 90, True, 'DS 013-2013-PRODUCE; guía MTPE', regime='pe_micro'),
 lp('indemnizacion_dias_por_anio', 'Indemnización por despido: remuneraciones diarias por año', 'days', 20, True, 'DS 013-2013-PRODUCE; guía MTPE', regime='pe_pequena'),
 lp('indemnizacion_tope_dias', 'Indemnización por despido: tope en remuneraciones diarias', 'days', 120, True, 'DS 013-2013-PRODUCE; guía MTPE', regime='pe_pequena'),
 # ---- Indemnizaciones y quinta del cese (v1.13, calculadora de referencia)
 lp('indemnizacion_dias_por_anio', 'Indemnización por despido: remuneraciones diarias por año', 'days', 45, True, 'DS 003-97-TR art. 38', 'Valor general: una remuneración y media por año completo; las fracciones se pagan por dozavos y treintavos. El régimen lo reemplaza.'),
 lp('indemnizacion_tope_dias', 'Indemnización por despido: tope en remuneraciones diarias', 'days', 360, True, 'DS 003-97-TR art. 38', 'Valor general: doce remuneraciones.'),
 lp('indemnizacion_plazo_fijo_dias_por_mes', 'Indemnización por despido en contrato a plazo fijo: remuneraciones diarias por mes que falta', 'days', 45, True, 'DS 003-97-TR art. 76', 'Una remuneración y media por mes dejado de laborar, con el tope de indemnizacion_tope_dias. Confirmar el tratamiento en micro y pequeña empresa.'),
 lp('indemnizacion_vacacional_aplica', 'Corresponde indemnización por vacaciones no gozadas en el año siguiente', 'count', 1, True, 'DL 713 art. 23', 'Una remuneración por el descanso no gozado. No alcanza a gerentes o representantes que decidieron no gozarlo (validar).'),
 lp('quinta_devuelve_exceso', 'El empleador devuelve el exceso de retención de quinta en la regularización o el cese', 'count', None, False, 'Reglamento LIR art. 40 y 45', 'Por confirmar el procedimiento y si se devuelve en la boleta o se informa a SUNAT.'),
 # ---- Construcción civil (docs/18 §4.3): tabla 2026, RM 197-2025-TR
 lp('cc_jornal_basico', 'Jornal básico diario por categoría', 'scale', None, True, 'RM 197-2025-TR; tabla FTCCP 2026', 'Moneda PEN.', regime='pe_construccion', vfrom_ok=True, vto='2026-12-31', json_value={'operario': 89.30, 'oficial': 69.75, 'peon': 62.80}),
 lp('cc_buc_pct', 'Bonificación unificada de construcción (% del jornal básico) por categoría', 'scale', None, True, 'RM 197-2025-TR; tabla FTCCP 2026', regime='pe_construccion', vfrom_ok=True, vto='2026-12-31', json_value={'operario': 32, 'oficial': 30, 'peon': 30}),
 lp('cc_movilidad_dia', 'Movilidad por día efectivamente laborado', 'amount', 8.60, True, 'RM 197-2025-TR; tabla FTCCP 2026', regime='pe_construccion', vfrom_ok=True, vto='2026-12-31'),
 lp('cc_gratificacion_jornales', 'Jornales básicos por gratificación (Fiestas Patrias y Navidad)', 'count', 40, True, 'Convenio CAPECO-FTCCP', 'Fuente secundaria.', regime='pe_construccion'),
 lp('cc_gratificacion_fracciones', 'Fracciones de la gratificación por periodo (meses)', 'scale', None, True, 'Convenio CAPECO-FTCCP', 'Sétimos enero-julio, quintos agosto-diciembre. Fuente secundaria.', regime='pe_construccion', json_value={'7': 7, '12': 5}),
 lp('cc_vacaciones_pct', 'Compensación vacacional (% de los jornales básicos)', 'percent', 10, True, 'Convenio CAPECO-FTCCP', 'Fuente secundaria.', regime='pe_construccion'),
 lp('cc_compensacion_pct', 'Compensación por tiempo de servicios (% de los jornales básicos; 12 % + 3 % de utilidades)', 'percent', 15, True, 'Convenio CAPECO-FTCCP', 'Fuente secundaria.', regime='pe_construccion'),
 lp('cc_asignacion_escolar_jornales_anio', 'Asignación escolar: jornales básicos por año por hijo', 'count', 30, True, 'Convenio CAPECO-FTCCP; tabla FTCCP 2026', regime='pe_construccion'),
 lp('cc_asignacion_escolar_edad_max', 'Asignación escolar: edad máxima con estudios técnicos o superiores', 'years', 24, True, 'Acta 2026 FTCCP', regime='pe_construccion', vfrom_ok=True),
 lp('cc_asignacion_escolar_modo', 'Asignación escolar: devengo diario o pago en oportunidad única', 'text', None, False, 'Convenio CAPECO-FTCCP', 'Por confirmar.', regime='pe_construccion'),
 lp('cc_altura_pct', 'Bonificación por altura (% del jornal básico por día)', 'percent', 8, True, 'Acta 2026 FTCCP', 'Antes 7 %.', regime='pe_construccion', vfrom_ok=True),
 lp('cc_contacto_agua_pct', 'Bonificación por contacto directo con agua (% del jornal básico)', 'percent', 20, True, 'Tabla 22 SUNAT, código 0310', regime='pe_construccion'),
 lp('cc_nocturno_pct', 'Bonificación por trabajo nocturno', 'percent', None, False, 'Convenio CAPECO-FTCCP', 'Discrepancia: 20 % (Tabla 22) o 25 % (fuente secundaria).', regime='pe_construccion'),
 lp('cc_altas_temperaturas_dia', 'Bonificación por altas temperaturas en infraestructura vial (por día)', 'amount', 4.50, True, 'Acta 2026 FTCCP', regime='pe_construccion', vfrom_ok=True),
 lp('cc_altitud', 'Bonificación por altitud', 'amount', None, False, 'Convenio CAPECO-FTCCP', 'No verificado.', regime='pe_construccion'),
 lp('cc_bae_pct', 'Bonificación por alta especialización por especialidad', 'scale', None, False, 'Convenio CAPECO-FTCCP', 'Las lecturas de la tabla discrepan.', regime='pe_construccion'),
 lp('cc_feriado_bae_pct', 'Asignación por trabajo en feriado (% de la BAE)', 'percent', 25, True, 'Acta 2026 FTCCP', regime='pe_construccion', vfrom_ok=True),
 lp('cc_he_tasa_1_pct', 'Sobretiempo hasta la décima hora', 'percent', 60, True, 'Convenio CAPECO-FTCCP', 'Fuente secundaria.', regime='pe_construccion'),
 lp('cc_he_tasa_2_pct', 'Sobretiempo después de la décima hora', 'percent', 100, True, 'Convenio CAPECO-FTCCP', 'Fuente secundaria.', regime='pe_construccion'),
 lp('cc_conafovicer_pct', 'CONAFOVICER a cargo del trabajador', 'percent', 2, True, 'RS 001-95-MTC', 'Fuente secundaria; base por confirmar.', regime='pe_construccion'),
 lp('cc_fondo_capacitacion_pct', 'Fondo de capacitación a cargo del empleador', 'percent', None, False, 'Convenio CAPECO-FTCCP', 'Una sola fuente (0,45 %).', regime='pe_construccion'),
 lp('cc_costo_obra_min_uit', 'Costo de obra desde el que aplica el régimen (en UIT)', 'multiple', 50, True, 'DLeg 727', 'Fuente secundaria.', regime='pe_construccion'),
 lp('cc_liquidacion_modo', 'Oportunidad de pago de vacaciones y compensación', 'text', None, False, 'Convenio CAPECO-FTCCP', 'semanal o al término; por confirmar.', regime='pe_construccion'),
 # ---- Agrario (docs/18 §4.4): Ley 31110
 lp('agr_gratificacion_pct', 'Gratificaciones (% de la remuneración básica)', 'percent', 16.66, True, 'Ley 31110 art. 3', regime='pe_agrario', vfrom='2021-01-01', vfrom_ok=True),
 lp('agr_cts_pct', 'CTS (% de la remuneración básica)', 'percent', 9.72, True, 'Ley 31110 art. 3', regime='pe_agrario', vfrom='2021-01-01', vfrom_ok=True),
 lp('agr_beta_pct_rmv', 'Bonificación especial por trabajo agrario (% de la RMV, no remunerativa)', 'percent', 30, True, 'Ley 31110 art. 3', regime='pe_agrario', vfrom='2021-01-01', vfrom_ok=True),
 lp('agr_vacaciones_dias', 'Días de vacaciones por año', 'days', 30, True, 'Ley 31110 art. 3', 'Fuente secundaria.', regime='pe_agrario', vfrom='2021-01-01'),
 lp('agr_vacaciones_truncas_pct', 'Vacaciones truncas (% de la remuneración básica)', 'percent', 8.33, True, 'Ley 31110 art. 3', regime='pe_agrario', vfrom='2021-01-01', vfrom_ok=True),
 lp('agr_indemnizacion_dias_por_anio', 'Indemnización por despido: remuneraciones diarias por año', 'days', 45, True, 'Ley 31110 art. 3', regime='pe_agrario', vfrom='2021-01-01', vfrom_ok=True),
 lp('agr_indemnizacion_tope_dias', 'Indemnización por despido: tope en remuneraciones diarias', 'days', 360, True, 'Ley 31110 art. 3', regime='pe_agrario', vfrom='2021-01-01', vfrom_ok=True),
 lp('agr_he_tasa_1_pct', 'Sobretiempo: dos primeras horas (mínimo)', 'percent', 25, True, 'Ley 31110 art. 3', regime='pe_agrario', vfrom='2021-01-01', vfrom_ok=True),
 lp('agr_he_tasa_2_pct', 'Sobretiempo: horas restantes (mínimo)', 'percent', 35, True, 'Ley 31110 art. 3', regime='pe_agrario', vfrom='2021-01-01', vfrom_ok=True),
 lp('agr_nocturno_pct', 'Sobretasa nocturna', 'percent', 35, True, 'Ley 31110 art. 3', regime='pe_agrario', vfrom='2021-01-01', vfrom_ok=True),
 lp('agr_utilidades_pct', 'Participación en utilidades', 'percent', 7.5, True, 'Ley 31110', '5 % en 2021-2023; 10 % desde 2027.', regime='pe_agrario', vfrom='2024-01-01', vfrom_ok=True, vto='2026-12-31'),
 lp('agr_utilidades_pct', 'Participación en utilidades', 'percent', 10, True, 'Ley 31110', regime='pe_agrario', vfrom='2027-01-01', vfrom_ok=True),
 lp('agr_essalud_pct', 'Aporte a EsSalud por tramo de la razón social', 'scale', None, True, 'Ley 31110 art. 9', 'Tramo A (100 o más trabajadores o ventas mayores de 1 700 UIT): 9 % desde 2025, verificado. Tramo B: 6 % de 2021 a 2027 (fuente secundaria).', regime='pe_agrario', vfrom='2025-01-01', vto='2027-12-31', json_value={'A': 9, 'B': 6}),
 lp('agr_essalud_pct', 'Aporte a EsSalud por tramo de la razón social', 'scale', None, True, 'Ley 31110 art. 9', 'Tramo A: 9 %. Tramo B: 9 % desde 2028 según una lectura; año de inicio por confirmar (sin valor, el tramo B no se calcula).', regime='pe_agrario', vfrom='2028-01-01', json_value={'A': 9, 'B': None}),
 lp('agr_essalud_tramo_a_trabajadores', 'Aporte agrario a EsSalud: trabajadores desde los que la razón social va al tramo A', 'count', 100, True, 'Ley 31110 art. 9', 'Dotación promedio del ejercicio anterior.', regime='pe_agrario', vfrom='2021-01-01', vfrom_ok=True),
 lp('agr_essalud_tramo_a_ventas_uit', 'Aporte agrario a EsSalud: ventas anuales (en UIT) por encima de las que la razón social va al tramo A', 'multiple', 1700, True, 'Ley 31110 art. 9', 'Ventas netas del ejercicio anterior en UIT de ese ejercicio.', regime='pe_agrario', vfrom='2021-01-01', vfrom_ok=True),
 lp('indemnizacion_dias_por_anio', 'Indemnización por despido: remuneraciones diarias por año', 'days', 45, True, 'Ley 31110 art. 3', 'Valor del régimen agrario (agr_indemnizacion_dias_por_anio) para el concepto general de indemnización.', regime='pe_agrario', vfrom='2021-01-01', vfrom_ok=True),
 lp('indemnizacion_tope_dias', 'Indemnización por despido: tope en remuneraciones diarias', 'days', 360, True, 'Ley 31110 art. 3', 'Valor del régimen agrario (agr_indemnizacion_tope_dias) para el concepto general de indemnización.', regime='pe_agrario', vfrom='2021-01-01', vfrom_ok=True),
 lp('agr_preferencia_contrataciones', 'Contrataciones que dan derecho preferencial', 'count', 2, True, 'Ley 31110 art. 4', regime='pe_agrario', vfrom='2021-01-01', vfrom_ok=True),
 lp('agr_preferencia_convocatoria_dias', 'Días previos a la temporada para convocar', 'days', 15, True, 'Ley 31110 art. 4', regime='pe_agrario', vfrom='2021-01-01', vfrom_ok=True),
 # ---- Comité de SST (docs/18 §5.1); artículos leídos en fuentes secundarias
 lp('sst_comite_miembros_min', 'Comité de SST: mínimo de miembros', 'count', 4, True, 'DS 005-2012-TR art. 43', 'Fuente secundaria.'),
 lp('sst_comite_miembros_max', 'Comité de SST: máximo de miembros', 'count', 12, True, 'DS 005-2012-TR art. 43', 'Fuente secundaria.'),
 lp('sst_mandato_min_anios', 'Mandato mínimo de los representantes de los trabajadores', 'years', 1, True, 'DS 005-2012-TR art. 62', 'Fuente secundaria.'),
 lp('sst_mandato_max_anios', 'Mandato máximo de los representantes de los trabajadores', 'years', 2, True, 'DS 005-2012-TR art. 62', 'Fuente secundaria.'),
 lp('sst_eleccion_aviso_dias', 'Aviso del proceso electoral respecto del fin del mandato', 'days', 60, True, 'RM 245-2021-TR', 'Fuente secundaria; sentido del cómputo por confirmar.'),
 lp('sst_eleccion_convocatoria_sindicato_dias', 'Plazo del sindicato mayoritario para convocar', 'days', 30, True, 'RM 245-2021-TR', 'Fuente secundaria.'),
 lp('sst_eleccion_nominacion_dias_habiles', 'Nominación de candidatos antes de la convocatoria', 'business_days', 15, True, 'DS 005-2012-TR art. 49', 'Fuente secundaria.'),
 lp('sst_eleccion_tachas_horas', 'Resolución de tachas', 'hours', 24, True, 'RM 245-2021-TR', 'Fuente secundaria.'),
 lp('sst_eleccion_personeros_dias_habiles', 'Designación de personeros tras la lista de candidatos aptos', 'business_days', 5, True, 'RM 245-2021-TR', 'Fuente secundaria.'),
 lp('sst_instalacion_dias_habiles', 'Instalación del comité desde la elección', 'business_days', 10, True, 'RM 245-2021-TR', 'Fuente secundaria.'),
 lp('sst_sin_quorum_reprogramacion_dias', 'Nueva sesión tras una sin quórum', 'days', 8, True, 'DS 005-2012-TR art. 69', 'Fuente secundaria; tipo de día por confirmar.'),
 lp('sst_vacancia_inasistencias_consecutivas', 'Inasistencias consecutivas que causan vacancia', 'count', 3, True, 'DS 005-2012-TR art. 63', 'Fuente secundaria.'),
 lp('sst_vacancia_inasistencias_alternas', 'Inasistencias alternas que causan vacancia', 'count', 4, True, 'DS 005-2012-TR art. 63', 'Fuente secundaria.'),
 lp('sst_licencia_dias', 'Licencia con goce de los representantes (días naturales por año)', 'days', 30, True, 'DS 005-2012-TR art. 73', 'Fuente secundaria.'),
 lp('sst_capacitaciones_anuales_min', 'Capacitaciones mínimas al año', 'count', None, False, 'Ley 29783 art. 35', 'Por confirmar.'),
lp('sst_notificacion_mortal_horas', 'Notificación a la autoridad de un accidente mortal', 'hours', 24, False, 'DS 005-2012-TR art. 110', 'SST-1 · RN-SST-03: plazo desde el accidente. Por validar con la norma vigente.'),
lp('sst_notificacion_incidente_peligroso_horas', 'Notificación a la autoridad de un incidente peligroso', 'hours', 24, False, 'DS 005-2012-TR art. 110', 'SST-1 · RN-SST-03: plazo desde el incidente. Por validar con la norma vigente.'),
 # ---- SUNAFIL (docs/18 §5.3)
 lp('sunafil_pas_descargos_dias_habiles', 'Procedimiento sancionador: descargos a la imputación', 'business_days', None, False, 'DS 019-2006-TR', 'Por confirmar.'),
 lp('sunafil_pas_informe_final_dias_habiles', 'Procedimiento sancionador: descargos al informe final', 'business_days', None, False, 'DS 019-2006-TR', 'Por confirmar.'),
 lp('sunafil_pas_apelacion_dias_habiles', 'Procedimiento sancionador: apelación', 'business_days', None, False, 'DS 019-2006-TR', 'Por confirmar.'),
 lp('sunafil_actuaciones_dias_habiles', 'Duración de las actuaciones inspectivas', 'business_days', None, False, 'Ley 28806', 'Por confirmar.'),
]

# COL-7 · Sistemas y administradoras de pensiones del Perú (pension_funds). Los códigos oficiales
# (T-Registro, AFPnet) quedan vacíos hasta validarlos con la fuente; las tasas viven en pension_fund_rates.
PENSION_FUNDS_PE = [
 ('pe_onp', 'Oficina de Normalización Previsional (ONP)', 'public'),
 ('pe_afp_habitat', 'AFP Habitat', 'private'), ('pe_afp_integra', 'AFP Integra', 'private'),
 ('pe_afp_prima', 'Prima AFP', 'private'), ('pe_afp_profuturo', 'Profuturo AFP', 'private'),
]

# DEC-4 · Código de cada AFP en AFPnet (guía rápida para empleadores de AFPnet, docs/18 §3.5, V). Distinto del
# código de la tabla 11 de SUNAT (statutory_code), que sigue vacío hasta cotejarlo.
AFPNET_CODES_PE = {'pe_afp_habitat': 'HA', 'pe_afp_integra': 'IN', 'pe_afp_prima': 'RI', 'pe_afp_profuturo': 'PR'}

# DEC-2 a DEC-4 · DEC-10 · Estructuras de los archivos oficiales como datos con vigencia (statutory_file_layouts),
# según docs/18 §3.1, §3.3 y §3.5. Todas van verified = False: hasta que el especialista acepte un archivo dorado
# importado sin errores en el PDT PLAME, el T-Registro o AFPnet, el archivo solo sale como borrador (AR-11).
# Cada campo: n, name, type (text|number|date|fixed_number), max_len, decimals, required, table, source y, en los de
# ancho fijo, width. «truncate» marca los textos que el archivo recorta (nombres en AFPnet) en vez de rechazar.
def _f(n, name, typ, max_len, required=True, table=None, source=None, decimals=None, width=None, truncate=False, values=None):
    d = dict(n=n, name=name, type=typ, max_len=max_len, required=required)
    if table is not None: d['table'] = table
    if source is not None: d['source'] = source
    if decimals is not None: d['decimals'] = decimals
    if width is not None: d['width'] = width
    if truncate: d['truncate'] = True
    if values is not None: d['values'] = values
    return d
_DOC = [_f(1, 'tipo_documento', 'text', 2, table=3, source='document.type_code'), _f(2, 'numero_documento', 'text', 15, source='document.number')]
_PLAME = dict(filing_kind='plame', file_name_pattern='0601{yyyy}{mm}{ruc}.{ext}', layout_version='2023-07', field_separator='|',
              encoding='ISO-8859-1', line_ending='CRLF', has_header=False, trailing_separator=True, valid_from='2023-07-01',
              source='R.S. 223-2017/SUNAT (estructura 26, V); estructuras 14, 15 y 18 por orden de campos V2 y longitudes por confirmar (docs/18 §3.1)')
_TREG = dict(filing_kind='t_registro', file_name_pattern='RP_{ruc}.{ext}', layout_version='2020-06', field_separator='|',
             encoding='ISO-8859-1', line_ending='CRLF', has_header=False, trailing_separator=True, valid_from='2020-06-01',
             source='SUNAT, Ejemplos de carga masiva al T-Registro (06/2020): orden de campos V; prefijo, extensiones, tipos y longitudes por confirmar (docs/18 §3.3)')
ESTRUCTURAS_PE = [
 dict(_PLAME, structure_code='18', name='Ingresos, tributos y descuentos', file_extension='rem', fields=_DOC + [
   _f(3, 'codigo_concepto', 'text', 4, table=22, source='concept.statutory_code'),
   _f(4, 'monto_devengado', 'number', 10, decimals=2, source='line.accrued'), _f(5, 'monto_pagado', 'number', 10, decimals=2, source='line.paid')]),
 dict(_PLAME, structure_code='15', name='Días subsidiados y otros no laborados', file_extension='snl', fields=_DOC + [
   _f(3, 'tipo_suspension', 'text', 2, table=21, source='absence.statutory_suspension_code'), _f(4, 'numero_dias', 'number', 2, decimals=0, source='absence.days')]),
 dict(_PLAME, structure_code='26', name='Otras condiciones del trabajador', file_extension='toc', fields=_DOC + [
   _f(3, 'asegura_tu_pension', 'text', 1, values=['0', '1'], source='profile.asegura_pension'), _f(4, 'mas_vida', 'text', 1, values=['0', '1'], source='profile.essalud_vida'),
   _f(5, 'fondo_artista', 'text', 1, required=False, source='profile.artist_fund'), _f(6, 'domiciliado', 'text', 1, values=['1', '2'], source='profile.is_tax_resident')]),
 # LOC-4 · Prestadores de servicios con rentas de cuarta categoría en la PLAME: datos del prestador y comprobantes
 # pagados en el mes. Número de estructura, orden de campos, tipos y longitudes por confirmar (AR-11).
 dict(_PLAME, structure_code='24', name='Prestadores de servicios con rentas de cuarta categoría', file_extension='ps4',
      source='SUNAT, PDT PLAME: importación de prestadores de servicios (.ps4); estructura y longitudes por confirmar (LOC-4)', fields=[
   _f(1, 'tipo_documento', 'text', 2, table=3, source='document.type_code'), _f(2, 'numero_documento', 'text', 15, source='document.number'),
   _f(3, 'apellido_paterno', 'text', 40, source='person.paternal_surname'), _f(4, 'apellido_materno', 'text', 40, required=False, source='person.maternal_surname'),
   _f(5, 'nombres', 'text', 40, source='person.first_names'), _f(6, 'domiciliado', 'text', 1, values=['1', '2'], source='contractor.is_tax_resident'),
   _f(7, 'convenio_doble_tributacion', 'text', 1, required=False, table=25, source='contractor.tax_treaty_code')]),
 dict(_PLAME, structure_code='25', name='Comprobantes de prestadores de servicios (cuarta categoría)', file_extension='4ta',
      source='SUNAT, PDT PLAME: importación de comprobantes de cuarta categoría (.4ta); estructura y longitudes por confirmar (LOC-4)', fields=[
   _f(1, 'tipo_documento', 'text', 2, table=3, source='document.type_code'), _f(2, 'numero_documento', 'text', 15, source='document.number'),
   _f(3, 'tipo_comprobante', 'text', 1, values=['R', 'N', 'D', 'O'], source='invoice.kind_code'), _f(4, 'serie', 'text', 4, required=False, source='invoice.series'),
   _f(5, 'numero', 'text', 8, source='invoice.number'), _f(6, 'monto_total', 'number', 15, decimals=2, source='invoice.gross'),
   _f(7, 'fecha_emision', 'date', 10, source='invoice.issued_on'), _f(8, 'fecha_pago', 'date', 10, source='invoice.paid_on'),
   _f(9, 'indicador_retencion', 'text', 1, values=['0', '1'], source='invoice.withheld')]),
 dict(_TREG, structure_code='4', name='Datos personales', file_extension='ide', fields=[
   _f(1, 'tipo_documento', 'text', 2, table=3, source='document.type_code'), _f(2, 'numero_documento', 'text', 15, source='document.number'),
   _f(3, 'pais_emisor', 'text', 3, table=26, source='document.issuing_country'), _f(4, 'fecha_nacimiento', 'date', 10, source='person.birth_date'),
   _f(5, 'apellido_paterno', 'text', 40, source='person.paternal_surname'), _f(6, 'apellido_materno', 'text', 40, required=False, source='person.maternal_surname'),
   _f(7, 'nombres', 'text', 40, source='person.first_names'), _f(8, 'sexo', 'text', 1, source='person.sex_code'), _f(9, 'nacionalidad', 'text', 4, table=4, source='person.nationality_code')]),
 dict(_TREG, structure_code='5', name='Datos del trabajador', file_extension='tra', fields=[
   _f(1, 'tipo_documento', 'text', 2, table=3, source='document.type_code'), _f(2, 'numero_documento', 'text', 15, source='document.number'),
   _f(3, 'pais_emisor', 'text', 3, table=26, source='document.issuing_country'), _f(4, 'regimen_laboral', 'text', 2, table=33, source='profile.labor_regime_sunat_code'),
   _f(5, 'situacion_educativa', 'text', 2, table=9, source='profile.education_status_code'), _f(6, 'ocupacion', 'text', 6, table=30, source='profile.occupation_code'),
   _f(7, 'discapacidad', 'text', 1, values=['0', '1'], source='profile.has_disability'), _f(8, 'cuspp', 'text', 12, required=False, source='pension.cuspp'),
   _f(9, 'sctr_pension', 'text', 1, values=['0', '1', '2'], source='profile.sctr_pension'), _f(10, 'tipo_contrato', 'text', 2, table=12, source='profile.contract_type_sunat_code'),
   _f(11, 'regimen_alternativo', 'text', 1, values=['0', '1'], source='profile.alternative_working_regime'), _f(12, 'jornada_maxima', 'text', 1, values=['0', '1'], source='profile.subject_to_max_working_time'),
   _f(13, 'horario_nocturno', 'text', 1, values=['0', '1'], source='profile.subject_to_night_shift'), _f(14, 'sindicalizado', 'text', 1, values=['0', '1'], source='profile.is_unionized'),
   _f(15, 'periodicidad', 'text', 1, table=13, source='profile.pay_periodicity_code'), _f(16, 'remuneracion_basica_inicial', 'number', 10, decimals=2, source='profile.initial_basic_remuneration'),
   _f(17, 'situacion', 'text', 2, table=15, source='profile.worker_situation_code'), _f(18, 'quinta_exonerada', 'text', 1, values=['0', '1'], source='profile.fifth_category_exempt'),
   _f(19, 'situacion_especial', 'text', 1, table=35, source='profile.special_situation_code'), _f(20, 'tipo_pago', 'text', 1, table=16, source='profile.payment_type_code'),
   _f(21, 'categoria_ocupacional', 'text', 2, required=False, table=24, source='profile.occupational_category_code'), _f(22, 'convenio_doble_tributacion', 'text', 1, table=25, source='profile.tax_treaty_code'),
   _f(23, 'ruc_cas', 'text', 11, required=False, source='profile.cas_tax_id')]),
 dict(_TREG, structure_code='11', name='Periodos', file_extension='per', fields=[
   _f(1, 'tipo_documento', 'text', 2, table=3, source='document.type_code'), _f(2, 'numero_documento', 'text', 15, source='document.number'),
   _f(3, 'pais_emisor', 'text', 3, table=26, source='document.issuing_country'), _f(4, 'categoria', 'text', 1, source='period.category_code'),
   _f(5, 'tipo_registro', 'text', 1, source='period.record_type_code'), _f(6, 'fecha_inicio', 'date', 10, source='period.starts_on'),
   _f(7, 'fecha_fin', 'date', 10, required=False, source='period.ends_on'), _f(8, 'indicador', 'text', 2, required=False, source='period.indicator_code'),
   _f(9, 'eps', 'text', 2, required=False, table=14, source='period.eps_code')]),
 dict(filing_kind='afpnet', structure_code='planilla', name='Planilla de declaración de aportes (texto de ancho fijo)', file_extension='txt',
      file_name_pattern='AFPNET_{ruc}_{yyyy}{mm}.{ext}', layout_version='guia-afpnet', field_separator=None, encoding='ISO-8859-1', line_ending='CRLF',
      has_header=False, trailing_separator=False, valid_from='2020-01-01',
      source='AFPnet, Guía rápida para empleadores: 17 columnas, 141 caracteres por línea, montos sin punto con ceros a la izquierda (V, docs/18 §3.5); códigos de documento 6 en adelante por confirmar',
      fields=[_f(1, 'secuencia', 'fixed_number', 5, width=5, source='seq'), _f(2, 'cuspp', 'text', 12, required=False, width=12, source='pension.cuspp'),
        _f(3, 'tipo_documento', 'fixed_number', 1, width=1, source='document.afpnet_code'), _f(4, 'numero_documento', 'text', 20, width=20, source='document.number'),
        _f(5, 'apellido_paterno', 'text', 20, required=False, width=20, truncate=True, source='person.paternal_surname'),
        _f(6, 'apellido_materno', 'text', 20, required=False, width=20, truncate=True, source='person.maternal_surname'),
        _f(7, 'nombres', 'text', 20, required=False, width=20, truncate=True, source='person.first_names'),
        _f(8, 'relacion_laboral', 'text', 1, width=1, values=['S', 'N'], source='afp.relation'), _f(9, 'inicio_relacion', 'text', 1, width=1, values=['S', 'N'], source='afp.start'),
        _f(10, 'cese_relacion', 'text', 1, width=1, values=['S', 'N'], source='afp.end'),
        _f(11, 'excepcion_aportar', 'text', 1, required=False, width=1, values=['', 'L', 'U', 'J', 'I', 'P', 'O'], source='afp.exception'),
        _f(12, 'remuneracion_asegurable', 'fixed_number', 9, width=9, decimals=2, source='afp.insurable'),
        _f(13, 'aporte_voluntario_previsional', 'fixed_number', 9, width=9, decimals=2, source='afp.voluntary_pension'),
        _f(14, 'aporte_voluntario_sin_fin', 'fixed_number', 9, width=9, decimals=2, source='afp.voluntary_other'),
        _f(15, 'aporte_voluntario_empleador', 'fixed_number', 9, width=9, decimals=2, source='afp.voluntary_employer'),
        _f(16, 'tipo_trabajo', 'text', 1, required=False, width=1, values=['', 'N', 'C', 'M', 'P'], source='afp.work_type'),
        _f(17, 'afp', 'text', 2, required=False, width=2, source='pension.afpnet_code')]),
]

REGIMES_PE = [
 ('pe_general', 'Régimen general', 'general'), ('pe_micro', 'Microempresa', 'micro'), ('pe_pequena', 'Pequeña empresa', 'small'),
 ('pe_construccion', 'Construcción civil', 'construction'), ('pe_agrario', 'Agrario', 'agrarian'),
 ('pe_formativo', 'Modalidades formativas', 'training'),
]

# PAI-3 · Segundo país de prueba (esqueleto, sin nómina): un régimen por validar con especialista local.
REGIMES_CO = [('co_general', 'Régimen general (por validar)', 'general')]

BASES = ['essalud', 'pension', 'quinta', 'cts', 'gratificacion', 'vacaciones', 'utilidades']
# CPT-5 · formula_motor / condicion_motor: la fórmula en el lenguaje del motor (NOM-3, docs/formulas-de-planilla.md)
# para los conceptos que ya se calculan con los datos del contexto y parámetros con valor. Los demás entran como
# «ingresados» (toman el monto de sus incidencias) hasta que su historia (PER, LIQ, BSO, PRV) complete la fórmula.
# Todo «por validar» con el especialista en planilla (ADR 0021).
def cp(code, name, kind, method, afecta, formula=None, rem=True, sunat=None, note='', params=None, ok=False, reg=None, proy=None, rol='accrued_and_paid', motor=None, cond=None, orden=None, procesos=None):
    return dict(codigo=code, nombre=name, tipo=kind, metodo=method, remunerativo=rem,
                afectaciones={b: (b in afecta) for b in BASES}, formula=formula,
                parametros_legales=params or [], codigo_plame=sunat, codigo_plame_verificado=bool(ok and sunat), regimenes=reg or ['pe_general', 'pe_micro', 'pe_pequena', 'pe_construccion', 'pe_agrario'], proyeccion_quinta=proy, rol_monto=rol, nota=note,
                formula_motor=motor, condicion_motor=cond, orden=orden, procesos=procesos or PROCESOS_MENSUALES)
ALL = BASES
# NOM-11 · NOM-12 · Regímenes que pagan con los conceptos generales (sueldo mensual, gratificación y CTS legales).
# Construcción civil y agrario tienen los suyos (jornal, BUC, CTS y gratificación prorrateadas…).
REG_GENERALES = ['pe_general', 'pe_micro', 'pe_pequena']
# BSO-1 a BSO-3 · Procesos en los que se calcula cada concepto: los del mes no corren en la gratificación, la CTS ni
# las utilidades (cada beneficio tiene su planilla propia y su base inafecta a aportes).
PROCESOS_MENSUALES = ['regular', 'special', 'settlement']
# CPT-7 · Tabla 22 de la Planilla Electrónica (ingresos, tributos y descuentos): solo los códigos cotejados con la
# «Tabla 22 – Definición de conceptos PLAME» publicada por SUNAT (versión del 01-10-2025, docs/18 §3.2). Ningún
# concepto de la plantilla usa un código que no esté aquí; los que faltan (serie 0800) quedan por confirmar.
TABLA22_PE_VERSION = 'SUNAT · Tabla 22 – Definición de conceptos PLAME, versión del 01-10-2025'
TABLA22_PE = [
 ('0103', 'Comisiones o destajo'), ('0105', 'Trabajo en sobretiempo (horas extras) 25 %'), ('0106', 'Trabajo en sobretiempo (horas extras) 35 %'),
 ('0107', 'Trabajo en día feriado o día de descanso'), ('0114', 'Vacaciones truncas'), ('0115', 'Remuneración día de descanso y feriados'),
 ('0117', 'Compensación vacacional'), ('0118', 'Remuneración vacacional'), ('0121', 'Remuneración o jornal básico'),
 ('0201', 'Asignación familiar'), ('0211', 'Asignación por escolaridad 30 jornales básicos por año'),
 ('0303', 'Bonificación por producción, altura, turno, etc.'), ('0309', 'Bonificación por turno nocturno 20 % jornal básico'),
 ('0310', 'Bonificación contacto directo con agua 20 % jornal básico'), ('0311', 'Bonificación unificada de construcción'),
 ('0312', 'Bonificación extraordinaria temporal – Ley 29351'), ('0313', 'Bonificación extraordinaria proporcional – Ley 29351'),
 ('0314', 'Bonificación especial por trabajo agrario Ley 31110 – BETA'), ('0403', 'Gratificaciones extraordinarias'),
 ('0406', 'Gratificaciones de Fiestas Patrias y Navidad – Ley 29351'), ('0407', 'Gratificaciones proporcionales – Ley 29351'),
 ('0501', 'Indemnización por despido injustificado u hostilidad'), ('0504', 'Indemnización por vacaciones no gozadas'),
 ('0601', 'SPP – comisión porcentual'), ('0602', 'CONAFOVICER'), ('0605', 'Renta de quinta categoría – retenciones'),
 ('0606', 'Prima de seguro AFP'), ('0607', 'Sistema Nacional de Pensiones – DL 19990'), ('0608', 'SPP – aportación obligatoria'),
 ('0701', 'Adelanto'), ('0702', 'Cuota sindical'), ('0703', 'Descuento autorizado u ordenado por mandato judicial'),
 ('0704', 'Tardanzas'), ('0705', 'Inasistencias'), ('0706', 'Otros descuentos no deducibles de la base imponible'),
 ('0707', 'Otros descuentos deducibles de la base imponible'), ('0902', 'Bono de productividad'),
 ('0904', 'Compensación por tiempo de servicios'), ('0909', 'Movilidad supeditada a asistencia y que cubre solo el traslado'),
 ('0910', 'Participación en las utilidades – pagadas antes de la declaración anual'),
 ('0911', 'Participación en las utilidades – pagadas después de la declaración anual'),
 ('0915', 'Subsidios por maternidad'), ('0916', 'Subsidios de incapacidad por enfermedad'), ('0917', 'Condiciones de trabajo'),
 ('0928', 'Devolución de retención en exceso de quinta categoría'),
]

# LIQ-1 · Remuneración computable de la liquidación (sueldo vigente al cese más la asignación familiar); el promedio de
# variables regulares queda por validar con el especialista, como en BSO-1 y BSO-2 (RN-BSO-12).
RC_PE = '(sueldo + si(tiene_asignacion_familiar y param.asignacion_familiar_aplica = 1, param.rmv * param.asignacion_familiar_pct_rmv / 100, 0))'
CONCEPTS_PE = [
 cp('rem_basica', 'Remuneración básica', 'earning', 'formula', ALL, 'sueldo_base * dias_trabajados / dias_periodo', sunat='0121', ok=True, proy='ordinary', motor='sueldo_tramos - sueldo / dias_base * (dias_sin_goce + dias_subsidio + dias_vacaciones)', cond='remuneracion_del_mes = 1', note='BSO-5 · Los días de descanso vacacional se pagan con la remuneración vacacional, no con la básica. LIQ-1 · En la liquidación solo se paga si se pide la remuneración pendiente (si no, la paga la planilla del mes).', orden=10, reg=REG_GENERALES),
 cp('asig_familiar', 'Asignación familiar', 'earning', 'formula', ALL, 'param(rmv) * param(asignacion_familiar_pct_rmv) / 100', sunat='0201', params=['rmv', 'asignacion_familiar_pct_rmv', 'asignacion_familiar_aplica'], ok=True, proy='ordinary', motor='param.rmv * param.asignacion_familiar_pct_rmv / 100', cond='tiene_asignacion_familiar y param.asignacion_familiar_aplica = 1 y remuneracion_del_mes = 1', note='BSO-4 · Solo con hijos con sustento vigente en derechohabientes (COL-6) y en los regímenes donde corresponde; el monto cambia solo con la RMV.', orden=20, reg=REG_GENERALES + ['pe_agrario']),
 cp('he_tramo1', 'Horas extra, primer tramo', 'earning', 'formula', ALL, 'valor_hora * (1 + param(sobretiempo_tasa_tramo1_pct)/100) * horas', sunat='0105', params=['sobretiempo_tasa_tramo1_pct'], ok=True, proy='ordinary'),
 cp('he_tramo2', 'Horas extra, segundo tramo', 'earning', 'formula', ALL, 'valor_hora * (1 + param(sobretiempo_tasa_tramo2_pct)/100) * horas', sunat='0106', params=['sobretiempo_tasa_tramo2_pct'], ok=True, proy='ordinary'),
 cp('trabajo_nocturno', 'Sobretasa por trabajo nocturno', 'earning', 'formula', ALL, 'incidencia', params=['nocturnidad_sobretasa_pct'], proy='ordinary'),
 cp('feriado_trabajado', 'Trabajo en feriado o día de descanso', 'earning', 'input', ALL, sunat='0107', ok=True, proy='ordinary'),
 cp('comisiones', 'Comisiones', 'earning', 'input', ALL, sunat='0103', ok=True, proy='ordinary'),
 cp('bono_productividad', 'Bonificación regular', 'earning', 'input', ALL, sunat='0902', ok=True, proy='ordinary'),
 cp('bono_extraordinario', 'Bonificación extraordinaria ocasional', 'earning', 'input', ['quinta'], rem=False, note='A título de liberalidad, no regular.', proy='extraordinary'),
 cp('movilidad', 'Movilidad supeditada a la asistencia', 'earning', 'input', [], rem=False, note='Condición de trabajo; validar tratamiento tributario según el caso.', sunat='0909', ok=True),
 cp('teletrabajo_gastos', 'Compensación de gastos de teletrabajo', 'earning', 'input', [], rem=False, note='Concepto no remunerativo (Ley 31572).'),
 cp('rem_vacacional', 'Remuneración vacacional', 'earning', 'formula', ['essalud', 'pension', 'quinta', 'cts', 'gratificacion', 'utilidades'], 'remuneracion_computable * dias_vacaciones / 30', sunat='0118', ok=True, proy='ordinary', motor='sueldo / dias_base * dias_vacaciones', cond='dias_vacaciones > 0 y remuneracion_del_mes = 1', note='BSO-5 · Días gozados del libro de vacaciones con su periodo vacacional en la traza. Base: sueldo vigente (la asignación familiar se paga aparte en el mes); remuneración computable con promedios por validar con el especialista.', orden=15, reg=REG_GENERALES + ['pe_agrario']),
 cp('vacaciones_compra', 'Compensación por venta de vacaciones', 'earning', 'formula', ['essalud', 'pension', 'quinta'], 'remuneracion_computable * dias_vendidos / 30', proy='ordinary', motor='sueldo / dias_base * cantidad.vacaciones_compra', cond='cantidad.vacaciones_compra > 0', note='BSO-5 · Días vendidos con acuerdo firmado (VAC-6) que la planilla toma como incidencia; base por validar.', orden=16),
 cp('subsidio_incapacidad', 'Subsidio por incapacidad temporal', 'earning', 'input', ['pension', 'quinta'], rem=False, note='A cargo de la seguridad social; el empleador adelanta y recupera.', sunat='0916', ok=True, proy='ordinary'),
 cp('subsidio_maternidad', 'Subsidio por maternidad', 'earning', 'input', ['pension', 'quinta'], rem=False, sunat='0915', ok=True, proy='ordinary'),
 cp('gratificacion', 'Gratificación legal', 'earning', 'formula', ['quinta'], 'remuneracion_computable * meses_completos / 6 * factor_regimen', sunat='0406', params=['gratificacion_aplica', 'gratificacion_factor', 'gratificacion_meses', 'rmv', 'asignacion_familiar_pct_rmv', 'asignacion_familiar_aplica'], note='Inafecta a aportes por Ley 30334. BSO-1 · Remuneración computable: sueldo vigente al fin del semestre más la asignación familiar; el promedio de remuneraciones variables regulares queda por validar con el especialista (RN-BSO-12). Meses calendario completos del semestre (enero-junio o julio-diciembre).', ok=True, proy='gratification', motor='(sueldo + si(tiene_asignacion_familiar y param.asignacion_familiar_aplica = 1, param.rmv * param.asignacion_familiar_pct_rmv / 100, 0)) * param.gratificacion_factor * meses_computables / 6', cond='param.gratificacion_aplica = 1 y meses_computables > 0 y no beneficios_prorrateados', orden=50, procesos=['gratification'], reg=REG_GENERALES + ['pe_agrario']),
 cp('bonif_extraordinaria', 'Bonificación extraordinaria de la gratificación', 'earning', 'formula', ['quinta'], 'gratificacion * param(gratificacion_bonificacion_extraordinaria_pct) / 100', rem=False, sunat='0312', params=['gratificacion_bonificacion_extraordinaria_pct', 'gratificacion_bonificacion_extraordinaria_eps_pct'], ok=True, proy='gratification', motor='si(sistema_salud = "eps", concepto.gratificacion * param.gratificacion_bonificacion_extraordinaria_eps_pct / 100, concepto.gratificacion * param.gratificacion_bonificacion_extraordinaria_pct / 100)', note='BSO-1 · Para afiliados a EPS usa su propio porcentaje (por validar: sin valor, el cálculo lo reporta).', orden=60, procesos=['gratification'], reg=REG_GENERALES + ['pe_agrario']),
 cp('gratificacion_trunca', 'Gratificación trunca', 'earning', 'formula', ['quinta'], 'remuneracion_computable * meses_completos / 6', sunat='0407', ok=True, proy='gratification', params=['gratificacion_aplica', 'gratificacion_factor', 'rmv', 'asignacion_familiar_pct_rmv', 'asignacion_familiar_aplica'], motor=RC_PE + ' * param.gratificacion_factor * liq_meses_gratificacion / 6', cond='param.gratificacion_aplica = 1 y liq_meses_gratificacion > 0 y no beneficios_prorrateados', note='BSO-1 · LIQ-1 · Misma regla de la gratificación sobre los meses calendario completos del semestre hasta el cese (RN-BSO-01). Remuneración computable por validar (RN-BSO-12).', orden=50, procesos=['settlement'], reg=REG_GENERALES + ['pe_agrario']),
 cp('cts_trunca', 'CTS trunca', 'benefit', 'formula', [], '(remuneracion_computable + gratificacion * param(cts_fraccion_gratificacion)) * tiempo / 12', rem=False, sunat='0904', ok=True, params=['cts_aplica', 'cts_fraccion_gratificacion', 'cts_dias_por_anio', 'dias_base_mes', 'rmv', 'asignacion_familiar_pct_rmv', 'asignacion_familiar_aplica'], motor='(' + RC_PE + ' + liq_gratificacion_cts * param.cts_fraccion_gratificacion) / param.dias_base_mes * param.cts_dias_por_anio * (liq_meses_cts / 12 + liq_dias_cts / (12 * param.dias_base_mes))', cond='param.cts_aplica = 1 y liq_meses_cts + liq_dias_cts > 0 y no beneficios_prorrateados', note='LIQ-1 · Tiempo desde el inicio del semestre de CTS sin depositar (último mes de depósito) hasta el cese, con la fracción de la gratificación recibida en ese periodo; se paga directamente al trabajador. Por validar con el especialista.', orden=70, procesos=['settlement'], reg=REG_GENERALES + ['pe_agrario']),
 cp('cts', 'Compensación por tiempo de servicios', 'benefit', 'formula', [], '(remuneracion_computable + gratificacion * param(cts_fraccion_gratificacion)) * meses / 12', rem=False, sunat='0904', params=['cts_aplica', 'cts_fraccion_gratificacion', 'cts_meses_deposito', 'cts_dias_por_anio', 'dias_base_mes', 'rmv', 'asignacion_familiar_pct_rmv', 'asignacion_familiar_aplica'], ok=True, motor='((sueldo + si(tiene_asignacion_familiar y param.asignacion_familiar_aplica = 1, param.rmv * param.asignacion_familiar_pct_rmv / 100, 0)) + gratificacion_ultima * param.cts_fraccion_gratificacion) / param.dias_base_mes * param.cts_dias_por_anio * (meses_computables / 12 + dias_computables / (12 * param.dias_base_mes))', cond='param.cts_aplica = 1 y meses_computables + dias_computables > 0 y no beneficios_prorrateados', note='BSO-2 · Semestre de CTS que termina el mes anterior al depósito (noviembre-abril o mayo-octubre). Remuneración computable: sueldo vigente más asignación familiar más la fracción de la última gratificación del semestre; la proporción del régimen sale de sus días de remuneración por año (pequeña empresa: 15; el tope acumulado de 90 días queda por validar). Promedios de variables por validar (RN-BSO-12).', orden=70, procesos=['cts'], reg=REG_GENERALES + ['pe_agrario']),
 cp('utilidades', 'Participación en utilidades', 'earning', 'formula', ['quinta'], 'monto_por_dias + monto_por_remuneraciones', rem=False, params=['utilidades_minimo_trabajadores'], sunat='0911', ok=True, proy='extraordinary', motor='utilidades_asignadas', cond='utilidades_asignadas > 0', note='BSO-3 · Monto de la liquidación individual de la distribución aprobada del ejercicio anterior (parte por días más parte por remuneraciones, con tope).', orden=80, procesos=['profit_sharing'], reg=REG_GENERALES + ['pe_agrario']),
 cp('vacaciones_truncas', 'Vacaciones truncas', 'earning', 'formula', ['essalud', 'pension', 'quinta'], 'remuneracion_computable * meses / 12', sunat='0114', ok=True, proy='extraordinary', params=['vacaciones_dias', 'dias_base_mes', 'rmv', 'asignacion_familiar_pct_rmv', 'asignacion_familiar_aplica'], motor=RC_PE + ' / param.dias_base_mes * param.vacaciones_dias * (liq_meses_vacaciones / 12 + liq_dias_vacaciones / (12 * param.dias_base_mes))', cond='liq_meses_vacaciones + liq_dias_vacaciones > 0', note='LIQ-1 · RN-LIQ-04 · Dozavos y treintavos del año de servicios en curso (desde el último aniversario de ingreso) con los días de vacaciones del régimen. Por validar con el especialista.', orden=30, procesos=['settlement'], reg=REG_GENERALES + ['pe_agrario']),
 cp('vacaciones_no_gozadas', 'Vacaciones ganadas y no gozadas', 'earning', 'formula', ['essalud', 'pension', 'quinta'], 'remuneracion_computable / 30 * dias_pendientes', sunat='0118', ok=True, proy='extraordinary', params=['dias_base_mes', 'rmv', 'asignacion_familiar_pct_rmv', 'asignacion_familiar_aplica'], motor=RC_PE + ' / param.dias_base_mes * liq_dias_vacaciones_pendientes', cond='liq_dias_vacaciones_pendientes > 0', note='LIQ-1 · RN-LIQ-04 · Días disponibles de los periodos ganados (vencidos o no) del libro de vacaciones al cese; la indemnización de los vencidos va aparte. Afectaciones por validar.', orden=31, procesos=['settlement'], reg=REG_GENERALES + ['pe_agrario']),
 cp('indemnizacion_vacacional', 'Indemnización por vacaciones no gozadas', 'earning', 'formula', [], 'remuneracion_computable', rem=False, sunat='0504', ok=True, params=['indemnizacion_vacacional_aplica'], motor='si(liq_dias_vacaciones_vencidas > 0, ' + RC_PE + ' / param.dias_base_mes * liq_dias_vacaciones_vencidas, sueldo / dias_base * cantidad.indemnizacion_vacacional) * param.indemnizacion_vacacional_aplica', cond='cantidad.indemnizacion_vacacional + liq_dias_vacaciones_vencidas > 0', note='BSO-5 · Días sin gozar de periodos vencidos; entra como incidencia pendiente de visto bueno para revisión de RRHH (no alcanza a quien decidió no gozarlas: por validar). LIQ-1 · En la liquidación toma los días vencidos del libro de vacaciones al cese.', orden=17),
 cp('indemnizacion_despido', 'Indemnización por despido', 'earning', 'formula', [], 'segun_regimen', rem=False, sunat='0501', ok=True, params=['indemnizacion_dias_por_anio', 'indemnizacion_tope_dias', 'indemnizacion_plazo_fijo_dias_por_mes', 'dias_base_mes', 'rmv', 'asignacion_familiar_pct_rmv', 'asignacion_familiar_aplica'], motor=RC_PE + ' / param.dias_base_mes * min(si(liq_plazo_fijo = 1, param.indemnizacion_plazo_fijo_dias_por_mes * (liq_meses_restantes + liq_dias_restantes / param.dias_base_mes), param.indemnizacion_dias_por_anio * (liq_meses_servicio / 12 + liq_dias_servicio / (12 * param.dias_base_mes))), param.indemnizacion_tope_dias)', cond='liq_indemnizacion = 1', note='LIQ-1 · RN-LIQ-03 · Solo si la liquidación indica que el motivo la genera (despido arbitrario) y fuera del periodo de prueba: remuneraciones diarias por año de servicios (o por mes que falta en el plazo fijo) con el tope del régimen de la relación. Por validar con el asesor legal.', orden=40, procesos=['settlement'], reg=REG_GENERALES + ['pe_agrario']),
 cp('afp_aporte', 'Aporte obligatorio AFP', 'employee_contribution', 'formula', [], 'base_pension * param(afp_aporte_obligatorio_pct) / 100', sunat='0608', params=['afp_aporte_obligatorio_pct'], ok=True, motor='base.pension * param.afp_aporte_obligatorio_pct / 100', cond='sistema_pension = "afp"', orden=100),
 cp('afp_comision', 'Comisión AFP', 'employee_contribution', 'formula', [], 'base_pension * tasa_afp(comision)', sunat='0601', params=['afp_comision_flujo_pct', 'afp_comision_mixta_pct'], ok=True, motor='si(afp_comision_tipo = "mixed", base.pension * param.afp_comision_mixta_pct / 100, base.pension * param.afp_comision_flujo_pct / 100)', cond='sistema_pension = "afp"', orden=100),
 cp('afp_prima', 'Prima de seguro AFP', 'employee_contribution', 'formula', [], 'min(base_pension, param(afp_remuneracion_maxima_asegurable)) * tasa_afp(prima)', sunat='0606', params=['afp_prima_seguro_pct', 'afp_remuneracion_maxima_asegurable'], ok=True, motor='min(base.pension, param.afp_remuneracion_maxima_asegurable) * param.afp_prima_seguro_pct / 100', cond='sistema_pension = "afp"', orden=100),
 cp('onp_aporte', 'Aporte ONP', 'employee_contribution', 'formula', [], 'base_pension * param(onp_aporte_pct) / 100', sunat='0607', params=['onp_aporte_pct'], ok=True, motor='base.pension * param.onp_aporte_pct / 100', cond='sistema_pension = "onp"', orden=100),
 cp('renta_quinta', 'Retención de renta de quinta categoría', 'tax', 'formula', [], 'retencion_quinta(proyeccion_anual, param(uit), param(quinta_deduccion_uit), param(quinta_escala))', sunat='0605', params=['uit', 'quinta_deduccion_uit', 'quinta_escala'], ok=True, procesos=['regular', 'special', 'settlement', 'gratification', 'profit_sharing']),
 cp('essalud', 'Aporte EsSalud', 'employer_contribution', 'formula', [], 'max(base_essalud, param(rmv)) * param(essalud_aporte_pct) / 100', note='CPT-7 · El código de la serie 0800 de la Tabla 22 (aportes del empleador) no se pudo leer en la revisión del 01-10-2025: se carga cuando el especialista lo coteje (docs/18 §3.2). NOM-11 · En la planilla semanal de construcción civil la base mínima mensual (RMV) no se aplica a cada semana; su consolidación en el mes tributario queda por confirmar.', params=['essalud_aporte_pct', 'rmv'], motor='si(remuneracion_del_mes = 1 y dias_periodo >= 28, max(base.essalud, param.rmv), base.essalud) * param.essalud_aporte_pct / 100', cond='sistema_salud <> "sis"', orden=200, reg=REG_GENERALES + ['pe_construccion']),
 cp('essalud_credito_eps', 'Crédito por EPS contra el aporte de salud', 'employer_contribution', 'formula', [], '-(aporte_essalud * param(eps_credito_pct) / 100)', note='PER-6 · Resta del aporte de salud el crédito por EPS cuando el trabajador está en una EPS; porcentaje y tope por validar (Ley 26790).', params=['eps_credito_pct'], motor='0 - concepto.essalud * param.eps_credito_pct / 100', cond='sistema_salud = "eps"', orden=210),
 cp('sctr', 'Seguro complementario de trabajo de riesgo', 'employer_contribution', 'formula', [], 'base * tasa_poliza'),
 cp('vida_ley', 'Seguro de vida de ley', 'employer_contribution', 'formula', [], 'base * tasa_poliza'),
 cp('dscto_prestamo', 'Descuento de préstamo', 'deduction', 'input', []),
 cp('dscto_adelanto', 'Descuento de adelanto', 'deduction', 'input', [], sunat='0701', ok=True),
 cp('dscto_judicial', 'Retención judicial', 'deduction', 'formula', [], 'segun_mandato', sunat='0703', ok=True),
 cp('cuota_sindical', 'Cuota sindical', 'deduction', 'formula', [], 'segun_sindicato', sunat='0702', ok=True),
 cp('tardanzas', 'Descuento por tardanzas', 'deduction', 'formula', [], 'valor_minuto * minutos_tardanza', sunat='0704', ok=True),
 cp('faltas', 'Descuento por faltas injustificadas', 'deduction', 'formula', [], 'valor_dia * dias_falta', sunat='0705', ok=True),
 cp('dscto_beneficio', 'Descuento por beneficio (copago del trabajador)', 'deduction', 'input', [], note='BNF-5 · Copago aceptado por el trabajador al inscribirse (RN-BNF-02). Código PLAME por validar.'),
 cp('aporte_beneficio', 'Beneficio otorgado por la empresa', 'earning', 'input', [], rem=False, note='BNF-5 · RN-BNF-05: por defecto no remunerativo; si el beneficio es remunerativo se usa un concepto con sus afectaciones (M-CPT). Afectaciones y código PLAME por validar.'),
 cp('eps_copago', 'Aporte del trabajador al plan de salud', 'deduction', 'input', []),
 cp('prov_cts', 'Provisión de CTS', 'provision', 'formula', [], 'provision_mensual(cts)'),
 cp('prov_gratificacion', 'Provisión de gratificaciones', 'provision', 'formula', [], 'provision_mensual(gratificacion)'),
 cp('prov_vacaciones', 'Provisión de vacaciones', 'provision', 'formula', [], 'provision_mensual(vacaciones)'),
 # ---- Devolución de quinta y bonificación proporcional (docs/18 §2.7 y §3.2)
 cp('renta_quinta_devolucion', 'Devolución de retención en exceso de quinta categoría', 'earning', 'formula', [], 'exceso_quinta(libro_de_retenciones)', rem=False, sunat='0928', ok=True, note='No es ingreso: devuelve una retención. Ver docs/18 §2.7.'),
 cp('bonif_extraordinaria_trunca', 'Bonificación extraordinaria proporcional', 'earning', 'formula', ['quinta'], 'gratificacion_trunca * param(gratificacion_bonificacion_extraordinaria_pct) / 100', rem=False, sunat='0313', ok=True, proy='gratification', params=['gratificacion_bonificacion_extraordinaria_pct', 'gratificacion_bonificacion_extraordinaria_eps_pct'], motor='si(sistema_salud = "eps", concepto.gratificacion_trunca * param.gratificacion_bonificacion_extraordinaria_eps_pct / 100, concepto.gratificacion_trunca * param.gratificacion_bonificacion_extraordinaria_pct / 100)', note='LIQ-1 · Proporcional a la gratificación trunca; para afiliados a EPS usa su propio porcentaje (por validar).', orden=60, procesos=['settlement'], reg=REG_GENERALES + ['pe_agrario']),
 # ---- Construcción civil (docs/18 §4.3 y §4.5) · NOM-11. Jornal y bonificaciones de la tabla salarial vigente al fin de
 # cada tramo (el periodo semanal se parte en tramos por cambio de categoría o de tabla: RN-PE-CC-02 y 03). Los días son
 # los efectivamente laborados del tramo; las bonificaciones por condición se pagan por los días del parte diario de
 # obra, que entra como incidencia del concepto con su cantidad de días (RN-PE-CC-10). Afectaciones por confirmar.
 cp('cc_jornal', 'Jornal básico (construcción civil)', 'earning', 'formula', ALL, 'suma_dias(param(cc_jornal_basico)[categoria])', sunat='0121', ok=True, reg=['pe_construccion'], proy='ordinary', params=['cc_jornal_basico'], motor='param.cc_jornal_basico[cc_categoria] * dias_laborados', cond='dias_laborados > 0', orden=10),
 cp('cc_dominical', 'Dominical (construcción civil)', 'earning', 'formula', ALL, 'suma_dias(param(cc_jornal_basico)[categoria]) / 6', sunat='0115', ok=True, reg=['pe_construccion'], proy='ordinary', params=['cc_jornal_basico'], motor='concepto.cc_jornal / 6', note='RN-PE-CC-04 · Un sexto del jornal por día laborado: seis días dan el dominical completo.', orden=11),
 cp('cc_buc', 'Bonificación unificada de construcción', 'earning', 'formula', [], 'cc_jornal * param(cc_buc_pct)[categoria] / 100', sunat='0311', ok=True, reg=['pe_construccion'], params=['cc_buc_pct'], motor='concepto.cc_jornal * param.cc_buc_pct[cc_categoria] / 100', note='Afectaciones por confirmar.', orden=12),
 cp('cc_movilidad', 'Movilidad por día laborado (construcción civil)', 'earning', 'formula', [], 'dias * param(cc_movilidad_dia)', rem=False, reg=['pe_construccion'], params=['cc_movilidad_dia'], motor='dias_laborados * param.cc_movilidad_dia', cond='dias_laborados > 0', orden=13),
 cp('cc_escolar', 'Asignación escolar (construcción civil)', 'earning', 'formula', [], 'hijos_con_sustento * cc_jornal * param(cc_asignacion_escolar_jornales_anio) / 360', sunat='0211', ok=True, reg=['pe_construccion'], params=['cc_asignacion_escolar_jornales_anio', 'cc_asignacion_escolar_edad_max'], motor='hijos_asignacion_escolar * concepto.cc_jornal * param.cc_asignacion_escolar_jornales_anio / 360', cond='hijos_asignacion_escolar > 0', note='RN-PE-CC-07 · Devengo diario por hijo con sustento de estudios vigente y edad dentro del máximo; el pago en oportunidad única (cc_asignacion_escolar_modo) queda por confirmar. Afectaciones por confirmar.', orden=14),
 cp('cc_altura', 'Bonificación por altura', 'earning', 'formula', [], 'jornal_dias_en_altura * param(cc_altura_pct) / 100', sunat='0303', ok=True, reg=['pe_construccion'], params=['cc_altura_pct', 'cc_jornal_basico'], motor='param.cc_jornal_basico[cc_categoria] * cantidad.cc_altura * param.cc_altura_pct / 100', cond='cantidad.cc_altura > 0', note='Días del parte diario de obra. Afectaciones por confirmar.', orden=15),
 cp('cc_agua', 'Bonificación por contacto directo con agua', 'earning', 'formula', [], 'jornal_dias_con_agua * param(cc_contacto_agua_pct) / 100', sunat='0310', ok=True, reg=['pe_construccion'], params=['cc_contacto_agua_pct', 'cc_jornal_basico'], motor='param.cc_jornal_basico[cc_categoria] * cantidad.cc_agua * param.cc_contacto_agua_pct / 100', cond='cantidad.cc_agua > 0', note='Días del parte diario de obra. Afectaciones por confirmar.', orden=15),
 cp('cc_nocturno', 'Bonificación por trabajo nocturno (construcción civil)', 'earning', 'formula', [], 'jornal_dias_nocturnos * param(cc_nocturno_pct) / 100', sunat='0309', ok=True, reg=['pe_construccion'], params=['cc_nocturno_pct', 'cc_jornal_basico'], motor='param.cc_jornal_basico[cc_categoria] * cantidad.cc_nocturno * param.cc_nocturno_pct / 100', cond='cantidad.cc_nocturno > 0', note='Porcentaje por confirmar: sin valor, bloquea el cierre de quien tenga días nocturnos.', orden=15),
 cp('cc_altas_temperaturas', 'Bonificación por altas temperaturas', 'earning', 'formula', [], 'dias_asfalto * param(cc_altas_temperaturas_dia)', reg=['pe_construccion'], params=['cc_altas_temperaturas_dia'], motor='cantidad.cc_altas_temperaturas * param.cc_altas_temperaturas_dia', cond='cantidad.cc_altas_temperaturas > 0', orden=15),
 cp('cc_altitud', 'Bonificación por altitud', 'earning', 'formula', [], 'dias_altitud * param(cc_altitud)', reg=['pe_construccion'], params=['cc_altitud'], motor='cantidad.cc_altitud * param.cc_altitud', cond='cantidad.cc_altitud > 0', note='No verificada: sin valor, bloquea el cierre de quien tenga días en altitud.', orden=15),
 cp('cc_bae', 'Bonificación por alta especialización', 'earning', 'formula', [], 'cc_jornal * param(cc_bae_pct)[especialidad] / 100', reg=['pe_construccion'], params=['cc_bae_pct'], motor='concepto.cc_jornal * param.cc_bae_pct[cc_especialidad] / 100', cond='cc_especialidad <> ""', note='Porcentajes por especialidad por confirmar: sin valor, bloquea el cierre de los operarios con especialidad.', orden=16),
 cp('cc_gratificacion', 'Gratificación de construcción civil', 'earning', 'formula', ['quinta'], 'param(cc_gratificacion_jornales) * param(cc_jornal_basico)[categoria] * meses / fracciones', sunat='0406', ok=True, reg=['pe_construccion'], proy='gratification', params=['cc_gratificacion_jornales', 'cc_gratificacion_fracciones', 'cc_jornal_basico'], motor='param.cc_gratificacion_jornales * param.cc_jornal_basico[cc_categoria] * cc_meses_gratificacion / param.cc_gratificacion_fracciones[cc_mes_gratificacion]', cond='cc_meses_gratificacion > 0', note='RN-PE-CC-08 · Sétimos (enero-julio) o quintos (agosto-diciembre) por mes laborado; al cese o fin de obra, la parte proporcional.', orden=50, procesos=['gratification', 'settlement']),
 cp('cc_comp_vacacional', 'Compensación vacacional (construcción civil)', 'earning', 'formula', [], 'cc_jornal * param(cc_vacaciones_pct) / 100', reg=['pe_construccion'], params=['cc_vacaciones_pct'], motor='concepto.cc_jornal * param.cc_vacaciones_pct / 100', note='RN-PE-CC-09 · Se devenga cada semana; la oportunidad de pago (cc_liquidacion_modo) queda por confirmar.', orden=20),
 cp('cc_comp_tiempo_servicios', 'Compensación por tiempo de servicios (construcción civil)', 'benefit', 'formula', [], 'cc_jornal * param(cc_compensacion_pct) / 100', rem=False, sunat='0904', ok=True, reg=['pe_construccion'], params=['cc_compensacion_pct'], motor='concepto.cc_jornal * param.cc_compensacion_pct / 100', note='RN-PE-CC-09 · 12 % de CTS más 3 % sustitutorio de utilidades, sobre los jornales básicos; oportunidad de pago por confirmar.', orden=20),
 cp('cc_conafovicer', 'CONAFOVICER', 'employee_contribution', 'formula', [], 'base_conafovicer * param(cc_conafovicer_pct) / 100', sunat='0602', ok=True, reg=['pe_construccion'], params=['cc_conafovicer_pct'], motor='concepto.cc_jornal * param.cc_conafovicer_pct / 100', note='RN-PE-CC-11 · Base: jornal básico percibido (por confirmar).', orden=100),
 # ---- Agrario (docs/18 §4.4 y §4.5) · NOM-12. La remuneración diaria se declara en tres componentes (RN-PE-AGR-03);
 # con la opción semestral (RN-PE-AGR-02) la gratificación y la CTS van por los procesos del régimen general.
 cp('agr_rb', 'Remuneración básica agraria', 'earning', 'formula', ALL, 'rb_mensual * dias / 30', sunat='0121', ok=True, reg=['pe_agrario'], proy='ordinary', motor='sueldo_tramos - sueldo / dias_base * (dias_sin_goce + dias_subsidio + dias_vacaciones)', cond='remuneracion_del_mes = 1', orden=10),
 cp('agr_gratif_pror', 'Gratificación prorrateada (agrario)', 'earning', 'formula', ['quinta'], 'agr_rb * param(agr_gratificacion_pct) / 100', sunat='0406', ok=True, reg=['pe_agrario'], proy='ordinary', params=['agr_gratificacion_pct'], motor='concepto.agr_rb * param.agr_gratificacion_pct / 100', cond='beneficios_prorrateados', note='Solo con opción de prorrateo. Afectaciones por confirmar.', orden=11),
 cp('agr_cts_pror', 'CTS prorrateada (agrario)', 'benefit', 'formula', [], 'agr_rb * param(agr_cts_pct) / 100', rem=False, sunat='0904', ok=True, reg=['pe_agrario'], params=['agr_cts_pct'], motor='concepto.agr_rb * param.agr_cts_pct / 100', cond='beneficios_prorrateados', note='Solo con opción de prorrateo. Afectaciones por confirmar.', orden=12),
 cp('agr_beta', 'Bonificación especial por trabajo agrario (BETA)', 'earning', 'formula', [], 'param(rmv) * param(agr_beta_pct_rmv) / 100 * dias / 30', rem=False, sunat='0314', ok=True, reg=['pe_agrario'], params=['rmv', 'agr_beta_pct_rmv'], motor='param.rmv * param.agr_beta_pct_rmv / 100 * (dias_relacion - dias_sin_goce - dias_subsidio) / dias_base', cond='remuneracion_del_mes = 1', note='RN-PE-AGR-04 · No remunerativa: fuera de toda base. Tratamiento en quinta por confirmar.', orden=13),
 cp('agr_essalud', 'Aporte a EsSalud (agrario)', 'employer_contribution', 'formula', [], 'base_essalud * param(agr_essalud_pct)[tramo]', reg=['pe_agrario'], params=['agr_essalud_pct', 'agr_essalud_tramo_a_trabajadores', 'agr_essalud_tramo_a_ventas_uit'], motor='base.essalud * param.agr_essalud_pct[agr_tramo_essalud] / 100', cond='sistema_salud <> "sis"', note='RN-PE-AGR-06 · Tasa del tramo de la razón social (dotación y ventas en UIT del ejercicio anterior).', orden=200),
]

assert all(p[1] in {m[0] for m in MODULES} for p in PARAMS)


# CUM-1 · Catálogo de obligaciones laborales del Perú (compliance_obligation_templates). La regla de aplicabilidad
# (applicability_rule) dice cómo se evalúa: «data» con su evaluador o «evidence» (solo con evidencia cargada), y el
# parámetro legal del umbral cuando la obligación depende del tamaño de la empresa (RN-CUM-01). Los umbrales son
# parámetros legales con vigencia; aquí no hay números.
OBLIGACIONES_PE = [
    # código, nombre, base legal, periodicidad, regla, evidencia esperada, módulo
    # SST-11 · RN-SST-17 · La evalúa el control mensual de sesiones del comité (módulo SST), no el tablero.
    ('sst_monthly_session', 'Sesión ordinaria mensual del comité de SST', 'DS 005-2012-TR (por validar)', 'monthly',
     {'requires': 'sst_committee'}, 'Acta de la sesión firmada por los asistentes', 'sst'),
    ('sst_committee', 'Comité o supervisor de seguridad y salud en el trabajo', 'Ley 29783 art. 29; DS 005-2012-TR art. 38-39', 'continuous',
     {'kind': 'data', 'evaluator': 'sst_committee', 'threshold_parameter': 'sst_comite_minimo_trabajadores'}, 'Acta de instalación y mandato vigente del comité o del supervisor.', 'compliance'),
    ('sst_regulations', 'Reglamento interno de seguridad y salud en el trabajo', 'Ley 29783 art. 34', 'continuous',
     {'kind': 'evidence', 'threshold_parameter': 'sst_comite_minimo_trabajadores'}, 'Reglamento aprobado por el comité y entregado al personal.', 'compliance'),
    ('sst_records', 'Registros obligatorios de seguridad y salud', 'Ley 29783 art. 28; DS 005-2012-TR art. 33', 'continuous',
     {'kind': 'evidence'}, 'Registros de accidentes, exámenes, inspecciones, capacitaciones, equipos y auditorías al día.', 'compliance'),
    ('harassment_committee', 'Comité de intervención o delegado frente al hostigamiento sexual', 'Ley 27942; DS 014-2019-MIMP', 'continuous',
     {'kind': 'data', 'evaluator': 'harassment_committee'}, 'Acta de elección y conformación vigente.', 'compliance'),
    ('salary_policy', 'Política salarial y cuadro de categorías y funciones', 'Ley 30709; DS 002-2018-TR', 'continuous',
     {'kind': 'data', 'evaluator': 'salary_policy'}, 'Política publicada y comunicada al personal.', 'compliance'),
    ('life_insurance', 'Seguro de vida de ley para todo trabajador', 'DLeg 688', 'continuous',
     {'kind': 'data', 'evaluator': 'life_insurance'}, 'Póliza vigente con todos los trabajadores incluidos desde su primer día.', 'compliance'),
    ('life_insurance_registration', 'Registro de la póliza de vida de ley ante la autoridad', 'DS 009-2020-TR', 'on_event',
     {'kind': 'data', 'evaluator': 'life_insurance_registration', 'deadline_parameter': 'vida_ley_registro_poliza_dias'}, 'Constancia de registro de la póliza.', 'compliance'),
    ('sctr', 'Seguro complementario de trabajo de riesgo (salud y pensión)', 'Ley 26790; DS 003-98-SA', 'continuous',
     {'kind': 'data', 'evaluator': 'sctr'}, 'Pólizas de salud y pensión vigentes para los trabajadores de puestos o sedes de riesgo.', 'compliance'),
    ('disability_quota', 'Cuota de empleo de personas con discapacidad', 'Ley 29973 art. 49', 'annual',
     {'kind': 'data', 'evaluator': 'disability_quota', 'threshold_parameter': 'discapacidad_cuota_minimo_trabajadores', 'rate_parameter': 'discapacidad_cuota_pct'}, 'Personas con discapacidad registradas con consentimiento o constancia de convocatorias y ajustes.', 'compliance'),
    ('lactation_room', 'Lactario por centro de trabajo', 'Ley 29896; DS 001-2016-MIMP', 'continuous',
     {'kind': 'data', 'evaluator': 'lactation_room', 'threshold_parameter': 'lactario_minimo_mujeres_edad_fertil'}, 'Constancia de implementación del lactario en la sede.', 'compliance'),
    ('t_registro', 'T-Registro al día (altas, bajas y modificaciones)', 'DS 018-2007-TR', 'continuous',
     {'kind': 'evidence'}, 'Constancias de alta y baja presentadas dentro del plazo.', 'compliance'),
    ('attendance_register', 'Registro de control de asistencia', 'DS 004-2006-TR', 'continuous',
     {'kind': 'evidence'}, 'Registro de asistencia del periodo disponible para la inspección.', 'compliance'),
    ('internal_work_regulations', 'Reglamento interno de trabajo', 'DS 039-91-TR', 'continuous',
     {'kind': 'evidence', 'threshold_parameter': 'rit_minimo_trabajadores'}, 'Reglamento aprobado y entregado al personal.', 'compliance'),
]


# ANA-2 · Catálogo de indicadores: una fórmula única publicada por indicador (RN-ANA-04). Cada módulo registra
# los suyos; un indicador de un módulo no contratado no aparece (RN-ANA-07). Se calculan sobre la capa analítica.
# código, módulo, unidad, categoría, permiso adicional (sensible) o None, nombre, fórmula, fuente
METRICS = [
 ('headcount', 'core', 'count', 'workforce', None, 'Dotación', 'Relaciones laborales de tipo trabajador vigentes al cierre del periodo (último día del mes o hoy). No cuenta practicantes ni locadores (RN-ANA-08).', 'Foto de cierre de la capa analítica (employments y asignación vigente a la fecha).'),
 ('average_headcount', 'core', 'count', 'workforce', None, 'Dotación promedio', 'Promedio de la dotación al cierre del mes anterior al periodo y al cierre de cada mes del periodo.', 'Fotos de cierre de mes de la capa analítica.'),
 ('hires', 'core', 'count', 'workforce', None, 'Altas', 'Relaciones laborales de tipo trabajador con fecha de ingreso dentro del periodo.', 'employments.hire_date.'),
 ('terminations', 'core', 'count', 'workforce', None, 'Bajas', 'Relaciones laborales de tipo trabajador con fecha de cese dentro del periodo.', 'employments.termination_date.'),
 ('turnover_rate', 'core', 'pct', 'workforce', None, 'Rotación', 'Bajas del periodo ÷ dotación promedio del periodo × 100 (RN-ANA-04).', 'Bajas y fotos de cierre de mes de la capa analítica.'),
 ('avg_tenure_years', 'core', 'years', 'workforce', None, 'Antigüedad promedio', 'Promedio de años desde la fecha de ingreso hasta el cierre del periodo, de la dotación al cierre.', 'Foto de cierre de la capa analítica.'),
 ('trainees_headcount', 'core', 'count', 'workforce', None, 'Practicantes', 'Practicantes y aprendices vigentes al cierre del periodo; se reportan aparte de la dotación (RN-ANA-08).', 'Foto de cierre de la capa analítica.'),
 ('promotions', 'core', 'count', 'mobility', None, 'Promociones', 'Movimientos de personal de tipo promoción aplicados con fecha efectiva dentro del periodo.', 'personnel_actions (kind promotion, aplicado).'),
 ('transfers', 'core', 'count', 'mobility', None, 'Traslados', 'Movimientos de personal de tipo traslado aplicados con fecha efectiva dentro del periodo.', 'personnel_actions (kind transfer, aplicado).'),
 ('internal_mobility_rate', 'core', 'pct', 'mobility', None, 'Movilidad interna', '(Promociones + traslados del periodo) ÷ dotación promedio del periodo × 100.', 'Movimientos de personal y fotos de cierre de mes.'),
 ('absence_days', 'time_off', 'days', 'time', None, 'Días de ausencia', 'Suma de días de las ausencias aprobadas o en curso que empiezan dentro del periodo.', 'absence_requests.'),
 ('absence_days_per_employee', 'time_off', 'days', 'time', None, 'Ausentismo por persona', 'Días de ausencia del periodo ÷ dotación promedio del periodo.', 'absence_requests y fotos de cierre de mes.'),
 ('late_days', 'attendance', 'count', 'time', None, 'Tardanzas', 'Días del periodo con minutos de tardanza mayores que cero.', 'attendance_days.late_minutes.'),
 ('overtime_hours', 'attendance', 'hours', 'time', None, 'Horas extra', 'Suma de minutos de sobretiempo del periodo ÷ 60.', 'attendance_days.overtime_minutes.'),
 ('labor_cost', 'payroll', 'money', 'cost', 'analytics.metrics.labor_cost.view', 'Costo laboral', 'Ingresos brutos + aportes del empleador de las boletas no anuladas de periodos que terminan dentro del periodo, por moneda.', 'payslips (gross_amount, employer_contributions).'),
 ('salary_distribution', 'core', 'distribution', 'cost', 'analytics.metrics.labor_cost.view', 'Distribución salarial', 'Cuartiles y mediana del sueldo base vigente al cierre, por moneda; solo agregado y con el mínimo de confidencialidad (RN-ANA-03).', 'employment_compensations vigente al cierre (capa analítica).'),
 ('training_completions', 'learning', 'count', 'talent', None, 'Capacitaciones completadas', 'Inscripciones completadas dentro del periodo.', 'enrollments.completed_at.'),
 ('sst_accidents', 'sst', 'count', 'sst', None, 'Accidentes de trabajo', 'Accidentes de trabajo ocurridos dentro del periodo, por empresa y sede.', 'sst_incidents (kind work_accident).'),
 ('open_requisitions', 'recruiting', 'count', 'recruiting', None, 'Vacantes abiertas', 'Vacantes abiertas o en pausa al cierre del periodo.', 'job_requisitions (opened_at, closed_at).'),
 ('requisitions_filled', 'recruiting', 'count', 'recruiting', None, 'Vacantes cubiertas', 'Vacantes cubiertas con fecha de cierre dentro del periodo.', 'job_requisitions (status filled).'),
 ('time_to_fill_days', 'recruiting', 'days', 'recruiting', None, 'Tiempo de cobertura', 'Promedio de días entre la apertura y el cierre de las vacantes cubiertas dentro del periodo (mismo criterio que ATS-9).', 'job_requisitions (opened_at, closed_at).'),
 ('diversity_sex', 'core', 'distribution', 'diversity', 'analytics.metrics.diversity.view', 'Diversidad por sexo', 'Distribución de la dotación al cierre por sexo registrado; solo agregado, con el mínimo de confidencialidad y donde la bandera analytics_diversity lo permite (RN-ANA-06).', 'people.sex (capa analítica).'),
 ('diversity_age', 'core', 'distribution', 'diversity', 'analytics.metrics.diversity.view', 'Diversidad por edad', 'Distribución de la dotación al cierre por tramo de edad (menos de 30, 30 a 44, 45 a 59, 60 o más); solo agregado y con el mínimo de confidencialidad (RN-ANA-06).', 'people.birth_date (año, capa analítica).'),
]

# INT-1 · Catálogo de conectores. Todos tienen adaptador falso (RN-INT-05); el proveedor real se registra en la
# configuración de la API (integrations.connectors) sin tocar a quien lo usa. config_schema declara los campos de
# configuración y credenciales (secret: se cifra y no vuelve por la API), qué datos lee y escribe y los recursos que
# sincroniza. Los nombres de proveedor son referencias de catálogo: la conexión real se valida con cada proveedor.
def _cx(fields, reads, writes, resources):
    return {'fields': [dict(key=k, label=l, secret=sec, required=req) for k, l, sec, req in fields], 'reads': reads, 'writes': writes, 'resources': resources}
_API = [('base_url', 'URL de la API', False, True), ('api_key', 'Clave de API', True, True)]
_ERP = _cx(_API + [('company_code', 'Código de empresa en el ERP', False, False)], ['plan de cuentas', 'centros de costo', 'respuesta del asiento'], ['asientos de planilla y gastos'], ['accounts', 'cost_centers'])
_BANK = _cx([('client_id', 'Identificador del cliente', False, True), ('client_secret', 'Secreto del cliente', True, True), ('debit_account', 'Cuenta de cargo', False, True)], ['resultado del pago por abono'], ['lotes de pago (cuenta, monto y titular)'], ['payment_results'])
_BIO = _cx([('host', 'Dirección del reloj o del servidor del fabricante', False, True), ('port', 'Puerto', False, False), ('comm_key', 'Clave de comunicación', True, False)], ['marcaciones'], ['trabajadores habilitados en el reloj (código y nombre)'], ['workers', 'punches'])
_CAL = _cx([('tenant_domain', 'Dominio de la organización en el proveedor', False, True), ('client_id', 'Identificador de la aplicación', False, True), ('client_secret', 'Secreto de la aplicación', True, True)], ['disponibilidad'], ['entrevistas, reuniones 1:1, capacitaciones y bloqueos por ausencia'], [])
_ATS = _cx(_API, ['resultado de la evaluación o verificación'], ['datos del candidato necesarios para la evaluación'], ['assessment_results'])
_LMS = _cx(_API, ['catálogo de cursos', 'avance y finalización'], ['inscripciones (correo y nombre del colaborador)'], ['course_catalog', 'enrollments', 'course_completions'])
INTEGRATION_CONNECTORS = [
    ('sap_business_one', 'SAP Business One', 'erp', _ERP), ('odoo', 'Odoo', 'erp', _ERP),
    ('contabilidad_api', 'Sistema contable por API', 'accounting', _ERP),
    ('bcp_conexion_directa', 'BCP · conexión directa', 'bank', _BANK), ('bbva_conexion_directa', 'BBVA · conexión directa', 'bank', _BANK),
    ('interbank_conexion_directa', 'Interbank · conexión directa', 'bank', _BANK),
    ('zkteco', 'ZKTeco', 'biometric', _BIO), ('hikvision', 'Hikvision', 'biometric', _BIO), ('suprema', 'Suprema', 'biometric', _BIO), ('anviz', 'Anviz', 'biometric', _BIO),
    ('google_calendar', 'Google Calendar', 'calendar', _CAL), ('microsoft_365', 'Microsoft 365 (Outlook)', 'calendar', _CAL),
    ('evaluaciones_psicometricas', 'Evaluaciones psicométricas', 'ats', _ATS), ('verificacion_antecedentes', 'Verificación de antecedentes', 'ats', _ATS),
    ('catalogo_cursos_externo', 'Catálogo de cursos externo', 'lms', _LMS),
]

