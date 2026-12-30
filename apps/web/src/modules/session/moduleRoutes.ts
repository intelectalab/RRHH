/** P-12 · Pantallas que no están en el menú lateral y exigen un módulo contratado (las demás se deducen del menú). */
export const EXTRA_MODULE_ROUTES: ReadonlyArray<{ href: string; module: string }> = [
  { href: '/configuracion/api', module: 'integrations' },
  { href: '/configuracion/sso', module: 'integrations' },
  { href: '/configuracion/integraciones', module: 'integrations' },
  { href: '/configuracion/whatsapp', module: 'whatsapp' },
  { href: '/configuracion/marca', module: 'white_label' },
  { href: '/configuracion/tipos-ausencia', module: 'time_off' },
  { href: '/configuracion/politicas-vacaciones', module: 'time_off' },
  { href: '/experiencia/planes-de-accion', module: 'engagement' },
]

/** Módulo que falta para abrir la ruta, o null si está contratado. Gana la coincidencia más larga. */
export function missingModule(pathname: string, routes: ReadonlyArray<{ href: string; module: string }>, active: readonly string[]): string | null {
  const match = routes.filter((r) => r.href !== '/' && (pathname === r.href || pathname.startsWith(`${r.href}/`)))
    .sort((a, b) => b.href.length - a.href.length)[0]
  return match && !active.includes(match.module) ? match.module : null
}
