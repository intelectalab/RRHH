'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { askConfirm } from '@/ui/dialogs'
import { useSession } from '@/modules/session/SessionProvider'
import { Card } from '@/ui/components/Card'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { text, type Row } from './types'

type Candidate = { id: string; person_name: string | null }
type Election = Row & { candidates?: Candidate[]; has_voted?: boolean; election_date?: string | null }

/**
 * Portal → SST (SST-1 · SST-10): reportar un incidente o condición insegura (también de forma anónima, RN-SST-12) y votar
 * en la elección del comité de SST (voto secreto, RN-SST-14). La API valida el padrón y que se vote una sola vez.
 */
export function MySstScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const [error, setError] = useState<string | null>(null)
  const [done, setDone] = useState<string | null>(null)
  const [elections, setElections] = useState<Election[]>([])
  const [form, setForm] = useState({ kind: 'incident', occurred_at: '', description: '', anonymous: false })

  const fail = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('sst.error')), [t])
  const load = useCallback(async () => {
    if (!can('sst.elections.vote')) return
    try { setElections((await api.get<{ data: Election[] }>('/me/sst-elections')).data) } catch (e) { fail(e) }
  }, [can, fail])
  useEffect(() => { void load() }, [load])

  const report = async () => {
    try {
      await api.post('/me/sst-incidents', { kind: form.kind, description: form.description, is_anonymous_report: form.anonymous,
        occurred_at: form.occurred_at ? new Date(form.occurred_at).toISOString() : '', client_id: crypto.randomUUID() })
      setForm({ ...form, description: '' }); setDone(t('sst.my_reported'))
    } catch (e) { fail(e) }
  }
  const vote = async (election: Election, candidate: Candidate) => {
    if (!(await askConfirm(t('sst.my_confirm_vote', { name: candidate.person_name ?? '' }), { danger: true }))) return
    try { await api.post(`/sst/elections/${election.id}/votes`, { candidate_id: candidate.id }); setDone(t('sst.my_voted')); await load() } catch (e) { fail(e) }
  }

  return (
    <>
      <PageHeader title={t('sst.my_title')} sub={t('sst.my_sub')} />
      <main className="main portal-main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {done && <Notice tone="ok" onDismiss={() => setDone(null)}>{done}</Notice>}
        {can('sst.incidents.create') && (
          <Card title={t('sst.my_report_title')}>
            <div style={{ display: 'grid', gap: 8 }}>
              <div><label className="form-label" htmlFor="my-sst-kind">{t('sst.kind')}</label>
                <select id="my-sst-kind" className="form-control" value={form.kind} onChange={(e) => setForm({ ...form, kind: e.target.value })}>
                  {['incident', 'dangerous_incident', 'work_accident'].map((k) => <option key={k} value={k}>{t(`sst.kind_${k}`)}</option>)}
                </select></div>
              <div><label className="form-label" htmlFor="my-sst-when">{t('sst.occurred_at')}</label>
                <input id="my-sst-when" className="form-control" type="datetime-local" value={form.occurred_at} onChange={(e) => setForm({ ...form, occurred_at: e.target.value })} /></div>
              <div><label className="form-label" htmlFor="my-sst-desc">{t('sst.description')}</label>
                <textarea id="my-sst-desc" className="form-control" value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} /></div>
              <label><input type="checkbox" checked={form.anonymous} onChange={(e) => setForm({ ...form, anonymous: e.target.checked })} /> {t('sst.my_anonymous')}</label>
              <div><button type="button" className="btn btn-primary" onClick={() => void report()}>{t('sst.report')}</button></div>
            </div>
          </Card>
        )}
        {elections.map((e) => (
          <Card key={e.id} title={t('sst.my_election_title', { date: formatDate(locale, text(e.election_date)) })}>
            {e.has_voted ? <p>{t('sst.my_already_voted')}</p> : e.status !== 'voting' ? <p className="sub2">{t('sst.my_voting_closed')}</p> : (
              <ul>{(e.candidates ?? []).map((c) => (
                <li key={c.id}>{c.person_name} <button type="button" className="btn btn-tertiary" onClick={() => void vote(e, c)}>{t('sst.my_vote')}</button></li>
              ))}</ul>
            )}
          </Card>
        ))}
      </main>
    </>
  )
}
