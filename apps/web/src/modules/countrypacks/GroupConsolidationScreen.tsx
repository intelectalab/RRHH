'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate, formatNumber } from '@/lib/format'
import { useT } from '@/lib/useT'
import { PageHeader } from '@/ui/components/PageHeader'
import { ErrorState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'

type Amount = { amount: string; currency: string }
type Row = { legal_entity_id: string; legal_name: string; country_code: string; country_pack: string | null; payroll_available: boolean; headcount: number; cost_period?: string | null; cost?: Amount | null; cost_converted?: Amount | null }
type Rate = { from: string; to: string; rate: string; rate_date: string; referential: boolean }
type Report = { reporting_currency: string; as_of: string; headcount: number; entities: Row[]; total_cost: Amount | null; cost_incomplete: boolean; exchange_rates: Rate[] }

/**
 * PAI-4 · Consolidado del grupo con empresas en varios países: dotación y costo de la última planilla cerrada de
 * cada empresa convertido a la moneda de reporte, con el tipo de cambio usado. El cálculo lo hace la API.
 */
export function GroupConsolidationScreen() {
  const { t, locale } = useT()
  const [currency, setCurrency] = useState('')
  const [data, setData] = useState<Report | null>(null)
  const [failed, setFailed] = useState(false)

  const load = useCallback(() => {
    setFailed(false)
    api.get<{ data: Report }>(`/reports/group-consolidation${currency.length === 3 ? `?currency=${currency}` : ''}`).then((r) => setData(r.data)).catch(() => setFailed(true))
  }, [currency])
  useEffect(load, [load])

  const money = (a: Amount | null | undefined) => (a ? `${formatNumber(locale, a.amount)} ${a.currency}` : '—')

  return (
    <>
      <PageHeader title={t('cpack.group_title')} sub={t('cpack.group_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <div className="row g-2 mb-3">
          <div className="col-md-3">
            <label className="form-label" htmlFor="gc-cur">{t('cpack.currency')}</label>
            <input id="gc-cur" className="form-control" maxLength={3} value={currency} onChange={(e) => setCurrency(e.target.value.toUpperCase())} placeholder={data?.reporting_currency ?? ''} />
          </div>
        </div>
        {failed && <ErrorState text={t('common.error')} retryLabel={t('common.retry')} onRetry={load} />}
        {data && (
          <>
            <p>{t('cpack.group_summary', { n: data.headcount, currency: data.reporting_currency, date: formatDate(locale, data.as_of) })}{data.total_cost && <> · <strong>{money(data.total_cost)}</strong></>}{data.cost_incomplete && <> · <StatusBadge tone="wa">{t('cpack.incomplete')}</StatusBadge></>}</p>
            <div className="table-responsive card mb-3">
              <table className="table mb-0">
                <thead><tr><th scope="col">{t('cpack.col_entity')}</th><th scope="col">{t('cpack.col_country')}</th><th scope="col">{t('cpack.col_headcount')}</th><th scope="col">{t('cpack.col_cost')}</th><th scope="col">{t('cpack.col_converted')}</th></tr></thead>
                <tbody>
                  {data.entities.map((e) => (
                    <tr key={e.legal_entity_id}>
                      <td>{e.legal_name}</td>
                      <td>{e.country_code} · {e.country_pack ?? t('cpack.no_pack')}{!e.payroll_available && <> · <StatusBadge tone="wa">{t('cpack.payroll_no')}</StatusBadge></>}</td>
                      <td>{e.headcount}</td>
                      <td>{data.total_cost ? <>{money(e.cost)}{e.cost_period ? <span className="small text-secondary"> · {e.cost_period}</span> : null}</> : '—'}</td>
                      <td>{data.total_cost ? money(e.cost_converted) : '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            {data.exchange_rates.length > 0 && (
              <section className="card"><div className="card-body">
                <h2 className="h6">{t('cpack.rates')}</h2>
                <ul className="list-unstyled mb-0">{data.exchange_rates.map((r) => <li key={`${r.from}${r.to}`}>{t('cpack.rate_line', { from: r.from, rate: r.rate, to: r.to, date: formatDate(locale, r.rate_date) })}{r.referential && <> · <StatusBadge tone="wa">{t('cpack.referential')}</StatusBadge></>}</li>)}</ul>
              </div></section>
            )}
          </>
        )}
      </main>
    </>
  )
}
