'use client'

import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { formatDate, formatDateTime } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState, ErrorState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { errorText } from './shared'

type Group = { payroll_group_id: string; group_name: string; period: string | null; status: string | null; payment_date: string | null }
type ClientPayroll = { tenant_id: string; name: string; access: string; groups: Group[] }
type Result = { tenant_id: string; name: string; ok: boolean; done: number; skipped: number; messages: string[] }
type Run = { id: string; action: string; params: { month?: string } | null; results: Result[]; succeeded: number; failed: number; created_at: string }

const ACTIONS = ['open_period', 'calculate', 'generate_files'] as const

/**
 * EST-3 · Planilla de todos los clientes en una pantalla (periodo, estado y fecha de pago por grupo) y acciones en
 * lote sobre los clientes elegidos: cada uno corre por separado y el resultado se muestra cliente por cliente.
 */
export function PartnerBatchScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const [overview, setOverview] = useState<ClientPayroll[] | null>(null)
  const [runs, setRuns] = useState<Run[]>([])
  const [failed, setFailed] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [selected, setSelected] = useState<string[]>([])
  const [action, setAction] = useState<(typeof ACTIONS)[number]>('open_period')
  const [month, setMonth] = useState('')
  const [last, setLast] = useState<Run | null>(null)

  const load = useCallback(() => {
    setFailed(false)
    Promise.all([api.get<{ data: ClientPayroll[] }>('/partner/payroll-overview'), api.get<{ data: Run[] }>('/partner/batch-runs')])
      .then(([o, r]) => { setOverview(o.data); setRuns(r.data) })
      .catch(() => setFailed(true))
  }, [])
  useEffect(load, [load])

  function toggle(id: string) {
    setSelected((s) => (s.includes(id) ? s.filter((x) => x !== id) : [...s, id]))
  }

  async function run(e: FormEvent) {
    e.preventDefault()
    setError(null)
    try {
      const r = await api.post<{ data: Run }>('/partner/batch-runs', { action, month, tenant_ids: selected })
      setLast(r.data)
      load()
    } catch (err) {
      setError(errorText(err, t))
    }
  }

  return (
    <>
      <PageHeader title={t('partner.batch_title')} sub={t('partner.batch_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {failed && <ErrorState text={t('common.error')} retryLabel={t('common.retry')} onRetry={load} />}
        {error && <Notice tone="error">{error}</Notice>}
        {overview && overview.length === 0 && <EmptyState title={t('partner.empty_title')} text={t('partner.empty')} />}
        {overview && overview.length > 0 && (
          <form onSubmit={run} noValidate>
            <div className="table-responsive card mb-3">
              <table className="table mb-0">
                <thead>
                  <tr>
                    <th scope="col"><span className="visually-hidden">{t('partner.select')}</span></th>
                    <th scope="col">{t('partner.col_client')}</th>
                    <th scope="col">{t('partner.col_group')}</th>
                    <th scope="col">{t('partner.col_payroll')}</th>
                    <th scope="col">{t('partner.col_payment')}</th>
                  </tr>
                </thead>
                <tbody>
                  {overview.map((c) => (c.groups.length === 0 ? [{ payroll_group_id: '', group_name: '', period: null, status: null, payment_date: null }] : c.groups).map((g, i) => (
                    <tr key={`${c.tenant_id}-${g.payroll_group_id}`}>
                      <td>{i === 0 && <input type="checkbox" className="form-check-input" aria-label={t('partner.select_client', { name: c.name })} checked={selected.includes(c.tenant_id)} onChange={() => toggle(c.tenant_id)} />}</td>
                      <td>{i === 0 ? c.name : ''}</td>
                      <td>{g.group_name || t('partner.no_groups')}</td>
                      <td>{g.period ? <>{g.period} · <StatusBadge tone="in">{t(`partner.pst_${g.status ?? 'none'}`)}</StatusBadge></> : '—'}</td>
                      <td>{g.payment_date ? formatDate(locale, g.payment_date) : '—'}</td>
                    </tr>
                  )))}
                </tbody>
              </table>
            </div>
            {can('partner.clients.run_batch') && (
              <section className="card mb-3">
                <div className="card-body row g-2">
                  <div className="col-md-4">
                    <label className="form-label" htmlFor="pb-action">{t('partner.action')}</label>
                    <select id="pb-action" className="form-select" value={action} onChange={(e) => setAction(e.target.value as (typeof ACTIONS)[number])}>
                      {ACTIONS.map((a) => <option key={a} value={a}>{t(`partner.act_${a}`)}</option>)}
                    </select>
                  </div>
                  <div className="col-md-4">
                    <label className="form-label" htmlFor="pb-month">{t('partner.month')}</label>
                    <input id="pb-month" type="month" className="form-control" value={month} onChange={(e) => setMonth(e.target.value)} />
                  </div>
                  <div className="col-md-4 d-flex align-items-end">
                    <button type="submit" className="btn btn-primary" disabled={selected.length === 0 || month === ''}>{t('partner.run', { count: selected.length })}</button>
                  </div>
                  <div className="form-text col-12">{t('partner.batch_help')}</div>
                </div>
              </section>
            )}
          </form>
        )}
        {last && (
          <section className="card mb-3" aria-live="polite">
            <div className="card-body">
              <h2 className="h6">{t('partner.result', { ok: last.succeeded, failed: last.failed })}</h2>
              <ul className="list-unstyled mb-0">
                {last.results.map((r) => (
                  <li key={r.tenant_id}>
                    <StatusBadge tone={r.ok ? 'ok' : 'er'}>{t(r.ok ? 'partner.ok' : 'partner.failed')}</StatusBadge> {r.name} · {t('partner.done_skipped', { done: r.done, skipped: r.skipped })}
                    {r.messages.length > 0 && <ul className="small text-secondary">{r.messages.map((m) => <li key={m}>{m}</li>)}</ul>}
                  </li>
                ))}
              </ul>
            </div>
          </section>
        )}
        {runs.length > 0 && (
          <section className="card">
            <div className="card-body">
              <h2 className="h6">{t('partner.history')}</h2>
              <ul className="list-unstyled mb-0">
                {runs.map((r) => (
                  <li key={r.id}>{formatDateTime(locale, r.created_at)} · {t(`partner.act_${r.action}`)} {r.params?.month ?? ''} · {t('partner.result', { ok: r.succeeded, failed: r.failed })}</li>
                ))}
              </ul>
            </div>
          </section>
        )}
      </main>
    </>
  )
}
