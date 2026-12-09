'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate, formatNumber } from '@/lib/format'
import { useT } from '@/lib/useT'
import type { ProfileTabContext } from '@/modules/people/profile/types'
import { useSession } from '@/modules/session/SessionProvider'
import { Card } from '@/ui/components/Card'
import { Notice } from '@/ui/components/Notice'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { SKILL_TONE, type EmploymentSkill, type Gaps } from './types'

const STATE_TONE = { met: 'ok', below: 'wa', not_assessed: 'gr', not_required: 'in' } as const

/**
 * CMP-4 · Ficha → Competencias: nivel actual frente al requerido por el puesto, con la fuente y la fecha (RN-CMP-02);
 * sin nivel registrado se muestra «sin evaluar» (RN-CMP-03). Debajo, las habilidades y certificaciones (CMP-3).
 */
export function CompetenciesTab({ header }: ProfileTabContext) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [gaps, setGaps] = useState<Gaps | null>(null)
  const [skills, setSkills] = useState<EmploymentSkill[]>([])
  const [error, setError] = useState<string | null>(null)

  const load = useCallback(async () => {
    try {
      if (can('performance.competencies.view_levels')) setGaps((await api.get<{ data: Gaps }>(`/employments/${header.id}/competency-gaps`)).data)
      if (can('performance.skills.view')) setSkills((await api.get<{ data: EmploymentSkill[] }>(`/employments/${header.id}/skills`)).data)
      setError(null)
    } catch (e) { setError(e instanceof Error ? e.message : t('cmp.error')) }
  }, [can, header.id, t])

  useEffect(() => { void load() }, [load])

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {error && <Notice tone="error">{error}</Notice>}
      {gaps && (
        <Card title={t('cmp.tab_title_gaps')} context={gaps.job_profile_name ?? t('cmp.no_job_profile')}>
          {gaps.items.length === 0 ? <EmptyState title={t('cmp.no_profile')} text={t('cmp.no_profile_text')} /> : (
            <div className="tabla-wrap">
              <table className="table">
                <thead><tr><th>{t('cmp.competency')}</th><th>{t('cmp.required_level')}</th><th>{t('cmp.current_level')}</th><th>{t('cmp.gap')}</th><th>{t('cmp.source')}</th></tr></thead>
                <tbody>
                  {gaps.items.map((g) => (
                    <tr key={g.competency_id}>
                      <td>{g.name}</td>
                      <td>{g.required_level ?? '—'}</td>
                      <td>{g.current_level !== null ? formatNumber(locale, g.current_level) : <StatusBadge tone="gr">{t('cmp.not_assessed')}</StatusBadge>}</td>
                      <td><StatusBadge tone={STATE_TONE[g.state]}>{g.gap !== null ? formatNumber(locale, g.gap) : t(`cmp.state_${g.state}`)}</StatusBadge></td>
                      <td>{g.source ? `${t(`cmp.source_${g.source}`)} · ${formatDate(locale, g.assessed_on)}` : '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </Card>
      )}
      <Card title={t('cmp.tab_title_skills')}>
        {skills.length === 0 ? <p className="text-secondary">{t('cmp.no_skills')}</p> : (
          <ul className="portal-list">
            {skills.map((s) => (
              <li key={s.id}>
                <b>{s.skill_name}</b> {t('cmp.declared_validated', { declared: s.declared_level ?? '—', validated: s.level ?? '—', max: s.max_level ?? '—' })}{' '}
                <StatusBadge tone={s.needs_revalidation ? 'wa' : SKILL_TONE[s.status]}>{t(s.needs_revalidation ? 'cmp.needs_revalidation' : `cmp.skill_status_${s.status}`)}</StatusBadge>
                {s.expires_on && <span className="sub2"> {t('cmp.expires', { date: formatDate(locale, s.expires_on) })}</span>}
              </li>
            ))}
          </ul>
        )}
      </Card>
    </div>
  )
}
