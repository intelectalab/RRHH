'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formErrors } from '@/lib/errors'
import { formatDate, localToday } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { SidePanel } from '@/ui/components/SidePanel'
import { EmptyState } from '@/ui/components/States'
import { useToast } from '@/ui/components/Toast'
import { SWAP_TONE, addDays, hoursLabel, mondayOf, segmentsLabel, type MyDay, type Segment, type SwapRequest } from './scheduling'

type Candidate = { shift_assignment_id: string; person_name: string | null; shift_name: string | null; segments: Segment[]; is_rest_day: boolean }

/**
 * Portal → Mi horario (TUR-6). Lo que se espera de mí cada día: el turno publicado o mi horario (los borradores
 * no se ven, RN-TUR-04). Puedo proponer a un compañero intercambiar un turno publicado y responder los que me
 * proponen; el jefe aprueba en el centro de aprobaciones.
 */
export function MyScheduleScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [from, setFrom] = useState(() => mondayOf(localToday()))
  const [days, setDays] = useState<MyDay[] | null>(null)
  const [swaps, setSwaps] = useState<SwapRequest[]>([])
  const [proposing, setProposing] = useState<MyDay | null>(null)
  const [reload, setReload] = useState(0)
  const to = addDays(from, 13)
  const canSwap = can('time.shift_assignments.swap')

  useEffect(() => {
    void api.get<{ data: MyDay[] }>(`/me/schedule?from=${from}&to=${to}`).then((r) => setDays(r.data)).catch(loadFailed(() => setDays([])))
    void api.get<{ data: SwapRequest[] }>('/shift-swap-requests').then((r) => setSwaps(r.data)).catch(loadFailed(() => setSwaps([])))
  }, [from, to, reload])

  async function act(id: string, action: 'accept' | 'decline' | 'cancel') {
    try {
      await api.post(`/shift-swap-requests/${id}/${action}`, {})
      toast(t(`tur.swap_done_${action}`))
      setReload((k) => k + 1)
    } catch (err) {
      toast(formErrors(err, t).general ?? t('tur.error'), 'error')
    }
  }

  const weekday = (date: string) => new Intl.DateTimeFormat(locale, { weekday: 'long', day: 'numeric', month: 'short' }).format(new Date(`${date}T12:00:00`))
  const open = swaps.filter((s) => s.status === 'pending' || s.status === 'accepted')

  return (
    <>
      <PageHeader title={t('tur.my_title')} sub={t('tur.my_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {open.map((s) => (
          <Notice key={s.id} tone="info" action={canSwap && <>
            {s.allowed_actions.includes('accept') && <button type="button" className="btn btn-primary btn-sm" onClick={() => void act(s.id, 'accept')}>{t('tur.swap_accept')}</button>}
            {s.allowed_actions.includes('decline') && <button type="button" className="btn btn-sec btn-sm" onClick={() => void act(s.id, 'decline')}>{t('tur.swap_decline')}</button>}
            {s.allowed_actions.includes('cancel') && <button type="button" className="btn btn-ter btn-sm" onClick={() => void act(s.id, 'cancel')}>{t('tur.swap_cancel')}</button>}
          </>}>
            {t('tur.swap_line', { date: s.date ? formatDate(locale, s.date) : '', requester: s.requester_name ?? '', counterpart: s.counterpart_name ?? '' })}
            {' '}<span className={`st ${SWAP_TONE[s.status]}`}>{t(`tur.swap_${s.status}`)}</span>
          </Notice>
        ))}
        <div className="d-flex gap-2 align-items-center mb-2">
          <button type="button" className="btn btn-sec btn-sm" aria-label={t('tur.previous')} onClick={() => setFrom((f) => addDays(f, -7))}>{'‹'}</button>
          <span>{t('tur.validity', { from: formatDate(locale, from), to: formatDate(locale, to) })}</span>
          <button type="button" className="btn btn-sec btn-sm" aria-label={t('tur.next')} onClick={() => setFrom((f) => addDays(f, 7))}>{'›'}</button>
        </div>
        {days === null && <span className="esq" style={{ width: 240 }} />}
        {days !== null && days.length === 0 && <EmptyState title={t('tur.my_empty_title')} text={t('tur.my_empty_text')} />}
        {days !== null && days.length > 0 && (
          <ul className="list-unstyled mi-horario">
            {days.map((d) => (
              <li key={`${d.employment_id}${d.date}`} className={d.is_rest_day || d.is_holiday ? 'libre' : undefined}>
                <b>{weekday(d.date)}</b>
                <span>
                  {d.is_holiday && <span className="st in">{d.holiday_name ?? t('tur.holiday')}</span>}{' '}
                  {d.segments.length > 0 ? <>{d.shift_name && <span className="turno-chip" style={{ borderColor: d.color ?? undefined }}>{d.shift_name}</span>} {segmentsLabel(d.segments)} <span className="sub2">({hoursLabel(d.expected_minutes)})</span></>
                    : d.source === 'none' ? <span className="sub2">{t('tur.no_schedule')}</span> : t('tur.rest_day')}
                </span>
                {canSwap && d.shift_assignment_id && d.date >= localToday() && <button type="button" className="btn btn-ter btn-sm" onClick={() => setProposing(d)}>{t('tur.propose_swap')}</button>}
              </li>
            ))}
          </ul>
        )}
      </main>
      {proposing && <ProposeSwap day={proposing} onClose={() => setProposing(null)} onDone={() => setReload((k) => k + 1)} toast={(m, k) => toast(m, k)} />}
      {toastNode}
    </>
  )
}

function ProposeSwap({ day, onClose, onDone, toast }: { day: MyDay; onClose: () => void; onDone: () => void; toast: (text: string, kind?: 'ok' | 'error') => void }) {
  const { t, locale } = useT()
  const [items, setItems] = useState<Candidate[] | null>(null)
  const [choice, setChoice] = useState('')
  const [reason, setReason] = useState('')
  const load = useCallback(() => {
    void api.get<{ data: Candidate[] }>(`/me/schedule/swap-candidates?shift_assignment_id=${day.shift_assignment_id ?? ''}`).then((r) => setItems(r.data)).catch(loadFailed(() => setItems([])))
  }, [day.shift_assignment_id])
  useEffect(load, [load])

  async function submit() {
    try {
      await api.post('/shift-swap-requests', { requester_assignment_id: day.shift_assignment_id, counterpart_assignment_id: choice, reason: reason || null })
      toast(t('tur.swap_sent'))
      onDone()
      onClose()
    } catch (err) {
      toast(formErrors(err, t).general ?? t('tur.error'), 'error')
    }
  }

  return (
    <SidePanel title={t('tur.propose_swap_title', { date: formatDate(locale, day.date) })} onClose={onClose} closeLabel={t('common.close')}
      footer={<button type="button" className="btn btn-primary" disabled={!choice} onClick={() => void submit()}>{t('tur.send')}</button>}>
      {items === null && <span className="esq" style={{ width: 240 }} />}
      {items !== null && items.length === 0 && <EmptyState title={t('tur.no_candidates_title')} text={t('tur.no_candidates_text')} />}
      {items !== null && items.length > 0 && (
        <fieldset className="mb-3">
          <legend className="form-label">{t('tur.choose_coworker')}</legend>
          {items.map((c) => (
            <div key={c.shift_assignment_id} className="form-check">
              <input id={`sw-${c.shift_assignment_id}`} type="radio" name="sw" className="form-check-input" checked={choice === c.shift_assignment_id} onChange={() => setChoice(c.shift_assignment_id)} />
              <label className="form-check-label" htmlFor={`sw-${c.shift_assignment_id}`}>{c.person_name} · {c.is_rest_day ? t('tur.rest_day') : `${c.shift_name ?? ''} ${segmentsLabel(c.segments)}`}</label>
            </div>
          ))}
        </fieldset>
      )}
      <label className="form-label" htmlFor="sw-reason">{t('tur.reason')}</label>
      <input id="sw-reason" className="form-control" value={reason} onChange={(e) => setReason(e.target.value)} />
    </SidePanel>
  )
}
