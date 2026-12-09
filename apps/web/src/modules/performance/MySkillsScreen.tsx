'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Card } from '@/ui/components/Card'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { SKILL_TONE, type EmploymentSkill, type Skill } from './types'

/**
 * CMP-3 · Portal → Mis habilidades: declarar habilidades y certificaciones propias (quedan «declaradas» hasta que el
 * jefe las valida, RN-CMP-04) y ver vencimientos y revalidaciones.
 */
export function MySkillsScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const [rows, setRows] = useState<EmploymentSkill[]>([])
  const [catalog, setCatalog] = useState<Skill[]>([])
  const [error, setError] = useState<string | null>(null)
  const [form, setForm] = useState({ skill_id: '', declared_level: '', expires_on: '', certificate_number: '', evidence_note: '' })

  const load = useCallback(async () => {
    try {
      setRows((await api.get<{ data: EmploymentSkill[] }>('/me/skills')).data)
      setCatalog((await api.get<{ data: Skill[] }>('/skills')).data)
      setError(null)
    } catch (e) { setError(e instanceof Error ? e.message : t('cmp.error')) }
  }, [t])

  useEffect(() => { void load() }, [load])

  const chosen = catalog.find((s) => s.id === form.skill_id)

  const declare = async () => {
    try {
      await api.post('/me/skills', {
        skill_id: form.skill_id, declared_level: Number(form.declared_level),
        expires_on: form.expires_on || undefined, certificate_number: form.certificate_number || undefined, evidence_note: form.evidence_note || undefined,
      })
      setForm({ skill_id: '', declared_level: '', expires_on: '', certificate_number: '', evidence_note: '' })
      await load()
    } catch (e) { setError(e instanceof Error ? e.message : t('cmp.error')) }
  }

  return (
    <>
      <PageHeader title={t('cmp.my_title')} sub={t('cmp.my_sub')} />
      <main className="main portal-main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error">{error}</Notice>}
        {can('performance.skills.declare') && (
          <Card title={t('cmp.declare')}>
            <div style={{ display: 'grid', gap: 8 }}>
              <label className="form-label" htmlFor="ms-skill">{t('cmp.skill')}</label>
              <select id="ms-skill" className="form-control" value={form.skill_id} onChange={(e) => setForm({ ...form, skill_id: e.target.value })}>
                <option value="">{t('cmp.choose')}</option>
                {catalog.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
              </select>
              <label className="form-label" htmlFor="ms-level">{t('cmp.level_of', { max: chosen?.max_level ?? 5 })}</label>
              <input id="ms-level" inputMode="numeric" className="form-control" value={form.declared_level} onChange={(e) => setForm({ ...form, declared_level: e.target.value })} />
              {chosen?.kind === 'certification' && (
                <>
                  <label className="form-label" htmlFor="ms-num">{t('cmp.certificate_number')}</label>
                  <input id="ms-num" className="form-control" value={form.certificate_number} onChange={(e) => setForm({ ...form, certificate_number: e.target.value })} />
                  <label className="form-label" htmlFor="ms-exp">{t('cmp.expires_on')}</label>
                  <input id="ms-exp" type="date" className="form-control" value={form.expires_on} onChange={(e) => setForm({ ...form, expires_on: e.target.value })} />
                </>
              )}
              <label className="form-label" htmlFor="ms-ev">{t('cmp.evidence_note')}</label>
              <textarea id="ms-ev" className="form-control" rows={2} value={form.evidence_note} onChange={(e) => setForm({ ...form, evidence_note: e.target.value })} />
              <div><button type="button" className="btn btn-primary" disabled={!form.skill_id || !form.declared_level} onClick={() => void declare()}>{t('cmp.declare_button')}</button></div>
            </div>
          </Card>
        )}
        {rows.length === 0 ? <EmptyState title={t('cmp.my_empty_title')} text={t('cmp.my_empty_text')} /> : (
          <div className="portal-cards">
            {rows.map((r) => (
              <Card key={r.id} title={r.skill_name ?? ''}>
                <ul className="portal-list">
                  <li><StatusBadge tone={r.needs_revalidation ? 'wa' : SKILL_TONE[r.status]}>{t(r.needs_revalidation ? 'cmp.needs_revalidation' : `cmp.skill_status_${r.status}`)}</StatusBadge></li>
                  <li>{t('cmp.declared_validated', { declared: r.declared_level ?? '—', validated: r.level ?? '—', max: r.max_level ?? '—' })}</li>
                  {r.expires_on && <li>{t('cmp.expires', { date: formatDate(locale, r.expires_on) })}</li>}
                  {r.revalidate_on && <li className="sub2">{t('cmp.revalidate', { date: formatDate(locale, r.revalidate_on) })}</li>}
                  {r.decision_comment && <li className="sub2">{r.decision_comment}</li>}
                </ul>
              </Card>
            ))}
          </div>
        )}
      </main>
    </>
  )
}
