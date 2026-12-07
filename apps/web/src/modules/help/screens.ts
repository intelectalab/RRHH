/**
 * AYU-3 · Clave de ayuda de cada pantalla por su ruta. Las claves son las de apps/api/resources/help/screens.json
 * (módulo y permisos que permiten abrirla); una prueba exige que ambas listas coincidan y que toda pantalla del
 * menú tenga su clave. La ruta más larga que coincide gana: /personas/colaboradores/123 → people.employees.
 */
export const HELP_SCREENS: ReadonlyArray<{ route: string; key: string }> = [
  { route: '/', key: 'home' },
  { route: '/pendientes', key: 'inbox' },
  { route: '/notificaciones', key: 'notifications' },
  { route: '/aprobaciones', key: 'approvals' },
  { route: '/tareas', key: 'tasks' },
  { route: '/exportaciones', key: 'exports' },
  { route: '/calendario', key: 'calendar' },
  { route: '/cuenta/seguridad', key: 'account.security' },
  { route: '/cuenta/notificaciones', key: 'account.notifications' },
  { route: '/configuracion', key: 'settings' },
  { route: '/configuracion/ayuda', key: 'settings.help' },
  { route: '/configuracion/asistente', key: 'settings.ai_assistant' },
  { route: '/configuracion/constructor', key: 'settings.flow_builder' },
  { route: '/primeros-pasos', key: 'setup' },
  { route: '/organizacion', key: 'org' },
  { route: '/organizacion/empresas', key: 'org.companies' },
  { route: '/organizacion/posiciones', key: 'org.positions' },
  { route: '/organizacion/dotacion', key: 'org.positions' },
  { route: '/organizacion/escenarios', key: 'org.scenarios' },
  { route: '/organizacion/solicitudes-de-posicion', key: 'org.positions' },
  { route: '/personas/colaboradores', key: 'people.employees' },
  { route: '/personas/directorio', key: 'people.directory' },
  { route: '/personas/organigrama', key: 'people.org_chart' },
  { route: '/personas/contratos', key: 'people.contracts' },
  { route: '/personas/movimientos', key: 'people.movements' },
  { route: '/personas/cambios-de-datos', key: 'people.changes' },
  { route: '/personas/constancias', key: 'people.certificates' },
  { route: '/personas/teletrabajo', key: 'people.remote_work' },
  { route: '/personas/renovaciones', key: 'people.renewal_batches' },
  { route: '/documentos/firmas', key: 'documents.signatures' },
  { route: '/mi/firmas', key: 'portal.signatures' },
  { route: '/personas/solicitudes', key: 'people.requests' },
  { route: '/mi-equipo', key: 'my_team' },
  { route: '/documentos/vencimientos', key: 'documents.expiry' },
  { route: '/documentos/solicitudes', key: 'documents.requests' },
  { route: '/documentos/plantillas', key: 'documents.templates' },
  { route: '/tiempo/vacaciones', key: 'time.vacations' },
  { route: '/tiempo/vacaciones/programacion', key: 'time.vacation_planning' },
  { route: '/tiempo/vacaciones/acuerdos', key: 'time.vacation_agreements' },
  { route: '/tiempo/ausencias', key: 'time.absences' },
  { route: '/tiempo/subsidios', key: 'time.subsidies' },
  { route: '/tiempo/marcaciones', key: 'time.punches' },
  { route: '/tiempo/dispositivos', key: 'time.punch_devices' },
  { route: '/tiempo/resumen-periodo', key: 'time.period_summary' },
  { route: '/tiempo/turnos', key: 'time.shifts' },
  { route: '/tiempo/horarios', key: 'time.schedules' },
  { route: '/tiempo/politicas', key: 'time.time_policies' },
  { route: '/mi/horario', key: 'portal.schedule' },
  { route: '/nomina/periodos', key: 'payroll.periods' },
  { route: '/nomina/conceptos', key: 'payroll.concepts' },
  { route: '/nomina/parametros', key: 'payroll.legal_parameters' },
  { route: '/nomina/calculos', key: 'payroll.runs' },
  { route: '/nomina/revision', key: 'payroll.review' },
  { route: '/nomina/pagos', key: 'payroll.payments' },
  { route: '/nomina/boletas', key: 'payroll.payslips' },
  { route: '/nomina/beneficios', key: 'payroll.benefits' },
  { route: '/nomina/liquidaciones', key: 'payroll.settlements' },
  { route: '/nomina/micro-pequena-empresa', key: 'payroll.small_business' },
  { route: '/nomina/construccion-civil', key: 'payroll.construction' },
  { route: '/nomina/regimen-agrario', key: 'payroll.agrarian' },
  { route: '/nomina/retenciones-quinta', key: 'payroll.fifth_ledger' },
  { route: '/nomina/paralelo', key: 'payroll.parallel' },
  { route: '/nomina/obligaciones', key: 'payroll.obligations' },
  { route: '/nomina/contabilidad', key: 'payroll.accounting' },
  { route: '/nomina/prestamos', key: 'payroll.loans' },
  { route: '/nomina/declaraciones', key: 'payroll.declarations' },
  { route: '/nomina/bitacora-declaraciones', key: 'payroll.declaration_log' },
  { route: '/nomina/registro-laboral', key: 'payroll.registry_profiles' },
  { route: '/nomina/devoluciones-quinta', key: 'payroll.fifth_refunds' },
  { route: '/mi', key: 'portal.home' },
  { route: '/mi/documentos', key: 'portal.documents' },
  { route: '/mi/boletas', key: 'portal.payslips' },
  { route: '/mi/asistencia', key: 'portal.attendance' },
  { route: '/mi/rentas-otros-empleadores', key: 'portal.external_income' },
  { route: '/mi/perfil', key: 'portal.profile' },
  { route: '/mi/solicitudes', key: 'portal.requests' },
]

/** Clave de ayuda de la pantalla abierta, o null si la ruta no tiene ayuda propia. */
export function helpScreenFor(pathname: string): string | null {
  const path = pathname.split('?')[0].replace(/\/+$/, '') || '/'
  let best: { route: string; key: string } | null = null
  for (const s of HELP_SCREENS) {
    const match = s.route === '/' ? path === '/' : path === s.route || path.startsWith(`${s.route}/`)
    if (match && (best === null || s.route.length > best.route.length)) best = s
  }
  return best?.key ?? null
}
