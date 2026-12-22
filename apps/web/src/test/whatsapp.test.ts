import { describe, expect, it } from 'vitest'
import en from '../../messages/en.json'
import es from '../../messages/es.json'
import pt from '../../messages/pt.json'
import { PORTAL_NAV } from '@/modules/selfservice/portal'
import { META_PROVIDER, formFrom, settingsBody, settingsTabs, statusTone, toggleAction, waLink, type WhatsAppSettings } from '@/modules/whatsapp/whatsapp'

const settings: WhatsAppSettings = {
  enabled: true, provider: 'default', business_number: '+51999000111', webhook_url: 'https://org.gestiahr.test/api/v1/channels/whatsapp/webhook', phone_number_id: null, business_account_id: null, platform_ready: true,
  webhook_secret_set: true, access_token_set: false, providers: ['default'], allowed_actions: ['boleta', 'vacaciones'], document_delivery: 'link',
  step_up_minutes: 15, session_minutes: 30, link_minutes: 30, linked_contacts: 2, pending_handoffs: 1,
}

describe('WHA · autoservicio por WhatsApp', () => {
  it('los secretos nunca se precargan y solo viajan si se escribe uno nuevo', () => {
    const form = formFrom(settings)
    expect(form.webhook_secret).toBe('')
    expect(form.access_token).toBe('')
    const body = settingsBody(form)
    expect(body).not.toHaveProperty('webhook_secret')
    expect(body).not.toHaveProperty('access_token')
    expect(body).toMatchObject({ enabled: true, business_number: '+51999000111', step_up_minutes: 15, document_delivery: 'link' })
    expect(settingsBody({ ...form, webhook_secret: '  nuevo-secreto-largo  ' }).webhook_secret).toBe('nuevo-secreto-largo')
  })

  it('los trámites salen en orden fijo y un número no numérico lo valida el servidor', () => {
    const form = { ...formFrom(settings), allowed_actions: toggleAction(toggleAction(['marcacion', 'boleta'], 'constancia'), 'boleta'), link_minutes: 'abc', business_number: ' ' }
    const body = settingsBody(form)
    expect(body.allowed_actions).toEqual(['constancia', 'marcacion'])
    expect(body).not.toHaveProperty('link_minutes')
    expect(body.business_number).toBeNull()
  })

  it('las pestañas siguen los permisos que da la API', () => {
    expect(settingsTabs((p) => p === 'integrations.whatsapp.view')).toEqual(['channel', 'contacts'])
    expect(settingsTabs((p) => p === 'integrations.whatsapp.view_conversations')).toEqual(['conversations'])
    expect(settingsTabs(() => false)).toEqual([])
  })

  it('estados y enlace al chat de la empresa', () => {
    expect(statusTone('linked')).toBe('ok')
    expect(statusTone('open')).toBe('wa')
    expect(statusTone('revoked')).toBe('gr')
    expect(waLink('+51 999 000 111')).toBe('https://wa.me/51999000111')
    expect(waLink(null)).toBeNull()
  })

  it('el portal ofrece Mi WhatsApp solo con el permiso de uso y el módulo contratado', () => {
    const item = PORTAL_NAV.find((i) => i.href === '/mi/whatsapp')
    expect(item).toMatchObject({ permission: 'integrations.whatsapp.use', module: 'whatsapp' })
  })

  it('los textos del canal existen en los tres idiomas', () => {
    const keys = Object.keys(es.wha).sort()
    expect(Object.keys(en.wha).sort()).toEqual(keys)
    expect(Object.keys(pt.wha).sort()).toEqual(keys)
    expect(en.portal.nav_whatsapp).toBeTruthy()
    expect(pt.cfg.card_whatsapp_help).toBeTruthy()
  })
})

describe('WHA-1 · conexión con Meta', () => {
  it('los identificadores solo viajan si el proveedor es Meta', () => {
    const form = { ...formFrom({ ...settings, provider: META_PROVIDER, phone_number_id: '123', business_account_id: '456' }) }
    expect(settingsBody(form)).toMatchObject({ provider: 'meta_cloud', phone_number_id: '123', business_account_id: '456' })
    expect(settingsBody({ ...form, provider: 'default' })).not.toHaveProperty('phone_number_id')
  })
})
