/**
 * WHA · Ayudantes puros de las pantallas del canal de WhatsApp. El navegador no decide nada legal ni de seguridad:
 * solo arma el cuerpo que envía y elige qué mostrar según los permisos que devuelve la API.
 */

export const WHA_ACTIONS = ['boleta', 'vacaciones', 'constancia', 'marcacion'] as const

/** Proveedor de la API oficial de WhatsApp (Meta). */
export const META_PROVIDER = 'meta_cloud'

export type WhatsAppSettings = {
  enabled: boolean
  provider: string | null
  business_number: string | null
  webhook_url: string
  phone_number_id: string | null
  business_account_id: string | null
  /** Falso si el proveedor es Meta y la plataforma todavía no tiene la clave secreta de su app. */
  platform_ready: boolean
  webhook_secret_set: boolean
  access_token_set: boolean
  providers: string[]
  allowed_actions: string[]
  document_delivery: 'link' | 'portal'
  step_up_minutes: number
  session_minutes: number
  link_minutes: number
  linked_contacts: number
  pending_handoffs: number
}

export type SettingsForm = {
  enabled: boolean
  provider: string
  business_number: string
  phone_number_id: string
  business_account_id: string
  webhook_secret: string
  access_token: string
  allowed_actions: string[]
  document_delivery: 'link' | 'portal'
  step_up_minutes: string
  session_minutes: string
  link_minutes: string
}

export function formFrom(s: WhatsAppSettings): SettingsForm {
  return {
    enabled: s.enabled,
    provider: s.provider ?? 'default',
    business_number: s.business_number ?? '',
    phone_number_id: s.phone_number_id ?? '',
    business_account_id: s.business_account_id ?? '',
    webhook_secret: '',
    access_token: '',
    allowed_actions: [...s.allowed_actions],
    document_delivery: s.document_delivery,
    step_up_minutes: String(s.step_up_minutes),
    session_minutes: String(s.session_minutes),
    link_minutes: String(s.link_minutes),
  }
}

/**
 * Cuerpo del PUT. Los secretos solo viajan si se escribió uno nuevo (vacío = se conserva el guardado; la API nunca
 * los devuelve). Los minutos van como enteros; uno no numérico se omite y lo valida el servidor.
 */
export function settingsBody(f: SettingsForm): Record<string, unknown> {
  const body: Record<string, unknown> = {
    enabled: f.enabled,
    provider: f.provider,
    business_number: f.business_number.trim() === '' ? null : f.business_number.trim(),
    allowed_actions: WHA_ACTIONS.filter((a) => f.allowed_actions.includes(a)),
    document_delivery: f.document_delivery,
  }
  for (const k of ['step_up_minutes', 'session_minutes', 'link_minutes'] as const) {
    if (/^\d+$/.test(f[k].trim())) body[k] = Number(f[k].trim())
  }
  if (f.provider === META_PROVIDER) {
    body.phone_number_id = f.phone_number_id.trim()
    body.business_account_id = f.business_account_id.trim()
  }
  if (f.webhook_secret.trim() !== '') body.webhook_secret = f.webhook_secret.trim()
  if (f.access_token.trim() !== '') body.access_token = f.access_token.trim()
  return body
}

export function toggleAction(list: string[], action: string): string[] {
  return list.includes(action) ? list.filter((a) => a !== action) : [...list, action]
}

/** Pestañas visibles de la pantalla de configuración según los permisos de la sesión. */
export function settingsTabs(can: (p: string) => boolean): Array<'channel' | 'contacts' | 'conversations'> {
  const tabs: Array<'channel' | 'contacts' | 'conversations'> = []
  if (can('integrations.whatsapp.view')) tabs.push('channel', 'contacts')
  if (can('integrations.whatsapp.view_conversations')) tabs.push('conversations')
  return tabs
}

export function statusTone(status: string): 'ok' | 'wa' | 'gr' {
  return status === 'linked' || status === 'open' ? (status === 'open' ? 'wa' : 'ok') : 'gr'
}

/** Número de la empresa para el enlace de WhatsApp (wa.me) sin el signo «+»; null si no hay uno válido. */
export function waLink(businessNumber: string | null): string | null {
  const digits = (businessNumber ?? '').replace(/\D/g, '')
  return digits.length >= 7 ? `https://wa.me/${digits}` : null
}
