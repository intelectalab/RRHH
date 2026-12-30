'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formErrors } from '@/lib/errors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { askText } from '@/ui/dialogs'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { PersonPicker, type Person } from '@/ui/components/PersonPicker'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { Tabs } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { CourseEditor } from './CourseEditor'
import { numOrNull, searchEmployments, targetField, useOrgOptions } from './learning'
import {
  CERTIFICATE_TONE, COMPLIANCE_TAGS, COURSE_TONE, ENROLLMENT_TONE, MODALITIES, RULE_TARGET_KINDS,
  type AssignmentRule, type Category, type Certificate, type Course, type Dashboard, type Enrollment, type Provider,
} from './types'

const NEW_COURSE = { code: '', title: '', course_category_id: '', training_provider_id: '', modality: 'self_paced', duration_minutes: '', is_mandatory: false, validity_months: '', passing_score: '', compliance_tag: 'none', competency_id: '', competency_level: '', description: '' }

/**
 * Aprendizaje → Cursos (LMS-1 a LMS-6): catálogo con categorías y proveedores, editor del curso (lecciones, evaluación,
 * publicación y asignación), seguimiento por unidad, curso o jefe con vencidos, reglas de asignación automática y
 * certificados (internos y externos, revocables). Avance, notas y vencimientos llegan calculados de la API.
 */
export function CoursesScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const opts = useOrgOptions()
  const [tab, setTab] = useState('catalog')
  const [error, setError] = useState<string | null>(null)
  const [courses, setCourses] = useState<Course[]>([])
  const [categories, setCategories] = useState<Category[]>([])
  const [providers, setProviders] = useState<Provider[]>([])
  const [competencies, setCompetencies] = useState<Array<{ id: string; name: string }>>([])
  const [selected, setSelected] = useState<Course | null>(null)
  const [form, setForm] = useState(NEW_COURSE)
  const [cat, setCat] = useState({ code: '', name: '' })
  const [prov, setProv] = useState({ name: '', tax_id: '' })
  const [filter, setFilter] = useState('')
  const [dash, setDash] = useState<Dashboard | null>(null)
  const [groupBy, setGroupBy] = useState('org_unit')
  const [enrollments, setEnrollments] = useState<Enrollment[]>([])
  const [enrollFilter, setEnrollFilter] = useState({ status: '', course_id: '' })
  const [rules, setRules] = useState<AssignmentRule[]>([])
  const [rule, setRule] = useState({ course_id: '', target_kind: 'job_profile', target_id: '', due_days: '', recurrence_months: '', is_mandatory: true })
  const [certs, setCerts] = useState<Certificate[]>([])
  const [certFilter, setCertFilter] = useState('')
  const [ext, setExt] = useState({ title: '', issued_on: '', expires_on: '', issuer_name: '' })
  const [extPerson, setExtPerson] = useState<Person | null>(null)

  const fail = useCallback((e: unknown) => {
    const f = formErrors(e, t)
    setError(f.general ?? Object.values(f.fields)[0] ?? t('lms.error'))
  }, [t])

  const loadCatalog = useCallback(async () => {
    try {
      const q = filter ? `?filter[status]=${filter}` : ''
      setCourses((await api.get<{ data: Course[] }>(`/courses${q}`)).data)
      setCategories((await api.get<{ data: Category[] }>('/course-categories')).data)
      setProviders((await api.get<{ data: Provider[] }>('/training-providers')).data)
      setError(null)
    } catch (e) { fail(e) }
    // Competencias: solo si el módulo de desempeño está contratado y hay permiso; si no, el curso no se vincula.
    void api.get<{ data: Array<{ id: string; name: string }> }>('/competencies').then((r) => setCompetencies(r.data)).catch(loadFailed(() => setCompetencies([])))
  }, [fail, filter])

  const loadTracking = useCallback(async () => {
    try {
      setDash((await api.get<{ data: Dashboard }>(`/learning-dashboard?group_by=${groupBy}`)).data)
      const p = new URLSearchParams({ per_page: '100' })
      if (enrollFilter.status) p.set('filter[status]', enrollFilter.status)
      if (enrollFilter.course_id) p.set('filter[course_id]', enrollFilter.course_id)
      setEnrollments((await api.get<{ data: Enrollment[] }>(`/enrollments?${p.toString()}`)).data)
      setError(null)
    } catch (e) { fail(e) }
  }, [enrollFilter, fail, groupBy])

  const loadRules = useCallback(async () => {
    try { setRules((await api.get<{ data: AssignmentRule[] }>('/course-assignment-rules')).data) } catch (e) { fail(e) }
  }, [fail])

  const loadCerts = useCallback(async () => {
    try { setCerts((await api.get<{ data: Certificate[] }>(`/certificates${certFilter ? `?filter[status]=${certFilter}` : ''}`)).data) } catch (e) { fail(e) }
  }, [certFilter, fail])

  useEffect(() => { void loadCatalog() }, [loadCatalog])
  useEffect(() => { if (tab === 'tracking') void loadTracking() }, [tab, loadTracking])
  useEffect(() => { if (tab === 'rules') void loadRules() }, [tab, loadRules])
  useEffect(() => { if (tab === 'certificates') void loadCerts() }, [tab, loadCerts])

  const act = async (fn: () => Promise<unknown>, ok: string, after: () => Promise<void>) => {
    try {
      await fn()
      toast(t(ok))
      await after()
    } catch (e) { fail(e) }
  }

  const open = async (id: string) => {
    try { setSelected((await api.get<{ data: Course }>(`/courses/${id}`)).data) } catch (e) { fail(e) }
  }

  const createCourse = () => void act(async () => {
    const r = await api.post<{ data: Course }>('/courses', {
      code: form.code, title: form.title, description: form.description || undefined, modality: form.modality,
      course_category_id: form.course_category_id || undefined, training_provider_id: form.training_provider_id || undefined,
      duration_minutes: numOrNull(form.duration_minutes) ?? undefined, is_mandatory: form.is_mandatory, validity_months: numOrNull(form.validity_months) ?? undefined,
      passing_score: form.passing_score || undefined, compliance_tag: form.compliance_tag,
      competency_id: form.competency_id || undefined, competency_level: numOrNull(form.competency_level) ?? undefined,
    })
    setForm(NEW_COURSE)
    await open(r.data.id)
  }, 'lms.course_created', loadCatalog)

  const onCourseChange = (c: Course) => {
    setSelected(c)
    setCourses((list) => list.map((x) => (x.id === c.id ? { ...x, ...c } : x)))
  }

  const catalog = (
    <>
      {can('learning.courses.create') && (
        <details className="card" style={{ padding: 16 }}>
          <summary><b>{t('lms.new_course')}</b></summary>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', marginTop: 8 }}>
            <div><label className="form-label" htmlFor="c-code">{t('lms.code')}</label><input id="c-code" className="form-control" value={form.code} onChange={(e) => setForm({ ...form, code: e.target.value })} /></div>
            <div style={{ flex: 1, minWidth: 220 }}><label className="form-label" htmlFor="c-title">{t('lms.title_field')}</label><input id="c-title" className="form-control" value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="c-cat">{t('lms.category')}</label>
              <select id="c-cat" className="form-control" value={form.course_category_id} onChange={(e) => setForm({ ...form, course_category_id: e.target.value })}>
                <option value="">{t('lms.none')}</option>{categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="c-mod">{t('lms.modality')}</label>
              <select id="c-mod" className="form-control" value={form.modality} onChange={(e) => setForm({ ...form, modality: e.target.value })}>
                {MODALITIES.map((m) => <option key={m} value={m}>{t(`lms.modality_${m}`)}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="c-prov">{t('lms.provider')}</label>
              <select id="c-prov" className="form-control" value={form.training_provider_id} onChange={(e) => setForm({ ...form, training_provider_id: e.target.value })}>
                <option value="">{t('lms.internal')}</option>{providers.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="c-min">{t('lms.duration_minutes')}</label><input id="c-min" inputMode="numeric" className="form-control" style={{ maxWidth: 110 }} value={form.duration_minutes} onChange={(e) => setForm({ ...form, duration_minutes: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="c-val">{t('lms.validity_months')}</label><input id="c-val" inputMode="numeric" className="form-control" style={{ maxWidth: 110 }} value={form.validity_months} onChange={(e) => setForm({ ...form, validity_months: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="c-pass">{t('lms.passing_score')}</label><input id="c-pass" inputMode="decimal" className="form-control" style={{ maxWidth: 110 }} value={form.passing_score} onChange={(e) => setForm({ ...form, passing_score: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="c-tag">{t('lms.compliance_tag')}</label>
              <select id="c-tag" className="form-control" value={form.compliance_tag} onChange={(e) => setForm({ ...form, compliance_tag: e.target.value })}>
                {COMPLIANCE_TAGS.map((m) => <option key={m} value={m}>{t(`lms.tag_${m}`)}</option>)}
              </select></div>
            {competencies.length > 0 && (
              <>
                <div><label className="form-label" htmlFor="c-comp">{t('lms.competency')}</label>
                  <select id="c-comp" className="form-control" value={form.competency_id} onChange={(e) => setForm({ ...form, competency_id: e.target.value })}>
                    <option value="">{t('lms.none')}</option>{competencies.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                  </select></div>
                {form.competency_id && <div><label className="form-label" htmlFor="c-lvl">{t('lms.competency_level')}</label><input id="c-lvl" inputMode="numeric" className="form-control" style={{ maxWidth: 90 }} value={form.competency_level} onChange={(e) => setForm({ ...form, competency_level: e.target.value })} /></div>}
              </>
            )}
            <label style={{ alignSelf: 'flex-end' }}><input type="checkbox" checked={form.is_mandatory} onChange={(e) => setForm({ ...form, is_mandatory: e.target.checked })} /> {t('lms.mandatory')}</label>
            <div style={{ flexBasis: '100%' }}><label className="form-label" htmlFor="c-desc">{t('lms.description')}</label><textarea id="c-desc" className="form-control" rows={2} value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} /></div>
            <button type="button" className="btn btn-primary" disabled={!form.code || !form.title} onClick={createCourse}>{t('lms.create_course')}</button>
          </div>
          <div style={{ display: 'flex', gap: 16, flexWrap: 'wrap', marginTop: 16 }}>
            <div style={{ display: 'flex', gap: 8, alignItems: 'flex-end' }}>
              <div><label className="form-label" htmlFor="cat-code">{t('lms.category_code')}</label><input id="cat-code" className="form-control" style={{ maxWidth: 120 }} value={cat.code} onChange={(e) => setCat({ ...cat, code: e.target.value })} /></div>
              <div><label className="form-label" htmlFor="cat-name">{t('lms.category_name')}</label><input id="cat-name" className="form-control" value={cat.name} onChange={(e) => setCat({ ...cat, name: e.target.value })} /></div>
              <button type="button" className="btn btn-sec btn-sm" disabled={!cat.code || !cat.name} onClick={() => void act(async () => { await api.post('/course-categories', cat); setCat({ code: '', name: '' }) }, 'lms.category_created', loadCatalog)}>{t('lms.add_category')}</button>
            </div>
            <div style={{ display: 'flex', gap: 8, alignItems: 'flex-end' }}>
              <div><label className="form-label" htmlFor="prov-name">{t('lms.provider_name')}</label><input id="prov-name" className="form-control" value={prov.name} onChange={(e) => setProv({ ...prov, name: e.target.value })} /></div>
              <div><label className="form-label" htmlFor="prov-ruc">{t('lms.provider_tax_id')}</label><input id="prov-ruc" className="form-control" style={{ maxWidth: 140 }} value={prov.tax_id} onChange={(e) => setProv({ ...prov, tax_id: e.target.value })} /></div>
              <button type="button" className="btn btn-sec btn-sm" disabled={!prov.name} onClick={() => void act(async () => { await api.post('/training-providers', { name: prov.name, tax_id: prov.tax_id || undefined }); setProv({ name: '', tax_id: '' }) }, 'lms.provider_created', loadCatalog)}>{t('lms.add_provider')}</button>
            </div>
          </div>
        </details>
      )}
      <div style={{ display: 'flex', gap: 8, alignItems: 'flex-end' }}>
        <div><label className="form-label" htmlFor="c-filter">{t('lms.status')}</label>
          <select id="c-filter" className="form-control" value={filter} onChange={(e) => setFilter(e.target.value)}>
            <option value="">{t('lms.all')}</option>{(['draft', 'published', 'archived'] as const).map((s) => <option key={s} value={s}>{t(`lms.course_status_${s}`)}</option>)}
          </select></div>
      </div>
      <section className="card">
        {courses.length === 0 ? <EmptyState title={t('lms.empty_title')} text={t('lms.empty_text')} /> : (
          <div className="tabla-wrap">
            <table className="table">
              <thead><tr><th>{t('lms.course')}</th><th>{t('lms.category')}</th><th>{t('lms.modality')}</th><th>{t('lms.status')}</th><th>{t('lms.enrolled')}</th><th /></tr></thead>
              <tbody>
                {courses.map((c) => (
                  <tr key={c.id} aria-selected={selected?.id === c.id}>
                    <td><b>{c.title}</b><div className="sub2">{c.code}{c.is_mandatory ? ` · ${t('lms.mandatory')}` : ''}{c.compliance_tag !== 'none' ? ` · ${t(`lms.tag_${c.compliance_tag}`)}` : ''}</div></td>
                    <td>{c.category_name ?? '—'}</td>
                    <td>{t(`lms.modality_${c.modality}`)}{c.provider_name ? <div className="sub2">{c.provider_name}</div> : null}</td>
                    <td><StatusBadge tone={COURSE_TONE[c.status]}>{t(`lms.course_status_${c.status}`)}</StatusBadge></td>
                    <td>{c.enrolled_count}</td>
                    <td><button type="button" className="btn btn-ter btn-sm" onClick={() => void open(c.id)}>{t('lms.open')}</button></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
      {selected && <CourseEditor key={`${selected.id}-${selected.content_version}-${selected.status}`} course={selected} onChange={onCourseChange} onError={setError} />}
    </>
  )

  const tracking = (
    <>
      {dash && (
        <>
          <div className="portal-cards">
            {(['total', 'completed', 'in_progress', 'not_started', 'overdue'] as const).map((k) => (
              <section key={k} className="card" style={{ padding: 12 }}><div className="sub2">{t(`lms.total_${k}`)}</div><b style={{ fontSize: 22 }}>{dash.totals[k]}</b></section>
            ))}
          </div>
          <div style={{ display: 'flex', gap: 8, alignItems: 'flex-end' }}>
            <div><label className="form-label" htmlFor="d-group">{t('lms.group_by')}</label>
              <select id="d-group" className="form-control" value={groupBy} onChange={(e) => setGroupBy(e.target.value)}>
                {['org_unit', 'course', 'manager'].map((g) => <option key={g} value={g}>{t(`lms.group_${g}`)}</option>)}
              </select></div>
          </div>
          <section className="card">
            <div className="tabla-wrap">
              <table className="table">
                <thead><tr><th>{t(`lms.group_${groupBy}`)}</th><th>{t('lms.total_total')}</th><th>{t('lms.total_completed')}</th><th>{t('lms.total_in_progress')}</th><th>{t('lms.total_overdue')}</th><th>{t('lms.completion')}</th></tr></thead>
                <tbody>
                  {dash.groups.map((g) => (
                    <tr key={g.key ?? 'none'}><td>{g.name ?? t('lms.unassigned')}</td><td>{g.total}</td><td>{g.completed}</td><td>{g.in_progress}</td><td>{g.overdue > 0 ? <StatusBadge tone="er">{g.overdue}</StatusBadge> : 0}</td><td>{g.completion_pct}%</td></tr>
                  ))}
                </tbody>
              </table>
            </div>
          </section>
          {dash.overdue.length > 0 && (
            <section className="card">
              <h2 style={{ padding: '12px 16px 0' }}>{t('lms.overdue_list')}</h2>
              <div className="tabla-wrap">
                <table className="table">
                  <thead><tr><th>{t('lms.person')}</th><th>{t('lms.course')}</th><th>{t('lms.due_on')}</th><th>{t('lms.group_org_unit')}</th><th>{t('lms.group_manager')}</th></tr></thead>
                  <tbody>
                    {dash.overdue.map((o) => (
                      <tr key={o.enrollment_id}><td>{o.person_name}<div className="sub2">{o.employee_code}</div></td><td>{o.course_title}</td><td>{formatDate(locale, o.due_on)}</td><td>{o.org_unit_name ?? '—'}</td><td>{o.manager_name ?? '—'}</td></tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </section>
          )}
        </>
      )}
      <div style={{ display: 'flex', gap: 8, alignItems: 'flex-end', flexWrap: 'wrap' }}>
        <div><label className="form-label" htmlFor="e-status">{t('lms.status')}</label>
          <select id="e-status" className="form-control" value={enrollFilter.status} onChange={(e) => setEnrollFilter({ ...enrollFilter, status: e.target.value })}>
            <option value="">{t('lms.all')}</option>{(['not_started', 'in_progress', 'overdue', 'failed', 'completed', 'cancelled'] as const).map((s) => <option key={s} value={s}>{t(`lms.enrollment_status_${s}`)}</option>)}
          </select></div>
        <div><label className="form-label" htmlFor="e-course">{t('lms.course')}</label>
          <select id="e-course" className="form-control" value={enrollFilter.course_id} onChange={(e) => setEnrollFilter({ ...enrollFilter, course_id: e.target.value })}>
            <option value="">{t('lms.all')}</option>{courses.map((c) => <option key={c.id} value={c.id}>{c.title}</option>)}
          </select></div>
      </div>
      <section className="card">
        {enrollments.length === 0 ? <EmptyState title={t('lms.no_enrollments_title')} text={t('lms.no_enrollments_text')} /> : (
          <div className="tabla-wrap">
            <table className="table">
              <thead><tr><th>{t('lms.person')}</th><th>{t('lms.course')}</th><th>{t('lms.status')}</th><th>{t('lms.progress')}</th><th>{t('lms.due_on')}</th><th>{t('lms.score')}</th><th /></tr></thead>
              <tbody>
                {enrollments.map((e) => (
                  <tr key={e.id}>
                    <td>{e.person_name}<div className="sub2">{e.org_unit_name ?? ''}</div></td>
                    <td>{e.course_title}<div className="sub2">{t(`lms.source_${e.source}`)}{e.is_mandatory ? ` · ${t('lms.mandatory')}` : ''}</div></td>
                    <td><StatusBadge tone={ENROLLMENT_TONE[e.status]}>{t(`lms.enrollment_status_${e.status}`)}</StatusBadge>{e.completed_late && <div className="sub2">{t('lms.completed_late')}</div>}</td>
                    <td>{e.progress_pct}%</td>
                    <td>{formatDate(locale, e.due_on)}</td>
                    <td>{e.score ?? '—'}</td>
                    <td style={{ whiteSpace: 'nowrap' }}>
                      {e.allowed_actions.includes('reset') && can('learning.enrollments.reset') && (
                        <button type="button" className="btn btn-ter btn-sm" onClick={() => void act(() => api.post(`/enrollments/${e.id}/reset`, {}), 'lms.reset_done', loadTracking)}>{t('lms.reset')}</button>
                      )}
                      {['not_started', 'in_progress', 'overdue', 'failed'].includes(e.status) && can('learning.enrollments.update') && (
                        <button type="button" className="btn btn-ter btn-sm" onClick={async () => {
                          const reason = await askText(t('lms.cancel_reason'))
                          if (reason) void act(() => api.post(`/enrollments/${e.id}/cancel`, { reason }), 'lms.cancelled', loadTracking)
                        }}>{t('lms.cancel')}</button>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
    </>
  )

  const ruleOptions = targetField(rule.target_kind) ? opts[rule.target_kind as keyof typeof opts] : []
  const rulesTab = (
    <>
      {can('learning.enrollments.create') && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('lms.new_rule')}</h2>
          <p className="sub2">{t('lms.rule_help')}</p>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end' }}>
            <div><label className="form-label" htmlFor="r-course">{t('lms.course')}</label>
              <select id="r-course" className="form-control" value={rule.course_id} onChange={(e) => setRule({ ...rule, course_id: e.target.value })}>
                <option value="">{t('lms.choose')}</option>{courses.filter((c) => c.status === 'published').map((c) => <option key={c.id} value={c.id}>{c.title}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="r-kind">{t('lms.target')}</label>
              <select id="r-kind" className="form-control" value={rule.target_kind} onChange={(e) => setRule({ ...rule, target_kind: e.target.value, target_id: '' })}>
                {RULE_TARGET_KINDS.map((k) => <option key={k} value={k}>{t(`lms.target_${k}`)}</option>)}
              </select></div>
            {targetField(rule.target_kind) && (
              <div><label className="form-label" htmlFor="r-target">{t(`lms.target_${rule.target_kind}`)}</label>
                <select id="r-target" className="form-control" value={rule.target_id} onChange={(e) => setRule({ ...rule, target_id: e.target.value })}>
                  <option value="">{t('lms.choose')}</option>{ruleOptions.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
                </select></div>
            )}
            <div><label className="form-label" htmlFor="r-days">{t('lms.due_days')}</label><input id="r-days" inputMode="numeric" className="form-control" style={{ maxWidth: 110 }} value={rule.due_days} onChange={(e) => setRule({ ...rule, due_days: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="r-rec">{t('lms.recurrence_months')}</label><input id="r-rec" inputMode="numeric" className="form-control" style={{ maxWidth: 110 }} value={rule.recurrence_months} onChange={(e) => setRule({ ...rule, recurrence_months: e.target.value })} /></div>
            <label><input type="checkbox" checked={rule.is_mandatory} onChange={(e) => setRule({ ...rule, is_mandatory: e.target.checked })} /> {t('lms.mandatory')}</label>
            <button type="button" className="btn btn-primary" disabled={!rule.course_id || (targetField(rule.target_kind) !== null && !rule.target_id)} onClick={() => void act(async () => {
              const field = targetField(rule.target_kind)
              await api.post('/course-assignment-rules', {
                course_id: rule.course_id, target_kind: rule.target_kind, ...(field ? { [field]: rule.target_id } : {}),
                due_days: numOrNull(rule.due_days), recurrence_months: numOrNull(rule.recurrence_months), is_mandatory: rule.is_mandatory,
              })
              setRule({ ...rule, course_id: '', target_id: '' })
            }, 'lms.rule_created', loadRules)}>{t('lms.create_rule')}</button>
          </div>
        </section>
      )}
      <section className="card">
        {rules.length === 0 ? <EmptyState title={t('lms.no_rules_title')} text={t('lms.no_rules_text')} /> : (
          <div className="tabla-wrap">
            <table className="table">
              <thead><tr><th>{t('lms.course')}</th><th>{t('lms.target')}</th><th>{t('lms.due_days')}</th><th>{t('lms.status')}</th><th /></tr></thead>
              <tbody>
                {rules.map((r) => (
                  <tr key={r.id}>
                    <td>{r.course_title ?? '—'}</td>
                    <td>{t(`lms.target_${r.target_kind}`)}{r.target_name ? `: ${r.target_name}` : ''}</td>
                    <td>{r.due_days ?? '—'}</td>
                    <td><StatusBadge tone={r.is_active ? 'ok' : 'gr'}>{t(r.is_active ? 'lms.active' : 'lms.inactive')}</StatusBadge></td>
                    <td style={{ whiteSpace: 'nowrap' }}>
                      {r.is_active && r.target_kind !== 'new_hires' && can('learning.enrollments.create') && (
                        <button type="button" className="btn btn-ter btn-sm" onClick={() => void act(() => api.post(`/course-assignment-rules/${r.id}/apply`), 'lms.rule_applied', loadRules)}>{t('lms.apply')}</button>
                      )}
                      {r.is_active && can('learning.enrollments.update') && (
                        <button type="button" className="btn btn-ter btn-sm" onClick={() => void act(() => api.post(`/course-assignment-rules/${r.id}/deactivate`), 'lms.rule_deactivated', loadRules)}>{t('lms.deactivate')}</button>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
    </>
  )

  const certificates = (
    <>
      {can('learning.certificates.issue') && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('lms.external_certificate')}</h2>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end' }}>
            <div style={{ minWidth: 240 }}><PersonPicker label={t('lms.person')} value={extPerson} onChange={setExtPerson} search={searchEmployments} required /></div>
            <div style={{ flex: 1, minWidth: 200 }}><label className="form-label" htmlFor="x-title">{t('lms.title_field')}</label><input id="x-title" className="form-control" value={ext.title} onChange={(e) => setExt({ ...ext, title: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="x-issuer">{t('lms.issuer')}</label><input id="x-issuer" className="form-control" value={ext.issuer_name} onChange={(e) => setExt({ ...ext, issuer_name: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="x-issued">{t('lms.issued_on')}</label><input id="x-issued" type="date" className="form-control" value={ext.issued_on} onChange={(e) => setExt({ ...ext, issued_on: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="x-exp">{t('lms.expires_on')}</label><input id="x-exp" type="date" className="form-control" value={ext.expires_on} onChange={(e) => setExt({ ...ext, expires_on: e.target.value })} /></div>
            <button type="button" className="btn btn-primary" disabled={!extPerson || !ext.title || !ext.issued_on} onClick={() => void act(async () => {
              await api.post('/certificates', { employment_id: extPerson?.id, title: ext.title, issued_on: ext.issued_on, expires_on: ext.expires_on || undefined, issuer_name: ext.issuer_name || undefined })
              setExt({ title: '', issued_on: '', expires_on: '', issuer_name: '' })
              setExtPerson(null)
            }, 'lms.certificate_registered', loadCerts)}>{t('lms.register')}</button>
          </div>
        </section>
      )}
      <div><label className="form-label" htmlFor="cert-f">{t('lms.status')}</label>
        <select id="cert-f" className="form-control" style={{ maxWidth: 220 }} value={certFilter} onChange={(e) => setCertFilter(e.target.value)}>
          <option value="">{t('lms.all')}</option>{(['valid', 'expiring', 'expired', 'revoked'] as const).map((s) => <option key={s} value={s}>{t(`lms.cert_status_${s}`)}</option>)}
        </select></div>
      <section className="card">
        {certs.length === 0 ? <EmptyState title={t('lms.no_certs_title')} text={t('lms.no_certs_text')} /> : (
          <div className="tabla-wrap">
            <table className="table">
              <thead><tr><th>{t('lms.person')}</th><th>{t('lms.certificate')}</th><th>{t('lms.issued_on')}</th><th>{t('lms.expires_on')}</th><th>{t('lms.status')}</th><th>{t('lms.code')}</th><th /></tr></thead>
              <tbody>
                {certs.map((c) => (
                  <tr key={c.id}>
                    <td>{c.person_name ?? '—'}</td>
                    <td>{c.title}{c.is_external && <div className="sub2">{t('lms.external_by', { issuer: c.issuer_name ?? '—' })}</div>}</td>
                    <td>{formatDate(locale, c.issued_on)}</td>
                    <td>{formatDate(locale, c.expires_on)}</td>
                    <td><StatusBadge tone={CERTIFICATE_TONE[c.status]}>{t(`lms.cert_status_${c.status}`)}</StatusBadge></td>
                    <td><code>{c.verification_code}</code></td>
                    <td>
                      {c.status !== 'revoked' && can('learning.certificates.issue') && (
                        <button type="button" className="btn btn-ter btn-sm" onClick={async () => {
                          const reason = await askText(t('lms.revoke_reason'))
                          if (reason) void act(() => api.post(`/certificates/${c.id}/revoke`, { reason }), 'lms.revoked', loadCerts)
                        }}>{t('lms.revoke')}</button>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
    </>
  )

  return (
    <>
      <PageHeader title={t('lms.title')} sub={t('lms.sub')} />
      <main className="main" id="contenido" tabIndex={-1} style={{ display: 'grid', gap: 12 }}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        <Tabs label={t('lms.title')} value={tab} onChange={setTab} items={[
          { id: 'catalog', label: t('lms.tab_catalog'), content: catalog },
          { id: 'tracking', label: t('lms.tab_tracking'), content: tracking },
          { id: 'rules', label: t('lms.tab_rules'), content: rulesTab },
          { id: 'certificates', label: t('lms.tab_certificates'), content: certificates },
        ]} />
      </main>
      {toastNode}
    </>
  )
}
