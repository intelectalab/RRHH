'use client'

import Link from 'next/link'
import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate, formatDateTime } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState, ErrorState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { errorText } from './shared'

type Approval = { decision: 'approved' | 'rejected'; comment: string | null; decided_at: string }
type Period = { id: string; period: string; kind: string; status: string; group_name: string; payment_date: string | null; approval: Approval | null }

const READY = ['calculated', 'in_review', 'approved']

/**
 * EST-5 · Portal de la empresa cliente del estudio: periodos de planilla con su aprobación; aprobar o devolver con
 * motivo la planilla que preparó el estudio, y accesos a las novedades del periodo y a las boletas.
 */
export function ClientPortalScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const [periods, setPeriods] = useState<Period[] | null>(null)
  const [hasFirm, setHasFirm] = useState(true)
  const [failed, setFailed] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [comments, setComments] = useState<Record<string, string>>({})

  const load = useCallback(() => {
    setFailed(false)
    api.get<{ data: Period[]; meta?: { has_active_firm?: boolean } }>('/partner-portal/periods')
      .then((r) => { setPeriods(r.data); setHasFirm(r.meta?.has_active_firm ?? true) }).catch(() => setFailed(true))
  }, [])
  useEffect(load, [load])

  async function decide(id: string, decision: 'approved' | 'rejected') {
    setError(null)
    try {
      await api.post(`/payroll-periods/${id}/client-approval`, { decision, comment: comments[id] || null })
      load()
    } catch (err) {
      setError(errorText(err, t))
    }
  }

  return (
    <>
      <PageHeader title={t('partner.portal_title')} sub={t('partner.portal_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <div className="d-flex gap-2 mb-3">
          {can('payroll.incidents.create') && <Link className="btn btn-sec btn-sm" href="/nomina/periodos">{t('partner.portal_incidents')}</Link>}
          {can('payroll.payslips.view') && <Link className="btn btn-sec btn-sm" href="/nomina/boletas">{t('partner.portal_payslips')}</Link>}
        </div>
        {error && <Notice tone="error">{error}</Notice>}
        {failed && <ErrorState text={t('common.error')} retryLabel={t('common.retry')} onRetry={load} />}
        {periods && !hasFirm && (
          <Notice tone="info" title={t('partner.no_firm_title')} action={can('partner.clients.grant_access') ? <Link className="btn btn-sec btn-sm" href="/configuracion/acceso-estudio">{t('partner.no_firm_action')}</Link> : undefined}>{t('partner.no_firm_text')}</Notice>
        )}
        {periods && periods.length === 0 && <EmptyState title={t('partner.portal_empty_title')} text={t('partner.portal_empty')} />}
        {periods && periods.map((p) => (
          <section key={p.id} className="card mb-3">
            <div className="card-body">
              <h2 className="h6">{p.group_name} · {p.period} · <StatusBadge tone="in">{t(`partner.pst_${p.status}`)}</StatusBadge></h2>
              <p className="small text-secondary">
                {p.payment_date ? t('partner.payment_on', { date: formatDate(locale, p.payment_date) }) : ''}
                {p.approval ? ` · ${t(`partner.dec_${p.approval.decision}`, { date: formatDateTime(locale, p.approval.decided_at) })}` : READY.includes(p.status) ? ` · ${t('partner.pending_approval')}` : ''}
              </p>
              {p.approval?.comment && <p className="small">{p.approval.comment}</p>}
              {READY.includes(p.status) && p.approval?.decision !== 'approved' && (
                <div className="row g-2">
                  <div className="col-md-8">
                    <label className="form-label" htmlFor={`cp-${p.id}`}>{t('partner.comment')}</label>
                    <input id={`cp-${p.id}`} className="form-control" value={comments[p.id] ?? ''} onChange={(e) => setComments((c) => ({ ...c, [p.id]: e.target.value }))} />
                  </div>
                  <div className="col-md-4 d-flex align-items-end gap-2">
                    <button type="button" className="btn btn-primary" onClick={() => void decide(p.id, 'approved')}>{t('partner.approve')}</button>
                    <button type="button" className="btn btn-sec" onClick={() => void decide(p.id, 'rejected')}>{t('partner.reject')}</button>
                  </div>
                </div>
              )}
            </div>
          </section>
        ))}
      </main>
    </>
  )
}
