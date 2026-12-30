'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate, formatNumber } from '@/lib/format'
import { useT } from '@/lib/useT'
import { askText } from '@/ui/dialogs'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { Tabs } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { SKILL_TONE, type Competency, type CompetencyProfile, type Coverage, type EmploymentSkill, type MatrixRow, type Skill, type TeamGap } from './types'

const EMPTY_LEVELS = [{ name: '', behaviors: '' }, { name: '', behaviors: '' }, { name: '', behaviors: '' }]

/**
 * Talento → Competencias (CMP-1 a CMP-4): catálogo con niveles y conductas, perfil por puesto versionado con el reporte
 * de puestos sin perfil, catálogo de habilidades, matriz con búsqueda y validación, alertas de vencimiento y brechas del
 * equipo. Los niveles vigentes y las brechas los calcula la API.
 */
export function CompetenciesScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [tab, setTab] = useState('catalog')
  const [error, setError] = useState<string | null>(null)
  const [competencies, setCompetencies] = useState<Competency[]>([])
  const [form, setForm] = useState({ code: '', name: '', family: '', scope: 'transversal', kind: 'core', description: '' })
  const [levels, setLevels] = useState(EMPTY_LEVELS)
  const [coverage, setCoverage] = useState<Coverage[]>([])
  const [profile, setProfile] = useState<CompetencyProfile | null>(null)
  const [draft, setDraft] = useState<Array<{ competency_id: string; required_level: string }>>([])
  const [skills, setSkills] = useState<Skill[]>([])
  const [skillForm, setSkillForm] = useState({ code: '', name: '', category: '', kind: 'skill', max_level: '5', validity_months: '' })
  const [matrix, setMatrix] = useState<{ rows: MatrixRow[]; skills: Array<{ skill_id: string; name: string }> }>({ rows: [], skills: [] })
  const [search, setSearch] = useState({ skill_id: '', min_level: '' })
  const [alerts, setAlerts] = useState<EmploymentSkill[]>([])
  const [gaps, setGaps] = useState<TeamGap[]>([])

  const fail = (e: unknown) => setError(e instanceof Error ? e.message : t('cmp.error'))

  const load = useCallback(async () => {
    try {
      setCompetencies((await api.get<{ data: Competency[] }>('/competencies')).data)
      setCoverage((await api.get<{ data: Coverage[] }>('/competency-profile-coverage')).data)
      setSkills((await api.get<{ data: Skill[] }>('/skills')).data)
      setAlerts((await api.get<{ data: EmploymentSkill[] }>('/skill-alerts')).data)
      if (can('performance.competencies.view_levels')) setGaps((await api.get<{ data: TeamGap[] }>('/competency-gaps')).data)
      setError(null)
    } catch (e) { setError(e instanceof Error ? e.message : t('cmp.error')) }
  }, [can, t])

  const loadMatrix = useCallback(async () => {
    try {
      const q = new URLSearchParams()
      if (search.skill_id) q.set('skill_id', search.skill_id)
      if (search.min_level) q.set('min_level', search.min_level)
      const r = await api.get<{ data: MatrixRow[]; meta: { skills: Array<{ skill_id: string; name: string }> } }>(`/skill-matrix?${q.toString()}`)
      setMatrix({ rows: r.data, skills: r.meta.skills })
    } catch (e) { setError(e instanceof Error ? e.message : t('cmp.error')) }
  }, [search, t])

  useEffect(() => { void load() }, [load])
  useEffect(() => { void loadMatrix() }, [loadMatrix])

  const createCompetency = async () => {
    try {
      await api.post('/competencies', { ...form, family: form.family || undefined, description: form.description || undefined, levels: levels.filter((l) => l.name) })
      setForm({ code: '', name: '', family: '', scope: 'transversal', kind: 'core', description: '' }); setLevels(EMPTY_LEVELS)
      toast(t('cmp.created')); await load()
    } catch (e) { fail(e) }
  }

  const toggleArchive = async (c: Competency) => {
    try { await api.post(`/competencies/${c.id}/${c.status === 'active' ? 'archive' : 'restore'}`); await load() } catch (e) { fail(e) }
  }

  const openProfile = async (jobProfileId: string) => {
    try {
      const p = (await api.get<{ data: CompetencyProfile }>(`/job-profiles/${jobProfileId}/competency-profile`)).data
      setProfile(p)
      setDraft(p.requirements.map((r) => ({ competency_id: r.competency_id, required_level: String(r.required_level) })))
    } catch (e) { fail(e) }
  }

  const saveProfile = async () => {
    if (!profile) return
    try {
      const reason = await askText(t('cmp.prompt_change_reason'), { optional: true })
      if (reason === null) return
      await api.request(`/job-profiles/${profile.job_profile_id}/competency-profile`, 'PUT', {
        requirements: draft.filter((d) => d.competency_id).map((d) => ({ competency_id: d.competency_id, required_level: Number(d.required_level) })),
        change_reason: reason || undefined,
      })
      toast(t('cmp.profile_saved')); await openProfile(profile.job_profile_id); await load()
    } catch (e) { fail(e) }
  }

  const createSkill = async () => {
    try {
      await api.post('/skills', { code: skillForm.code, name: skillForm.name, category: skillForm.category || undefined, kind: skillForm.kind, max_level: Number(skillForm.max_level), validity_months: skillForm.validity_months ? Number(skillForm.validity_months) : undefined })
      setSkillForm({ code: '', name: '', category: '', kind: 'skill', max_level: '5', validity_months: '' })
      toast(t('cmp.skill_created')); await load()
    } catch (e) { fail(e) }
  }

  const decide = async (employmentSkillId: string, action: 'validate' | 'reject') => {
    try {
      const body: Record<string, unknown> = {}
      if (action === 'reject') {
        const c = await askText(t('cmp.prompt_reject'))
        if (!c) return
        body.comment = c
      }
      await api.post(`/employment-skills/${employmentSkillId}/${action}`, body)
      toast(t('cmp.done')); await loadMatrix(); await load()
    } catch (e) { fail(e) }
  }

  const catalog = (
    <>
      {can('performance.competencies.create') && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('cmp.new')}</h2>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            <div><label className="form-label" htmlFor="cmp-code">{t('cmp.code')}</label><input id="cmp-code" className="form-control" value={form.code} onChange={(e) => setForm({ ...form, code: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="cmp-name">{t('cmp.name')}</label><input id="cmp-name" className="form-control" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="cmp-fam">{t('cmp.family')}</label><input id="cmp-fam" className="form-control" value={form.family} onChange={(e) => setForm({ ...form, family: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="cmp-scope">{t('cmp.scope')}</label>
              <select id="cmp-scope" className="form-control" value={form.scope} onChange={(e) => setForm({ ...form, scope: e.target.value })}>
                {['transversal', 'specific'].map((s) => <option key={s} value={s}>{t(`cmp.scope_${s}`)}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="cmp-kind">{t('cmp.kind')}</label>
              <select id="cmp-kind" className="form-control" value={form.kind} onChange={(e) => setForm({ ...form, kind: e.target.value })}>
                {['core', 'leadership', 'functional', 'technical'].map((k) => <option key={k} value={k}>{t(`cmp.kind_${k}`)}</option>)}
              </select></div>
          </div>
          <h3>{t('cmp.levels')}</h3>
          {levels.map((l, i) => (
            <div key={i} style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
              <div><label className="form-label" htmlFor={`lv-n-${i}`}>{t('cmp.level_n', { n: i + 1 })}</label>
                <input id={`lv-n-${i}`} className="form-control" value={l.name} onChange={(e) => setLevels(levels.map((x, j) => (j === i ? { ...x, name: e.target.value } : x)))} /></div>
              <div style={{ flex: 1, minWidth: 240 }}><label className="form-label" htmlFor={`lv-b-${i}`}>{t('cmp.behaviors')}</label>
                <textarea id={`lv-b-${i}`} className="form-control" rows={2} value={l.behaviors} onChange={(e) => setLevels(levels.map((x, j) => (j === i ? { ...x, behaviors: e.target.value } : x)))} /></div>
            </div>
          ))}
          <div style={{ display: 'flex', gap: 8 }}>
            <button type="button" className="btn btn-ter btn-sm" onClick={() => setLevels([...levels, { name: '', behaviors: '' }])}>{t('cmp.add_level')}</button>
            <button type="button" className="btn btn-primary" disabled={!form.code || !form.name} onClick={() => void createCompetency()}>{t('cmp.create')}</button>
          </div>
        </section>
      )}
      <section className="card">
        {competencies.length === 0 ? <EmptyState title={t('cmp.empty_title')} text={t('cmp.empty_text')} /> : (
          <div className="tabla-wrap">
            <table className="table">
              <thead><tr><th>{t('cmp.name')}</th><th>{t('cmp.family')}</th><th>{t('cmp.scope')}</th><th>{t('cmp.levels')}</th><th /></tr></thead>
              <tbody>
                {competencies.map((c) => (
                  <tr key={c.id}>
                    <td><b>{c.name}</b><div className="sub2">{c.code}</div></td>
                    <td>{c.family ?? '—'}</td>
                    <td>{t(`cmp.scope_${c.scope}`)}</td>
                    <td><ol>{c.levels.map((l) => <li key={l.level}><b>{l.name}</b>{l.behaviors ? `: ${l.behaviors}` : ''}</li>)}</ol></td>
                    <td>{can('performance.competencies.archive') && <button type="button" className="btn btn-ter btn-sm" onClick={() => void toggleArchive(c)}>{t(c.status === 'active' ? 'cmp.archive' : 'cmp.restore')}</button>}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
    </>
  )

  const profiles = (
    <>
      {coverage.some((c) => !c.has_profile) && <Notice tone="warn" title={t('cmp.missing_profiles', { n: coverage.filter((c) => !c.has_profile).length })}>{t('cmp.missing_profiles_text')}</Notice>}
      <section className="card">
        <div className="tabla-wrap">
          <table className="table">
            <thead><tr><th>{t('cmp.job_profile')}</th><th>{t('cmp.requirements')}</th><th>{t('cmp.version')}</th><th>{t('cmp.occupants')}</th><th /></tr></thead>
            <tbody>
              {coverage.map((c) => (
                <tr key={c.job_profile_id}>
                  <td>{c.name}<div className="sub2">{c.code}</div></td>
                  <td>{c.has_profile ? c.requirements : <StatusBadge tone="wa">{t('cmp.no_profile')}</StatusBadge>}</td>
                  <td>{c.version ?? '—'}</td><td>{c.occupants}</td>
                  <td><button type="button" className="btn btn-ter btn-sm" onClick={() => void openProfile(c.job_profile_id)}>{t('cmp.edit_profile')}</button></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </section>
      {profile && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('cmp.profile_of', { name: profile.name })}</h2>
          <p className="sub2">{profile.version ? t('cmp.version_from', { v: profile.version, date: formatDate(locale, profile.effective_on) }) : t('cmp.no_profile')}</p>
          {draft.map((d, i) => (
            <div key={i} style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
              <select aria-label={t('cmp.competency')} className="form-control" style={{ maxWidth: 320 }} value={d.competency_id} onChange={(e) => setDraft(draft.map((x, j) => (j === i ? { ...x, competency_id: e.target.value } : x)))}>
                <option value="">{t('cmp.choose')}</option>
                {competencies.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </select>
              <input aria-label={t('cmp.required_level')} inputMode="numeric" className="form-control" style={{ maxWidth: 100 }} value={d.required_level} onChange={(e) => setDraft(draft.map((x, j) => (j === i ? { ...x, required_level: e.target.value } : x)))} />
              <button type="button" className="btn btn-ter btn-sm" onClick={() => setDraft(draft.filter((_, j) => j !== i))}>{t('cmp.remove')}</button>
            </div>
          ))}
          {can('performance.competencies.update') && (
            <div style={{ display: 'flex', gap: 8 }}>
              <button type="button" className="btn btn-ter btn-sm" onClick={() => setDraft([...draft, { competency_id: '', required_level: '2' }])}>{t('cmp.add_requirement')}</button>
              <button type="button" className="btn btn-primary" onClick={() => void saveProfile()}>{t('cmp.save_profile')}</button>
            </div>
          )}
        </section>
      )}
    </>
  )

  const skillsTab = (
    <>
      {can('performance.skills.create') && (
        <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end' }}>
          <div><label className="form-label" htmlFor="sk-code">{t('cmp.code')}</label><input id="sk-code" className="form-control" value={skillForm.code} onChange={(e) => setSkillForm({ ...skillForm, code: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="sk-name">{t('cmp.name')}</label><input id="sk-name" className="form-control" value={skillForm.name} onChange={(e) => setSkillForm({ ...skillForm, name: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="sk-cat">{t('cmp.category')}</label><input id="sk-cat" className="form-control" value={skillForm.category} onChange={(e) => setSkillForm({ ...skillForm, category: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="sk-kind">{t('cmp.kind')}</label>
            <select id="sk-kind" className="form-control" value={skillForm.kind} onChange={(e) => setSkillForm({ ...skillForm, kind: e.target.value })}>
              {['skill', 'certification'].map((k) => <option key={k} value={k}>{t(`cmp.skill_kind_${k}`)}</option>)}
            </select></div>
          <div><label className="form-label" htmlFor="sk-max">{t('cmp.max_level')}</label><input id="sk-max" inputMode="numeric" className="form-control" value={skillForm.max_level} onChange={(e) => setSkillForm({ ...skillForm, max_level: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="sk-val">{t('cmp.validity_months')}</label><input id="sk-val" inputMode="numeric" className="form-control" value={skillForm.validity_months} onChange={(e) => setSkillForm({ ...skillForm, validity_months: e.target.value })} /></div>
          <button type="button" className="btn btn-primary" disabled={!skillForm.code || !skillForm.name} onClick={() => void createSkill()}>{t('cmp.create_skill')}</button>
        </section>
      )}
      <section className="card">
        {skills.length === 0 ? <EmptyState title={t('cmp.skills_empty_title')} text={t('cmp.skills_empty_text')} /> : (
          <div className="tabla-wrap">
            <table className="table">
              <thead><tr><th>{t('cmp.name')}</th><th>{t('cmp.category')}</th><th>{t('cmp.kind')}</th><th>{t('cmp.max_level')}</th><th>{t('cmp.holders')}</th></tr></thead>
              <tbody>{skills.map((s) => <tr key={s.id}><td>{s.name}<div className="sub2">{s.code}</div></td><td>{s.category ?? '—'}</td><td>{t(`cmp.skill_kind_${s.kind}`)}</td><td>{s.max_level}</td><td>{s.holders}</td></tr>)}</tbody>
            </table>
          </div>
        )}
      </section>
    </>
  )

  const matrixTab = (
    <section className="card">
      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', padding: 12, alignItems: 'flex-end' }}>
        <div><label className="form-label" htmlFor="mx-skill">{t('cmp.who_has')}</label>
          <select id="mx-skill" className="form-control" value={search.skill_id} onChange={(e) => setSearch({ ...search, skill_id: e.target.value })}>
            <option value="">{t('cmp.all_skills')}</option>
            {skills.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
          </select></div>
        <div><label className="form-label" htmlFor="mx-min">{t('cmp.min_level')}</label>
          <input id="mx-min" inputMode="numeric" className="form-control" style={{ maxWidth: 100 }} value={search.min_level} onChange={(e) => setSearch({ ...search, min_level: e.target.value })} /></div>
      </div>
      {matrix.rows.length === 0 ? <EmptyState title={t('cmp.matrix_empty_title')} text={t('cmp.matrix_empty_text')} /> : (
        <div className="tabla-wrap">
          <table className="table">
            <thead><tr><th>{t('cmp.person')}</th>{matrix.skills.map((s) => <th key={s.skill_id}>{s.name}</th>)}</tr></thead>
            <tbody>
              {matrix.rows.map((r) => (
                <tr key={r.employment_id}>
                  <td>{r.person_name}<div className="sub2">{r.org_unit_name ?? ''}</div></td>
                  {matrix.skills.map((s) => {
                    const cell = r.skills[s.skill_id]
                    return (
                      <td key={s.skill_id}>
                        {cell ? (
                          <>
                            <b>{cell.level ?? cell.declared_level ?? '—'}</b>{' '}
                            <StatusBadge tone={cell.needs_revalidation ? 'wa' : SKILL_TONE[cell.status]}>{t(cell.needs_revalidation ? 'cmp.needs_revalidation' : `cmp.skill_status_${cell.status}`)}</StatusBadge>
                            {cell.status === 'declared' && can('performance.skills.validate') && (
                              <div style={{ display: 'flex', gap: 4 }}>
                                <button type="button" className="btn btn-ter btn-sm" onClick={() => void decide(cell.employment_skill_id, 'validate')}>{t('cmp.validate')}</button>
                                <button type="button" className="btn btn-ter btn-sm" onClick={() => void decide(cell.employment_skill_id, 'reject')}>{t('cmp.reject')}</button>
                              </div>
                            )}
                          </>
                        ) : '—'}
                      </td>
                    )
                  })}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  )

  const alertsTab = (
    <section className="card">
      {alerts.length === 0 ? <EmptyState title={t('cmp.alerts_empty_title')} text={t('cmp.alerts_empty_text')} /> : (
        <div className="tabla-wrap">
          <table className="table">
            <thead><tr><th>{t('cmp.person')}</th><th>{t('cmp.skill')}</th><th>{t('cmp.alert_on')}</th><th>{t('cmp.status')}</th></tr></thead>
            <tbody>
              {alerts.map((a) => (
                <tr key={a.id}>
                  <td>{a.person_name}</td><td>{a.skill_name}{a.certificate_number ? <div className="sub2">{a.certificate_number}</div> : null}</td>
                  <td>{formatDate(locale, a.alert_on ?? null)}{typeof a.days_left === 'number' && <div className="sub2">{a.days_left < 0 ? t('cmp.expired_days', { n: -a.days_left }) : t('cmp.days_left', { n: a.days_left })}</div>}</td>
                  <td><StatusBadge tone={a.days_left !== null && a.days_left !== undefined && a.days_left < 0 ? 'er' : 'wa'}>{t(a.needs_revalidation ? 'cmp.needs_revalidation' : `cmp.skill_status_${a.status}`)}</StatusBadge></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  )

  const gapsTab = (
    <section className="card">
      {gaps.length === 0 ? <EmptyState title={t('cmp.gaps_empty_title')} text={t('cmp.gaps_empty_text')} /> : (
        <div className="tabla-wrap">
          <table className="table">
            <thead><tr><th>{t('cmp.competency')}</th><th>{t('cmp.people')}</th><th>{t('cmp.below')}</th><th>{t('cmp.met')}</th><th>{t('cmp.not_assessed')}</th><th>{t('cmp.avg_gap')}</th></tr></thead>
            <tbody>{gaps.map((g) => <tr key={g.competency_id}><td>{g.name}<div className="sub2">{g.family ?? ''}</div></td><td>{g.people}</td><td>{g.below > 0 ? <StatusBadge tone="wa">{g.below}</StatusBadge> : 0}</td><td>{g.met}</td><td>{g.not_assessed}</td><td>{g.avg_gap !== null ? formatNumber(locale, g.avg_gap) : '—'}</td></tr>)}</tbody>
          </table>
        </div>
      )}
    </section>
  )

  const items = [
    { id: 'catalog', label: t('cmp.tab_catalog'), content: catalog },
    { id: 'profiles', label: t('cmp.tab_profiles'), content: profiles },
    { id: 'skills', label: t('cmp.tab_skills'), content: skillsTab },
    { id: 'matrix', label: t('cmp.tab_matrix'), content: matrixTab },
    { id: 'alerts', label: t('cmp.tab_alerts'), content: alertsTab, count: alerts.length },
    ...(can('performance.competencies.view_levels') ? [{ id: 'gaps', label: t('cmp.tab_gaps'), content: gapsTab }] : []),
  ]

  return (
    <>
      <PageHeader title={t('cmp.title')} sub={t('cmp.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error">{error}</Notice>}
        <Tabs items={items} value={tab} onChange={setTab} label={t('cmp.title')} />
        {toastNode}
      </main>
    </>
  )
}
