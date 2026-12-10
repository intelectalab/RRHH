'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import type { ProfileTabContext } from '@/modules/people/profile/types'
import { useSession } from '@/modules/session/SessionProvider'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { ENROLLMENT_TONE, money, type Eligibility, type Enrollment } from './types'

/** Ficha → Beneficios (BNF-2 · BNF-3): inscripciones de la relación laboral y para qué beneficios es elegible hoy. */
export function BenefitsTab({ header, toast }: ProfileTabContext) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [rows, setRows] = useState<Enrollment[]>([])
  const [eligibility, setEligibility] = useState<Eligibility[]>([])

  const load = useCallback(async () => {
    try {
      setRows((await api.get<{ data: Enrollment[] }>(`/employments/${header.id}/benefits`)).data)
      if (can('benefits.benefits.view')) setEligibility((await api.get<{ data: Eligibility[] }>(`/employments/${header.id}/benefit-eligibility`)).data)
    } catch (e) { toast(e instanceof Error ? e.message : t('bnf.error'), 'error') }
  }, [header.id, can, toast, t])
  useEffect(() => { void load() }, [load])

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <h2>{t('bnf.tab_enrollments')}</h2>
      {rows.length === 0 ? <EmptyState title={t('bnf.enr_empty_title')} text={t('bnf.enr_empty_text')} /> : (
        <table className="table">
          <thead><tr><th>{t('bnf.benefit')}</th><th>{t('bnf.starts_on')}</th><th>{t('bnf.cost_employee')}</th><th>{t('bnf.status')}</th></tr></thead>
          <tbody>
            {rows.map((e) => (
              <tr key={e.id}>
                <td>{e.benefit_name}{e.plan_name && <div className="sub2">{e.plan_name}</div>}{e.has_payroll_effect && <div className="sub2">{t('bnf.payroll_effect')}</div>}</td>
                <td>{formatDate(locale, e.starts_on)}{e.ends_on && ` – ${formatDate(locale, e.ends_on)}`}</td>
                <td>{money(locale, e.cost_employee)}</td>
                <td><StatusBadge tone={ENROLLMENT_TONE[e.status]}>{t(`bnf.enr_${e.status}`)}</StatusBadge></td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
      {eligibility.length > 0 && (
        <>
          <h2>{t('bnf.eligibility')}</h2>
          <ul className="portal-list">
            {eligibility.map((e) => (
              <li key={e.benefit_id}>
                <StatusBadge tone={e.eligible ? 'ok' : 'gr'}>{e.eligible ? t('bnf.eligible') : t('bnf.not_eligible')}</StatusBadge> {e.benefit_name}
                {e.reason_text && <span className="sub2"> · {e.reason_text}</span>}
              </li>
            ))}
          </ul>
        </>
      )}
    </div>
  )
}
