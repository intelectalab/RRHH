'use client'

import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { formErrors } from '@/lib/errors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { QrCode } from '@/ui/components/QrCode'
import { EmptyState } from '@/ui/components/States'
import { useToast } from '@/ui/components/Toast'
import { AppPunchCard } from './AppPunchCard'
import { PUNCH_KINDS, PUNCH_TONE, newIdempotencyKey, splitMinutes, type AttendanceToday, type PunchKind, type TimePunch } from './attendance'

/**
 * Portal → Mi asistencia (ASI-2, ASI-3, ASI-4, ASI-6). Marcar con el teléfono (ubicación, selfie y cola sin conexión). Marcar entrada, salida y descansos desde la web con la hora del
 * servidor; ver las marcas del día y el tiempo trabajado (los calcula la API). Una marca fuera de la red
 * permitida se registra observada. QR personal rotativo y PIN para el kiosko de la sede.
 */
export function MyAttendanceScreen() {
  const { t, locale } = useT()
  const { toast, node: toastNode } = useToast()
  const [today, setToday] = useState<AttendanceToday | null>(null)
  const [failed, setFailed] = useState(false)
  const [busy, setBusy] = useState<PunchKind | null>(null)
  const [last, setLast] = useState<TimePunch | null>(null)

  const load = useCallback(async () => {
    try {
      setToday((await api.get<{ data: AttendanceToday }>('/me/attendance/today')).data)
      setFailed(false)
    } catch {
      setFailed(true)
    }
  }, [])

  useEffect(() => {
    void load()
    const timer = window.setInterval(() => { void load() }, 60_000)
    return () => window.clearInterval(timer)
  }, [load])

  async function punch(kind: PunchKind) {
    setBusy(kind)
    try {
      const res = await api.post<{ data: TimePunch }>('/time-punches', { kind, method: 'web', client_id: newIdempotencyKey() })
      setLast(res.data)
      toast(t('att.punched', { kind: t(`att.kind_${kind}`), time: res.data.local_time.slice(0, 5) }))
      await load()
    } catch (err) {
      toast(formErrors(err, t).general ?? t('att.error'), 'error')
    } finally {
      setBusy(null)
    }
  }

  const worked = splitMinutes(today?.worked_minutes ?? 0)

  return (
    <>
      <PageHeader title={t('att.my_title')} sub={t('att.my_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {failed && <Notice tone="error">{t('att.load_error')}</Notice>}
        <AppPunchCard conditions={today?.app ?? null} nextKind={today?.next_kind ?? null} onPunched={() => { void load() }} toast={toast} />
        {!today && !failed && <span className="esq" style={{ width: 260 }} />}
        {today && (
          <>
            <section className="card mb-3" aria-labelledby="att-today">
              <div className="card-body">
                <h2 className="h6" id="att-today">{t('att.today', { date: formatDate(locale, today.date) })}</h2>
                <p className="mb-2" aria-live="polite">
                  <b>{t('att.worked', { h: worked.h, m: worked.m })}</b>
                  {today.in_progress && <span className="sub2"> · {t('att.in_progress')}</span>}
                </p>
                {!today.web_allowed && <Notice tone="warn">{t('att.web_not_allowed')}</Notice>}
                {today.network_restricted && !today.inside_network && <Notice tone="warn">{t('att.outside_network')}</Notice>}
                {last && last.observations.length > 0 && <Notice tone="warn">{t('att.last_observed')}</Notice>}
                <div className="d-flex flex-wrap gap-2 mt-2" role="group" aria-label={t('att.punch_group')}>
                  {PUNCH_KINDS.map((k) => (
                    <button key={k} type="button" className={k === today.next_kind ? 'btn btn-primary' : 'btn btn-sec'} disabled={busy !== null} onClick={() => { void punch(k) }}>
                      {busy === k && <span className="spin" aria-hidden="true" />}{t(`att.kind_${k}`)}
                    </button>
                  ))}
                </div>
              </div>
            </section>
            <section className="card mb-3" aria-labelledby="att-list">
              <div className="card-body">
                <h2 className="h6" id="att-list">{t('att.punches_today')}</h2>
                {today.punches.length === 0
                  ? <EmptyState title={t('att.none_title')} text={t('att.none_text')} />
                  : (
                    <ul className="list-unstyled mb-0">
                      {today.punches.map((p) => (
                        <li key={p.id} className="mb-1">
                          <b>{p.local_time.slice(0, 5)}</b> · {t(`att.kind_${p.kind}`)} <span className="sub2">· {t(`att.method_${p.method}`)}</span>{' '}
                          <span className={`st ${PUNCH_TONE[p.status]}`}>{t(`att.status_${p.status}`)}</span>
                          {p.observations.map((o) => <span key={o} className="sub2"> · {t(`att.obs_${o}`)}</span>)}
                        </li>
                      ))}
                    </ul>
                  )}
              </div>
            </section>
            <div className="row g-3">
              <div className="col-md-6"><KioskQr /></div>
              <div className="col-md-6"><KioskPin hasPin={today.has_pin} onSaved={() => { void load() }} toast={toast} /></div>
            </div>
          </>
        )}
      </main>
      {toastNode}
    </>
  )
}

/** QR personal rotativo: se pide otro al vencer; cada código sirve una sola vez en el kiosko. */
function KioskQr() {
  const { t } = useT()
  const [qr, setQr] = useState<{ token: string; ttl_seconds: number } | null>(null)
  const [shown, setShown] = useState(false)
  const [failed, setFailed] = useState(false)

  useEffect(() => {
    if (!shown) return
    let timer = 0
    const next = async () => {
      try {
        const res = (await api.get<{ data: { token: string; ttl_seconds: number } }>('/me/attendance/qr')).data
        setQr(res)
        setFailed(false)
        timer = window.setTimeout(() => { void next() }, Math.max(5, res.ttl_seconds - 3) * 1000)
      } catch {
        setFailed(true)
      }
    }
    void next()
    return () => window.clearTimeout(timer)
  }, [shown])

  return (
    <section className="card h-100" aria-labelledby="att-qr">
      <div className="card-body">
        <h2 className="h6" id="att-qr">{t('att.qr_title')}</h2>
        <p className="sub2">{t('att.qr_text')}</p>
        {!shown && <button type="button" className="btn btn-sec" onClick={() => setShown(true)}>{t('att.qr_show')}</button>}
        {shown && failed && <Notice tone="error">{t('att.load_error')}</Notice>}
        {shown && qr && <QrCode value={qr.token} label={t('att.qr_label')} />}
      </div>
    </section>
  )
}

function KioskPin({ hasPin, onSaved, toast }: { hasPin: boolean; onSaved: () => void; toast: (text: string, kind?: 'ok' | 'error') => void }) {
  const { t } = useT()
  const [pin, setPin] = useState('')
  const [confirm, setConfirm] = useState('')
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setBusy(true)
    setErrors({})
    try {
      await api.request('/me/attendance/pin', 'PUT', { pin, pin_confirmation: confirm })
      setPin('')
      setConfirm('')
      toast(t('att.pin_saved'))
      onSaved()
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
    } finally {
      setBusy(false)
    }
  }

  return (
    <section className="card h-100" aria-labelledby="att-pin">
      <div className="card-body">
        <h2 className="h6" id="att-pin">{t('att.pin_title')}</h2>
        <p className="sub2">{hasPin ? t('att.pin_has') : t('att.pin_none')}</p>
        <form onSubmit={submit} noValidate>
          <div className="mb-2">
            <label className="form-label" htmlFor="att-pin-1">{t('att.pin_new')}</label>
            <input id="att-pin-1" type="password" inputMode="numeric" autoComplete="new-password" maxLength={8} className={`form-control${errors.pin ? ' is-invalid' : ''}`} value={pin} onChange={(e) => setPin(e.target.value.replace(/\D/g, ''))} />
            {errors.pin && <div className="invalid-feedback" role="alert">{errors.pin}</div>}
          </div>
          <div className="mb-2">
            <label className="form-label" htmlFor="att-pin-2">{t('att.pin_confirm')}</label>
            <input id="att-pin-2" type="password" inputMode="numeric" autoComplete="new-password" maxLength={8} className="form-control" value={confirm} onChange={(e) => setConfirm(e.target.value.replace(/\D/g, ''))} />
          </div>
          <button type="submit" className="btn btn-sec" disabled={busy}>{busy && <span className="spin" aria-hidden="true" />}{t('att.pin_save')}</button>
        </form>
      </div>
    </section>
  )
}
