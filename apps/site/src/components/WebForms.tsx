'use client'

import { useEffect, useState, type FormEvent } from 'react'
import type { Content, Locale } from '@/lib/i18n'
import { fill } from '@/lib/i18n'
import { captchaToken, newKey, origin, publicCall, type ApiError } from '@/lib/publicApi'

function errorText(t: Content, err: ApiError | null): string | null {
  if (!err) return null
  if (err.code === 'upstream_unavailable') return t.forms.unavailable
  return Object.values(err.fields)[0] || t.forms.error
}

function Honeypot() {
  return <input className="hp" name="website" tabIndex={-1} autoComplete="off" aria-hidden="true" />
}

function formatDate(lang: Locale, iso: string): string {
  return new Intl.DateTimeFormat(lang, { dateStyle: 'long', timeZone: 'UTC' }).format(new Date(`${iso}T00:00:00Z`))
}

/** WEB-8 · Suscripción al boletín con doble confirmación (el correo trae el enlace para confirmar y el de baja). */
export function NewsletterForm({ lang, t }: { lang: Locale; t: Content }) {
  const [state, setState] = useState<'idle' | 'busy' | 'sent'>('idle')
  const [error, setError] = useState<ApiError | null>(null)
  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    const f = new FormData(e.currentTarget)
    setState('busy')
    setError(null)
    const res = await publicCall('POST', 'newsletter-subscriptions', {
      email: String(f.get('email') ?? ''), locale: lang, consent: f.get('consent') === 'on', consent_purpose: t.newsletter.purpose,
      website: String(f.get('website') ?? ''), captcha_token: captchaToken(), ...origin(),
    })
    if (res.ok) setState('sent')
    else { setState('idle'); setError(res.error) }
  }
  if (state === 'sent') return <p className="hint-ok" role="status">{t.newsletter.sent}</p>
  const err = errorText(t, error)
  return (
    <form onSubmit={submit}>
      <div className="inline-form">
        <input className="in" name="email" type="email" required maxLength={254} placeholder={t.newsletter.email} aria-label={t.newsletter.email} autoComplete="email" />
        <button type="submit" className="btn btn-primary" disabled={state === 'busy'}>{t.newsletter.send}</button>
      </div>
      <label className="ck-line"><input type="checkbox" name="consent" required /> {t.forms.consent}</label>
      <Honeypot />
      {err && <p className="hint-bad" role="alert">{err}</p>}
    </form>
  )
}

/** WEB-8 · Página del enlace del correo: confirma la suscripción o la da de baja en un clic. */
export function NewsletterToken({ t, action }: { t: Content; action: 'confirm' | 'unsubscribe' }) {
  const [state, setState] = useState<'working' | 'ok' | 'bad' | 'gone'>('working')
  useEffect(() => {
    const token = new URLSearchParams(window.location.search).get('token') ?? ''
    if (!/^[A-Za-z0-9]{20,200}$/.test(token)) { setState('bad'); return }
    publicCall('POST', `newsletter-subscriptions/${token}/${action}`).then((res) => {
      if (res.ok) setState('ok')
      else setState(res.status === 409 ? 'gone' : 'bad')
    })
  }, [action])
  const text = state === 'working' ? t.newsletter.working
    : state === 'ok' ? (action === 'confirm' ? t.newsletter.confirm_ok : t.newsletter.unsub_ok)
      : state === 'gone' ? t.newsletter.confirm_gone : t.newsletter.confirm_bad
  return <p className={state === 'ok' ? 'hint-ok' : state === 'working' ? 'note' : 'hint-bad'} role="status">{text}</p>
}

type Comment = { id: string; author_name: string; body: string; created_at: string }

/** WEB-8 · Comentarios del artículo: se ven los aprobados; uno nuevo queda pendiente de moderación. */
export function Comments({ lang, t, slug }: { lang: Locale; t: Content; slug: string }) {
  const [items, setItems] = useState<Comment[]>([])
  const [sent, setSent] = useState(false)
  const [error, setError] = useState<ApiError | null>(null)
  const [key] = useState(newKey)
  useEffect(() => {
    publicCall<Comment[]>('GET', `articles/${slug}/comments`).then((res) => { if (res.ok) setItems(res.data) })
  }, [slug])
  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    const f = new FormData(e.currentTarget)
    setError(null)
    const res = await publicCall('POST', `articles/${slug}/comments`, {
      author_name: String(f.get('author_name') ?? ''), author_email: String(f.get('author_email') ?? ''), body: String(f.get('body') ?? ''),
      locale: lang, consent: f.get('consent') === 'on', website: String(f.get('website') ?? ''), captcha_token: captchaToken(),
    }, key)
    if (res.ok) setSent(true)
    else setError(res.error)
  }
  const err = errorText(t, error)
  return (
    <section className="comments" aria-labelledby="cm-t">
      <h2 id="cm-t">{t.comments.title}</h2>
      {items.length === 0 && <p className="note">{t.comments.none}</p>}
      {items.map((c) => (
        <div key={c.id} className="comment">
          <b>{c.author_name}</b><small>{formatDate(lang, c.created_at.slice(0, 10))}</small>
          <p>{c.body}</p>
        </div>
      ))}
      {sent ? <p className="hint-ok" role="status">{t.comments.sent}</p> : (
        <form className="form" onSubmit={submit} style={{ marginTop: 20 }}>
          <label className="f">{t.comments.body}<textarea className="in" name="body" required minLength={3} maxLength={3000} rows={4} /></label>
          <div className="row2">
            <label className="f">{t.comments.name}<input className="in" name="author_name" required minLength={2} maxLength={120} autoComplete="name" /></label>
            <label className="f">{t.comments.email}<input className="in" name="author_email" type="email" required maxLength={254} autoComplete="email" /></label>
          </div>
          <label className="ck-line"><input type="checkbox" name="consent" required /> {t.forms.consent}</label>
          <Honeypot />
          {err && <p className="hint-bad" role="alert">{err}</p>}
          <div><button type="submit" className="btn btn-primary">{t.comments.send}</button></div>
        </form>
      )}
    </section>
  )
}

type Receipt = { code: string; kind: 'claim' | 'complaint'; due_on: string | null; consumer_email: string }

/** WEB-12 · Hoja del libro de reclamaciones virtual: código correlativo, plazo de respuesta y copia por correo. */
export function ComplaintForm({ lang, t, currencies }: { lang: Locale; t: Content; currencies: string[] }) {
  const c = t.complaints
  const [minor, setMinor] = useState(false)
  const [busy, setBusy] = useState(false)
  const [done, setDone] = useState<Receipt | null>(null)
  const [error, setError] = useState<ApiError | null>(null)
  const [key] = useState(newKey)

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    const f = new FormData(e.currentTarget)
    const get = (n: string) => { const v = f.get(n); return v === null || v === '' ? null : String(v) }
    const amount = get('amount')
    setBusy(true)
    setError(null)
    const res = await publicCall<Receipt>('POST', 'complaints', {
      kind: get('kind'), consumer_name: get('consumer_name'), consumer_doc_type: get('consumer_doc_type'), consumer_doc: get('consumer_doc'),
      consumer_email: get('consumer_email'), consumer_phone: get('consumer_phone'), consumer_address: get('consumer_address'),
      is_minor: minor, guardian_name: minor ? get('guardian_name') : null, good_type: get('good_type'), good_description: get('good_description'),
      claimed_amount: amount ? { amount, currency: get('currency') ?? currencies[0] } : null,
      detail: get('detail'), request: get('request'), locale: lang, consent: f.get('consent') === 'on',
      website: get('website'), captcha_token: captchaToken(),
    }, key)
    setBusy(false)
    if (res.ok) {
      setDone(res.data)
      window.scrollTo({ top: 0 })
    } else setError(res.error)
  }

  if (done) {
    return (
      <div className="done" role="status">
        <h2>{fill(c.done_title, { kind: c.kinds[done.kind].toLowerCase() })}</h2>
        <p className="code">{done.code}</p>
        <p>{fill(c.done_text, { code: done.code, email: done.consumer_email })}</p>
        <p>{done.due_on ? fill(c.due, { date: formatDate(lang, done.due_on) }) : c.due_pending}</p>
      </div>
    )
  }
  const err = errorText(t, error)
  return (
    <form className="form" onSubmit={submit}>
      <fieldset className="group">
        <legend>{c.s1}</legend>
        <label className="f">{c.name}<input className="in" name="consumer_name" required minLength={3} maxLength={200} autoComplete="name" /></label>
        <div className="row2">
          <label className="f">{c.doc_type}
            <select className="in" name="consumer_doc_type" required defaultValue="dni">
              {(['dni', 'ce', 'passport', 'ruc'] as const).map((d) => <option key={d} value={d}>{c.doc_types[d]}</option>)}
            </select>
          </label>
          <label className="f">{c.doc}<input className="in" name="consumer_doc" required minLength={6} maxLength={20} pattern="[A-Za-z0-9-]+" /></label>
        </div>
        <div className="row2">
          <label className="f">{t.forms.email}<input className="in" name="consumer_email" type="email" required maxLength={254} autoComplete="email" /></label>
          <label className="f">{t.forms.phone} <small>{t.forms.optional}</small><input className="in" name="consumer_phone" type="tel" maxLength={30} autoComplete="tel" /></label>
        </div>
        <label className="f">{c.address}<input className="in" name="consumer_address" required minLength={5} maxLength={300} autoComplete="street-address" /></label>
        <label className="ck-line"><input type="checkbox" checked={minor} onChange={(e) => setMinor(e.target.checked)} /> {c.minor}</label>
        {minor && <label className="f">{c.guardian}<input className="in" name="guardian_name" required maxLength={200} /></label>}
      </fieldset>
      <fieldset className="group">
        <legend>{c.s2}</legend>
        <div className="radio-row">
          {(['service', 'product'] as const).map((g) => <label key={g}><input type="radio" name="good_type" value={g} defaultChecked={g === 'service'} /> {c.good_types[g]}</label>)}
        </div>
        <label className="f">{c.good_description}<input className="in" name="good_description" required minLength={3} maxLength={500} /></label>
        <div className="row2">
          <label className="f">{c.amount} <small>{t.forms.optional}</small><input className="in" name="amount" inputMode="decimal" pattern="\d{1,12}(\.\d{1,2})?" /></label>
          <label className="f">{c.currency}
            <select className="in" name="currency" defaultValue={currencies[0]}>{currencies.map((code) => <option key={code} value={code}>{code}</option>)}</select>
          </label>
        </div>
      </fieldset>
      <fieldset className="group">
        <legend>{c.s3}</legend>
        <div className="radio-row">
          {(['claim', 'complaint'] as const).map((k) => (
            <label key={k}><input type="radio" name="kind" value={k} defaultChecked={k === 'claim'} /> <span>{c.kinds[k]}<small>{c.kind_help[k]}</small></span></label>
          ))}
        </div>
        <label className="f">{c.detail}<textarea className="in" name="detail" required minLength={10} maxLength={5000} rows={5} /></label>
        <label className="f">{c.request}<textarea className="in" name="request" required minLength={5} maxLength={3000} rows={3} /></label>
      </fieldset>
      <label className="ck-line"><input type="checkbox" name="consent" required /> {c.consent_text}</label>
      <Honeypot />
      {err && <p className="hint-bad" role="alert">{err}</p>}
      <div><button type="submit" className="btn btn-primary" disabled={busy}>{busy ? t.forms.sending : c.send}</button></div>
    </form>
  )
}
