'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { useT } from '@/lib/useT'
import { searchActiveUsers } from '@/modules/identity/peopleSearch'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice as Alert } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { PersonPicker, type Person } from '@/ui/components/PersonPicker'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { useToast } from '@/ui/components/Toast'
import type { MailboxCheck, Notice } from './types'

type Entity = { id: string; legal_name: string }

const TONE: Record<Notice['status'], 'ok' | 'wa' | 'er' | 'gr' | 'in'> = { new: 'in', assigned: 'in', in_preparation: 'wa', answered: 'ok', overdue: 'er', archived: 'gr' }

/**
 * Cumplimiento → Casilla electrónica (CUM-7, ME-45): notificaciones con el instante del depósito, efectos y plazo en
 * días hábiles (los calcula el servidor con el calendario de la empresa), responsable, respuesta con su cargo y la
 * revisión diaria de la casilla por empresa.
 */
export function MailboxScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [rows, setRows] = useState<Notice[]>([])
  const [checks, setChecks] = useState<MailboxCheck[]>([])
  const [entities, setEntities] = useState<Entity[]>([])
  const [form, setForm] = useState({ legal_entity_id: '', notice_reference: '', deposited_at: '', subject: '', response_days: '' })
  const [assignee, setAssignee] = useState<Record<string, Person | null>>({})
  const [answer, setAnswer] = useState<Record<string, { response: string; receipt: string }>>({})
  const [error, setError] = useState<string | null>(null)
  const onError = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('cum.error')), [t])

  const load = useCallback(async () => {
    try {
      setRows((await api.get<{ data: Notice[] }>('/compliance/sunafil-notices')).data)
      setChecks((await api.get<{ data: MailboxCheck[] }>('/compliance/mailbox-checks')).data)
    } catch (e) { onError(e) }
  }, [onError])
  useEffect(() => {
    void load()
    void api.get<{ data: Entity[] }>('/legal-entities?per_page=100').then((r) => setEntities(r.data)).catch(onError)
  }, [load, onError])

  const name = (id: string) => entities.find((e) => e.id === id)?.legal_name ?? id
  const act = async (fn: () => Promise<unknown>, msg: string) => {
    try { await fn(); setError(null); toast(msg); await load() } catch (e) { onError(e) }
  }
  const register = () => act(async () => {
    const deposited = form.deposited_at ? new Date(form.deposited_at).toISOString() : ''
    await api.post('/compliance/sunafil-notices', { legal_entity_id: form.legal_entity_id, notice_reference: form.notice_reference, deposited_at: deposited,
      subject: form.subject || null, ...(form.response_days ? { response_days: Number(form.response_days) } : {}) })
    setForm({ ...form, notice_reference: '', deposited_at: '', subject: '', response_days: '' })
  }, t('cum.notice_registered'))

  return (
    <>
      <PageHeader title={t('cum.mailbox_title')} sub={t('cum.mailbox_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Alert tone="error" onDismiss={() => setError(null)}>{error}</Alert>}
        <section className="card" style={{ padding: 16, marginBottom: 16 }}>
          <h2>{t('cum.daily_check')}</h2>
          <table className="table table-sm">
            <thead><tr><th>{t('cum.company')}</th><th>{t('cum.last_check')}</th><th>{t('cum.checked_by')}</th><th /></tr></thead>
            <tbody>{checks.map((c) => (
              <tr key={c.legal_entity_id}>
                <td>{name(c.legal_entity_id)}</td>
                <td>{c.checked_today ? <StatusBadge tone="ok">{t('cum.checked_today')}</StatusBadge> : <StatusBadge tone="wa">{c.last_checked_at ?? t('cum.never')}</StatusBadge>}</td>
                <td>{c.checked_by ?? '—'}</td>
                <td>{can('compliance.notices.update') && (
                  <button type="button" className="btn btn-secondary" onClick={() => void act(() => api.post('/compliance/mailbox-checks', { legal_entity_id: c.legal_entity_id }), t('cum.check_recorded'))}>{t('cum.record_check')}</button>
                )}</td>
              </tr>
            ))}</tbody>
          </table>
        </section>
        {can('compliance.notices.create') && (
          <section className="card" style={{ padding: 16, marginBottom: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
            <h2 style={{ width: '100%' }}>{t('cum.new_notice')}</h2>
            <div><label className="form-label" htmlFor="mb-entity">{t('cum.company')}</label>
              <select id="mb-entity" className="form-control" value={form.legal_entity_id} onChange={(e) => setForm({ ...form, legal_entity_id: e.target.value })}>
                <option value="">{t('cum.choose')}</option>
                {entities.map((e) => <option key={e.id} value={e.id}>{e.legal_name}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="mb-ref">{t('cum.notice_reference')}</label>
              <input id="mb-ref" className="form-control" value={form.notice_reference} onChange={(e) => setForm({ ...form, notice_reference: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="mb-dep">{t('cum.deposited_at')}</label>
              <input id="mb-dep" type="datetime-local" className="form-control" value={form.deposited_at} onChange={(e) => setForm({ ...form, deposited_at: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="mb-days">{t('cum.response_days')}</label>
              <input id="mb-days" type="number" min={1} className="form-control" value={form.response_days} onChange={(e) => setForm({ ...form, response_days: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="mb-subject">{t('cum.subject')}</label>
              <input id="mb-subject" className="form-control" value={form.subject} onChange={(e) => setForm({ ...form, subject: e.target.value })} /></div>
            <button type="button" className="btn btn-primary" onClick={() => void register()}>{t('cum.register')}</button>
          </section>
        )}
        {rows.length === 0 ? <EmptyState title={t('cum.no_notices')} text={t('cum.no_notices_text')} /> : (
          <table className="table table-sm">
            <thead><tr><th>{t('cum.notice_reference')}</th><th>{t('cum.company')}</th><th>{t('cum.effective_on')}</th><th>{t('cum.due_on')}</th><th>{t('cum.days_left')}</th><th>{t('cum.responsible')}</th><th>{t('cum.status')}</th><th /></tr></thead>
            <tbody>{rows.map((n) => (
              <tr key={n.id}>
                <td>{n.notice_reference}{n.subject && <div className="muted">{n.subject}</div>}</td>
                <td>{n.legal_entity_name}</td>
                <td>{n.effective_on ?? '—'}</td>
                <td>{n.due_on ?? '—'}</td>
                <td>{n.business_days_left ?? '—'}</td>
                <td>{n.responsible_name ?? '—'}</td>
                <td><StatusBadge tone={TONE[n.status]}>{t(`cum.notice_${n.status}`)}</StatusBadge></td>
                <td style={{ display: 'grid', gap: 4 }}>
                  {n.allowed_actions.includes('assign') && can('compliance.notices.assign') && (
                    <div style={{ display: 'flex', gap: 4, alignItems: 'end' }}>
                      <PersonPicker label={t('cum.responsible')} value={assignee[n.id] ?? null} onChange={(p) => setAssignee({ ...assignee, [n.id]: p })} search={searchActiveUsers} />
                      <button type="button" className="btn btn-secondary" disabled={!assignee[n.id]} onClick={() => void act(() => api.post(`/compliance/sunafil-notices/${n.id}/assign`, { responsible_user_id: assignee[n.id]?.id }), t('cum.assigned'))}>{t('cum.assign')}</button>
                    </div>
                  )}
                  {n.allowed_actions.includes('prepare') && can('compliance.notices.update') && (
                    <button type="button" className="btn btn-tertiary" onClick={() => void act(() => api.post(`/compliance/sunafil-notices/${n.id}/prepare`), t('cum.done'))}>{t('cum.prepare')}</button>
                  )}
                  {n.allowed_actions.includes('answer') && can('compliance.notices.answer') && (
                    <div style={{ display: 'flex', gap: 4, flexWrap: 'wrap' }}>
                      <input aria-label={t('cum.response_document')} placeholder={t('cum.response_document')} className="form-control" value={answer[n.id]?.response ?? ''}
                        onChange={(e) => setAnswer({ ...answer, [n.id]: { response: e.target.value, receipt: answer[n.id]?.receipt ?? '' } })} />
                      <input aria-label={t('cum.receipt_document')} placeholder={t('cum.receipt_document')} className="form-control" value={answer[n.id]?.receipt ?? ''}
                        onChange={(e) => setAnswer({ ...answer, [n.id]: { response: answer[n.id]?.response ?? '', receipt: e.target.value } })} />
                      <button type="button" className="btn btn-primary" onClick={() => void act(() => api.post(`/compliance/sunafil-notices/${n.id}/answer`, { response_document_id: answer[n.id]?.response, receipt_document_id: answer[n.id]?.receipt }), t('cum.answered'))}>{t('cum.answer')}</button>
                    </div>
                  )}
                  {n.allowed_actions.includes('close') && can('compliance.notices.close') && (
                    <button type="button" className="btn btn-tertiary" onClick={() => void act(() => api.post(`/compliance/sunafil-notices/${n.id}/close`, { reason: n.status === 'overdue' ? t('cum.close_overdue_reason') : null }), t('cum.done'))}>{t('cum.archive')}</button>
                  )}
                </td>
              </tr>
            ))}</tbody>
          </table>
        )}
        {toastNode}
      </main>
    </>
  )
}
