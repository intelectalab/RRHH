'use client'

import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formErrors } from '@/lib/errors'
import { formatDate, localToday } from '@/lib/format'
import { useT } from '@/lib/useT'
import { ExportButton } from '@/modules/exports/ExportButton'
import { useSession } from '@/modules/session/SessionProvider'
import { Modal } from '@/ui/components/Modal'
import { EmptyState } from '@/ui/components/States'
import { hm } from './attendance'

type Toast = (text: string, kind?: 'ok' | 'error') => void

export type TimeBankLot = { id: string; work_date: string | null; tier: string | null; expires_on: string | null; minutes: number; remaining: number }
export type TimeBankMovement = { id: string; employment_id: string; date: string; minutes: number; kind: string; work_date: string | null; tier: string | null; expires_on: string | null; reason: string | null; source_type: string | null }
export type TimeBankSummary = { employment_id: string; person_name?: string | null; balance_minutes: number; available_minutes: number; expiring_minutes: number; next_expiry: string | null; lots: TimeBankLot[] }
type ReportRow = { group_id: string | null; group_name: string | null; people: number; paid_minutes: number; banked_minutes: number; pending_minutes: number; rejected_minutes: number; bank_used_minutes: number; bank_expired_paid_minutes: number; bank_balance_minutes: number }

function signed(minutes: number): string {
  return minutes < 0 ? `−${hm(-minutes)}` : hm(minutes)
}

/** BHO-3 · Saldos por persona con sus lotes y vencimientos; movimientos del libro y ajuste manual con motivo. */
export function TimeBankTab({ toast }: { toast: Toast }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [rows, setRows] = useState<TimeBankSummary[] | null>(null)
  const [selected, setSelected] = useState<TimeBankSummary | null>(null)
  const [moves, setMoves] = useState<TimeBankMovement[] | null>(null)
  const [adjusting, setAdjusting] = useState(false)
  const load = useCallback(async () => {
    try {
      setRows((await api.get<{ data: TimeBankSummary[] }>('/time-bank-balances')).data)
    } catch {
      setRows([])
    }
  }, [])
  useEffect(() => { void load() }, [load])
  useEffect(() => {
    if (!selected) return
    setMoves(null)
    api.get<{ data: TimeBankMovement[] }>(`/time-bank-movements?filter[employment_id]=${selected.employment_id}`).then((r) => setMoves(r.data)).catch(loadFailed(() => setMoves([])))
  }, [selected])

  return (
    <>
      {rows === null && <span className="esq" style={{ width: 320 }} />}
      {rows !== null && rows.length === 0 && <EmptyState title={t('tb.none')} text={t('tb.none_text')} />}
      {rows !== null && rows.length > 0 && (
        <table className="table">
          <thead><tr><th scope="col">{t('ot.employee')}</th><th scope="col" className="text-end">{t('tb.balance')}</th><th scope="col" className="text-end">{t('tb.available')}</th><th scope="col">{t('tb.expiring')}</th><th scope="col"><span className="visually-hidden">{t('ot.actions')}</span></th></tr></thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.employment_id}>
                <td>{r.person_name ?? '—'}</td>
                <td className="text-end">{signed(r.balance_minutes)}</td>
                <td className="text-end">{signed(r.available_minutes)}</td>
                <td>{r.expiring_minutes > 0 && r.next_expiry ? t('tb.expiring_on', { hours: hm(r.expiring_minutes), date: formatDate(locale, r.next_expiry) }) : '—'}</td>
                <td><button type="button" className="btn btn-ter btn-sm" onClick={() => setSelected(r)}>{t('tb.movements')}</button></td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
      {selected && (
        <Modal title={t('tb.movements_of', { name: selected.person_name ?? '' })} onClose={() => { setSelected(null); setMoves(null) }}
          footer={can('time.time_bank.create') ? <button type="button" className="btn btn-sec" onClick={() => setAdjusting(true)}>{t('tb.adjust')}</button> : undefined}>
          <Movements rows={moves} />
        </Modal>
      )}
      {adjusting && selected && (
        <AdjustModal employmentId={selected.employment_id} onClose={() => setAdjusting(false)}
          onDone={() => { setAdjusting(false); toast(t('tb.adjusted')); const s = selected; setSelected(null); void load().then(() => setSelected(s)) }} />
      )}
    </>
  )
}

export function Movements({ rows }: { rows: TimeBankMovement[] | null }) {
  const { t, locale } = useT()
  if (rows === null) return <span className="esq" style={{ width: 280 }} />
  if (rows.length === 0) return <p className="sub2">{t('tb.no_movements')}</p>
  return (
    <table className="table">
      <thead><tr><th scope="col">{t('ot.date')}</th><th scope="col">{t('tb.kind')}</th><th scope="col">{t('tb.detail')}</th><th scope="col" className="text-end">{t('ot.hours')}</th></tr></thead>
      <tbody>
        {rows.map((m) => (
          <tr key={m.id}>
            <td>{formatDate(locale, m.date)}</td>
            <td>{t(`tb.k_${m.kind}`)}</td>
            <td className="sub2">
              {m.work_date && t('tb.worked_on', { date: formatDate(locale, m.work_date) })}
              {m.tier && <> · {t(`ot.tier_${m.tier}`)}</>}
              {m.expires_on && <> · {t('tb.expires', { date: formatDate(locale, m.expires_on) })}</>}
              {m.kind === 'adjustment' && m.reason && <> · {m.reason}</>}
            </td>
            <td className="text-end">{signed(m.minutes)}</td>
          </tr>
        ))}
      </tbody>
    </table>
  )
}

function AdjustModal({ employmentId, onClose, onDone }: { employmentId: string; onClose: () => void; onDone: () => void }) {
  const { t } = useT()
  const [sign, setSign] = useState<1 | -1>(1)
  const [hours, setHours] = useState('1')
  const [minutes, setMinutes] = useState('0')
  const [reason, setReason] = useState('')
  const [errors, setErrors] = useState<{ fields: Record<string, string>; general: string | null }>({ fields: {}, general: null })
  const [busy, setBusy] = useState(false)
  async function submit(e: FormEvent) {
    e.preventDefault()
    setBusy(true)
    try {
      const total = sign * (Number(hours || 0) * 60 + Number(minutes || 0))
      await api.post('/time-bank-movements', { employment_id: employmentId, minutes: total, date: localToday(), reason })
      onDone()
    } catch (err) {
      setErrors(formErrors(err, t))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Modal title={t('tb.adjust')} onClose={onClose}
      footer={<><button type="button" className="btn btn-ter" onClick={onClose}>{t('common.cancel')}</button><button type="submit" form="tb-adjust" className="btn btn-primary" disabled={busy}>{t('tb.save_adjust')}</button></>}>
      <form id="tb-adjust" onSubmit={submit} noValidate>
        {errors.general && <p className="text-danger" role="alert">{errors.general}</p>}
        <fieldset className="mb-3">
          <legend className="form-label">{t('tb.direction')}</legend>
          <label className="form-check form-check-inline"><input type="radio" className="form-check-input" name="tb-sign" checked={sign === 1} onChange={() => setSign(1)} /><span className="form-check-label">{t('tb.add')}</span></label>
          <label className="form-check form-check-inline"><input type="radio" className="form-check-input" name="tb-sign" checked={sign === -1} onChange={() => setSign(-1)} /><span className="form-check-label">{t('tb.subtract')}</span></label>
        </fieldset>
        <div className="row g-2 mb-3">
          <div className="col"><label className="form-label" htmlFor="tb-h">{t('ot.hours')}</label><input id="tb-h" type="number" min="0" className="form-control" value={hours} onChange={(e) => setHours(e.target.value)} /></div>
          <div className="col"><label className="form-label" htmlFor="tb-m">{t('ot.minutes')}</label><input id="tb-m" type="number" min="0" max="59" className="form-control" value={minutes} onChange={(e) => setMinutes(e.target.value)} /></div>
        </div>
        {errors.fields.minutes && <p className="text-danger small">{errors.fields.minutes}</p>}
        <label className="form-label" htmlFor="tb-r">{t('ot.reason')}</label>
        <textarea id="tb-r" className="form-control" required value={reason} onChange={(e) => setReason(e.target.value)} aria-invalid={Boolean(errors.fields.reason)} />
        {errors.fields.reason && <p className="text-danger small">{errors.fields.reason}</p>}
      </form>
    </Modal>
  )
}

/** BHO-3 · BHO-4 · Mi bolsa: saldo, disponible, lo que vence pronto y mis movimientos. El descanso se pide en Ausencias. */
export function MyTimeBankTab() {
  const { t, locale } = useT()
  const [data, setData] = useState<(TimeBankSummary & { movements: TimeBankMovement[] }) | null | false>(null)
  useEffect(() => {
    api.get<{ data: TimeBankSummary & { movements: TimeBankMovement[] } }>('/me/time-bank').then((r) => setData(r.data)).catch(() => setData(false))
  }, [])
  if (data === null) return <span className="esq" style={{ width: 320 }} />
  if (data === false) return <EmptyState title={t('tb.mine_none')} text={t('tb.mine_none_text')} />
  return (
    <>
      <dl className="row mb-3">
        <dt className="col-sm-4">{t('tb.balance')}</dt><dd className="col-sm-8">{signed(data.balance_minutes)}</dd>
        <dt className="col-sm-4">{t('tb.available')}</dt><dd className="col-sm-8">{signed(data.available_minutes)}</dd>
        <dt className="col-sm-4">{t('tb.expiring')}</dt>
        <dd className="col-sm-8">{data.expiring_minutes > 0 && data.next_expiry ? t('tb.expiring_on', { hours: hm(data.expiring_minutes), date: formatDate(locale, data.next_expiry) }) : '—'}</dd>
      </dl>
      <p className="sub2">{t('tb.request_hint')}</p>
      <Movements rows={data.movements} />
    </>
  )
}

/** BHO-5 · Sobretiempo por unidad, empresa o sede: pagado, compensado, pendiente y movimiento de la bolsa. */
export function OvertimeReportTab({ toast }: { toast: Toast }) {
  const { t } = useT()
  const today = localToday()
  const [from, setFrom] = useState(`${today.slice(0, 7)}-01`)
  const [to, setTo] = useState(today)
  const [groupBy, setGroupBy] = useState<'org_unit' | 'legal_entity' | 'site'>('org_unit')
  const [rows, setRows] = useState<ReportRow[] | null>(null)
  const load = useCallback(async () => {
    setRows(null)
    try {
      setRows((await api.get<{ data: ReportRow[] }>(`/overtime-report?from=${from}&to=${to}&group_by=${groupBy}`)).data)
    } catch (err) {
      setRows([])
      const e = formErrors(err, t)
      toast(e.general ?? Object.values(e.fields)[0] ?? t('common.error'), 'error')
    }
  }, [from, to, groupBy, t, toast])
  useEffect(() => { void load() }, [load])

  return (
    <>
      <div className="d-flex flex-wrap gap-2 align-items-end mb-3">
        <div><label className="form-label" htmlFor="ot-r-from">{t('tb.from')}</label><input id="ot-r-from" type="date" className="form-control" value={from} onChange={(e) => setFrom(e.target.value)} /></div>
        <div><label className="form-label" htmlFor="ot-r-to">{t('tb.to')}</label><input id="ot-r-to" type="date" className="form-control" value={to} onChange={(e) => setTo(e.target.value)} /></div>
        <div>
          <label className="form-label" htmlFor="ot-r-group">{t('tb.group_by')}</label>
          <select id="ot-r-group" className="form-select" value={groupBy} onChange={(e) => setGroupBy(e.target.value as typeof groupBy)}>
            {(['org_unit', 'legal_entity', 'site'] as const).map((g) => <option key={g} value={g}>{t(`tb.g_${g}`)}</option>)}
          </select>
        </div>
        <ExportButton resource="overtime_report" filters={{ from, to, group_by: groupBy }} onError={(m) => toast(m, 'error')} onQueued={(m) => toast(m)} />
      </div>
      {rows === null && <span className="esq" style={{ width: 320 }} />}
      {rows !== null && rows.length === 0 && <EmptyState title={t('tb.report_none')} text={t('tb.report_none_text')} />}
      {rows !== null && rows.length > 0 && (
        <table className="table">
          <thead><tr>
            <th scope="col">{t(`tb.g_${groupBy}`)}</th><th scope="col" className="text-end">{t('tb.people')}</th>
            <th scope="col" className="text-end">{t('tb.paid')}</th><th scope="col" className="text-end">{t('tb.banked')}</th><th scope="col" className="text-end">{t('tb.pending')}</th>
            <th scope="col" className="text-end">{t('tb.used')}</th><th scope="col" className="text-end">{t('tb.expired_paid')}</th><th scope="col" className="text-end">{t('tb.balance')}</th>
          </tr></thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.group_id ?? 'none'}>
                <td>{r.group_name ?? t('tb.no_group')}</td><td className="text-end">{r.people}</td>
                <td className="text-end">{hm(r.paid_minutes)}</td><td className="text-end">{hm(r.banked_minutes)}</td><td className="text-end">{hm(r.pending_minutes)}</td>
                <td className="text-end">{hm(r.bank_used_minutes)}</td><td className="text-end">{hm(r.bank_expired_paid_minutes)}</td><td className="text-end">{signed(r.bank_balance_minutes)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </>
  )
}
