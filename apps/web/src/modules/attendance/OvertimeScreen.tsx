'use client'

import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { formErrors } from '@/lib/errors'
import { formatDate, localToday } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Modal } from '@/ui/components/Modal'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { Tabs } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { DecisionModal } from './AttendanceScreen'
import { groupPending, hm, type OvertimeRecordRow, type OvertimeRequestRow } from './attendance'
import { MyTimeBankTab, OvertimeReportTab, TimeBankTab } from './TimeBankTabs'

type Toast = (text: string, kind?: 'ok' | 'error') => void

/**
 * Tiempo → Horas extra (BHO-1, BHO-2). El sobretiempo detectado por la asistencia y no autorizado espera la decisión
 * del jefe (reconocer para pago o compensación, o rechazar con motivo); las solicitudes previas o posteriores se
 * aprueban indicando el destino. Los tramos y su explicación los calcula la API con parámetros con vigencia.
 */
export function OvertimeScreen() {
  const { t } = useT()
  const { toast, node: toastNode } = useToast()
  const [tab, setTab] = useState('pending')
  const [creating, setCreating] = useState(false)
  const [reloadKey, setReloadKey] = useState(0)
  const { can } = useSession()
  const items = [
    { id: 'pending', label: t('ot.tab_pending'), content: <PendingTab toast={toast} /> },
    { id: 'requests', label: t('ot.tab_requests'), content: <RequestsTab toast={toast} reloadKey={reloadKey} /> },
    // BHO-3 · BHO-4 · BHO-5 · Bolsa de horas, la propia y el reporte de sobretiempo por unidad.
    ...(can('time.time_bank.view') ? [{ id: 'bank', label: t('tb.tab_bank'), content: <TimeBankTab toast={toast} /> }, { id: 'mine', label: t('tb.tab_mine'), content: <MyTimeBankTab /> }] : []),
    { id: 'report', label: t('tb.tab_report'), content: <OvertimeReportTab toast={toast} /> },
  ]
  return (
    <>
      <PageHeader title={t('ot.title')} sub={t('ot.sub')}
        actions={can('time.overtime_requests.create') ? <button type="button" className="btn btn-primary" onClick={() => setCreating(true)}>{t('ot.new')}</button> : undefined} />
      <main className="main" id="contenido" tabIndex={-1}>
        <Tabs items={items} value={tab} onChange={setTab} label={t('ot.title')} />
      </main>
      {creating && <RequestModal onClose={() => setCreating(false)} onDone={() => { setCreating(false); setTab('requests'); setReloadKey((k) => k + 1); toast(t('ot.requested')) }} />}
      {toastNode}
    </>
  )
}

function PendingTab({ toast }: { toast: Toast }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [rows, setRows] = useState<OvertimeRecordRow[] | null>(null)
  const [deciding, setDeciding] = useState<{ employment_id: string; date: string; action: 'approve' | 'reject'; name: string } | null>(null)
  const [compensation, setCompensation] = useState<'pay' | 'time_bank'>('pay')
  const load = useCallback(async () => {
    try {
      setRows((await api.get<{ data: OvertimeRecordRow[] }>('/overtime-records')).data)
    } catch {
      setRows([])
    }
  }, [])
  useEffect(() => { void load() }, [load])
  const groups = groupPending(rows ?? [])

  return (
    <>
      {rows === null && <span className="esq" style={{ width: 320 }} />}
      {rows !== null && groups.length === 0 && <EmptyState title={t('ot.none_pending')} text={t('ot.none_pending_text')} />}
      {groups.length > 0 && (
        <table className="table">
          <thead><tr><th scope="col">{t('ot.employee')}</th><th scope="col">{t('ot.date')}</th><th scope="col">{t('ot.tiers')}</th><th scope="col" className="text-end">{t('ot.total')}</th><th scope="col"><span className="visually-hidden">{t('ot.actions')}</span></th></tr></thead>
          <tbody>
            {groups.map((g) => (
              <tr key={g.key}>
                <td>{g.person_name}</td>
                <td>{formatDate(locale, g.date)}</td>
                <td>{g.tiers.map((r) => <span key={r.id} className="d-block sub2">{t(`ot.tier_${r.tier}`)}: {hm(r.minutes)}</span>)}</td>
                <td className="text-end">{hm(g.minutes)}</td>
                <td className="text-nowrap">
                  {can('time.overtime_requests.approve') && <button type="button" className="btn btn-ter btn-sm" onClick={() => setDeciding({ employment_id: g.employment_id, date: g.date, action: 'approve', name: g.person_name })}>{t('ot.recognize')}</button>}
                  {can('time.overtime_requests.reject') && <button type="button" className="btn btn-ter btn-sm" onClick={() => setDeciding({ employment_id: g.employment_id, date: g.date, action: 'reject', name: g.person_name })}>{t('ot.reject')}</button>}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
      {deciding && (
        <DecisionModal
          title={t(deciding.action === 'approve' ? 'ot.recognize_title' : 'ot.reject_title', { name: deciding.name, date: formatDate(locale, deciding.date) })}
          required
          endpoint={`/overtime-records/${deciding.action}`}
          extra={{ employment_id: deciding.employment_id, date: deciding.date, ...(deciding.action === 'approve' ? { compensation } : {}) }}
          onClose={() => setDeciding(null)}
          onDone={() => { setDeciding(null); toast(t(deciding.action === 'approve' ? 'ot.recognized' : 'ot.rejected')); void load() }}
        >
          {deciding.action === 'approve' && (
            <fieldset className="mb-3">
              <legend className="form-label">{t('ot.compensation')}</legend>
              {(['pay', 'time_bank'] as const).map((c) => (
                <label key={c} className="form-check form-check-inline">
                  <input type="radio" className="form-check-input" name="ot-comp" checked={compensation === c} onChange={() => setCompensation(c)} />
                  <span className="form-check-label">{t(`ot.comp_${c}`)}</span>
                </label>
              ))}
            </fieldset>
          )}
        </DecisionModal>
      )}
    </>
  )
}

function RequestsTab({ toast, reloadKey }: { toast: Toast; reloadKey: number }) {
  const { t, locale } = useT()
  const [rows, setRows] = useState<OvertimeRequestRow[] | null>(null)
  const [deciding, setDeciding] = useState<{ row: OvertimeRequestRow; action: 'approve' | 'reject' | 'cancel' } | null>(null)
  const load = useCallback(async () => {
    try {
      setRows((await api.get<{ data: OvertimeRequestRow[] }>('/overtime-requests')).data)
    } catch {
      setRows([])
    }
  }, [])
  useEffect(() => { void load() }, [load, reloadKey])

  return (
    <>
      {rows === null && <span className="esq" style={{ width: 320 }} />}
      {rows !== null && rows.length === 0 && <EmptyState title={t('ot.none_requests')} text={t('ot.none_requests_text')} />}
      {rows !== null && rows.length > 0 && (
        <table className="table">
          <thead><tr><th scope="col">{t('ot.employee')}</th><th scope="col">{t('ot.date')}</th><th scope="col" className="text-end">{t('ot.minutes')}</th><th scope="col">{t('ot.compensation')}</th><th scope="col">{t('ot.state')}</th><th scope="col">{t('ot.reason')}</th><th scope="col"><span className="visually-hidden">{t('ot.actions')}</span></th></tr></thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.id}>
                <td>{r.person_name ?? '—'}</td>
                <td>{formatDate(locale, r.date)}{r.is_after_the_fact && <span className="sub2"> · {t('ot.after')}</span>}</td>
                <td className="text-end">{hm(r.minutes)}</td>
                <td>{t(`ot.comp_${r.compensation}`)}</td>
                <td>{t(`ot.s_${r.status}`)}</td>
                <td>{r.reason}{r.decision_reason && <span className="d-block sub2">{r.decision_reason}</span>}</td>
                <td className="text-nowrap">
                  {(['approve', 'reject', 'cancel'] as const).filter((a) => r.allowed_actions.includes(a)).map((a) => (
                    <button key={a} type="button" className="btn btn-ter btn-sm" onClick={() => setDeciding({ row: r, action: a })}>{t(`ot.a_${a}`)}</button>
                  ))}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
      {deciding && (
        <DecisionModal
          title={t(`ot.a_${deciding.action}`)}
          required={deciding.action === 'reject'}
          endpoint={`/overtime-requests/${deciding.row.id}/${deciding.action}`}
          onClose={() => setDeciding(null)}
          onDone={() => { setDeciding(null); toast(t('ot.done')); void load() }}
        />
      )}
    </>
  )
}

function RequestModal({ onClose, onDone }: { onClose: () => void; onDone: () => void }) {
  const { t } = useT()
  const [form, setForm] = useState({ date: localToday(), hours: '1', minutes: '0', compensation: 'pay', reason: '' })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [general, setGeneral] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setBusy(true)
    setErrors({})
    setGeneral(null)
    try {
      const total = Number(form.hours || 0) * 60 + Number(form.minutes || 0)
      await api.post('/overtime-requests', { date: form.date, minutes: total, compensation: form.compensation, reason: form.reason })
      onDone()
    } catch (err) {
      const r = formErrors(err, t)
      setErrors(r.fields)
      setGeneral(r.general ?? null)
    } finally {
      setBusy(false)
    }
  }
  return (
    <Modal title={t('ot.new')} onClose={onClose}
      footer={<><button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button><button type="submit" form="ot-new" className="btn btn-primary" disabled={busy}>{t('ot.send')}</button></>}>
      <form id="ot-new" onSubmit={submit} noValidate>
        {general && <p role="alert" className="text-danger">{general}</p>}
        <div className="mb-3">
          <label className="form-label" htmlFor="ot-date">{t('ot.date')} *</label>
          <input id="ot-date" type="date" className={`form-control${errors.date ? ' is-invalid' : ''}`} value={form.date} onChange={(e) => setForm((f) => ({ ...f, date: e.target.value }))} />
          {errors.date && <div className="invalid-feedback" role="alert">{errors.date}</div>}
        </div>
        <div className="row g-2 mb-3">
          <div className="col">
            <label className="form-label" htmlFor="ot-hours">{t('ot.hours')}</label>
            <input id="ot-hours" type="number" min={0} max={24} className="form-control" value={form.hours} onChange={(e) => setForm((f) => ({ ...f, hours: e.target.value }))} />
          </div>
          <div className="col">
            <label className="form-label" htmlFor="ot-minutes">{t('ot.minutes')}</label>
            <input id="ot-minutes" type="number" min={0} max={59} className={`form-control${errors.minutes ? ' is-invalid' : ''}`} value={form.minutes} onChange={(e) => setForm((f) => ({ ...f, minutes: e.target.value }))} />
            {errors.minutes && <div className="invalid-feedback" role="alert">{errors.minutes}</div>}
          </div>
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="ot-comp">{t('ot.compensation')}</label>
          <select id="ot-comp" className="form-select" value={form.compensation} onChange={(e) => setForm((f) => ({ ...f, compensation: e.target.value }))}>
            <option value="pay">{t('ot.comp_pay')}</option>
            <option value="time_bank">{t('ot.comp_time_bank')}</option>
          </select>
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="ot-reason">{t('ot.reason')} *</label>
          <textarea id="ot-reason" rows={3} className={`form-control${errors.reason ? ' is-invalid' : ''}`} value={form.reason} onChange={(e) => setForm((f) => ({ ...f, reason: e.target.value }))} />
          {errors.reason && <div className="invalid-feedback" role="alert">{errors.reason}</div>}
        </div>
      </form>
    </Modal>
  )
}
