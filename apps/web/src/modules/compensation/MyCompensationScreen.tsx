'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { notifyLoadError } from '@/lib/loadErrors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { Card } from '@/ui/components/Card'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { money } from './SalaryBandsScreen'
import type { Money, PolicyCommunication } from './types'

type Total = { employment_id: string; base_salary: Money | null; monthly_fixed_total: Money[]; history: Array<{ valid_from: string; base_salary: Money; change_pct: string | null }> }

/**
 * Portal → Mi compensación (COM-1 · COM-7): la política remunerativa que me comunicaron, con acuse por firma simple
 * (nombre completo), y mi compensación total si la organización la publica. La API decide qué se muestra.
 */
export function MyCompensationScreen() {
  const { t, locale } = useT()
  const [comms, setComms] = useState<PolicyCommunication[]>([])
  const [totals, setTotals] = useState<Total[] | null>(null)
  const [names, setNames] = useState<Record<string, string>>({})
  const [error, setError] = useState<string | null>(null)

  const load = useCallback(async () => {
    try {
      setComms((await api.get<{ data: PolicyCommunication[] }>('/me/salary-policy-communications')).data)
      try { setTotals((await api.get<{ data: Total[] }>('/me/total-compensation')).data) } catch (e) { setTotals(null); notifyLoadError(e) }
      setError(null)
    } catch (e) { setError(e instanceof Error ? e.message : t('com.error')) }
  }, [t])

  useEffect(() => { void load() }, [load])

  const acknowledge = async (id: string) => {
    try { await api.post(`/me/salary-policy-communications/${id}/acknowledge`, { full_name: names[id] ?? '' }); await load() } catch (e) { setError(e instanceof Error ? e.message : t('com.error')) }
  }

  return (
    <>
      <PageHeader title={t('com.my_title')} sub={t('com.my_sub')} />
      <main className="main portal-main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error">{error}</Notice>}
        {comms.length === 0 ? <EmptyState title={t('com.my_empty_title')} text={t('com.my_empty_text')} /> : comms.map((c) => (
          <Card key={c.id} title={c.policy_title ?? t('com.policy')}>
            <div style={{ display: 'grid', gap: 8 }}>
              <p className="sub2">{t('com.communicated_on', { date: formatDate(locale, c.communicated_at) })}</p>
              {c.policy_criteria && <p style={{ whiteSpace: 'pre-wrap' }}>{c.policy_criteria}</p>}
              {c.acknowledged_at ? <StatusBadge tone="ok">{t('com.acknowledged_on', { date: formatDate(locale, c.acknowledged_at), name: c.acknowledged_by_name ?? '' })}</StatusBadge> : (
                <>
                  <label className="form-label" htmlFor={`ack-${c.id}`}>{t('com.sign_full_name')}</label>
                  <input id={`ack-${c.id}`} className="form-control" value={names[c.id] ?? ''} onChange={(e) => setNames({ ...names, [c.id]: e.target.value })} />
                  <div><button type="button" className="btn btn-primary" disabled={(names[c.id] ?? '').trim().length < 3} onClick={() => void acknowledge(c.id)}>{t('com.acknowledge')}</button></div>
                </>
              )}
            </div>
          </Card>
        ))}
        {totals && totals.map((tc) => (
          <Card key={tc.employment_id} title={t('com.my_total')}>
            <p><b>{money(tc.base_salary, locale)}</b></p>
            <ol>{tc.history.map((h) => <li key={h.valid_from}>{formatDate(locale, h.valid_from)}: {money(h.base_salary, locale)}</li>)}</ol>
          </Card>
        ))}
      </main>
    </>
  )
}
