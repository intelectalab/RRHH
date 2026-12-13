'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'

type Assessment = { id: string; kind: string; provider: string | null; status: string; requested_at: string; completed_at: string | null; result?: { score: number | null; summary: string | null } | null }
type Integration = { id: string; name: string; category: string | null; status: string }

const KINDS = ['psychometric', 'references', 'education', 'identity', 'criminal_record', 'credit', 'other']

/** INT-7 · Evaluaciones externas en la ficha del candidato. El resultado solo viaja con el permiso sensible. */
export function ExternalAssessmentsPanel({ candidateId }: { candidateId: string }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [rows, setRows] = useState<Assessment[]>([])
  const [providers, setProviders] = useState<Integration[]>([])
  const [form, setForm] = useState({ integration_id: '', kind: 'psychometric', consent_confirmed: false })
  const [msg, setMsg] = useState<{ tone: 'ok' | 'error'; text: string } | null>(null)
  const view = can('integrations.assessments.view')
  const request = can('integrations.assessments.request') && can('integrations.connections.view')
  const load = useCallback(async () => {
    try {
      if (view) setRows((await api.get<{ data: Assessment[] }>(`/candidates/${candidateId}/external-assessments`)).data)
      if (request) setProviders((await api.get<{ data: Integration[] }>('/integrations?filter[category]=ats')).data.filter((i) => i.status === 'active'))
    } catch (e) { setMsg({ tone: 'error', text: e instanceof Error ? e.message : t('intg.error') }) }
  }, [candidateId, view, request, t])
  useEffect(() => { void load() }, [load])
  if (!view && !request) return null
  const send = async () => {
    try {
      await api.post(`/candidates/${candidateId}/external-assessments`, form)
      setMsg({ tone: 'ok', text: t('intg.as_requested') })
      await load()
    } catch (e) { setMsg({ tone: 'error', text: e instanceof Error ? e.message : t('intg.error') }) }
  }

  return (
    <div style={{ display: 'grid', gap: 6 }}>
      <h3>{t('intg.as_title')}</h3>
      <p className="sub2">{t('intg.as_note')}</p>
      {msg && <Notice tone={msg.tone} onDismiss={() => setMsg(null)}>{msg.text}</Notice>}
      {view && (rows.length === 0 ? <p className="sub2">{t('intg.as_none')}</p> : (
        <ul>{rows.map((r) => (
          <li key={r.id}>{t(`intg.as_kind_${r.kind}`)} · {t(`intg.as_status_${r.status}`)} · {formatDate(locale, r.completed_at ?? r.requested_at)}
            {r.result && <div className="sub2">{r.result.score !== null && t('intg.as_score', { score: r.result.score })} {r.result.summary ?? ''}</div>}</li>
        ))}</ul>
      ))}
      {request && providers.length > 0 && (
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          <div><label className="form-label" htmlFor="as-provider">{t('intg.as_provider')}</label>
            <select id="as-provider" className="form-control" value={form.integration_id} onChange={(e) => setForm({ ...form, integration_id: e.target.value })}>
              <option value="" />{providers.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select></div>
          <div><label className="form-label" htmlFor="as-kind">{t('intg.as_kind')}</label>
            <select id="as-kind" className="form-control" value={form.kind} onChange={(e) => setForm({ ...form, kind: e.target.value })}>
              {KINDS.map((k) => <option key={k} value={k}>{t(`intg.as_kind_${k}`)}</option>)}</select></div>
          {['criminal_record', 'credit'].includes(form.kind) && (
            <label><input type="checkbox" checked={form.consent_confirmed} onChange={(e) => setForm({ ...form, consent_confirmed: e.target.checked })} /> {t('intg.as_consent')}</label>
          )}
          <button type="button" className="btn btn-secondary btn-sm" disabled={!form.integration_id} onClick={() => void send()}>{t('intg.as_request')}</button>
        </div>
      )}
    </div>
  )
}
