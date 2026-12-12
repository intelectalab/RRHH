/** ALE-1 · ALE-3 · Registro afectado por una alerta (solo los que el usuario puede ver). */
export type AlertRecord = { type: string; id: string; label: string; employment_id: string | null }

/** ALE-3 · Alerta explicada: la explicación y los registros llegan de la API; aquí solo se muestran. */
export type Alert = {
  id: string
  rule_id: string
  rule_key: string
  title: string
  explanation: string
  factors: { items: Array<{ code: string; value: number | string }>; is_estimate: boolean }
  records: AlertRecord[]
  records_partial: boolean
  severity: 'info' | 'warning' | 'critical'
  is_estimate: boolean
  assigned_to_user_id: string | null
  assigned_to_name: string | null
  snoozed_until: string | null
  snooze_count: number
  dismiss_reason: string | null
  resolution: 'automatic' | 'manual' | null
  feedback_useful: boolean | null
  raised_at: string
  status: 'open' | 'acknowledged' | 'snoozed' | 'resolved' | 'dismissed' | 'expired'
  allowed_actions: string[]
}

/** ALE-2 · Regla de alerta: el umbral es un parámetro con vigencia (threshold.value). */
export type AlertRule = {
  id: string
  key: string
  name: string
  description: string | null
  evaluator: string
  severity: 'info' | 'warning' | 'critical'
  threshold_parameter_code: string | null
  threshold: { value: number | number[] | string } | null
  is_system: boolean
  is_estimate: boolean
  status: 'active' | 'paused'
  last_evaluated_at: string | null
  allowed_actions: string[]
}

/** ALE-4 · Riesgo de rotación: factores con peso, valor y contribución; siempre una estimación. */
export type TurnoverRiskRow = {
  employment_id: string
  employee_name: string
  org_unit_name: string | null
  score: number
  risk_level: 'low' | 'medium' | 'high'
  factors: Array<{ code: string; label: string; weight: number; value: number; contribution: number }>
  explanation: string
  is_estimate: boolean
  computed_on: string
}

/** Enlace de un registro afectado: la ficha de la persona o la pantalla del registro. */
export function recordHref(r: AlertRecord): string | null {
  if (r.type === 'signature_request') return '/documentos/firmas'
  if (r.type === 'review') return '/talento/evaluaciones'
  return r.employment_id ? `/personas/colaboradores/${r.employment_id}` : null
}

/** El umbral se edita como texto: una lista de días separada por comas o un número. */
export function thresholdText(t: AlertRule['threshold']): string {
  if (!t) return ''
  return Array.isArray(t.value) ? t.value.join(', ') : String(t.value)
}

export function parseThreshold(text: string, current: AlertRule['threshold']): number | number[] | null {
  const clean = text.trim()
  if (clean === '') return null
  if (current && Array.isArray(current.value)) {
    const items = clean.split(',').map((x) => Number(x.trim()))
    return items.every((n) => Number.isInteger(n) && n > 0) ? items : null
  }
  const n = Number(clean.replace(',', '.'))
  return Number.isFinite(n) && n > 0 ? n : null
}
