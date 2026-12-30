'use client'

import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { formatDate, formatMoney, formatNumber, localToday } from '@/lib/format'
import { useT } from '@/lib/useT'
import { askConfirm, askText } from '@/ui/dialogs'
import { EntitySelect, useEntityChoice } from '@/modules/session/EntitySelect'
import { useSession } from '@/modules/session/SessionProvider'
import { useCurrency } from '@/modules/session/useCurrency'
import { EmploymentPicker } from '@/modules/people/EmploymentPicker'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { useToast } from '@/ui/components/Toast'

type Work = {
  id: string; code: string; name: string; budget: { amount: string; currency: string } | null; budget_in_uit: number | null
  special_regime_applies: boolean | null; regime_applied: string; starts_on: string; ends_on: string | null
  status: 'planned' | 'in_progress' | 'suspended' | 'finished'; assigned_workers: number
}
type Assignment = {
  id: string; employment_id: string; person_name?: string | null; employee_code?: string | null; construction_work_id: string; category: 'operario' | 'oficial' | 'peon'
  specialty_code: string | null; valid_from: string; valid_to: string | null
}

/**
 * Planilla → Construcción civil (NOM-11). Obras de la empresa con su costo en UIT y si aplican el régimen (el
 * servidor compara con el umbral vigente), y la categoría de cada trabajador por obra con vigencia: asignar desde
 * una fecha cierra la anterior. El jornal, la BUC y las demás bonificaciones salen de la tabla salarial vigente
 * al calcular la planilla semanal; esta pantalla no calcula montos.
 */
export function ConstructionScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const company = useEntityChoice()
  const entity = company.value
  const currency = useCurrency(entity)
  // Otra empresa (elegida aquí o en la barra superior): se cierra la obra abierta de la anterior.
  useEffect(() => setWork(null), [entity])
  const [works, setWorks] = useState<Work[]>([])
  const [work, setWork] = useState<Work | null>(null)
  const [assignments, setAssignments] = useState<Assignment[]>([])
  const [form, setForm] = useState({ code: '', name: '', amount: '', starts_on: '' })
  const [assign, setAssign] = useState({ employment_id: '', category: 'peon', specialty_code: '', valid_from: '' })
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    if (can('payroll.construction_assignments.create')) {
    }
  }, [can])

  const load = useCallback(async () => {
    if (entity === '') return
    setError(null)
    try {
      const r = await api.get<{ data: Work[] }>(`/construction-works?filter[legal_entity_id]=${entity}`)
      setWorks(r.data)
      setWork((w) => (w === null ? null : r.data.find((x) => x.id === w.id) ?? null))
    } catch (e) {
      setError(e instanceof Error ? e.message : t('civil.error'))
    }
  }, [entity, t])

  useEffect(() => { void load() }, [load])

  const loadAssignments = useCallback(async () => {
    if (work === null) { setAssignments([]); return }
    try {
      const r = await api.get<{ data: Assignment[] }>(`/construction-assignments?filter[construction_work_id]=${work.id}`)
      setAssignments(r.data)
    } catch {
      setAssignments([])
    }
  }, [work])

  useEffect(() => { void loadAssignments() }, [loadAssignments])

  const create = async (e: FormEvent<HTMLFormElement>) => {
    e.preventDefault()
    try {
      await api.post('/construction-works', {
        legal_entity_id: entity, code: form.code, name: form.name, starts_on: form.starts_on,
        budget: form.amount === '' ? null : { amount: form.amount, currency },
      })
      toast(t('civil.created'))
      setForm({ code: '', name: '', amount: '', starts_on: '' })
      await load()
    } catch (err) {
      toast(err instanceof Error ? err.message : t('civil.error'), 'error')
    }
  }

  const finish = async (w: Work) => {
    if (!(await askConfirm(t('civil.confirm_finish', { code: w.code })))) return
    try {
      await api.post(`/construction-works/${w.id}/finish`, {})
      toast(t('civil.finished'))
      await load()
    } catch (err) {
      toast(err instanceof Error ? err.message : t('civil.error'), 'error')
    }
  }

  const addAssignment = async (e: FormEvent<HTMLFormElement>) => {
    e.preventDefault()
    if (work === null) return
    try {
      await api.post('/construction-assignments', {
        employment_id: assign.employment_id, construction_work_id: work.id, category: assign.category,
        specialty_code: assign.category === 'operario' && assign.specialty_code !== '' ? assign.specialty_code : null, valid_from: assign.valid_from,
      })
      toast(t('civil.assigned'))
      setAssign({ employment_id: '', category: 'peon', specialty_code: '', valid_from: '' })
      await Promise.all([loadAssignments(), load()])
    } catch (err) {
      toast(err instanceof Error ? err.message : t('civil.error'), 'error')
    }
  }

  const endAssignment = async (a: Assignment) => {
    const date = await askText(t('civil.end_prompt'), { type: 'date', value: localToday() })
    if (date === null || date === '') return
    try {
      await api.post(`/construction-assignments/${a.id}/cancel`, { effective_on: date })
      toast(t('civil.ended'))
      await loadAssignments()
    } catch (err) {
      toast(err instanceof Error ? err.message : t('civil.error'), 'error')
    }
  }

  return (
    <>
      <PageHeader title={t('civil.title')} sub={t('civil.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <div className="card" style={{ padding: 16 }}>
          <EntitySelect id="cc-entity" label={t('civil.entity')} choice={company} />
        </div>
        {error && <Notice tone="error">{error}</Notice>}
        {entity === '' && <EmptyState title={t('civil.empty_title')} text={t('civil.empty_text')} />}

        {entity !== '' && (
          <section className="card">
            <div className="card-header"><h2>{t('civil.works')}</h2></div>
            <div className="tabla-wrap">
              <table className="table">
                <thead><tr><th>{t('civil.col_code')}</th><th>{t('civil.col_name')}</th><th>{t('civil.col_budget')}</th><th>{t('civil.col_uit')}</th><th>{t('civil.col_regime')}</th><th>{t('civil.col_workers')}</th><th>{t('civil.col_status')}</th><th /></tr></thead>
                <tbody>
                  {works.length === 0 && <tr><td colSpan={8} className="sub2">{t('civil.no_works')}</td></tr>}
                  {works.map((w) => (
                    <tr key={w.id} className={work?.id === w.id ? 'is-selected' : undefined}>
                      <td><button type="button" className="btn-link" onClick={() => setWork(w)}>{w.code}</button></td>
                      <td>{w.name}</td>
                      <td className="nowrap">{w.budget ? formatMoney(locale, w.budget) : '—'}</td>
                      <td>{w.budget_in_uit === null ? '—' : formatNumber(locale, String(w.budget_in_uit))}</td>
                      <td>
                        {w.special_regime_applies === null
                          ? <span className="tag wa">{t('civil.not_evaluated')}</span>
                          : <span className={w.special_regime_applies ? 'tag ok' : 'tag'}>{t(w.special_regime_applies ? 'cc.regime_construction' : 'cc.regime_general')}</span>}
                      </td>
                      <td>{w.assigned_workers}</td>
                      <td>{t(`civil.status_${w.status}`)}{w.ends_on ? ` · ${formatDate(locale, w.ends_on)}` : ''}</td>
                      <td>{w.status !== 'finished' && can('payroll.construction_works.finish') && <button type="button" className="btn btn-sec btn-sm" onClick={() => void finish(w)}>{t('civil.finish')}</button>}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            {can('payroll.construction_works.create') && (
              <form onSubmit={(e) => void create(e)} style={{ padding: 16, display: 'flex', gap: 12, flexWrap: 'wrap', alignItems: 'flex-end' }}>
                <div><label className="form-label" htmlFor="cc-code">{t('civil.col_code')}</label><input id="cc-code" className="form-control" value={form.code} onChange={(e) => setForm((f) => ({ ...f, code: e.target.value }))} required /></div>
                <div style={{ flex: 1, minWidth: 200 }}><label className="form-label" htmlFor="cc-name">{t('civil.col_name')}</label><input id="cc-name" className="form-control" value={form.name} onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))} required /></div>
                <div><label className="form-label" htmlFor="cc-budget">{t('civil.budget_pen', { currency })}</label><input id="cc-budget" className="form-control" inputMode="decimal" value={form.amount} onChange={(e) => setForm((f) => ({ ...f, amount: e.target.value }))} /></div>
                <div><label className="form-label" htmlFor="cc-start">{t('civil.starts_on')}</label><input id="cc-start" className="form-control" type="date" value={form.starts_on} onChange={(e) => setForm((f) => ({ ...f, starts_on: e.target.value }))} required /></div>
                <button type="submit" className="btn btn-primary">{t('civil.create')}</button>
              </form>
            )}
          </section>
        )}

        {work !== null && (
          <section className="card">
            <div className="card-header"><h2>{t('civil.assignments', { code: work.code })}</h2></div>
            {work.special_regime_applies !== true && <Notice tone="info">{t('civil.below_threshold')}</Notice>}
            <div className="tabla-wrap">
              <table className="table">
                <thead><tr><th>{t('civil.col_worker')}</th><th>{t('civil.col_category')}</th><th>{t('civil.col_specialty')}</th><th>{t('civil.col_from')}</th><th>{t('civil.col_to')}</th><th /></tr></thead>
                <tbody>
                  {assignments.length === 0 && <tr><td colSpan={6} className="sub2">{t('civil.no_assignments')}</td></tr>}
                  {assignments.map((a) => (
                    <tr key={a.id}>
                      <td>{a.person_name ?? '—'}{a.employee_code && ` · ${a.employee_code}`}</td>
                      <td>{t(`civil.cat_${a.category}`)}</td>
                      <td>{a.specialty_code ?? '—'}</td>
                      <td>{formatDate(locale, a.valid_from)}</td>
                      <td>{a.valid_to ? formatDate(locale, a.valid_to) : t('civil.current')}</td>
                      <td>{a.valid_to === null && can('payroll.construction_assignments.cancel') && <button type="button" className="btn btn-sec btn-sm" onClick={() => void endAssignment(a)}>{t('civil.end')}</button>}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            {work.status !== 'finished' && can('payroll.construction_assignments.create') && (
              <form onSubmit={(e) => void addAssignment(e)} style={{ padding: 16, display: 'flex', gap: 12, flexWrap: 'wrap', alignItems: 'flex-end' }}>
                <div style={{ minWidth: 220 }}>
                  <EmploymentPicker label={t('civil.col_worker')} value={assign.employment_id} onChange={(v) => setAssign((a) => ({ ...a, employment_id: v }))} required />
                </div>
                <div>
                  <label className="form-label" htmlFor="cc-cat">{t('civil.col_category')}</label>
                  <select id="cc-cat" className="form-select" value={assign.category} onChange={(e) => setAssign((a) => ({ ...a, category: e.target.value }))}>
                    {(['operario', 'oficial', 'peon'] as const).map((c) => <option key={c} value={c}>{t(`civil.cat_${c}`)}</option>)}
                  </select>
                </div>
                {assign.category === 'operario' && (
                  <div><label className="form-label" htmlFor="cc-spec">{t('civil.col_specialty')}</label><input id="cc-spec" className="form-control" value={assign.specialty_code} onChange={(e) => setAssign((a) => ({ ...a, specialty_code: e.target.value }))} /></div>
                )}
                <div><label className="form-label" htmlFor="cc-from">{t('civil.col_from')}</label><input id="cc-from" className="form-control" type="date" value={assign.valid_from} onChange={(e) => setAssign((a) => ({ ...a, valid_from: e.target.value }))} required /></div>
                <button type="submit" className="btn btn-primary">{t('civil.assign')}</button>
              </form>
            )}
          </section>
        )}
      </main>
      {toastNode}
    </>
  )
}
