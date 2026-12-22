import type { Icon } from '@/ui/components/Icon'

type IconName = Parameters<typeof Icon>[0]['name']
export type ConsoleGroup = 'home' | 'customers' | 'product' | 'operations' | 'account'
export type ConsoleLink = { href: string; key: string; group: ConsoleGroup; icon: IconName; perms: string[] }

/** Grupos del cuerpo de la barra; «account» va al pie, como en la aplicación. */
export const CONSOLE_GROUPS = ['home', 'customers', 'product', 'operations'] as const

const MENU: ConsoleLink[] = [
  { href: '/plataforma', key: 'console.tab_dashboard', group: 'home', icon: 'home', perms: ['platform.metrics.view'] },
  { href: '/plataforma/organizaciones', key: 'console.tab_tenants', group: 'customers', icon: 'building', perms: ['platform.tenants.view'] },
  { href: '/plataforma/planes', key: 'console.tab_plans', group: 'customers', icon: 'checkSquare', perms: ['platform.plans.view'] },
  { href: '/plataforma/suscripciones', key: 'console.tab_subscriptions', group: 'customers', icon: 'calendar', perms: ['platform.subscriptions.view'] },
  { href: '/plataforma/cobros', key: 'console.tab_billing', group: 'customers', icon: 'file', perms: ['platform.billing.view'] },
  { href: '/plataforma/funciones', key: 'console.tab_flags', group: 'product', icon: 'sliders', perms: ['platform.feature_flags.view'] },
  // WEB-13 · Sitio web: se ve con cualquiera de los permisos de sus secciones.
  { href: '/plataforma/sitio-web', key: 'console.tab_web', group: 'product', icon: 'inbox', perms: ['platform.web_leads.view', 'platform.web_complaints.view', 'platform.web_settings.view', 'platform.web_demo_bookings.view'] },
  { href: '/plataforma/ayuda', key: 'console.tab_help', group: 'product', icon: 'help', perms: ['platform.help_articles.view'] },
  { href: '/plataforma/soporte', key: 'console.tab_support', group: 'operations', icon: 'users', perms: ['platform.support_sessions.view'] },
  { href: '/plataforma/monitoreo', key: 'console.tab_health', group: 'operations', icon: 'info', perms: ['platform.health.view'] },
  { href: '/plataforma/copias', key: 'console.tab_backups', group: 'operations', icon: 'download', perms: ['platform.backups.view'] },
  { href: '/plataforma/auditoria', key: 'console.tab_audit', group: 'operations', icon: 'search', perms: ['platform.audit.view'] },
  { href: '/plataforma/registros', key: 'console.tab_records', group: 'operations', icon: 'file', perms: ['platform.logs.view'] },
  { href: '/plataforma/configuracion', key: 'console.tab_settings', group: 'account', icon: 'sliders', perms: ['platform.settings.view'] },
]

export function consoleMenu(permissions: string[]): ConsoleLink[] {
  return MENU.filter((m) => m.perms.some((p) => permissions.includes(p)))
}

/** Una sola opción activa: el tablero solo en su dirección exacta; las demás, también en sus fichas. */
export function activeConsoleHref(pathname: string, items: ConsoleLink[]): string | undefined {
  return items.find((m) => pathname === m.href || (m.href !== '/plataforma' && pathname.startsWith(`${m.href}/`)))?.href
}
