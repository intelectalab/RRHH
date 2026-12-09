'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { SidePanel } from '@/ui/components/SidePanel'
import { EmptyState } from '@/ui/components/States'

type Job = { requisition_id: string; code: string; title: string; description: string | null; requirements: string | null; modality: string | null; location: string | null; closes_at: string | null; my_application_status: string | null }
type Data = { jobs: Job[]; referral_reward: string | null; privacy: { version: string; text: string } }
type Referral = { id: string; referred_name: string; relationship: string | null; requisition_title: string | null; status: string; created_at: string }

/**
 * ATS-8 · Portal → Vacantes internas: postular a una vacante interna (confidencial frente al jefe hasta la etapa de la
 * política) y referir a alguien; de los referidos se ve solo el estado general.
 */
export function InternalJobsScreen() {
  const { t, locale } = useT()
  const [data, setData] = useState<Data | null>(null)
  const [referrals, setReferrals] = useState<Referral[]>([])
  const [error, setError] = useState<string | null>(null)
  const [info, setInfo] = useState<string | null>(null)
  const [applying, setApplying] = useState<Job | null>(null)
  const [referring, setReferring] = useState<Job | null>(null)
  const [consent, setConsent] = useState(false)
  const [message, setMessage] = useState('')
  const [ref, setRef] = useState({ first_name: '', last_name: '', email: '', phone: '', relationship: '' })

  const load = useCallback(async () => {
    try {
      setData((await api.get<{ data: Data }>('/me/internal-jobs')).data)
      setReferrals((await api.get<{ data: Referral[] }>('/me/referrals')).data)
      setError(null)
    } catch (e) { setError(e instanceof Error ? e.message : t('mobility.error')) }
  }, [t])
  useEffect(() => { void load() }, [load])

  const apply = async () => {
    if (!applying || !data) return
    try {
      await api.post(`/me/internal-jobs/${applying.requisition_id}/apply`, { consent, consent_version: data.privacy.version, message })
      setInfo(t('mobility.applied', { title: applying.title }))
      setApplying(null)
      await load()
    } catch (e) { setError(e instanceof Error ? e.message : t('mobility.error')) }
  }
  const refer = async () => {
    if (!referring) return
    try {
      await api.post('/me/referrals', { requisition_id: referring.requisition_id, ...ref })
      setInfo(t('mobility.referred', { name: `${ref.first_name} ${ref.last_name}` }))
      setReferring(null)
      setRef({ first_name: '', last_name: '', email: '', phone: '', relationship: '' })
      await load()
    } catch (e) { setError(e instanceof Error ? e.message : t('mobility.error')) }
  }

  return (
    <>
      <PageHeader title={t('mobility.title')} sub={t('mobility.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error">{error}</Notice>}
        {info && <Notice tone="ok">{info}</Notice>}
        {data?.referral_reward && <Notice tone="info">{t('mobility.reward', { rule: data.referral_reward })}</Notice>}
        <section className="card" style={{ padding: 12 }}>
          <h2>{t('mobility.jobs')}</h2>
          {!data || data.jobs.length === 0 ? <EmptyState title={t('mobility.no_jobs_title')} text={t('mobility.no_jobs_text')} /> : (
            <ul style={{ display: 'grid', gap: 12, listStyle: 'none', padding: 0 }}>
              {data.jobs.map((j) => (
                <li key={j.requisition_id} className="card" style={{ padding: 12 }}>
                  <h3>{j.title}</h3>
                  <p className="sub2">{[j.code, j.location, j.closes_at ? t('mobility.closes', { date: formatDate(locale, j.closes_at) }) : null].filter(Boolean).join(' · ')}</p>
                  {j.description && <p>{j.description}</p>}
                  {j.my_application_status ? <p className="sub2">{t('mobility.my_status', { status: t(`careers.status_${j.my_application_status}`) })}</p> : (
                    <button type="button" className="btn btn-primary btn-sm" onClick={() => { setApplying(j); setConsent(false); setMessage('') }}>{t('mobility.apply')}</button>
                  )}{' '}
                  <button type="button" className="btn btn-ter btn-sm" onClick={() => setReferring(j)}>{t('mobility.refer')}</button>
                </li>
              ))}
            </ul>
          )}
        </section>
        <section className="card" style={{ padding: 12 }}>
          <h2>{t('mobility.my_referrals')}</h2>
          {referrals.length === 0 ? <p className="sub2">{t('mobility.no_referrals')}</p> : (
            <table className="table"><tbody>{referrals.map((r) => <tr key={r.id}><td>{r.referred_name}</td><td>{r.requisition_title ?? '—'}</td><td>{t(`careers.status_${r.status}`)}</td></tr>)}</tbody></table>
          )}
        </section>
        {applying && data && (
          <SidePanel title={t('mobility.apply_to', { title: applying.title })} onClose={() => setApplying(null)} closeLabel={t('mobility.close')}
            footer={<button type="button" className="btn btn-primary" disabled={!consent} onClick={() => void apply()}>{t('mobility.send')}</button>}>
            <p className="sub2">{t('mobility.confidential')}</p>
            <label className="form-label" htmlFor="mob-msg">{t('mobility.message')}</label>
            <textarea id="mob-msg" className="form-control" rows={3} value={message} onChange={(e) => setMessage(e.target.value)} />
            <p className="sub2">{data.privacy.text}</p>
            <label style={{ display: 'flex', gap: 6 }}><input type="checkbox" checked={consent} onChange={(e) => setConsent(e.target.checked)} />{t('careers.consent')}</label>
          </SidePanel>
        )}
        {referring && (
          <SidePanel title={t('mobility.refer_to', { title: referring.title })} onClose={() => setReferring(null)} closeLabel={t('mobility.close')}
            footer={<button type="button" className="btn btn-primary" disabled={!ref.first_name || !ref.last_name || (!ref.email && !ref.phone)} onClick={() => void refer()}>{t('mobility.send')}</button>}>
            {(['first_name', 'last_name', 'email', 'phone', 'relationship'] as const).map((k) => (
              <div key={k}><label className="form-label" htmlFor={`mob-${k}`}>{t(`mobility.field_${k}`)}</label>
                <input id={`mob-${k}`} className="form-control" value={ref[k]} onChange={(e) => setRef({ ...ref, [k]: e.target.value })} /></div>
            ))}
            <p className="sub2">{t('mobility.refer_hint')}</p>
          </SidePanel>
        )}
      </main>
    </>
  )
}
