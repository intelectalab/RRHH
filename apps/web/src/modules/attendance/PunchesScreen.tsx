'use client'

import { useEffect, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { formErrors } from '@/lib/errors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { DataTable, type TableColumn, type TableFilter } from '@/ui/components/DataTable'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { SidePanel } from '@/ui/components/SidePanel'
import { EmptyState } from '@/ui/components/States'
import { useToast } from '@/ui/components/Toast'
import { PUNCH_KINDS, PUNCH_METHODS, PUNCH_STATUSES, PUNCH_TONE, correctionBody, zoneOffset, type PunchEvidence, type TimePunch } from './attendance'

type Toast = (text: string, kind?: 'ok' | 'error') => void

/**
 * Tiempo → Marcaciones (ASI-1). Registro inalterable de marcas con su medio, observaciones y estado. Corregir o
 * anular crea otra marca enlazada con motivo y autor: la original se conserva (RN-ASI-01). El alcance lo aplica
 * el servidor (propio, equipo u organización).
 */
export function PunchesScreen() {
  const { t, locale } = useT()
  const { toast, node: toastNode } = useToast()
  const [reloadKey, setReloadKey] = useState(0)
  const [detail, setDetail] = useState<string | null>(null)

  const columns: Array<TableColumn<TimePunch>> = [
    { key: 'person', label: t('att.employee'), hideable: false, width: 220, render: (r) => <><b>{r.employee_name ?? '—'}</b><span className="sub2">{r.employee_code ?? ''}</span></> },
    { key: 'when', label: t('att.when'), render: (r) => <>{formatDate(locale, r.local_date)} <b>{r.local_time.slice(0, 5)}</b></> },
    { key: 'kind', label: t('att.kind'), render: (r) => t(`att.kind_${r.kind}`) },
    { key: 'method', label: t('att.method'), render: (r) => <>{t(`att.method_${r.method}`)}{r.is_offline && <span className="sub2"> · {t('att.offline')}</span>}</> },
    { key: 'entry', label: t('att.entry_type'), render: (r) => t(`att.entry_${r.entry_type}`) },
    { key: 'status', label: t('att.status'), render: (r) => <><span className={`st ${PUNCH_TONE[r.status]}`}>{t(`att.status_${r.status}`)}</span>{r.observations.map((o) => <span key={o} className="sub2"> · {t(`att.obs_${o}`)}</span>)}</> },
  ]
  const filters: TableFilter[] = [
    { key: 'status', label: t('att.status'), options: PUNCH_STATUSES.map((s) => ({ value: s, label: t(`att.status_${s}`) })) },
    { key: 'method', label: t('att.method'), options: PUNCH_METHODS.map((m) => ({ value: m, label: t(`att.method_${m}`) })) },
  ]

  return (
    <>
      <PageHeader title={t('att.punches_title')} sub={t('att.punches_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <DataTable<TimePunch>
          resource="time-punches"
          endpoint="/time-punches"
          defaultSort="-punched_at"
          searchLabel={t('att.search')}
          reloadKey={reloadKey}
          rowKey={(r) => r.id}
          columns={columns}
          filters={filters}
          empty={<EmptyState title={t('att.none_title')} text={t('att.list_empty')} />}
          rowActions={(r) => <button type="button" className="btn btn-ter btn-sm" onClick={() => setDetail(r.id)}>{t('att.detail')}</button>}
        />
      </main>
      {detail && <PunchPanel id={detail} onClose={() => setDetail(null)} onChanged={(id) => { setDetail(id); setReloadKey((k) => k + 1) }} toast={toast} />}
      {toastNode}
    </>
  )
}

function PunchPanel({ id, onClose, onChanged, toast }: { id: string; onClose: () => void; onChanged: (id: string) => void; toast: Toast }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [punch, setPunch] = useState<TimePunch | null>(null)
  const [failed, setFailed] = useState(false)
  const [editing, setEditing] = useState(false)
  const [form, setForm] = useState({ annul: false, kind: '', localDateTime: '', reason: '' })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    setFailed(false)
    void api.get<{ data: TimePunch }>(`/time-punches/${id}`).then((r) => setPunch(r.data)).catch(() => setFailed(true))
  }, [id])

  const correctable = punch !== null && can('time.attendance_corrections.approve') && !['replaced', 'duplicate'].includes(punch.status) && punch.entry_type !== 'annulment'

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    if (!punch) return
    setBusy(true)
    setErrors({})
    try {
      const offset = form.localDateTime ? zoneOffset(punch.timezone, new Date(`${form.localDateTime}:00Z`)) : ''
      const res = await api.post<{ data: TimePunch }>(`/time-punches/${punch.id}/correct`, correctionBody({ ...form, offset }))
      toast(t(form.annul ? 'att.annulled' : 'att.corrected'))
      setEditing(false)
      onChanged(res.data.id)
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
    } finally {
      setBusy(false)
    }
  }

  const footer = correctable && !editing
    ? <button type="button" className="btn btn-primary" onClick={() => { setForm({ annul: false, kind: punch.kind, localDateTime: `${punch.local_date}T${punch.local_time.slice(0, 5)}`, reason: '' }); setEditing(true) }}>{t('att.correct')}</button>
    : editing
      ? <>
          <button type="button" className="btn btn-sec" onClick={() => setEditing(false)}>{t('common.cancel')}</button>
          <button type="submit" form="att-correct" className="btn btn-primary" disabled={busy}>{busy && <span className="spin" aria-hidden="true" />}{t(form.annul ? 'att.annul' : 'att.save_correction')}</button>
        </>
      : undefined

  return (
    <SidePanel title={punch?.employee_name ?? t('att.detail')} onClose={onClose} closeLabel={t('common.close')} footer={footer}>
      {failed && <p role="alert">{t('att.load_error')}</p>}
      {!punch && !failed && <span className="esq" style={{ width: 240 }} />}
      {punch && !editing && (
        <>
          {punch.status === 'replaced' && <Notice tone="info">{t('att.replaced_notice')}</Notice>}
          <dl className="ficha mb-3">
            <dt>{t('att.status')}</dt><dd><span className={`st ${PUNCH_TONE[punch.status]}`}>{t(`att.status_${punch.status}`)}</span></dd>
            <dt>{t('att.when')}</dt><dd>{formatDate(locale, punch.local_date)} {punch.local_time} <span className="sub2">({punch.timezone})</span></dd>
            <dt>{t('att.kind')}</dt><dd>{t(`att.kind_${punch.kind}`)}</dd>
            <dt>{t('att.method')}</dt><dd>{t(`att.method_${punch.method}`)}{punch.source_ref && <span className="sub2"> · {punch.source_ref}</span>}</dd>
            {punch.employer_name && <><dt>{t('att.employer')}</dt><dd>{punch.employer_name}{punch.employer_tax_id && <span className="sub2"> · {t('att.tax_id', { id: punch.employer_tax_id })}</span>}</dd></>}
            {punch.observations.length > 0 && <><dt>{t('att.observations')}</dt><dd>{punch.observations.map((o) => t(`att.obs_${o}`)).join(' · ')}</dd></>}
            {punch.within_geofence !== null && punch.within_geofence !== undefined && <><dt>{t('att.geofence')}</dt><dd>{t(punch.within_geofence ? 'att.geofence_inside' : 'att.geofence_outside')}</dd></>}
            {punch.correction_reason && <><dt>{t('att.reason')}</dt><dd>{punch.correction_reason}{punch.registered_by_name && <span className="sub2"> · {punch.registered_by_name}</span>}</dd></>}
          </dl>
          {(punch.has_location || punch.has_selfie) && <EvidenceBlock id={punch.id} hasSelfie={punch.has_selfie ?? false} />}
          {punch.history && punch.history.length > 1 && (
            <>
              <h3 className="h6">{t('att.history')}</h3>
              <ol className="mb-0">
                {punch.history.map((h) => (
                  <li key={h.id} className={h.id === punch.id ? 'fw-semibold' : undefined}>
                    {t(`att.entry_${h.entry_type}`)} · {h.local_time.slice(0, 5)} · {t(`att.kind_${h.kind}`)}
                    {h.correction_reason && <span className="sub2"> · {h.correction_reason}</span>}
                    {h.registered_by_name && <span className="sub2"> · {h.registered_by_name}</span>}
                  </li>
                ))}
              </ol>
            </>
          )}
        </>
      )}
      {punch && editing && (
        <form id="att-correct" onSubmit={submit} noValidate>
          <p className="sub2">{t('att.correct_hint')}</p>
          <div className="form-check mb-3">
            <input id="att-annul" type="checkbox" className="form-check-input" checked={form.annul} onChange={(e) => setForm((f) => ({ ...f, annul: e.target.checked }))} />
            <label className="form-check-label" htmlFor="att-annul">{t('att.annul_label')}</label>
          </div>
          {!form.annul && (
            <>
              <div className="mb-3">
                <label className="form-label" htmlFor="att-when">{t('att.when')} ({punch.timezone})</label>
                <input id="att-when" type="datetime-local" className={`form-control${errors.punched_at ? ' is-invalid' : ''}`} value={form.localDateTime} onChange={(e) => setForm((f) => ({ ...f, localDateTime: e.target.value }))} />
                {errors.punched_at && <div className="invalid-feedback" role="alert">{errors.punched_at}</div>}
              </div>
              <div className="mb-3">
                <label className="form-label" htmlFor="att-kind">{t('att.kind')}</label>
                <select id="att-kind" className="form-select" value={form.kind} onChange={(e) => setForm((f) => ({ ...f, kind: e.target.value }))}>
                  {PUNCH_KINDS.map((k) => <option key={k} value={k}>{t(`att.kind_${k}`)}</option>)}
                </select>
              </div>
            </>
          )}
          <div className="mb-3">
            <label className="form-label" htmlFor="att-reason">{t('att.reason')} *</label>
            <textarea id="att-reason" rows={3} className={`form-control${errors.reason ? ' is-invalid' : ''}`} value={form.reason} onChange={(e) => setForm((f) => ({ ...f, reason: e.target.value }))} />
            {errors.reason && <div className="invalid-feedback" role="alert">{errors.reason}</div>}
          </div>
        </form>
      )}
    </SidePanel>
  )
}

/**
 * ASI-3 · Evidencia de la marca de la app. Se pide a demanda: la ubicación y la foto solo llegan con el permiso
 * biométrico y cada lectura queda en el registro de accesos.
 */
function EvidenceBlock({ id, hasSelfie }: { id: string; hasSelfie: boolean }) {
  const { t } = useT()
  const [evidence, setEvidence] = useState<PunchEvidence | null>(null)
  const [failed, setFailed] = useState(false)

  async function load() {
    try {
      setEvidence((await api.get<{ data: PunchEvidence }>(`/time-punches/${id}/evidence`)).data)
    } catch {
      setFailed(true)
    }
  }

  if (!evidence) {
    return (
      <div className="mb-3">
        {failed && <p role="alert">{t('att.load_error')}</p>}
        <button type="button" className="btn btn-sec btn-sm" onClick={() => { void load() }}>{t('att.evidence_show')}</button>
      </div>
    )
  }
  const restricted = evidence.latitude === undefined && evidence.selfie === undefined
  return (
    <section className="mb-3" aria-label={t('att.evidence_title')}>
      <h3 className="h6">{t('att.evidence_title')}</h3>
      {restricted && <Notice tone="info">{t('att.evidence_restricted')}</Notice>}
      <dl className="ficha">
        {evidence.geofence_name && <><dt>{t('att.geofence')}</dt><dd>{evidence.geofence_name}</dd></>}
        {evidence.latitude !== undefined && evidence.latitude !== null && (
          <><dt>{t('att.location')}</dt><dd>{t('att.coordinates', { lat: evidence.latitude, lon: evidence.longitude ?? '' })}{evidence.accuracy_m !== null && evidence.accuracy_m !== undefined && <span className="sub2">{t('att.accuracy', { m: evidence.accuracy_m })}</span>}</dd></>
        )}
        {evidence.liveness_score !== null && <><dt>{t('att.liveness')}</dt><dd>{evidence.liveness_score}</dd></>}
      </dl>
      {evidence.selfie && (
        // eslint-disable-next-line @next/next/no-img-element
        <img src={`data:${evidence.selfie.mime};base64,${evidence.selfie.content_base64}`} alt={t('att.selfie_alt')} style={{ maxWidth: 200, borderRadius: 8 }} />
      )}
      {hasSelfie && !evidence.selfie_available && <p className="sub2">{t('att.selfie_purged')}</p>}
    </section>
  )
}
