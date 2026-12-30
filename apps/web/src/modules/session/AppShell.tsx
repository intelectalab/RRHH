'use client'

import Link from 'next/link'
import { usePathname, useRouter } from 'next/navigation'
import { useEffect, useRef, useState, type ReactNode } from 'react'
import { api } from '@/lib/api'
import { locales, type Locale } from '@/lib/i18n'
import { useT } from '@/lib/useT'
import { applyTheme, storedTheme, type ThemeChoice } from '@/lib/theme'
import { BrandMark } from '@/ui/components/BrandMark'
import { BrandName } from '@/ui/components/BrandName'
import { Icon } from '@/ui/components/Icon'
import { CommandPalette } from './CommandPalette'
import { CompanyProvider } from './CompanyProvider'
import { CompanySelector } from './CompanySelector'
import { EXTRA_MODULE_ROUTES, missingModule } from './moduleRoutes'
import { ModuleNotEnabled } from './ModuleNotEnabled'
import { LoadGuard } from './LoadGuard'
import { InboxButton, useInboxCount } from './InboxButton'
import { PlatformBanners } from './PlatformBanners'
import { QuickCreate } from './QuickCreate'
import { HelpButton, HelpProvider } from '@/modules/help/HelpCenter'
import { PORTAL_NAV } from '@/modules/selfservice/portal'
import { useInstallPrompt, useOnline } from '@/modules/pwa/pwa'
import { NotificationBell } from '@/modules/notifications/NotificationBell'
import { SessionProvider, useSession } from './SessionProvider'
import { ShellTitleProvider, useShellTitle } from './ShellTitle'

type IconName = Parameters<typeof Icon>[0]['name']

/** module: código del módulo contratado (tenant_modules); visible: permisos que lo habilitan. */
type NavGroup = 'home' | 'people' | 'time' | 'payroll' | 'talent'
type NavLink = { href: string; key: string; group: NavGroup; icon: IconName; module: string; visible: (can: (p: string) => boolean) => boolean; count?: 'approval' | 'task'; exact?: boolean }

/** UI-2 · Grupos de la barra lateral en el orden de docs/10 §4 (se agregan a medida que existen pantallas). */
const GROUPS: NavGroup[] = ['home', 'people', 'time', 'payroll', 'talent']

/** Menú principal (docs/10 §3.12 y §4). Se agregan entradas a medida que existen pantallas (sin botones sin función). */
const MENU: NavLink[] = [
  { href: '/', key: 'shell.modules_home', group: 'home', icon: 'home', module: 'base', visible: () => true },
  { href: '/mi', key: 'shell.modules_portal', group: 'home', icon: 'user', module: 'core', visible: (can) => can('people.employments.view') },
  { href: '/organizacion/empresas', key: 'shell.modules_org', group: 'people', icon: 'building', module: 'base', visible: (can) => can('org.legal_entities.view') },
  { href: '/mi-equipo', key: 'shell.modules_my_team', group: 'people', icon: 'users', module: 'core', visible: (can) => can('people.team.view') },
  { href: '/personas/colaboradores', key: 'shell.modules_employees', group: 'people', icon: 'user', module: 'core', visible: (can) => can('people.employments.view'), exact: true },
  { href: '/personas/directorio', key: 'shell.modules_directory', group: 'people', icon: 'users', module: 'core', visible: (can) => can('people.directory.view'), exact: true },
  { href: '/personas/organigrama', key: 'shell.modules_org_chart', group: 'people', icon: 'orgChart', module: 'core', visible: (can) => can('people.directory.view'), exact: true },
  { href: '/primeros-pasos', key: 'shell.modules_setup', group: 'home', icon: 'checkSquare', module: 'core', visible: (can) => can('imports.setup.use') },
  { href: '/aprobaciones', key: 'shell.modules_approvals', group: 'home', icon: 'inbox', module: 'base', visible: (can) => can('workflow.approval_requests.view'), count: 'approval' },
  { href: '/tareas', key: 'shell.modules_tasks', group: 'home', icon: 'checkSquare', module: 'base', visible: (can) => can('workflow.tasks.view'), count: 'task' },
  { href: '/exportaciones', key: 'shell.modules_exports', group: 'home', icon: 'download', module: 'base', visible: (can) => can('reports.exports.view') },
  { href: '/analitica', key: 'shell.modules_analytics', group: 'home', icon: 'sliders', module: 'analytics', visible: (can) => can('analytics.metrics.view'), exact: true },
  { href: '/analitica/tableros', key: 'shell.modules_dashboards', group: 'home', icon: 'checkSquare', module: 'analytics', visible: (can) => can('analytics.dashboards.view') },
  { href: '/analitica/reportes', key: 'shell.modules_reports', group: 'home', icon: 'file', module: 'analytics', visible: (can) => can('reports.reports.view') },
  // ALE-1 a ALE-4 · Alertas explicadas por alcance, reglas y riesgo de rotación.
  { href: '/alertas', key: 'shell.modules_alerts', group: 'home', icon: 'inbox', module: 'analytics', visible: (can) => can('alerts.alerts.view') || can('analytics.turnover_risk.view') },
  // IAR-4 a IAR-7 · Asistente de IA: consulta de indicadores, redacción y resúmenes (cada pestaña según su caso de uso).
  { href: '/asistente-ia', key: 'shell.modules_ai_workspace', group: 'home', icon: 'help', module: 'ai', visible: (can) => can('ai.conversations.query_data') || can('ai.drafts.create') || can('ai.summaries.create') },
  { href: '/documentos/vencimientos', key: 'shell.modules_documents', group: 'people', icon: 'file', module: 'core', visible: (can) => can('documents.documents.view') },
  { href: '/documentos/solicitudes', key: 'shell.modules_document_requests', group: 'people', icon: 'inbox', module: 'core', visible: (can) => can('documents.documents.request') },
  { href: '/documentos/plantillas', key: 'shell.modules_document_templates', group: 'people', icon: 'file', module: 'core', visible: (can) => can('documents.templates.view') },
  { href: '/documentos/firmas', key: 'shell.modules_signatures', group: 'people', icon: 'file', module: 'core', visible: (can) => can('documents.signature_requests.create') },
  { href: '/personas/renovaciones', key: 'shell.modules_renewals', group: 'people', icon: 'file', module: 'core', visible: (can) => can('contracts.contracts.bulk_renew') },
  { href: '/personas/teletrabajo', key: 'shell.modules_remote_work', group: 'people', icon: 'home', module: 'core', visible: (can) => can('contracts.remote_work.create') || can('contracts.remote_work.decide') },
  { href: '/personas/onboarding', key: 'shell.modules_onboarding', group: 'people', icon: 'user', module: 'onboarding', visible: (can) => can('onboarding.processes.view') || can('onboarding.templates.view') },
  { href: '/personas/constancias', key: 'shell.modules_certificates', group: 'people', icon: 'file', module: 'core', visible: (can) => can('people.certificates.issue') },
  { href: '/personas/solicitudes', key: 'shell.modules_hr_requests', group: 'people', icon: 'inbox', module: 'core', visible: (can) => can('helpdesk.tickets.update') },
  // CIN-1 a CIN-4 · Comunicación interna: publicaciones, lecturas, cumpleaños y eventos.
  { href: '/experiencia/comunicaciones', key: 'shell.modules_communications', group: 'people', icon: 'inbox', module: 'engagement', visible: (can) => can('engagement.announcements.create') || can('engagement.announcements.create_for_team') || can('engagement.announcements.view_reads') || can('engagement.announcements.manage_events') },
  // ACT-1 a ACT-6 · Activos, EPP y uniformes.
  { href: '/personas/activos', key: 'shell.modules_assets', group: 'people', icon: 'file', module: 'assets', visible: (can) => can('assets.assets.view') || can('assets.ppe_deliveries.create') },
  { href: '/personas/salidas', key: 'shell.modules_offboarding', group: 'people', icon: 'user', module: 'onboarding', visible: (can) => can('onboarding.offboardings.view'), exact: true },
  { href: '/personas/salidas/plantillas', key: 'shell.modules_offboarding_templates', group: 'people', icon: 'file', module: 'onboarding', visible: (can) => can('onboarding.templates.view') },
  { href: '/calendario', key: 'shell.modules_calendar', group: 'time', icon: 'calendar', module: 'base', visible: (can) => can('time.calendar.view') },
  { href: '/tiempo/ausencias', key: 'shell.modules_absences', group: 'time', icon: 'calendar', module: 'time_off', visible: (can) => can('time.absences.view') },
  { href: '/tiempo/vacaciones', key: 'shell.modules_vacations', group: 'time', icon: 'calendar', module: 'time_off', visible: (can) => can('time.vacation_requests.view') },
  { href: '/tiempo/vacaciones/programacion', key: 'shell.modules_vacation_planning', group: 'time', icon: 'calendar', module: 'time_off', visible: (can) => can('time.vacation_requests.view') },
  { href: '/tiempo/vacaciones/acuerdos', key: 'shell.modules_vacation_agreements', group: 'time', icon: 'file', module: 'time_off', visible: (can) => can('time.vacation_balances.adjust') },
  // ASI-8 a ASI-10 · BHO-1 · BHO-2 · Asistencia calculada, regularizaciones, registro legal y horas extra.
  { href: '/tiempo/asistencia', key: 'shell.modules_attendance_days', group: 'time', icon: 'calendar', module: 'attendance', visible: (can) => can('time.attendance_days.view') && (can('time.attendance_days.justify') || can('time.attendance_days.export_legal')) },
  { href: '/tiempo/horas-extra', key: 'shell.modules_overtime', group: 'time', icon: 'calendar', module: 'attendance', visible: (can) => can('time.overtime_requests.view') },
  { href: '/tiempo/marcaciones', key: 'shell.modules_punches', group: 'time', icon: 'calendar', module: 'attendance', visible: (can) => can('time.punches.view') && (can('time.attendance_corrections.approve') || can('time.devices.view')) },
  { href: '/tiempo/dispositivos', key: 'shell.modules_punch_devices', group: 'time', icon: 'sliders', module: 'attendance', visible: (can) => can('time.devices.view') },
  // ASI-5 · Cuadrillas: el supervisor marca a su cuadrilla; RRHH las arma.
  { href: '/tiempo/cuadrillas', key: 'shell.modules_crews', group: 'time', icon: 'checkSquare', module: 'attendance', visible: (can) => can('time.punches.create_for_crew') || can('time.crews.view') },
  // TSH-1 · Proyectos y tareas imputables (módulo timesheets).
  { href: '/tiempo/hojas-tiempo', key: 'shell.modules_timesheets', group: 'time', icon: 'clock', module: 'timesheets', visible: (can) => can('time.timesheets.view') },
  { href: '/tiempo/proyectos', key: 'shell.modules_projects', group: 'time', icon: 'file', module: 'timesheets', visible: (can) => can('time.projects.create') || can('time.projects.update') },
  { href: '/tiempo/subsidios', key: 'shell.modules_subsidies', group: 'time', icon: 'file', module: 'time_off', visible: (can) => can('time.absences.manage_subsidy') },
  // TUR-1 a TUR-6 · Horarios, políticas de tiempo y planificador de turnos (módulo attendance).
  { href: '/tiempo/turnos', key: 'shell.modules_shifts', group: 'time', icon: 'calendar', module: 'attendance', visible: (can) => can('time.shift_assignments.create') || can('time.shifts.create') },
  { href: '/tiempo/horarios', key: 'shell.modules_schedules', group: 'time', icon: 'calendar', module: 'attendance', visible: (can) => can('time.schedules.create') || can('time.schedules.update') },
  { href: '/tiempo/politicas', key: 'shell.modules_time_policies', group: 'time', icon: 'file', module: 'attendance', visible: (can) => can('time.schedules.update') },
  { href: '/tiempo/resumen-periodo', key: 'shell.modules_period_summary', group: 'time', icon: 'calendar', module: 'time_off', visible: (can) => can('time.absences.create_for_others') },
  // GAS-2 a GAS-6 · Gastos y viáticos: bandejas del jefe y de finanzas, anticipos, reembolso y políticas.
  { href: '/nomina/gastos', key: 'shell.modules_expenses', group: 'payroll', icon: 'file', module: 'expenses', visible: (can) => can('expenses.reports.approve') || can('expenses.reports.review') || can('expenses.policies.view') || can('expenses.advances.approve') },
  { href: '/nomina/periodos', key: 'shell.modules_payroll_periods', group: 'payroll', icon: 'file', module: 'payroll', visible: (can) => can('payroll.periods.view') },
  { href: '/nomina/conceptos', key: 'shell.modules_payroll_concepts', group: 'payroll', icon: 'sliders', module: 'payroll', visible: (can) => can('payroll.concepts.view') },
  { href: '/nomina/parametros', key: 'shell.modules_legal_parameters', group: 'payroll', icon: 'file', module: 'payroll', visible: (can) => can('payroll.legal_parameters.view') },
  { href: '/nomina/calculos', key: 'shell.modules_payroll_runs', group: 'payroll', icon: 'file', module: 'payroll', visible: (can) => can('payroll.periods.view') },
  { href: '/nomina/revision', key: 'shell.modules_payroll_review', group: 'payroll', icon: 'file', module: 'payroll', visible: (can) => can('payroll.results.view') },
  { href: '/nomina/boletas', key: 'shell.modules_payslips', group: 'payroll', icon: 'file', module: 'payroll', visible: (can) => can('payroll.payslips.publish') || (can('payroll.payslips.view') && can('payroll.results.view')) },
  { href: '/nomina/pagos', key: 'shell.modules_payroll_payments', group: 'payroll', icon: 'file', module: 'payroll', visible: (can) => can('payroll.periods.mark_paid') },
  { href: '/nomina/beneficios', key: 'shell.modules_payroll_benefits', group: 'payroll', icon: 'file', module: 'payroll', visible: (can) => can('payroll.benefit_runs.view') },
  { href: '/nomina/liquidaciones', key: 'shell.modules_payroll_settlements', group: 'payroll', icon: 'file', module: 'payroll', visible: (can) => can('payroll.settlements.view') },
  { href: '/nomina/retenciones-quinta', key: 'shell.modules_fifth_ledger', group: 'payroll', icon: 'file', module: 'payroll', visible: (can) => can('payroll.fifth_category_ledger.view') && can('payroll.periods.view') },
  { href: '/nomina/paralelo', key: 'shell.modules_parallel_payroll', group: 'payroll', icon: 'file', module: 'payroll', visible: (can) => can('payroll.periods.view') && can('payroll.results.view') },
  { href: '/nomina/obligaciones', key: 'shell.modules_payroll_obligations', group: 'payroll', icon: 'calendar', module: 'payroll', visible: (can) => can('payroll.periods.view') },
  // EST · Consola del estudio contable (organización del estudio) y portal de su empresa cliente.
  { href: '/estudio-contable', key: 'shell.modules_partner', group: 'payroll', icon: 'building', module: 'partner', visible: (can) => can('partner.clients.view') },
  { href: '/portal-estudio', key: 'shell.modules_partner_portal', group: 'payroll', icon: 'checkSquare', module: 'payroll', visible: (can) => can('partner.portal.approve_payroll') },
  { href: '/nomina/contabilidad', key: 'shell.modules_accounting', group: 'payroll', icon: 'file', module: 'payroll', visible: (can) => can('payroll.accounting_entries.view') || can('payroll.provisions.view') },
  { href: '/nomina/prestamos', key: 'shell.modules_loans', group: 'payroll', icon: 'file', module: 'advances', visible: (can) => can('payroll.loans.view') || can('payroll.salary_advances.view') },
  // ATS-1 a ATS-3 · Vacantes, aprobación, publicación y portal de empleos.
  { href: '/talento/reclutamiento', key: 'shell.modules_recruiting', group: 'talent', icon: 'users', module: 'recruiting', visible: (can) => can('recruiting.requisitions.view') },
  { href: '/talento/entrevistas', key: 'shell.modules_interviews', group: 'talent', icon: 'calendar', module: 'recruiting', visible: (can) => can('recruiting.interviews.view') || can('recruiting.offers.view') },
  // OKR-1 a OKR-4 · CMP-1 a CMP-4 · Objetivos y competencias.
  { href: '/talento/objetivos', key: 'shell.modules_objectives', group: 'talent', icon: 'checkSquare', module: 'performance', visible: (can) => can('performance.objectives.view') },
  { href: '/talento/competencias', key: 'shell.modules_competencies', group: 'talent', icon: 'users', module: 'performance', visible: (can) => can('performance.competencies.view') || can('performance.skills.view') },
  // LMS-1 a LMS-8 · Cursos, seguimiento, certificados y plan anual de capacitación.
  { href: '/aprendizaje/cursos', key: 'shell.modules_courses', group: 'talent', icon: 'checkSquare', module: 'learning', visible: (can) => can('learning.courses.view') && (can('learning.courses.create') || can('learning.enrollments.create') || can('learning.certificates.issue')) },
  { href: '/aprendizaje/plan-anual', key: 'shell.modules_training_plan', group: 'talent', icon: 'calendar', module: 'learning', visible: (can) => can('learning.training_plans.view') },
  { href: '/talento/evaluaciones', key: 'shell.modules_performance', group: 'talent', icon: 'users', module: 'performance', visible: (can) => can('performance.cycles.view') },
  // CAR-1 a CAR-7 · Desarrollo, carrera, sucesión y revisión de talento.
  { href: '/talento/desarrollo', key: 'shell.modules_careers', group: 'talent', icon: 'users', module: 'careers', visible: (can) => can('careers.development_plans.view') || can('careers.paths.view') || can('careers.succession_plans.view') || can('careers.talent_reviews.view') },
  // DEN-1 a DEN-8 · DIS-1 a DIS-4 · Denuncias, hostigamiento y disciplina (módulo grievances).
  { href: '/cumplimiento/denuncias', key: 'shell.modules_grievances', group: 'people', icon: 'inbox', module: 'grievances', visible: (can) => can('grievances.cases.view') || can('grievances.settings.update') || can('grievances.harassment_committees.view') || can('grievances.statistics.view') },
  { href: '/cumplimiento/disciplina', key: 'shell.modules_discipline', group: 'people', icon: 'users', module: 'grievances', visible: (can) => can('discipline.cases.view') || can('discipline.cases.report') },
  // ENC-1 a ENC-8 · Encuestas, clima, eNPS y planes de acción (módulo engagement).
  { href: '/experiencia/encuestas', key: 'shell.modules_surveys', group: 'talent', icon: 'checkSquare', module: 'engagement', visible: (can) => can('engagement.surveys.view') || can('engagement.action_plans.view') },
  // COM-2 a COM-8 · Bandas salariales, revisión salarial e igualdad salarial (Ley 30709).
  // BNF-1 a BNF-5: catálogo de beneficios, inscripciones, ventanas y costo por unidad.
  { href: '/talento/beneficios', key: 'shell.modules_benefits', group: 'talent', icon: 'checkSquare', module: 'benefits', visible: (can) => can('benefits.benefits.view') || can('benefits.enrollments.view') },
  // SST-1 a SST-11: tablero, incidentes, medidas, IPERC, inspecciones, aptitud, capacitaciones, comité, elecciones y registros.
  { href: '/sst', key: 'shell.modules_sst', group: 'people', icon: 'checkSquare', module: 'sst', visible: (can) => can('sst.incidents.view') || can('sst.medical_exams.view_fitness') || can('sst.committees.view') || can('sst.records.export') },
  // REC-1 a REC-4: muro de reconocimientos, valores e insignias y reporte.
  { href: '/experiencia/reconocimientos', key: 'shell.modules_recognitions', group: 'talent', icon: 'users', module: 'engagement', visible: (can) => can('engagement.recognitions.view') },
  { href: '/compensacion/bandas', key: 'shell.modules_salary_bands', group: 'talent', icon: 'sliders', module: 'compensation', visible: (can) => can('compensation.bands.view') },
  { href: '/compensacion/revision', key: 'shell.modules_salary_review', group: 'talent', icon: 'checkSquare', module: 'compensation', visible: (can) => can('compensation.cycles.view') || can('compensation.proposals.view') },
  { href: '/compensacion/igualdad', key: 'shell.modules_pay_equity', group: 'talent', icon: 'file', module: 'compensation', visible: (can) => can('compensation.pay_equity.view') },
  // FBK-1 a FBK-3 · Reuniones 1:1 y feedback continuo (solo lo propio).
  { href: '/talento/conversaciones', key: 'shell.modules_conversations', group: 'talent', icon: 'users', module: 'performance', visible: (can) => can('performance.one_on_ones.view') || can('performance.feedback.view') },
  // CUM-1 a CUM-8 · Cumplimiento laboral (tablero, casilla electrónica, expedientes y libro); SIN-1 a SIN-4 · Relaciones laborales.
  { href: '/cumplimiento', key: 'shell.modules_compliance', group: 'people', icon: 'checkSquare', module: 'compliance', exact: true, visible: (can) => can('compliance.obligations.view') },
  { href: '/cumplimiento/casilla', key: 'shell.modules_mailbox', group: 'people', icon: 'file', module: 'compliance', visible: (can) => can('compliance.notices.view') },
  { href: '/cumplimiento/expedientes', key: 'shell.modules_inspections', group: 'people', icon: 'file', module: 'compliance', visible: (can) => can('compliance.inspection_files.view') || can('compliance.ledger.verify') || can('compliance.evidence_exports.view') },
  // PRI-1 a PRI-7 · Privacidad y datos personales.
  { href: '/cumplimiento/privacidad', key: 'shell.modules_privacy', group: 'people', icon: 'file', module: 'compliance', visible: (can) => can('privacy.processing_register.view') || can('privacy.subject_requests.view') || can('privacy.incidents.view') || can('privacy.retention_policies.view') || can('privacy.impact_assessments.view') },
  { href: '/relaciones-laborales', key: 'shell.modules_unions', group: 'people', icon: 'users', module: 'compliance', visible: (can) => can('unions.unions.view') },
  { href: '/nomina/locadores', key: 'shell.modules_contractors', group: 'payroll', icon: 'file', module: 'contractors', visible: (can) => can('payroll.contractors.view') || can('payroll.contractor_invoices.view') },
  { href: '/nomina/declaraciones', key: 'shell.modules_declarations', group: 'payroll', icon: 'file', module: 'payroll', visible: (can) => can('payroll.declaration_files.view') },
  { href: '/nomina/bitacora-declaraciones', key: 'shell.modules_declaration_log', group: 'payroll', icon: 'file', module: 'payroll', visible: (can) => can('payroll.declaration_files.view') },
  { href: '/nomina/registro-laboral', key: 'shell.modules_registry_profiles', group: 'payroll', icon: 'file', module: 'payroll', visible: (can) => can('payroll.registry_profiles.view') && can('payroll.declaration_files.view') },
  { href: '/nomina/devoluciones-quinta', key: 'shell.modules_fifth_refunds', group: 'payroll', icon: 'file', module: 'payroll', visible: (can) => can('payroll.fifth_category_refunds.view') && can('payroll.fifth_category_ledger.view') },
  { href: '/nomina/micro-pequena-empresa', key: 'shell.modules_small_business', group: 'payroll', icon: 'building', module: 'payroll', visible: (can) => can('payroll.entity_annual_figures.view') },
  { href: '/nomina/construccion-civil', key: 'shell.modules_construction', group: 'payroll', icon: 'building', module: 'payroll', visible: (can) => can('payroll.construction_works.view') },
  { href: '/nomina/regimen-agrario', key: 'shell.modules_agrarian', group: 'payroll', icon: 'building', module: 'payroll', visible: (can) => can('payroll.agrarian_benefit_options.view') || can('payroll.agrarian_season_calls.view') },
]

const SETTINGS_PERMS = ['settings.catalogs.update', 'identity.users.view', 'identity.roles.view', 'workflow.approval_flows.view', 'workflow.workflows.view', 'notifications.templates.view', 'settings.parameters.view', 'time.holiday_calendars.view', 'audit.trash.view', 'settings.custom_fields.view', 'settings.exchange_rates.view', 'audit.logs.view', 'contracts.contract_types.view', 'time.absence_types.view', 'time.vacation_policies.view', 'audit.activity.view', 'imports.imports.view', 'imports.setup.use', 'settings.organization.view']

const MODULE_ROUTES = [...MENU, ...PORTAL_NAV, ...EXTRA_MODULE_ROUTES]

const MIN_KEY = 'gestia.side_min'

function initials(name: string): string {
  return name.split(/\s+/).filter(Boolean).slice(0, 2).map((p) => p[0]?.toUpperCase() ?? '').join('')
}

function Shell({ children }: { children: ReactNode }) {
  const { t, locale, setLocale } = useT()
  const { session, can, logout } = useSession()
  const pathname = usePathname()
  const router = useRouter()
  const title = useShellTitle()
  const [userOpen, setUserOpen] = useState(false)
  const [drawer, setDrawer] = useState(false)
  const [min, setMin] = useState(false)
  const [theme, setTheme] = useState<ThemeChoice>('system')
  const menuRef = useRef<HTMLDivElement>(null)
  const inbox = useInboxCount()
  const online = useOnline()
  const { install } = useInstallPrompt()

  useEffect(() => {
    setTheme(storedTheme())
    try { setMin(window.localStorage.getItem(MIN_KEY) === '1') } catch { /* sin almacenamiento: barra completa */ }
  }, [])
  useEffect(() => setDrawer(false), [pathname])
  // SEG-5: con la clave vencida o temporal, todo lleva a cambiarla primero.
  useEffect(() => {
    if (session.user.must_change_password && pathname !== '/cuenta/seguridad') router.replace('/cuenta/seguridad')
  }, [session.user.must_change_password, pathname, router])
  // OFF-4: el ex colaborador solo tiene su portal de boletas y documentos de cese.
  useEffect(() => {
    if (session.user.former_employee_until && pathname !== '/ex-colaborador') router.replace('/ex-colaborador')
  }, [session.user.former_employee_until, pathname, router])

  useEffect(() => {
    if (!userOpen) return
    const close = (e: MouseEvent) => {
      if (menuRef.current && !menuRef.current.contains(e.target as Node)) setUserOpen(false)
    }
    document.addEventListener('mousedown', close)
    return () => document.removeEventListener('mousedown', close)
  }, [userOpen])

  useEffect(() => {
    if (!drawer) return
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') setDrawer(false) }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [drawer])

  // CFG-6: el idioma cambia al instante; se guarda en la cuenta para la API y las notificaciones.
  async function changeLocale(next: Locale) {
    const previous = locale
    setLocale(next)
    try {
      await api.request('/me/preferences', 'PATCH', { locale: next })
    } catch {
      setLocale(previous)
    }
  }

  function toggleMin() {
    setMin((v) => {
      try { window.localStorage.setItem(MIN_KEY, v ? '0' : '1') } catch { /* preferencia solo en memoria */ }
      return !v
    })
  }

  const role = session.roles[0]?.name ?? ''
  // SAS-5: el menú muestra los módulos activos y los retirados que siguen en solo lectura (RN-SAS-06).
  const visibleModules = [...session.modules, ...(session.modules_read_only ?? [])]
  const items = MENU.filter((m) => visibleModules.includes(m.module) && m.visible(can))
  const offModule = missingModule(pathname, MODULE_ROUTES, visibleModules)
  const showSettings = session.modules.includes('base') && SETTINGS_PERMS.some((p) => can(p))
  // Una sola opción activa: la coincidencia más larga; si la pantalla no está en el menú, la primera de su sección.
  const hrefs = [...items.map((m) => m.href), '/cuenta/seguridad', '/configuracion']
  const activeHref = pathname === '/' ? '/' : hrefs.filter((h) => h !== '/' && (pathname === h || pathname.startsWith(`${h}/`))).sort((a, b) => b.length - a.length)[0]
    ?? hrefs.find((h) => h !== '/' && h.split('/')[1] === pathname.split('/')[1])
  const active = (href: string) => href === activeHref
  // Miga de pan: organización · grupo de la pantalla abierta (en el inicio, el rol).
  const current = items.filter((m) => m.href !== '/' && active(m.href)).sort((a, b) => b.href.length - a.href.length)[0]
  const crumb = [session.tenant?.name, current ? t(`shell.group_${current.group}`) : role].filter(Boolean).join(' · ')

  const navLink = (href: string, label: string, icon: IconName, count = 0) => (
    <Link key={href} href={href} className={`nav${active(href) ? ' on' : ''}`} aria-current={active(href) ? 'page' : undefined} title={min ? label : undefined}>
      <Icon name={icon} size={20} />
      <span className="l">{label}</span>
      {count > 0 && <span className="badge-n" aria-label={t('shell.inbox_aria', { n: count })}>{count}</span>}
    </Link>
  )

  return (
    <HelpProvider>
    <div className={`app${min ? ' min' : ''}${drawer ? ' sopen' : ''}`}>
      <a href="#contenido" className="saltar">{t('shell.skip')}</a>
      <aside className="side" id="menu-principal" aria-label={t('shell.modules')}>
        <div className="brand">
          <Link className="logo" href="/" aria-label={t('shell.home_aria')}>
            <BrandMark />
            <BrandName />
          </Link>
          <button type="button" className="sbtn side-min" onClick={toggleMin} aria-label={t(min ? 'shell.expand_menu' : 'shell.collapse_menu')} aria-pressed={min}>
            <Icon name="sidebar" />
          </button>
          <button type="button" className="sbtn side-close" onClick={() => setDrawer(false)} aria-label={t('shell.close_menu')}>
            <Icon name="close" />
          </button>
        </div>
        <div className="side-user">
          <span className="av" aria-hidden="true">{initials(session.user.display_name)}</span>
          <div>
            <b>{session.user.display_name}</b>
            <span className="r">{role}</span>
          </div>
        </div>
        <nav className="side-nav">
          {GROUPS.map((g) => {
            const inGroup = items.filter((m) => m.group === g)
            if (inGroup.length === 0) return null
            return (
              <div key={g} className="side-grupo" role="group" aria-labelledby={`side-g-${g}`}>
                <div className="side-sec" id={`side-g-${g}`}>{t(`shell.group_${g}`)}</div>
                {inGroup.map((m) => navLink(m.href, t(m.key), m.icon, m.count ? (inbox?.[m.count] ?? 0) : 0))}
              </div>
            )
          })}
        </nav>
        <div className="side-foot">
          <div className="side-sec">{t('shell.account_section')}</div>
          {navLink('/cuenta/seguridad', t('shell.account_security'), 'user')}
          {showSettings && navLink('/configuracion', t('shell.modules_settings'), 'sliders')}
          <button type="button" className="nav" onClick={() => void logout()} title={min ? t('shell.logout') : undefined}>
            <Icon name="signOut" size={20} />
            <span className="l">{t('shell.logout')}</span>
          </button>
        </div>
      </aside>
      {drawer && <div className="side-velo" onClick={() => setDrawer(false)} aria-hidden="true" />}

      <div className="app-main">
        <header className="top">
          <button type="button" className="ibtn top-menu" onClick={() => setDrawer(true)} aria-label={t('shell.open_menu')} aria-expanded={drawer} aria-controls="menu-principal">
            <Icon name="menu" />
          </button>
          <div className="top-t">
            <span className="crumb">{crumb}</span>
            {title && <h1 className="ttl">{title}</h1>}
          </div>
          <CommandPalette />
          <QuickCreate />
          <CompanySelector />
          <InboxButton counts={inbox} />
          <NotificationBell />
          <HelpButton />
          <div className="menu" ref={menuRef}>
            <button type="button" className="userbtn" onClick={() => setUserOpen((v) => !v)} aria-expanded={userOpen} aria-haspopup="menu">
              <span className="av" aria-hidden="true">{initials(session.user.display_name)}</span>
              <span className="userbtn-t">
                <span className="vh">{t('shell.account_prefix')}</span>
                <b>{session.user.display_name}</b>
                <small>{role}</small>
              </span>
            </button>
            {userOpen && (
              <div className="menu-lista" role="menu">
                <div className="menu-grupo" role="group" aria-label={t('shell.theme')}>
                  <span className="small text-secondary">{t('shell.theme')}</span>
                  <div className="seg">
                    {(['light', 'dark', 'system'] as const).map((c) => (
                      <button key={c} type="button" role="menuitemradio" aria-checked={theme === c} className={theme === c ? 'on' : undefined} onClick={() => { applyTheme(c); setTheme(c) }}>
                        {t(`shell.theme_${c}`)}
                      </button>
                    ))}
                  </div>
                </div>
                <div className="menu-grupo" role="group" aria-label={t('shell.language')}>
                  <span className="small text-secondary">{t('shell.language')}</span>
                  <div className="seg">
                    {locales.map((l) => (
                      <button key={l} type="button" role="menuitemradio" lang={l} aria-checked={locale === l} className={locale === l ? 'on' : undefined} onClick={() => void changeLocale(l)}>
                        {t(`shell.lang_${l}`)}
                      </button>
                    ))}
                  </div>
                </div>
                <Link href="/cuenta/seguridad" className="menu-item" role="menuitem" onClick={() => setUserOpen(false)}>
                  <Icon name="lock" /> {t('shell.account_security')}
                </Link>
                <Link href="/cuenta/notificaciones" className="menu-item" role="menuitem" onClick={() => setUserOpen(false)}>
                  <Icon name="bell" /> {t('shell.my_notifications')}
                </Link>
                {can('ai.mcp.use') && (
                  <Link href="/cuenta/asistentes" className="menu-item" role="menuitem" onClick={() => setUserOpen(false)}>
                    <Icon name="sliders" /> {t('shell.my_assistants')}
                  </Link>
                )}
                {install && (
                  <button type="button" className="menu-item" role="menuitem" onClick={() => { setUserOpen(false); void install() }}>
                    <Icon name="download" /> {t('shell.install')}
                  </button>
                )}
                <button type="button" className="menu-item" role="menuitem" onClick={() => void logout()}>
                  <Icon name="signOut" /> {t('shell.logout')}
                </button>
              </div>
            )}
          </div>
        </header>
        {!online && <div className="offline-aviso" role="status">{t('shell.offline')}</div>}
        <PlatformBanners />
        <div className="app-content">{offModule ? <ModuleNotEnabled module={offModule} /> : <LoadGuard>{children}</LoadGuard>}</div>
      </div>
    </div>
    </HelpProvider>
  )
}

export function AppShell({ children }: { children: ReactNode }) {
  return (
    <SessionProvider fallback={<div className="main" aria-busy="true"><span className="esq" style={{ width: 240 }} /></div>}>
      <CompanyProvider>
        <ShellTitleProvider>
          <Shell>{children}</Shell>
        </ShellTitleProvider>
      </CompanyProvider>
    </SessionProvider>
  )
}
