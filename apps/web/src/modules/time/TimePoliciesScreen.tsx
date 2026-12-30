'use client'

import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formErrors } from '@/lib/errors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { DataTable, type TableColumn, type TableFilter } from '@/ui/components/DataTable'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { PersonPicker, type Person } from '@/ui/components/PersonPicker'
import { SidePanel } from '@/ui/components/SidePanel'
import { EmptyState } from '@/ui/components/States'
import { useToast } from '@/ui/components/Toast'
import type { TimePolicy, WorkSchedule } from './scheduling'

type Toast = (text: string, kind?: 'ok' | 'error') => void
type Option = { id: string; name: string }
type Resolved = { level: string | null; policy: TimePolicy | null; chain: Array<{ level: string; id: string | null; policy_id: string | null }> }

const LEVELS = ['organization', 'legal_entity', 'site', 'org_unit'] as const

/**
 * Tiempo → Políticas de tiempo (TUR-2). Tolerancia, redondeo, sobretiempo, ventana nocturna, horario por defecto,
 * si los límites advierten o bloquean y la cobertura mínima, por organización, empresa, sede o unidad, con
 * vigencia. La política de un trabajador en una fecha la resuelve el servidor (de lo específico a lo general).
 */
export function TimePoliciesScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [reloadKey, setReloadKey] = useState(0)
  const [editing, setEditing] = useState<TimePolicy | 'new' | null>(null)
  const [resolving, setResolving] = useState(false)

  const scopeName = (p: TimePolicy) => p.org_unit_name ?? p.site_name ?? p.legal_entity_name ?? t('tur.level_organization')
  const columns: Array<TableColumn<TimePolicy>> = [
    { key: 'name', label: t('tur.col_name'), hideable: false, width: 220, render: (r) => <b>{r.name}</b> },
    { key: 'scope', label: t('tur.col_scope'), render: (r) => <>{t(`tur.level_${r.scope_level}`)}<span className="sub2"> · {scopeName(r)}</span></> },
    { key: 'tolerance', label: t('tur.tolerance'), render: (r) => r.tolerance_minutes === null ? '—' : t('tur.minutes_n', { n: r.tolerance_minutes }) },
    { key: 'limits', label: t('tur.limits_mode'), render: (r) => t(`tur.limits_${r.limits_mode}`) },
    { key: 'validity', label: t('tur.col_validity'), render: (r) => t('tur.validity', { from: formatDate(locale, r.valid_from), to: r.valid_to ? formatDate(locale, r.valid_to) : t('tur.open_end') }) },
  ]
  const filters: TableFilter[] = [{ key: 'scope_level', label: t('tur.col_scope'), options: LEVELS.map((l) => ({ value: l, label: t(`tur.level_${l}`) })) }]

  return (
    <>
      <PageHeader
        title={t('tur.policies_title')}
        sub={t('tur.policies_sub')}
        actions={<>
          <button type="button" className="btn btn-sec" onClick={() => setResolving(true)}>{t('tur.resolve')}</button>
          {can('time.schedules.create') && <button type="button" className="btn btn-primary" onClick={() => setEditing('new')}>{t('tur.new_policy')}</button>}
        </>}
      />
      <main className="main" id="contenido" tabIndex={-1}>
        <DataTable<TimePolicy>
          resource="time-policies"
          endpoint="/time-policies"
          defaultSort="name"
          searchLabel={t('tur.search')}
          reloadKey={reloadKey}
          rowKey={(r) => r.id}
          columns={columns}
          filters={filters}
          empty={<EmptyState title={t('tur.policies_empty_title')} text={t('tur.policies_empty_text')} />}
          rowActions={(r) => <button type="button" className="btn btn-ter btn-sm" onClick={() => setEditing(r)}>{t('tur.open')}</button>}
        />
      </main>
      {editing && <PolicyForm policy={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={() => setReloadKey((k) => k + 1)} toast={toast} />}
      {resolving && <ResolvePanel onClose={() => setResolving(false)} />}
      {toastNode}
    </>
  )
}

function PolicyForm({ policy, onClose, onSaved, toast }: { policy: TimePolicy | null; onClose: () => void; onSaved: () => void; toast: Toast }) {
  const { t } = useT()
  const { can } = useSession()
  const [level, setLevel] = useState<(typeof LEVELS)[number]>(policy?.scope_level ?? 'organization')
  const [scopeId, setScopeId] = useState(policy?.org_unit_id ?? policy?.site_id ?? policy?.legal_entity_id ?? '')
  const [options, setOptions] = useState<Option[]>([])
  const [schedules, setSchedules] = useState<WorkSchedule[]>([])
  const [form, setForm] = useState({
    name: policy?.name ?? '', tolerance_minutes: policy?.tolerance_minutes?.toString() ?? '', rounding_minutes: policy?.rounding_minutes?.toString() ?? '',
    overtime_requires_approval: policy?.overtime_requires_approval ?? true, overtime_compensation: policy?.overtime_compensation ?? 'pay',
    night_start: policy?.night_start ?? '', night_end: policy?.night_end ?? '', work_schedule_id: policy?.work_schedule_id ?? '',
    limits_mode: policy?.limits_mode ?? 'warn', min_coverage: policy?.min_coverage?.toString() ?? '', effective_from: '',
  })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    void api.get<{ data: WorkSchedule[] }>('/work-schedules?filter[status]=active').then((r) => setSchedules(r.data)).catch(loadFailed(() => setSchedules([])))
  }, [])
  useEffect(() => {
    const endpoint = level === 'legal_entity' ? '/legal-entities' : level === 'site' ? '/sites' : level === 'org_unit' ? '/org-units' : null
    if (!endpoint) { setOptions([]); return }
    void api.get<{ data: Array<{ id: string; name?: string; legal_name?: string; trade_name?: string | null }> }>(endpoint)
      .then((r) => setOptions(r.data.map((o) => ({ id: o.id, name: o.name ?? o.trade_name ?? o.legal_name ?? o.id }))))
      .catch(loadFailed(() => setOptions([])))
  }, [level])

  const num = (v: string) => (v.trim() === '' ? null : Number(v))
  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setBusy(true)
    setErrors({})
    const body: Record<string, unknown> = {
      name: form.name, tolerance_minutes: num(form.tolerance_minutes), rounding_minutes: num(form.rounding_minutes),
      overtime_requires_approval: form.overtime_requires_approval, overtime_compensation: form.overtime_compensation,
      night_start: form.night_start || null, night_end: form.night_end || null, work_schedule_id: form.work_schedule_id || null,
      limits_mode: form.limits_mode, min_coverage: num(form.min_coverage), ...(form.effective_from ? { effective_from: form.effective_from } : {}),
    }
    if (!policy && level !== 'organization') body[`${level}_id`] = scopeId || null
    try {
      if (policy) await api.request(`/time-policies/${policy.id}`, 'PATCH', body)
      else await api.post('/time-policies', body)
      toast(t('tur.saved'))
      onSaved()
      onClose()
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
    } finally {
      setBusy(false)
    }
  }

  async function archive() {
    if (!policy) return
    try {
      await api.post(`/time-policies/${policy.id}/archive`, {})
      toast(t('tur.done_archive'))
      onSaved()
      onClose()
    } catch (err) {
      toast(formErrors(err, t).general ?? t('tur.error'), 'error')
    }
  }

  const field = (key: keyof typeof form, label: string, type = 'number') => (
    <div className="col-6">
      <label className="form-label" htmlFor={`tp-${key}`}>{label}</label>
      <input id={`tp-${key}`} type={type} min={0} className={`form-control${errors[key] ? ' is-invalid' : ''}`} value={String(form[key])} onChange={(e) => setForm((f) => ({ ...f, [key]: e.target.value }))} />
      {errors[key] && <div className="invalid-feedback" role="alert">{errors[key]}</div>}
    </div>
  )

  return (
    <SidePanel title={policy ? policy.name : t('tur.new_policy')} onClose={onClose} closeLabel={t('common.close')}
      footer={<>
        {policy && policy.status === 'active' && can('time.schedules.archive') && <button type="button" className="btn btn-sec" onClick={() => void archive()}>{t('tur.action_archive')}</button>}
        <button type="submit" form="politica" className="btn btn-primary" disabled={busy}>{busy && <span className="spin" aria-hidden="true" />}{t('tur.save')}</button>
      </>}>
      {policy && <Notice tone="info">{t('tur.policy_versioned')}</Notice>}
      <form id="politica" onSubmit={submit} noValidate>
        <div className="mb-3">
          <label className="form-label" htmlFor="tp-name">{t('tur.col_name')} *</label>
          <input id="tp-name" className={`form-control${errors.name ? ' is-invalid' : ''}`} value={form.name} onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))} />
          {errors.name && <div className="invalid-feedback" role="alert">{errors.name}</div>}
        </div>
        <div className="row g-2 mb-3">
          <div className="col-6">
            <label className="form-label" htmlFor="tp-level">{t('tur.col_scope')}</label>
            <select id="tp-level" className="form-select" value={level} disabled={policy !== null} onChange={(e) => { setLevel(e.target.value as (typeof LEVELS)[number]); setScopeId('') }}>
              {LEVELS.map((l) => <option key={l} value={l}>{t(`tur.level_${l}`)}</option>)}
            </select>
          </div>
          {level !== 'organization' && (
            <div className="col-6">
              <label className="form-label" htmlFor="tp-scope">{t(`tur.level_${level}`)} *</label>
              <select id="tp-scope" className={`form-select${errors[`${level}_id`] ? ' is-invalid' : ''}`} value={scopeId} disabled={policy !== null} onChange={(e) => setScopeId(e.target.value)}>
                <option value="">{t('tur.choose')}</option>
                {options.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
              </select>
              {errors[`${level}_id`] && <div className="invalid-feedback" role="alert">{errors[`${level}_id`]}</div>}
            </div>
          )}
          {field('tolerance_minutes', t('tur.tolerance'))}
          {field('rounding_minutes', t('tur.rounding'))}
          {field('night_start', t('tur.night_start'), 'time')}
          {field('night_end', t('tur.night_end'), 'time')}
          <div className="col-6">
            <label className="form-label" htmlFor="tp-comp">{t('tur.overtime_compensation')}</label>
            <select id="tp-comp" className="form-select" value={form.overtime_compensation} onChange={(e) => setForm((f) => ({ ...f, overtime_compensation: e.target.value as TimePolicy['overtime_compensation'] }))}>
              {(['pay', 'time_bank', 'choice'] as const).map((o) => <option key={o} value={o}>{t(`tur.comp_${o}`)}</option>)}
            </select>
          </div>
          <div className="col-6 d-flex align-items-end">
            <div className="form-check">
              <input id="tp-ot" type="checkbox" className="form-check-input" checked={form.overtime_requires_approval} onChange={(e) => setForm((f) => ({ ...f, overtime_requires_approval: e.target.checked }))} />
              <label className="form-check-label" htmlFor="tp-ot">{t('tur.overtime_approval')}</label>
            </div>
          </div>
          <div className="col-6">
            <label className="form-label" htmlFor="tp-sch">{t('tur.default_schedule')}</label>
            <select id="tp-sch" className="form-select" value={form.work_schedule_id} onChange={(e) => setForm((f) => ({ ...f, work_schedule_id: e.target.value }))}>
              <option value="">{t('tur.none')}</option>
              {schedules.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
            </select>
          </div>
          <div className="col-6">
            <label className="form-label" htmlFor="tp-limits">{t('tur.limits_mode')}</label>
            <select id="tp-limits" className="form-select" value={form.limits_mode} onChange={(e) => setForm((f) => ({ ...f, limits_mode: e.target.value as TimePolicy['limits_mode'] }))}>
              <option value="warn">{t('tur.limits_warn')}</option>
              <option value="block">{t('tur.limits_block')}</option>
            </select>
          </div>
          {field('min_coverage', t('tur.min_coverage'))}
          {field('effective_from', t('tur.effective_from'), 'date')}
        </div>
      </form>
    </SidePanel>
  )
}

function ResolvePanel({ onClose }: { onClose: () => void }) {
  const { t, locale } = useT()
  const [person, setPerson] = useState<Person | null>(null)
  const [date, setDate] = useState('')
  const [result, setResult] = useState<Resolved | null>(null)
  const [error, setError] = useState<string | null>(null)

  const search = useCallback(async (q: string): Promise<Person[]> => {
    const p = new URLSearchParams({ per_page: '10', 'filter[status]': 'active' })
    if (q !== '') p.set('q', q)
    const r = await api.get<{ data: Array<{ id: string; person_name?: string | null; employee_code: string }> }>(`/employments?${p.toString()}`)
    return r.data.map((e) => ({ id: e.id, name: e.person_name ?? e.employee_code, detail: e.employee_code }))
  }, [])

  useEffect(() => {
    if (!person) { setResult(null); return }
    setError(null)
    void api.get<{ data: Resolved }>(`/employments/${person.id}/time-policy${date ? `?date=${date}` : ''}`)
      .then((r) => setResult(r.data))
      .catch((e) => { setResult(null); setError(formErrors(e, t).general) })
  }, [person, date, t])

  return (
    <SidePanel title={t('tur.resolve')} onClose={onClose} closeLabel={t('common.close')}>
      <p className="sub2">{t('tur.resolve_help')}</p>
      <div className="mb-3"><PersonPicker label={t('tur.worker')} value={person} onChange={setPerson} search={search} /></div>
      <div className="mb-3">
        <label className="form-label" htmlFor="rs-date">{t('tur.date')}</label>
        <input id="rs-date" type="date" className="form-control" value={date} onChange={(e) => setDate(e.target.value)} />
      </div>
      {error && <Notice tone="error">{error}</Notice>}
      {result && !result.policy && <Notice tone="warn">{t('tur.no_policy')}</Notice>}
      {result?.policy && (
        <dl className="ficha">
          <dt>{t('tur.policy')}</dt><dd><b>{result.policy.name}</b></dd>
          <dt>{t('tur.inherited_from')}</dt><dd>{t(`tur.level_${result.level ?? 'organization'}`)}</dd>
          <dt>{t('tur.tolerance')}</dt><dd>{result.policy.tolerance_minutes === null ? '—' : t('tur.minutes_n', { n: result.policy.tolerance_minutes })}</dd>
          <dt>{t('tur.limits_mode')}</dt><dd>{t(`tur.limits_${result.policy.limits_mode}`)}</dd>
          <dt>{t('tur.default_schedule')}</dt><dd>{result.policy.work_schedule_name ?? t('tur.none')}</dd>
          <dt>{t('tur.col_validity')}</dt><dd>{t('tur.validity', { from: formatDate(locale, result.policy.valid_from), to: result.policy.valid_to ? formatDate(locale, result.policy.valid_to) : t('tur.open_end') })}</dd>
        </dl>
      )}
    </SidePanel>
  )
}
