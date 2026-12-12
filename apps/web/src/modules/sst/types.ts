import type { StatusTone } from '@/ui/components/Status'

/** Fila genérica de los listados de SST (la API define los campos; aquí solo se muestran). */
export type Row = { id: string; status?: string; allowed_actions?: string[] } & Record<string, unknown>

/** Tono del estado por recurso: verde lo terminado, ámbar lo pendiente, rojo lo vencido o anulado. */
export function tone(status: string | undefined): StatusTone {
  if (!status) return 'gr'
  if (['closed', 'verified', 'approved', 'done', 'held', 'minutes_signed', 'installed', 'active', 'fit', 'compliant'].includes(status)) return 'ok'
  if (['overdue', 'annulled', 'cancelled', 'dismissed', 'no_quorum', 'unfit', 'expired', 'non_compliant'].includes(status)) return 'er'
  if (['draft', 'scheduled', 'planned', 'reported'].includes(status)) return 'gr'
  return 'wa'
}

export const text = (v: unknown): string => (v === null || v === undefined ? '' : String(v))
