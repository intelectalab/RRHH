'use client'

import Link from 'next/link'
import { usePathname } from 'next/navigation'
import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react'
import type { Content, Locale } from '@/lib/i18n'
import { href } from '@/lib/i18n'
import { captchaToken, newKey, origin, publicCall } from '@/lib/publicApi'
import { bareSitePath, consentValid, popupApplies, type Consent, type SitePopup, type SiteSettings } from '@/lib/siteSettings'

const CONSENT_KEY = 'gestia_consent'
const POPUP_SEEN = 'gestia_popup_seen'
const POPUP_VISIT = 'gestia_popup_visit'

function readJson<T>(storage: Storage | undefined, key: string): T | null {
  try {
    const raw = storage?.getItem(key)
    return raw ? (JSON.parse(raw) as T) : null
  } catch {
    return null
  }
}

function writeJson(storage: Storage | undefined, key: string, value: unknown): void {
  try {
    storage?.setItem(key, JSON.stringify(value))
  } catch {
    // Sin almacenamiento (navegación privada): la elección vale solo para esta página.
  }
}

/** WEB-11 · Etiquetas de medición: se inyectan solo después del consentimiento de su categoría. */
function loadMeasurement(settings: SiteSettings, consent: Consent): void {
  const ga = settings.measurement.ga4_id
  if (consent.analytics && ga && !document.getElementById('gestia-ga4')) {
    const s = document.createElement('script')
    s.id = 'gestia-ga4'
    s.async = true
    s.src = `https://www.googletagmanager.com/gtag/js?id=${encodeURIComponent(ga)}`
    document.head.appendChild(s)
    const w = window as unknown as { dataLayer: unknown[]; gtag: (...a: unknown[]) => void }
    w.dataLayer = w.dataLayer || []
    w.gtag = function gtag(...args: unknown[]) { w.dataLayer.push(args) }
    w.gtag('js', new Date())
    w.gtag('config', ga, { anonymize_ip: true })
  }
  const pixel = settings.measurement.meta_pixel_id
  if (consent.marketing && pixel && !document.getElementById('gestia-pixel')) {
    const s = document.createElement('script')
    s.id = 'gestia-pixel'
    s.async = true
    s.src = 'https://connect.facebook.net/en_US/fbevents.js'
    s.onload = () => {
      const f = (window as unknown as { fbq?: (...a: unknown[]) => void }).fbq
      f?.('init', pixel)
      f?.('track', 'PageView')
    }
    document.head.appendChild(s)
  }
}

function CookieBanner({ t, lang, settings, onChange, open, setOpen }: { t: Content; lang: Locale; settings: SiteSettings; onChange: (c: Consent) => void; open: boolean; setOpen: (v: boolean) => void }) {
  const [configure, setConfigure] = useState(false)
  const [analytics, setAnalytics] = useState(false)
  const [marketing, setMarketing] = useState(false)
  if (!open) return null
  const cats = settings.cookies.categories
  const save = (a: boolean, m: boolean) => {
    onChange({ v: settings.cookies.policy_version, analytics: a && cats.analytics, marketing: m && cats.marketing, at: Date.now() })
    setOpen(false)
    setConfigure(false)
  }
  return (
    <section className="ck" role="dialog" aria-labelledby="ck-t" aria-live="polite">
      <div className="ck-in">
        <div>
          <h2 id="ck-t">{t.cookies.title}</h2>
          <p>{t.cookies.text} <Link href={href(lang, '/legal/cookies')}>{t.cookies.policy}</Link></p>
          {configure && (
            <fieldset className="ck-cats">
              <label><input type="checkbox" checked disabled /> <b>{t.cookies.necessary}</b> <span>{t.cookies.necessary_d}</span></label>
              {cats.analytics && <label><input type="checkbox" checked={analytics} onChange={(e) => setAnalytics(e.target.checked)} /> <b>{t.cookies.analytics}</b> <span>{t.cookies.analytics_d}</span></label>}
              {cats.marketing && <label><input type="checkbox" checked={marketing} onChange={(e) => setMarketing(e.target.checked)} /> <b>{t.cookies.marketing}</b> <span>{t.cookies.marketing_d}</span></label>}
            </fieldset>
          )}
        </div>
        <div className="ck-acts">
          {configure ? (
            <button type="button" className="btn btn-primary" onClick={() => save(analytics, marketing)}>{t.cookies.save}</button>
          ) : (
            <>
              <button type="button" className="btn btn-primary" onClick={() => save(true, true)}>{t.cookies.accept}</button>
              <button type="button" className="btn btn-line" onClick={() => save(false, false)}>{t.cookies.reject}</button>
              <button type="button" className="btn-link" onClick={() => setConfigure(true)}>{t.cookies.configure}</button>
            </>
          )}
        </div>
      </div>
    </section>
  )
}

/** WEB-11 · Como mucho un popup por visita, respetando su frecuencia; nunca en el registro ni en el pago. */
function PopupHost({ t, lang, popups, blocked }: { t: Content; lang: Locale; popups: SitePopup[]; blocked: boolean }) {
  const pathname = usePathname() ?? '/'
  const [shown, setShown] = useState<SitePopup | null>(null)
  const done = useRef(false)

  useEffect(() => {
    if (blocked || done.current || popups.length === 0) return
    let session: Storage | undefined
    let local: Storage | undefined
    try { session = window.sessionStorage; local = window.localStorage } catch { return }
    if (session?.getItem(POPUP_VISIT)) return
    const seen = readJson<Record<string, number>>(local, POPUP_SEEN) ?? {}
    const path = bareSitePath(pathname)
    const mobile = window.matchMedia('(max-width: 760px)').matches
    const candidate = popups.find((p) => popupApplies(p, path, lang, mobile) && !(seen[p.id] && Date.now() - seen[p.id] < p.frequency_days * 86400000))
    if (!candidate) return

    const show = () => {
      if (done.current || session?.getItem(POPUP_VISIT)) return
      done.current = true
      session?.setItem(POPUP_VISIT, candidate.id)
      writeJson(local, POPUP_SEEN, { ...seen, [candidate.id]: Date.now() })
      setShown(candidate)
    }
    if (candidate.trigger === 'time') {
      const timer = window.setTimeout(show, Math.max(0, candidate.trigger_value) * 1000)
      return () => window.clearTimeout(timer)
    }
    if (candidate.trigger === 'scroll') {
      const onScroll = () => {
        const max = document.documentElement.scrollHeight - window.innerHeight
        if (max > 0 && (window.scrollY / max) * 100 >= candidate.trigger_value) show()
      }
      window.addEventListener('scroll', onScroll, { passive: true })
      return () => window.removeEventListener('scroll', onScroll)
    }
    const onLeave = (e: MouseEvent) => { if (e.clientY <= 0) show() }
    document.addEventListener('mouseout', onLeave)
    return () => document.removeEventListener('mouseout', onLeave)
  }, [blocked, lang, pathname, popups])

  if (!shown) return null
  return (
    <div className="pop-back" role="presentation" onClick={() => setShown(null)}>
      <section className="pop" role="dialog" aria-modal="true" aria-labelledby="pop-t" onClick={(e) => e.stopPropagation()}>
        <button type="button" className="pop-x" aria-label={t.popup.close} onClick={() => setShown(null)}>{'×'}</button>
        <h2 id="pop-t">{shown.title}</h2>
        <p>{shown.body}</p>
        {shown.cta_label && shown.cta_href && <a className="btn btn-primary" href={shown.cta_href}>{shown.cta_label}</a>}
      </section>
    </div>
  )
}

type ChatReply = {
  session_ref: string
  reply: { text: string; explanation: string; citations: { id: string; title: string; url: string | null }[] }
  handoff: 'none' | 'sales' | 'whatsapp' | 'lead'
  quick_replies: { label: string; kind: 'link' | 'whatsapp' | 'lead'; href: string | null }[]
}
type Line = { role: 'visitor' | 'bot'; text: string; data?: ChatReply }

/** WEB-10 · Chatbot comercial «¿Tienes dudas?»: responde con el contenido público y deriva a ventas o al formulario. */
function ChatWidget({ t, lang, settings }: { t: Content; lang: Locale; settings: SiteSettings }) {
  const [open, setOpen] = useState(false)
  const [lines, setLines] = useState<Line[]>([])
  const [busy, setBusy] = useState(false)
  const [ref, setRef] = useState<string | null>(null)
  const [lead, setLead] = useState<'hidden' | 'form' | 'sent'>('hidden')
  const [key] = useState(newKey)
  const greeting = settings.chatbot.greeting?.[lang] || t.chat.intro

  async function ask(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    const form = e.currentTarget
    const message = String(new FormData(form).get('message') ?? '').trim()
    if (!message || busy) return
    form.reset()
    setLines((l) => [...l, { role: 'visitor', text: message }])
    setBusy(true)
    const res = await publicCall<ChatReply>('POST', 'chat/messages', { message, session_ref: ref, locale: lang, source_page: origin().source_page })
    setBusy(false)
    if (res.ok) {
      setRef(res.data.session_ref)
      setLines((l) => [...l, { role: 'bot', text: res.data.reply.text, data: res.data }])
      if (res.data.handoff === 'lead') setLead((s) => (s === 'sent' ? s : 'form'))
    } else {
      setLines((l) => [...l, { role: 'bot', text: t.chat.error }])
      if (res.error.code === 'chat_limit') setLead((s) => (s === 'sent' ? s : 'form'))
    }
  }

  async function sendLead(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    const f = new FormData(e.currentTarget)
    const res = await publicCall('POST', 'leads', {
      kind: 'contact', full_name: String(f.get('full_name') ?? ''), email: String(f.get('email') ?? ''), message: lines.filter((l) => l.role === 'visitor').map((l) => l.text).join('\n').slice(0, 2000),
      locale: lang, consent: f.get('consent') === 'on', consent_purpose: t.chat.lead_purpose, captcha_token: captchaToken(), ...origin(), source_page: `chatbot:${origin().source_page}`.slice(0, 500),
    }, key)
    if (res.ok) setLead('sent')
  }

  if (!settings.chatbot.enabled) return null
  const last = [...lines].reverse().find((l) => l.data)?.data
  return (
    <div className={`chat${open ? ' on' : ''}`}>
      {open && (
        <section className="chat-p" aria-label={t.chat.title}>
          <header><b>{t.chat.title}</b><button type="button" aria-label={t.chat.close} onClick={() => setOpen(false)}>{'×'}</button></header>
          <div className="chat-log" aria-live="polite">
            <p className="bot">{greeting}</p>
            {lines.map((l, i) => (
              <div key={i} className={l.role}>
                <p>{l.text}</p>
                {l.data && l.data.reply.citations.length > 0 && (
                  <p className="src">{t.chat.sources}: {l.data.reply.citations.map((c, j) => (
                    <span key={c.id}>{j > 0 && ' · '}{c.url ? <a href={c.url}>{c.title}</a> : c.title}</span>
                  ))}</p>
                )}
              </div>
            ))}
            {busy && <p className="bot muted">{t.chat.sending}</p>}
          </div>
          {last && (
            <div className="chat-q">
              {last.quick_replies.map((q) => q.kind === 'lead'
                ? <button key={q.label} type="button" onClick={() => setLead((s) => (s === 'sent' ? s : 'form'))}>{q.label}</button>
                : <a key={q.label} href={q.href ?? '#'} target={q.kind === 'whatsapp' ? '_blank' : undefined} rel={q.kind === 'whatsapp' ? 'noopener noreferrer' : undefined}>{q.label}</a>)}
            </div>
          )}
          {lead === 'form' && (
            <form className="chat-lead" onSubmit={sendLead}>
              <b>{t.chat.lead_title}</b>
              <input className="in" name="full_name" required maxLength={200} placeholder={t.forms.name} autoComplete="name" />
              <input className="in" name="email" type="email" required maxLength={254} placeholder={t.forms.email} autoComplete="email" />
              <label className="ck-line"><input type="checkbox" name="consent" required /> {t.forms.consent}</label>
              <button type="submit" className="btn btn-primary">{t.forms.send}</button>
            </form>
          )}
          {lead === 'sent' && <p className="hint-ok" role="status">{t.chat.lead_sent}</p>}
          <form className="chat-in" onSubmit={ask}>
            <input className="in" name="message" maxLength={1000} placeholder={t.chat.placeholder} aria-label={t.chat.placeholder} autoComplete="off" />
            <button type="submit" className="btn btn-primary" disabled={busy}>{t.chat.send}</button>
          </form>
        </section>
      )}
      {!open && <button type="button" className="chat-b" onClick={() => setOpen(true)}>{t.chat.open}</button>}
    </div>
  )
}

/**
 * WEB-10 · WEB-11 · Piezas del sitio que dependen de la consola: banner de cookies (las etiquetas de medición solo
 * se cargan con consentimiento), popups y chatbot. Se monta una vez en el armazón de cada página.
 */
export function SiteExtras({ t, lang, settings }: { t: Content; lang: Locale; settings: SiteSettings | null }) {
  const [bannerOpen, setBannerOpen] = useState(false)
  const [decided, setDecided] = useState(true)

  useEffect(() => {
    if (!settings) return
    let local: Storage | undefined
    try { local = window.localStorage } catch { local = undefined }
    const consent = readJson<Consent>(local, CONSENT_KEY)
    if (consentValid(consent, settings.cookies, Date.now()) && consent) {
      loadMeasurement(settings, consent)
      setDecided(true)
    } else {
      setDecided(false)
      setBannerOpen(true)
    }
    const reopen = () => setBannerOpen(true)
    window.addEventListener('gestia:cookies', reopen)
    return () => window.removeEventListener('gestia:cookies', reopen)
  }, [settings])

  const onChange = useCallback((c: Consent) => {
    let local: Storage | undefined
    try { local = window.localStorage } catch { local = undefined }
    writeJson(local, CONSENT_KEY, c)
    setDecided(true)
    if (settings) loadMeasurement(settings, c)
  }, [settings])

  if (!settings) return null
  return (
    <>
      <CookieBanner t={t} lang={lang} settings={settings} onChange={onChange} open={bannerOpen} setOpen={setBannerOpen} />
      <PopupHost t={t} lang={lang} popups={settings.popups} blocked={!decided || bannerOpen} />
      <ChatWidget t={t} lang={lang} settings={settings} />
    </>
  )
}

/** Enlace del pie para volver a abrir el banner de cookies. */
export function CookiePreferencesLink({ label }: { label: string }) {
  return <button type="button" className="foot-link" onClick={() => window.dispatchEvent(new Event('gestia:cookies'))}>{label}</button>
}

/** WEB-12 · Imprimir o guardar como PDF una página legal. */
export function PrintButton({ label }: { label: string }) {
  return <button type="button" className="btn btn-line noprint" onClick={() => window.print()}>{label}</button>
}
