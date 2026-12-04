'use client'

import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { formErrors } from '@/lib/errors'
import { useT } from '@/lib/useT'
import { Notice } from '@/ui/components/Notice'
import { newIdempotencyKey, readDeviceToken, saveDeviceToken } from './attendance'

type KioskInfo = { id: string; name: string; site_name?: string | null; timezone: string; server_time: string }
type Confirmation = { first_name: string; kind: string; local_time: string; observed: boolean }

/**
 * Kiosko de marcación (ASI-4). Tableta compartida registrada como dispositivo de una sede: sin sesión de
 * usuario, se identifica con la credencial del dispositivo (guardada en la tableta). El trabajador marca con su
 * QR rotativo (lector o cámara que escribe el código) o con su documento y PIN. Solo permite marcar y responde
 * una confirmación mínima; luego se limpia sola.
 */
export function KioskScreen({ deviceId }: { deviceId: string }) {
  const { t } = useT()
  const [token, setToken] = useState<string | null>(null)
  const [info, setInfo] = useState<KioskInfo | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [tokenInput, setTokenInput] = useState('')
  const [mode, setMode] = useState<'qr' | 'pin'>('qr')
  const [qr, setQr] = useState('')
  const [doc, setDoc] = useState('')
  const [pin, setPin] = useState('')
  const [done, setDone] = useState<Confirmation | null>(null)
  const [busy, setBusy] = useState(false)
  const [now, setNow] = useState(() => new Date())
  const qrRef = useRef<HTMLInputElement>(null)

  const headers = useCallback((tk: string) => ({ 'X-Device-Token': tk, 'Idempotency-Key': newIdempotencyKey() }), [])

  const connect = useCallback(async (tk: string) => {
    try {
      const res = await api.get<{ data: KioskInfo }>(`/kiosk/${deviceId}`, { headers: headers(tk) })
      setInfo(res.data)
      setToken(tk)
      setError(null)
      saveDeviceToken(deviceId, tk)
    } catch (err) {
      setInfo(null)
      setToken(null)
      saveDeviceToken(deviceId, null)
      setError(formErrors(err, t).general ?? t('kiosk.error'))
    }
  }, [deviceId, headers, t])

  useEffect(() => {
    const saved = readDeviceToken(deviceId)
    if (saved) void connect(saved)
  }, [deviceId, connect])

  useEffect(() => {
    const timer = window.setInterval(() => setNow(new Date()), 1000)
    return () => window.clearInterval(timer)
  }, [])

  useEffect(() => {
    if (!done) return
    const timer = window.setTimeout(() => { setDone(null); qrRef.current?.focus() }, 5000)
    return () => window.clearTimeout(timer)
  }, [done])

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    if (!token) return
    setBusy(true)
    setError(null)
    try {
      const body = mode === 'qr' ? { qr_token: qr.trim() } : { document_number: doc.trim(), pin }
      const res = await api.post<{ data: Confirmation }>(`/kiosk/${deviceId}/punches`, body, { headers: headers(token) })
      setDone(res.data)
    } catch (err) {
      setError(formErrors(err, t).general ?? t('kiosk.error'))
    } finally {
      setQr('')
      setDoc('')
      setPin('')
      setBusy(false)
    }
  }

  if (!info) {
    return (
      <main className="main" id="contenido" style={{ maxWidth: 480, margin: '0 auto' }}>
        <h1 className="h4">{t('kiosk.setup_title')}</h1>
        <p className="sub2">{t('kiosk.setup_text')}</p>
        {error && <Notice tone="error">{error}</Notice>}
        <form onSubmit={(e) => { e.preventDefault(); void connect(tokenInput.trim()) }} noValidate>
          <label className="form-label" htmlFor="k-token">{t('kiosk.token')}</label>
          <input id="k-token" type="password" autoComplete="off" className="form-control mb-2" value={tokenInput} onChange={(e) => setTokenInput(e.target.value)} />
          <button type="submit" className="btn btn-primary" disabled={tokenInput.trim() === ''}>{t('kiosk.connect')}</button>
        </form>
      </main>
    )
  }

  const clock = new Intl.DateTimeFormat(undefined, { timeZone: info.timezone, hour: '2-digit', minute: '2-digit', second: '2-digit' }).format(now)
  return (
    <main className="main" id="contenido" style={{ maxWidth: 560, margin: '0 auto', textAlign: 'center' }}>
      <h1 className="h5 mb-0">{info.name}</h1>
      {info.site_name && <p className="sub2">{info.site_name}</p>}
      <p className="display-4 my-3" aria-live="off">{clock}</p>
      {done ? (
        <Notice tone={done.observed ? 'warn' : 'ok'}>
          <span aria-live="assertive">{t('kiosk.done', { name: done.first_name, kind: t(`att.kind_${done.kind}`), time: done.local_time })}</span>
        </Notice>
      ) : (
        <>
          <div className="btn-group mb-3" role="group" aria-label={t('kiosk.mode')}>
            <button type="button" className={mode === 'qr' ? 'btn btn-primary' : 'btn btn-sec'} aria-pressed={mode === 'qr'} onClick={() => setMode('qr')}>{t('kiosk.mode_qr')}</button>
            <button type="button" className={mode === 'pin' ? 'btn btn-primary' : 'btn btn-sec'} aria-pressed={mode === 'pin'} onClick={() => setMode('pin')}>{t('kiosk.mode_pin')}</button>
          </div>
          {error && <Notice tone="error">{error}</Notice>}
          <form onSubmit={submit} noValidate style={{ textAlign: 'left' }}>
            {mode === 'qr' ? (
              <div className="mb-3">
                <label className="form-label" htmlFor="k-qr">{t('kiosk.qr_label')}</label>
                <input id="k-qr" ref={qrRef} autoFocus autoComplete="off" className="form-control" value={qr} onChange={(e) => setQr(e.target.value)} />
              </div>
            ) : (
              <>
                <div className="mb-3">
                  <label className="form-label" htmlFor="k-doc">{t('kiosk.document')}</label>
                  <input id="k-doc" inputMode="numeric" autoComplete="off" className="form-control" value={doc} onChange={(e) => setDoc(e.target.value)} />
                </div>
                <div className="mb-3">
                  <label className="form-label" htmlFor="k-pin">{t('kiosk.pin')}</label>
                  <input id="k-pin" type="password" inputMode="numeric" autoComplete="off" maxLength={8} className="form-control" value={pin} onChange={(e) => setPin(e.target.value.replace(/\D/g, ''))} />
                </div>
              </>
            )}
            <button type="submit" className="btn btn-primary w-100" disabled={busy || (mode === 'qr' ? qr.trim() === '' : doc.trim() === '' || pin === '')}>
              {busy && <span className="spin" aria-hidden="true" />}{t('kiosk.punch')}
            </button>
          </form>
        </>
      )}
    </main>
  )
}
