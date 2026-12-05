'use client'

import { useCallback, useEffect, useRef, useState } from 'react'
import { api, ApiRequestError } from '@/lib/api'
import { formErrors } from '@/lib/errors'
import { useT } from '@/lib/useT'
import { useOnline } from '@/modules/pwa/pwa'
import { Notice } from '@/ui/components/Notice'
import { PUNCH_KINDS, newIdempotencyKey, type AppConditions, type PunchKind, type TimePunch } from './attendance'
import { currentPosition, deviceQueue, readImage, retryDelayMs, type QueuedPunch, type SyncResult } from './offlineQueue'

/**
 * ASI-3 · ASI-6 · Marcar con el teléfono (PWA del portal, ADR 0031): envía la ubicación y, si la empresa la pide y la
 * persona consintió, una selfie (ADR 0036). Sin señal, la marca queda cifrada en el teléfono con su hora y se envía
 * sola al volver la conexión. La geocerca, la foto obligatoria y el desfase de reloj los decide el servidor.
 */
export function AppPunchCard({ conditions, nextKind, onPunched, toast }: {
  conditions: AppConditions | null
  nextKind: PunchKind | null
  onPunched: () => void
  toast: (text: string, kind?: 'ok' | 'error') => void
}) {
  const { t } = useT()
  const online = useOnline()
  const queue = useRef(deviceQueue())
  const [pending, setPending] = useState(0)
  const [busy, setBusy] = useState<PunchKind | null>(null)
  const [photo, setPhoto] = useState<{ base64: string; mime: string } | null>(null)
  const [consentBusy, setConsentBusy] = useState(false)
  const [lastObserved, setLastObserved] = useState(false)
  const attempt = useRef(0)

  const refreshPending = useCallback(async () => {
    try {
      setPending(await queue.current.count())
    } catch {
      setPending(0)
    }
  }, [])

  const sync = useCallback(async (): Promise<boolean> => {
    try {
      const results = await queue.current.sync(async (body) => (await api.post<{ data: { results: SyncResult[] } }>('/time-punches/batch', body)).data.results)
      attempt.current = 0
      await refreshPending()
      if (results.length > 0) {
        toast(t('att.app_synced', { n: results.length }))
        onPunched()
      }
      return true
    } catch {
      attempt.current += 1
      await refreshPending()
      return false
    }
  }, [onPunched, refreshPending, t, toast])

  // Al volver la señal se envía lo pendiente; si falla, se reintenta con espera creciente.
  useEffect(() => {
    void refreshPending()
    if (!online) return
    let timer = 0
    const run = async () => {
      if ((await queue.current.count()) === 0) return
      const ok = await sync()
      if (!ok) timer = window.setTimeout(() => { void run() }, retryDelayMs(attempt.current))
    }
    void run()
    return () => window.clearTimeout(timer)
  }, [online, refreshPending, sync])

  async function punch(kind: PunchKind) {
    setBusy(kind)
    setLastObserved(false)
    const position = await currentPosition()
    const body: QueuedPunch = {
      client_id: newIdempotencyKey(),
      kind,
      recorded_at: new Date().toISOString(),
      ...(position ?? {}),
      ...(photo ? { selfie: photo.base64, selfie_mime: photo.mime } : {}),
    }
    try {
      if (!online) throw new ApiRequestError(0, 'network_error', 'offline')
      const res = await api.post<{ data: TimePunch }>('/me/attendance/app-punches', {
        kind, client_id: body.client_id, latitude: body.latitude, longitude: body.longitude, accuracy_m: body.accuracy_m, selfie: body.selfie, selfie_mime: body.selfie_mime,
      })
      setLastObserved(res.data.observations.length > 0)
      setPhoto(null)
      toast(t('att.punched', { kind: t(`att.kind_${kind}`), time: res.data.local_time.slice(0, 5) }))
      onPunched()
    } catch (err) {
      if (err instanceof ApiRequestError && err.status === 0) {
        // Sin conexión: la marca queda guardada en el teléfono con su hora.
        await queue.current.enqueue(body)
        setPhoto(null)
        await refreshPending()
        toast(t('att.app_saved_offline'))
      } else {
        toast(formErrors(err, t).general ?? t('att.error'), 'error')
      }
    } finally {
      setBusy(null)
    }
  }

  async function consent(grant: boolean) {
    setConsentBusy(true)
    try {
      await api.post(grant ? '/me/attendance/selfie-consent' : '/me/attendance/selfie-consent/revoke', {})
      toast(t(grant ? 'att.consent_granted' : 'att.consent_revoked'))
      onPunched()
    } catch (err) {
      toast(formErrors(err, t).general ?? t('att.error'), 'error')
    } finally {
      setConsentBusy(false)
    }
  }

  if (conditions && !conditions.app_allowed) return null
  const needsPhoto = conditions?.selfie_required ?? false

  return (
    <section className="card mb-3" aria-labelledby="att-app">
      <div className="card-body">
        <h2 className="h6" id="att-app">{t('att.app_title')}</h2>
        <p className="sub2">{t('att.app_text')}</p>
        {!online && <Notice tone="warn">{t('att.app_offline')}</Notice>}
        {pending > 0 && (
          <Notice tone="info">
            {t('att.app_pending', { n: pending })}{' '}
            {online && <button type="button" className="btn btn-link p-0" onClick={() => { void sync() }}>{t('att.app_sync_now')}</button>}
          </Notice>
        )}
        {conditions && conditions.geofence_required && conditions.zones.length > 0 && (
          <p className="sub2 mb-2">{t('att.app_zones', { zones: conditions.zones.map((z) => z.name).join(', ') })}</p>
        )}
        {lastObserved && <Notice tone="warn">{t('att.last_observed')}</Notice>}

        {conditions && (
          <div className="mb-2">
            {conditions.selfie_consent
              ? (
                <p className="sub2 mb-1">
                  {t('att.consent_has')}{' '}
                  <button type="button" className="btn btn-link p-0" disabled={consentBusy} onClick={() => { void consent(false) }}>{t('att.consent_revoke')}</button>
                </p>
              )
              : (
                <details className="mb-1">
                  <summary>{t('att.consent_title')}</summary>
                  <p className="sub2 mt-1">{t('att.consent_text')}</p>
                  <button type="button" className="btn btn-sec btn-sm" disabled={consentBusy} onClick={() => { void consent(true) }}>{t('att.consent_grant')}</button>
                </details>
              )}
          </div>
        )}

        {(conditions?.selfie_consent ?? false) && (
          <div className="mb-2">
            <label className="form-label" htmlFor="att-selfie">{needsPhoto ? t('att.selfie_required') : t('att.selfie_optional')}</label>
            <input id="att-selfie" type="file" accept="image/jpeg,image/png,image/webp" capture="user" className="form-control"
              onChange={(e) => { const f = e.target.files?.[0]; if (f) void readImage(f).then(setPhoto) }} />
            {photo && <p className="sub2 mt-1">{t('att.selfie_ready')}</p>}
          </div>
        )}

        <div className="d-flex flex-wrap gap-2 mt-2" role="group" aria-label={t('att.punch_group')}>
          {PUNCH_KINDS.map((k) => (
            <button key={k} type="button" className={k === nextKind ? 'btn btn-primary' : 'btn btn-sec'}
              disabled={busy !== null || (needsPhoto && online && !photo)} onClick={() => { void punch(k) }}>
              {busy === k && <span className="spin" aria-hidden="true" />}{t(`att.kind_${k}`)}
            </button>
          ))}
        </div>
      </div>
    </section>
  )
}
