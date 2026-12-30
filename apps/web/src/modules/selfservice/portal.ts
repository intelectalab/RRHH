import type { ChangeField } from '@/modules/people/profile/types'
import type { HomeCard } from './types'

/** Destinos de la barra inferior del portal (mobile-first: 4–5 destinos). */
export const PORTAL_NAV: ReadonlyArray<{ href: string; key: string; icon: 'home' | 'calendar' | 'file' | 'user' | 'inbox' | 'checkSquare'; exact: boolean; permission: string | readonly string[] | null; module: string }> = [
  { href: '/mi', key: 'portal.nav_home', icon: 'home', exact: true, permission: null, module: 'core' },
  { href: '/tiempo/vacaciones', key: 'portal.nav_vacations', icon: 'calendar', exact: false, permission: 'time.vacation_requests.view', module: 'time_off' },
  { href: '/tiempo/ausencias', key: 'portal.nav_absences', icon: 'file', exact: false, permission: 'time.absences.view', module: 'time_off' },
  // TUR-6: mi horario publicado e intercambios con compañeros.
  { href: '/mi/horario', key: 'portal.nav_schedule', icon: 'calendar', exact: true, permission: 'time.shift_assignments.view', module: 'attendance' },
  // ASI-2 · ASI-4: marcar asistencia desde la web, QR y PIN del kiosko.
  { href: '/mi/asistencia', key: 'portal.nav_attendance', icon: 'checkSquare', exact: true, permission: 'time.punches.create', module: 'attendance' },
  // ESS-3 · ESS-4 · ESS-5: documentos y trámites (constancias y solicitudes a RRHH).
  { href: '/mi/documentos', key: 'portal.nav_documents', icon: 'file', exact: true, permission: 'documents.documents.view', module: 'core' },
  // BOL-2 · BOL-3: mis boletas de pago.
  { href: '/mi/boletas', key: 'portal.nav_payslips', icon: 'file', exact: true, permission: null, module: 'payroll' },
  // PRE-4: adelanto de sueldo sobre lo devengado.
  { href: '/mi/adelanto', key: 'portal.nav_advances', icon: 'file', exact: true, permission: 'payroll.salary_advances.create', module: 'advances' },
  // ATS-8: vacantes internas y referidos.
  { href: '/mi/vacantes-internas', key: 'portal.nav_internal_jobs', icon: 'file', exact: true, permission: 'recruiting.referrals.create', module: 'recruiting' },
  // DEC-9: declaración jurada de rentas de otros empleadores.
  { href: '/mi/rentas-otros-empleadores', key: 'portal.nav_external_income', icon: 'file', exact: true, permission: null, module: 'payroll' },
  // DOC-6: firmar desde el teléfono.
  { href: '/mi/firmas', key: 'portal.nav_signatures', icon: 'checkSquare', exact: true, permission: 'documents.signature_requests.sign', module: 'core' },
  // ONB-5: mi ingreso (avance, mis tareas e hitos de seguimiento).
  { href: '/mi/ingreso', key: 'portal.nav_onboarding', icon: 'checkSquare', exact: true, permission: 'onboarding.processes.complete_task', module: 'onboarding' },
  // OKR-4 · CMP-3: mis objetivos y mis habilidades.
  { href: '/mi/objetivos', key: 'portal.nav_objectives', icon: 'checkSquare', exact: true, permission: 'performance.objectives.view', module: 'performance' },
  { href: '/mi/habilidades', key: 'portal.nav_skills', icon: 'user', exact: true, permission: 'performance.skills.view', module: 'performance' },
  // LMS-2 · LMS-6: mis cursos y certificados.
  { href: '/mi/cursos', key: 'portal.nav_courses', icon: 'checkSquare', exact: true, permission: 'learning.enrollments.view', module: 'learning' },
  { href: '/mi/evaluaciones', key: 'portal.nav_reviews', icon: 'checkSquare', exact: true, permission: 'performance.reviews.view', module: 'performance' },
  // CAR-1 a CAR-4: mi plan de desarrollo, mis rutas y mis nominaciones comunicadas.
  { href: '/mi/desarrollo', key: 'portal.nav_development', icon: 'user', exact: true, permission: 'careers.development_plans.view', module: 'careers' },
  // ENC-3 · Encuestas a las que fui invitado (anónimas o no); cada una se responde una vez.
  { href: '/mi/encuestas', key: 'portal.nav_surveys', icon: 'checkSquare', exact: true, permission: 'engagement.surveys.respond', module: 'engagement' },
  { href: '/mi/descargos', key: 'portal.nav_defense', icon: 'checkSquare', exact: true, permission: 'discipline.cases.submit_defense', module: 'grievances' },
  // BNF-4: mis beneficios (inscribirme, mis solicitudes y cómo usarlos). REC-2 · REC-3: muro de reconocimientos.
  { href: '/mi/beneficios', key: 'portal.nav_benefits', icon: 'checkSquare', exact: true, permission: 'benefits.enrollments.view', module: 'benefits' },
  // SST-1 · SST-10: reportar incidentes (también anónimos) y votar en la elección del comité de SST.
  { href: '/mi/sst', key: 'portal.nav_sst', icon: 'checkSquare', exact: true, permission: 'sst.incidents.create', module: 'sst' },
  // ACT-2 · ACT-5 · ACT-6: mis activos y EPP con las actas por firmar y mis tallas. GAS-1 · GAS-4: mis gastos y viáticos.
  { href: '/mi/activos', key: 'portal.nav_assets', icon: 'file', exact: true, permission: 'assets.ppe_deliveries.sign', module: 'assets' },
  { href: '/mi/gastos', key: 'portal.nav_expenses', icon: 'file', exact: true, permission: 'expenses.reports.create', module: 'expenses' },
  { href: '/mi/reconocimientos', key: 'portal.nav_recognitions', icon: 'user', exact: true, permission: 'engagement.recognitions.view', module: 'engagement' },
  // COM-1 · COM-7: política remunerativa (acuse) y mi compensación total si la organización la publica.
  { href: '/mi/compensacion', key: 'portal.nav_compensation', icon: 'file', exact: true, permission: null, module: 'compensation' },
  // CIN-1 a CIN-4: novedades de mi segmento, comunicados por confirmar, cumpleaños y eventos.
  { href: '/mi/comunicaciones', key: 'portal.nav_communications', icon: 'inbox', exact: true, permission: 'engagement.announcements.view', module: 'engagement' },
  { href: '/mi/solicitudes', key: 'portal.nav_requests', icon: 'checkSquare', exact: false, permission: ['people.certificates.request', 'helpdesk.tickets.create'], module: 'core' },
  // PRI-1 · PRI-2 · PRI-7: mis consentimientos, mis solicitudes de derechos y la descarga de mis datos.
  { href: '/mi/privacidad', key: 'portal.nav_privacy', icon: 'user', exact: true, permission: 'privacy.subject_requests.create', module: 'compliance' },
  // WHA-1: vincular o desvincular mi número del autoservicio por WhatsApp.
  { href: '/mi/whatsapp', key: 'portal.nav_whatsapp', icon: 'user', exact: true, permission: 'integrations.whatsapp.use', module: 'whatsapp' },
  { href: '/mi/perfil', key: 'portal.nav_profile', icon: 'user', exact: true, permission: 'people.employments.view', module: 'core' },
  { href: '/pendientes', key: 'portal.nav_pending', icon: 'inbox', exact: false, permission: null, module: 'base' },
]

export type PortalNavItem = (typeof PORTAL_NAV)[number]

/** ESS-6 · Destinos que caben en la barra inferior; con más, los últimos van a «Más» (sin desplazamiento a 360 px). */
export const PORTAL_NAV_MAX = 5

/** Reparte los destinos: los que van en la barra y los que se abren desde «Más». */
export function splitNav<T>(items: readonly T[], max: number = PORTAL_NAV_MAX): { bar: T[]; more: T[] } {
  if (items.length <= max) return { bar: [...items], more: [] }
  return { bar: items.slice(0, max - 1), more: items.slice(max - 1) }
}

/**
 * ESS-6 · Acciones del colaborador a un toque en su inicio. Es el punto de extensión del portal: cada
 * módulo suma la suya cuando se activa (marcar asistencia, ver boletas, responder encuestas…), atada a la
 * tarjeta que su módulo registra en el inicio (HomeCardRegistry): sin esa tarjeta, la acción no aparece.
 * `create` abre directamente el formulario de la pantalla (UI-8, `?crear=`).
 */
export type PortalAction = {
  key: string
  card: HomeCard['key']
  href: string
  icon: 'home' | 'calendar' | 'file' | 'user' | 'inbox' | 'checkSquare'
  permission: string | null
  /** false: también se ofrece en modo solo lectura (no escribe nada). */
  writes: boolean
}

export const PORTAL_ACTIONS: readonly PortalAction[] = [
  { key: 'portal.request_vacation', card: 'vacations', href: '/tiempo/vacaciones?crear=vacation_request', icon: 'calendar', permission: 'time.vacation_requests.create', writes: true },
  { key: 'portal.request_absence', card: 'absences', href: '/tiempo/ausencias?crear=absence', icon: 'file', permission: 'time.absences.create', writes: true },
  { key: 'portal.my_profile', card: 'profile', href: '/mi/perfil', icon: 'user', permission: null, writes: false },
  { key: 'portal.request_certificate', card: 'certificates', href: '/mi/solicitudes', icon: 'file', permission: null, writes: false },
  { key: 'portal.request_hr', card: 'hr_requests', href: '/mi/solicitudes', icon: 'checkSquare', permission: null, writes: true },
]

/** Acciones visibles: su tarjeta está en el inicio, hay permiso y, si escribe, la relación no es de solo lectura. */
export function portalActions(cards: readonly HomeCard[], can: (p: string) => boolean, readOnly: boolean, actions: readonly PortalAction[] = PORTAL_ACTIONS): PortalAction[] {
  const present = new Set(cards.map((c) => c.key))
  return actions.filter((a) => present.has(a.card) && (a.permission === null || can(a.permission)) && !(a.writes && readOnly))
}

/** Destinos visibles: módulo contratado y permiso (el servidor vuelve a validar al entrar). */
export function portalNav(modules: readonly string[], can: (p: string) => boolean): PortalNavItem[] {
  return PORTAL_NAV.filter((n) => modules.includes(n.module) && allowed(n.permission, can))
}

/** Un destino con varios permisos se muestra si el usuario tiene cualquiera de ellos. */
function allowed(permission: string | readonly string[] | null, can: (p: string) => boolean): boolean {
  if (permission === null) return true
  return typeof permission === 'string' ? can(permission) : permission.some(can)
}

/** ESS-5 · Tono del estado de una solicitud a RRHH (la que espera al colaborador resalta). */
export function ticketTone(status: string): 'ok' | 'wa' | 'er' | 'in' | 'gr' {
  if (status === 'waiting_info') return 'wa'
  if (status === 'resolved') return 'ok'
  if (status === 'closed' || status === 'cancelled') return 'gr'
  return 'in'
}

/** ESS-4 · Tono del estado de una constancia. */
export function certificateTone(status: string): 'ok' | 'wa' | 'er' | 'in' | 'gr' {
  if (status === 'issued') return 'ok'
  if (status === 'rejected') return 'er'
  return 'wa'
}

/** ESS-5 · Un tipo que exige adjunto no se envía sin archivo (el servidor también lo valida). */
export function missingAttachment(category: { requires_attachment: boolean } | undefined, files: readonly File[]): boolean {
  return Boolean(category?.requires_attachment) && files.length === 0
}

/** Un usuario cuyo alcance sobre relaciones laborales es solo la propia entra directo a su portal. */
export function prefersPortal(scopes: Record<string, string>): boolean {
  // La API llama «self» al alcance propio.
  return ['self', 'own'].includes(scopes['people.employments.view'] ?? '')
}

export function isActive(pathname: string, href: string, exact: boolean): boolean {
  return exact ? pathname === href : pathname === href || pathname.startsWith(`${href}/`)
}

/** Busca la tarjeta de un tipo con su forma tipada. */
export function cardOf<K extends HomeCard['key']>(cards: readonly HomeCard[], key: K): Extract<HomeCard, { key: K }> | undefined {
  return cards.find((c): c is Extract<HomeCard, { key: K }> => c.key === key)
}

/**
 * ESS-2 · Campos del formulario de cambio: solo los que la organización habilita en el portal, en el orden
 * de la ficha. Un campo con un cambio pendiente sigue visible, pero se marca como pendiente.
 */
export function proposableFields(all: readonly ChangeField[], editable: readonly string[] | undefined): ChangeField[] {
  if (!editable) return [...all]
  return all.filter((f) => editable.includes(f))
}

/** Un número de días del servidor (decimal en texto) sin ceros de relleno: «15.00» → «15». */
export function days(value: string | null | undefined): string {
  if (value === null || value === undefined || value === '') return '0'
  return value.includes('.') ? value.replace(/\.?0+$/, '') : value
}
