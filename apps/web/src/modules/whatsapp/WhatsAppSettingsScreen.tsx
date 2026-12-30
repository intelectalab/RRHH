'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDateTime } from '@/lib/format'
import { useT } from '@/lib/useT'
import { askText } from '@/ui/dialogs'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { StatusBadge } from '@/ui/components/Status'
import { Tabs, type TabItem } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { META_PROVIDER, WHA_ACTIONS, formFrom, settingsBody, settingsTabs, statusTone, toggleAction, type SettingsForm, type WhatsAppSettings } from './whatsapp'

type Contact = { id: string; person_name: string | null; phone_last4: string; status: string; verified_at: string | null; revoked_at: string | null; revoke_reason: string | null; last_message_at: string | null; allowed_actions: string[] }
type Message = { direction: string; kind: string; occurred_at: string; text: string | null }
type Conversation = { id: string; status: string; person_name: string | null; phone_last4: string | null; handoff_reason: string | null; handoff_requested_at: string | null; messages: Message[]; allowed_actions: string[] }

/**
 * Autoservicio por WhatsApp (WHA-1 · WHA-2 · WHA-3): configuración del canal de la organización (proveedor, número,
 * secreto del webhook y token, que se escriben pero nunca se muestran), trámites habilitados y entrega de documentos;
 * números vinculados con revocación; conversaciones derivadas a RRHH con su contexto. Los permisos los decide la API.
 */
export function WhatsAppSettingsScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const tabs = settingsTabs(can)
  const [tab, setTab] = useState<string>(tabs[0] ?? 'channel')
  const [error, setError] = useState<string | null>(null)
  const [settings, setSettings] = useState<WhatsAppSettings | null>(null)
  const [form, setForm] = useState<SettingsForm | null>(null)
  const [contacts, setContacts] = useState<Contact[]>([])
  const [conversations, setConversations] = useState<Conversation[]>([])
  const [contactStatus, setContactStatus] = useState('linked')
  const [conversationStatus, setConversationStatus] = useState('open')
  const edit = can('integrations.whatsapp.update')
  const onError = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('wha.error')), [t])

  const load = useCallback(async () => {
    try {
      if (can('integrations.whatsapp.view')) {
        const s = (await api.get<{ data: WhatsAppSettings }>('/channels/whatsapp/settings')).data
        setSettings(s)
        setForm(formFrom(s))
        setContacts((await api.get<{ data: Contact[] }>(`/whatsapp/contacts?filter[status]=${contactStatus}&per_page=100`)).data)
      }
      if (can('integrations.whatsapp.view_conversations')) {
        setConversations((await api.get<{ data: Conversation[] }>(`/whatsapp/conversations?filter[status]=${conversationStatus}&per_page=50`)).data)
      }
    } catch (e) { onError(e) }
  }, [can, contactStatus, conversationStatus, onError])
  useEffect(() => { void load() }, [load])
  const run = async (fn: () => Promise<unknown>, msg: string) => { try { await fn(); setError(null); toast(msg); await load() } catch (e) { onError(e) } }

  const channel = settings && form && (
    <section className="card" style={{ padding: 16, display: 'grid', gap: 12 }}>
      <p className="muted">{t('wha.channel_help')}</p>
      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
        <StatusBadge tone={settings.enabled ? 'ok' : 'gr'}>{settings.enabled ? t('wha.enabled') : t('wha.disabled')}</StatusBadge>
        <span className="muted">{t('wha.linked_count', { n: settings.linked_contacts })}</span>
        <span className="muted">{t('wha.handoff_count', { n: settings.pending_handoffs })}</span>
      </div>
      <label><input type="checkbox" disabled={!edit} checked={form.enabled} onChange={(e) => setForm({ ...form, enabled: e.target.checked })} /> {t('wha.enable')}</label>
      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
        <div><label className="form-label" htmlFor="wha-provider">{t('wha.provider')}</label>
          <select id="wha-provider" className="form-control" disabled={!edit} value={form.provider} onChange={(e) => setForm({ ...form, provider: e.target.value })}>
            {settings.providers.map((p) => <option key={p} value={p}>{p === 'default' ? t('wha.provider_default') : p === META_PROVIDER ? t('wha.provider_meta') : p}</option>)}
          </select></div>
        <div><label className="form-label" htmlFor="wha-number">{t('wha.business_number')}</label>
          <input id="wha-number" className="form-control" placeholder="+51999000111" disabled={!edit} value={form.business_number} onChange={(e) => setForm({ ...form, business_number: e.target.value })} /></div>
      </div>
      {form.provider === META_PROVIDER && (
        <>
          <p className="muted">{t('wha.meta_help')}</p>
          {settings.provider === META_PROVIDER && !settings.platform_ready && <Notice tone="warn">{t('wha.meta_platform_missing')}</Notice>}
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
            <div><label className="form-label" htmlFor="wha-phone-id">{t('wha.phone_number_id')}</label>
              <input id="wha-phone-id" className="form-control" inputMode="numeric" disabled={!edit} value={form.phone_number_id} onChange={(e) => setForm({ ...form, phone_number_id: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="wha-waba">{t('wha.business_account_id')}</label>
              <input id="wha-waba" className="form-control" inputMode="numeric" disabled={!edit} value={form.business_account_id} onChange={(e) => setForm({ ...form, business_account_id: e.target.value })} /></div>
          </div>
        </>
      )}
      <div><label className="form-label" htmlFor="wha-webhook">{t('wha.webhook_url')}</label>
        <input id="wha-webhook" className="form-control" readOnly value={settings.webhook_url} /></div>
      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
        <div><label className="form-label" htmlFor="wha-secret">{t('wha.webhook_secret')}</label>
          <input id="wha-secret" type="password" autoComplete="new-password" className="form-control" disabled={!edit} placeholder={settings.webhook_secret_set ? t('wha.secret_saved') : t('wha.secret_missing')}
            value={form.webhook_secret} onChange={(e) => setForm({ ...form, webhook_secret: e.target.value })} /></div>
        <div><label className="form-label" htmlFor="wha-token">{t('wha.access_token')}</label>
          <input id="wha-token" type="password" autoComplete="new-password" className="form-control" disabled={!edit} placeholder={settings.access_token_set ? t('wha.secret_saved') : t('wha.secret_missing')}
            value={form.access_token} onChange={(e) => setForm({ ...form, access_token: e.target.value })} /></div>
      </div>
      <p className="muted">{t('wha.secrets_help')}</p>
      <fieldset style={{ display: 'flex', gap: 12, flexWrap: 'wrap', border: 0, padding: 0 }}>
        <legend className="form-label">{t('wha.actions')}</legend>
        {WHA_ACTIONS.map((a) => (
          <label key={a}><input type="checkbox" disabled={!edit} checked={form.allowed_actions.includes(a)} onChange={() => setForm({ ...form, allowed_actions: toggleAction(form.allowed_actions, a) })} /> {t(`wha.action_${a}`)}</label>
        ))}
      </fieldset>
      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
        <div><label className="form-label" htmlFor="wha-delivery">{t('wha.delivery')}</label>
          <select id="wha-delivery" className="form-control" disabled={!edit} value={form.document_delivery} onChange={(e) => setForm({ ...form, document_delivery: e.target.value === 'portal' ? 'portal' : 'link' })}>
            <option value="link">{t('wha.delivery_link')}</option>
            <option value="portal">{t('wha.delivery_portal')}</option>
          </select></div>
        {(['step_up_minutes', 'session_minutes', 'link_minutes'] as const).map((k) => (
          <div key={k}><label className="form-label" htmlFor={`wha-${k}`}>{t(`wha.${k}`)}</label>
            <input id={`wha-${k}`} className="form-control" inputMode="numeric" disabled={!edit} value={form[k]} onChange={(e) => setForm({ ...form, [k]: e.target.value })} /></div>
        ))}
      </div>
      {edit && <div><button type="button" className="btn btn-primary" onClick={() => void run(() => api.request('/channels/whatsapp/settings', 'PUT', settingsBody(form)), t('wha.saved'))}>{t('wha.save')}</button>{' '}
        {settings.enabled && settings.provider === META_PROVIDER && settings.platform_ready && (
          <button type="button" className="btn btn-sec" onClick={() => void run(() => api.post('/channels/whatsapp/connect'), t('wha.connected'))}>{t('wha.connect')}</button>
        )}</div>}
    </section>
  )

  const contactsPanel = (
    <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
      <div><label className="form-label" htmlFor="wha-cstatus">{t('wha.status')}</label>
        <select id="wha-cstatus" className="form-control" value={contactStatus} onChange={(e) => setContactStatus(e.target.value)}>
          {['linked', 'revoked'].map((s) => <option key={s} value={s}>{t(`wha.contact_${s}`)}</option>)}
        </select></div>
      {contacts.length === 0 ? <p className="muted">{t('wha.no_contacts')}</p> : (
        <table className="table table-sm">
          <thead><tr><th>{t('wha.person')}</th><th>{t('wha.phone')}</th><th>{t('wha.status')}</th><th>{t('wha.last_message')}</th><th /></tr></thead>
          <tbody>{contacts.map((c) => (
            <tr key={c.id}>
              <td>{c.person_name ?? '—'}</td>
              <td>{t('wha.phone_masked', { last4: c.phone_last4 })}</td>
              <td><StatusBadge tone={statusTone(c.status)}>{t(`wha.contact_${c.status}`)}</StatusBadge>{c.revoke_reason && <div className="muted">{c.revoke_reason}</div>}</td>
              <td>{c.last_message_at ? formatDateTime(locale, c.last_message_at) : '—'}</td>
              <td>{edit && c.allowed_actions.includes('revoke') && (
                <button type="button" className="btn btn-tertiary" onClick={async () => {
                  const reason = await askText(t('wha.revoke_reason'), { optional: true })
                  if (reason !== null) void run(() => api.post(`/whatsapp/contacts/${c.id}/revoke`, { reason: reason.trim() || null }), t('wha.revoked'))
                }}>{t('wha.revoke')}</button>
              )}</td>
            </tr>
          ))}</tbody>
        </table>
      )}
    </section>
  )

  const conversationsPanel = (
    <section className="card" style={{ padding: 16, display: 'grid', gap: 12 }}>
      <p className="muted">{t('wha.conversations_help')}</p>
      <div><label className="form-label" htmlFor="wha-vstatus">{t('wha.status')}</label>
        <select id="wha-vstatus" className="form-control" value={conversationStatus} onChange={(e) => setConversationStatus(e.target.value)}>
          {['open', 'closed'].map((s) => <option key={s} value={s}>{t(`wha.conversation_${s}`)}</option>)}
        </select></div>
      {conversations.length === 0 ? <p className="muted">{t('wha.no_conversations')}</p> : conversations.map((c) => (
        <article key={c.id} className="card" style={{ padding: 12, display: 'grid', gap: 6 }}>
          <strong>{c.person_name ?? t('wha.phone_masked', { last4: c.phone_last4 ?? '' })} <StatusBadge tone={statusTone(c.status)}>{t(`wha.conversation_${c.status}`)}</StatusBadge></strong>
          <div className="muted">{t(`wha.reason_${c.handoff_reason === 'sensitive' ? 'sensitive' : 'requested'}`)}{c.handoff_requested_at && ` · ${formatDateTime(locale, c.handoff_requested_at)}`}</div>
          <ul style={{ margin: 0, paddingLeft: 16 }}>
            {c.messages.map((m, i) => (
              <li key={i}><span className="muted">{m.direction === 'inbound' ? t('wha.from_person') : t('wha.from_channel')}:</span> {m.kind === 'location' ? t('wha.location') : m.text}</li>
            ))}
          </ul>
          {c.allowed_actions.includes('close') && <div><button type="button" className="btn btn-secondary" onClick={() => void run(() => api.post(`/whatsapp/conversations/${c.id}/close`), t('wha.closed'))}>{t('wha.close')}</button></div>}
        </article>
      ))}
    </section>
  )

  const items: TabItem[] = tabs.map((id) => ({
    id,
    label: t(`wha.tab_${id}`),
    content: id === 'channel' ? channel : id === 'contacts' ? contactsPanel : conversationsPanel,
  }))

  return (
    <>
      <PageHeader title={t('wha.title')} sub={t('wha.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {items.length === 0 ? <Notice tone="info">{t('wha.no_access')}</Notice> : <Tabs items={items} value={tab} onChange={setTab} label={t('wha.title')} />}
        {toastNode}
      </main>
    </>
  )
}
