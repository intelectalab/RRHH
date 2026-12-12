'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { StatusBadge } from '@/ui/components/Status'
import { DEADLINE_TONE, GRIEVANCE_TONE, type Grievance } from './types'

/** Campos que pide cada acción (el servidor valida y decide; la pantalla solo los reúne). */
const ACTION_FIELDS: Record<string, string[]> = {
  admit: ['severity'], dismiss: ['reason'], assign: ['user_ids'], 'add-protection-measure': ['measure', 'detail'],
  'offer-care': [], 'refer-to-committee': [], 'start-investigation': [], 'issue-report': ['report'],
  decide: ['decision', 'outcome'], resolve: ['resolution', 'outcome', 'measures'], close: [],
}

/**
 * DEN-4 a DEN-8 · Detalle del caso para receptores e investigadores asignados: etapa y plazos con lo que falta,
 * medidas, comunicaciones a la autoridad con su cargo, bitácora y mensajes con el denunciante.
 */
export function GrievanceDetail({ id, onClose, onChanged, onError, onDone }: { id: string; onClose: () => void; onChanged: () => void; onError: (e: unknown) => void; onDone: (m: string) => void }) {
  const { t, locale } = useT()
  const [c, setC] = useState<Grievance | null>(null)
  const [action, setAction] = useState<string | null>(null)
  const [fields, setFields] = useState<Record<string, string>>({})
  const [message, setMessage] = useState('')
  const [messages, setMessages] = useState<{ id: string; author: string; body: string; sent_on: string }[]>([])
  const [receipt, setReceipt] = useState<{ id: string; file: File | null; sent_on: string } | null>(null)

  const load = useCallback(async () => {
    try {
      setC((await api.get<{ data: Grievance }>(`/grievances/${id}`)).data)
      setMessages((await api.get<{ data: typeof messages }>(`/grievances/${id}/messages`)).data)
    } catch (e) { onError(e) }
  }, [id, onError])
  useEffect(() => { void load() }, [load])

  const run = async () => {
    if (!action) return
    const body: Record<string, unknown> = { ...fields }
    if (fields.user_ids) body.user_ids = fields.user_ids.split(',').map((s) => s.trim()).filter(Boolean)
    try { await api.post(`/grievances/${id}/${action}`, body); setAction(null); setFields({}); onDone(t('den.done')); onChanged(); await load() } catch (e) { onError(e) }
  }
  const send = async () => {
    try { await api.post(`/grievances/${id}/messages`, { body: message }); setMessage(''); await load() } catch (e) { onError(e) }
  }
  const file = async () => {
    if (!receipt?.file) return
    const form = new FormData(); form.append('file', receipt.file); form.append('sent_on', receipt.sent_on)
    try { await api.postForm(`/grievances/${id}/authority-communications/${receipt.id}/register`, form); setReceipt(null); onDone(t('den.done')); await load() } catch (e) { onError(e) }
  }
  const implement = async (measure: string) => {
    try { await api.post(`/grievances/${id}/protection-measures/${measure}/implement`, {}); await load() } catch (e) { onError(e) }
  }
  const download = async (path: string) => {
    try { const { blob, filename } = await api.download(path); const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = filename; a.click() } catch (e) { onError(e) }
  }

  if (!c) return null
  return (
    <section className="card" style={{ padding: 16, display: 'grid', gap: 12 }}>
      <div style={{ display: 'flex', justifyContent: 'space-between', gap: 8, flexWrap: 'wrap' }}>
        <h2>{c.number} · {t(`den.cat_${c.category}`)}</h2>
        <button type="button" className="btn" onClick={onClose}>{t('den.close_panel')}</button>
      </div>
      <div><StatusBadge tone={GRIEVANCE_TONE[c.status] ?? 'gr'}>{t(`den.status_${c.status}`)}</StatusBadge>
        {c.procedure_stage && <span className="sub2"> · {t(`den.stage_${c.procedure_stage}`)}</span>}
        <span className="sub2"> · {c.anonymous ? t('den.anonymous_case') : t('den.identified_case')}{c.received_by_third_party ? ` · ${t('den.third_party')}` : ''}</span></div>
      {c.description && <p style={{ whiteSpace: 'pre-wrap' }}>{c.description}</p>}
      {c.reporter && <p className="sub2">{t('den.reporter')}: {c.reporter.name}{c.reporter.contact ? ` · ${c.reporter.contact}` : ''}</p>}

      {c.deadlines.length > 0 && (
        <table className="table"><thead><tr><th>{t('den.deadline')}</th><th>{t('den.due_on')}</th><th>{t('den.status')}</th></tr></thead>
          <tbody>{c.deadlines.map((d) => (
            <tr key={d.code}><td>{t(`den.deadline_${d.code}`)}<div className="sub2">{t(d.day_kind === 'business' ? 'den.business_days' : 'den.calendar_days', { n: d.parameter_value })}</div></td>
              <td>{formatDate(locale, d.due_on)}{d.days_remaining !== null && <div className="sub2">{t('den.days_remaining', { n: d.days_remaining })}</div>}{d.days_late > 0 && <div className="sub2">{t('den.days_late', { n: d.days_late })}</div>}</td>
              <td><StatusBadge tone={DEADLINE_TONE[d.status] ?? 'gr'}>{t(`den.deadline_status_${d.status}`)}</StatusBadge></td></tr>
          ))}</tbody></table>
      )}

      {(c.protection_measures ?? []).length > 0 && (
        <div><h3>{t('den.measures')}</h3><ul>{(c.protection_measures ?? []).map((m) => (
          <li key={m.id}>{t(`den.measure_${m.measure}`)} · {t('den.issued', { date: formatDate(locale, m.issued_on) })}{m.implemented_on ? ` · ${t('den.implemented', { date: formatDate(locale, m.implemented_on) })}` : ''}
            {m.status === 'ordered' && c.allowed_actions.includes('add-protection-measure') && <button type="button" className="btn btn-sm" style={{ marginLeft: 8 }} onClick={() => void implement(m.id)}>{t('den.implement')}</button>}</li>
        ))}</ul></div>
      )}

      {c.authority_communications.length > 0 && (
        <div><h3>{t('den.authority')}</h3><ul>{c.authority_communications.map((a) => (
          <li key={a.id}>{t(`den.authority_${a.kind}`)} · {a.due_on ? t('den.due', { date: formatDate(locale, a.due_on) }) : ''} · {t(`den.comm_${a.status}`)}
            <button type="button" className="btn btn-sm" style={{ marginLeft: 8 }} onClick={() => void download(`/grievances/${id}/authority-communications/${a.id}/document`)}>{t('den.pdf')}</button>
            {a.status !== 'sent' && <button type="button" className="btn btn-sm" style={{ marginLeft: 4 }} onClick={() => setReceipt({ id: a.id, file: null, sent_on: '' })}>{t('den.register_receipt')}</button>}</li>
        ))}</ul>
          {receipt && (
            <div style={{ display: 'flex', gap: 8, alignItems: 'end', flexWrap: 'wrap' }}>
              <div><label className="form-label" htmlFor="den-sent">{t('den.sent_on')}</label><input id="den-sent" type="date" className="form-control" value={receipt.sent_on} onChange={(e) => setReceipt({ ...receipt, sent_on: e.target.value })} /></div>
              <div><label className="form-label" htmlFor="den-rcpt">{t('den.receipt')}</label><input id="den-rcpt" type="file" accept=".pdf,.png,.jpg,.jpeg" onChange={(e) => setReceipt({ ...receipt, file: e.target.files?.[0] ?? null })} /></div>
              <button type="button" className="btn btn-primary" disabled={!receipt.file || !receipt.sent_on} onClick={() => void file()}>{t('den.save')}</button>
            </div>
          )}
        </div>
      )}

      <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
        {c.allowed_actions.map((a) => <button key={a} type="button" className="btn" onClick={() => { setAction(a); setFields({}) }}>{t(`den.action_${a.replace(/-/g, '_')}`)}</button>)}
      </div>
      {action && (
        <div className="card" style={{ padding: 12, display: 'grid', gap: 8 }}>
          <strong>{t(`den.action_${action.replace(/-/g, '_')}`)}</strong>
          {(ACTION_FIELDS[action] ?? []).map((f) => (
            <div key={f}><label className="form-label" htmlFor={`den-f-${f}`}>{t(`den.field_${f}`)}</label>
              {f === 'outcome' ? (
                <select id={`den-f-${f}`} className="form-control" value={fields[f] ?? ''} onChange={(e) => setFields({ ...fields, [f]: e.target.value })}>
                  <option value="" />{['substantiated', 'partially_substantiated', 'unsubstantiated', 'redirected'].map((o) => <option key={o} value={o}>{t(`den.outcome_${o}`)}</option>)}
                </select>
              ) : f === 'measure' ? (
                <select id={`den-f-${f}`} className="form-control" value={fields[f] ?? ''} onChange={(e) => setFields({ ...fields, [f]: e.target.value })}>
                  <option value="" />{['rotation', 'suspension_of_accused', 'restraining', 'remote_work', 'psychological_support', 'other'].map((o) => <option key={o} value={o}>{t(`den.measure_${o}`)}</option>)}
                </select>
              ) : f === 'severity' ? (
                <select id={`den-f-${f}`} className="form-control" value={fields[f] ?? ''} onChange={(e) => setFields({ ...fields, [f]: e.target.value })}>
                  <option value="" />{['low', 'medium', 'high', 'critical'].map((o) => <option key={o} value={o}>{t(`den.severity_${o}`)}</option>)}
                </select>
              ) : <textarea id={`den-f-${f}`} className="form-control" rows={f === 'user_ids' ? 1 : 3} value={fields[f] ?? ''} onChange={(e) => setFields({ ...fields, [f]: e.target.value })} />}
            </div>
          ))}
          <div style={{ display: 'flex', gap: 6 }}><button type="button" className="btn btn-primary" onClick={() => void run()}>{t('den.confirm')}</button><button type="button" className="btn" onClick={() => setAction(null)}>{t('den.cancel')}</button></div>
        </div>
      )}

      <div><h3>{t('den.messages')}</h3>
        <ul style={{ listStyle: 'none', padding: 0, display: 'grid', gap: 6 }}>{messages.map((m) => <li key={m.id} className="card" style={{ padding: 8 }}><div className="sub2">{t(`den.author_${m.author === 'reporter' ? 'reporter' : 'investigator'}`)} · {formatDate(locale, m.sent_on)}</div>{m.body}</li>)}</ul>
        {c.allowed_actions.length > 0 && <div style={{ display: 'flex', gap: 6, marginTop: 6 }}><input aria-label={t('den.reply')} className="form-control" value={message} onChange={(e) => setMessage(e.target.value)} /><button type="button" className="btn" disabled={!message} onClick={() => void send()}>{t('den.send_reply')}</button></div>}
      </div>

      {(c.events ?? []).length > 0 && (
        <div><h3>{t('den.log')}</h3><ul>{(c.events ?? []).map((e, i) => <li key={i}>{formatDate(locale, e.on)} · {t(`den.event_${e.event}`)}{e.by ? ` · ${e.by}` : ''}</li>)}</ul></div>
      )}
    </section>
  )
}
