import { formErrors } from '@/lib/errors'

/** EST · Mensaje de error de una llamada (general o del primer campo), ya traducido. */
export function errorText(err: unknown, t: (key: string, vars?: Record<string, string | number>) => string): string {
  const e = formErrors(err, t)

  return e.general ?? Object.values(e.fields)[0] ?? t('common.error')
}

export type StatusTone = 'ok' | 'wa' | 'er' | 'gr' | 'in'

export function lightTone(light: string | null): StatusTone {
  return light === 'red' ? 'er' : light === 'amber' ? 'wa' : light === 'green' ? 'ok' : 'gr'
}
