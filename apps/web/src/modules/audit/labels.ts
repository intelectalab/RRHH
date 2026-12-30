type T = (key: string) => string

const known = (t: T, key: string): string | null => { const label = t(key); return label === key ? null : label }

/** Nombre del registro afectado; si no está en el catálogo, su código. */
export function entityLabel(t: T, code: string): string {
  return known(t, `aent.${code}`) ?? code
}

/** Nombre del campo; sin nombre propio se lee su código sin guiones bajos. */
export function fieldLabel(t: T, code: string): string {
  return known(t, `afield.${code}`) ?? code.replace(/_/g, ' ')
}

/**
 * Acción legible a partir de su código («vacation_request.approved» → «Solicitud de vacaciones: aprobación»). Los códigos
 * compuestos («privacy.consent_revoked») se leen por su verbo final. Si no se reconoce, se muestra el código.
 */
export function actionLabel(t: T, action: string, entity: string): string {
  const dot = action.lastIndexOf('.')
  const subject = action.slice(0, Math.max(dot, 0))
  const words = action.slice(dot + 1).split('_')
  for (let i = 0; i < words.length; i++) {
    const verb = known(t, `averb.${words.slice(i).join('_')}`)
    if (verb === null) continue
    const detail = words.slice(0, i).join('_')
    const who = (detail !== '' ? known(t, `aent.${detail}`) : null) ?? known(t, `aent.${subject}`) ?? known(t, `aent.${entity}`)
    return who === null ? action : `${who}: ${verb}`
  }
  return action
}
