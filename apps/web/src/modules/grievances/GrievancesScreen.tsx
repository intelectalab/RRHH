'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { Tabs, type TabItem } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { GrievanceDetail } from './GrievanceDetail'
import { GRIEVANCE_TONE, type Channel, type Grievance } from './types'

type Requirement = { legal_entity_id: string; legal_entity_name: string; threshold: number | null; sites: { site_id: string | null; site_name: string | null; headcount: number; required_kind: string | null; compliant: boolean; issues: string[] }[] }
type Training = { learning_enabled: boolean; not_up_to_date: { employment_id: string; name: string; status: string; due_on: string | null; committee_member: boolean }[] }
type Stats = { total: number; minimum_per_group: number; by_category: { category: string; cases: number }[]; by_status: Record<string, number> }

/**
 * Cumplimiento → Denuncias (DEN-1 a DEN-8): casos para receptores e investigadores asignados, canales, comité o
 * delegado con la capacitación de prevención y estadísticas agregadas. Cada pestaña aparece con su permiso.
 */
export function GrievancesScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [error, setError] = useState<string | null>(null)
  const onError = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('den.error')), [t])
  const onDone = useCallback((m: string) => { setError(null); toast(m) }, [toast])
  const items: TabItem[] = []
  if (can('grievances.cases.view')) items.push({ id: 'cases', label: t('den.tab_cases'), content: <CasesTab onError={onError} onDone={onDone} /> })
  if (can('grievances.settings.update')) items.push({ id: 'channels', label: t('den.tab_channels'), content: <ChannelsTab onError={onError} onDone={onDone} /> })
  if (can('grievances.harassment_committees.view')) items.push({ id: 'committee', label: t('den.tab_committee'), content: <CommitteeTab onError={onError} /> })
  if (can('grievances.statistics.view')) items.push({ id: 'stats', label: t('den.tab_stats'), content: <StatsTab onError={onError} /> })
  const [tab, setTab] = useState(items[0]?.id ?? 'cases')
  return (
    <>
      <PageHeader title={t('den.title_screen')} sub={t('den.sub_screen')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {items.length > 0 && <Tabs items={items} value={tab} onChange={setTab} label={t('den.title_screen')} />}
        {toastNode}
      </main>
    </>
  )
}

function CasesTab({ onError, onDone }: { onError: (e: unknown) => void; onDone: (m: string) => void }) {
  const { t, locale } = useT()
  const [list, setList] = useState<Grievance[]>([])
  const [open, setOpen] = useState<string | null>(null)
  const load = useCallback(async () => { try { setList((await api.get<{ data: Grievance[] }>('/grievances')).data) } catch (e) { onError(e) } }, [onError])
  useEffect(() => { void load() }, [load])
  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <p className="sub2">{t('den.cases_hint')}</p>
      {list.length === 0 ? <EmptyState title={t('den.empty_title')} text={t('den.empty_text')} /> : (
        <table className="table"><thead><tr><th>{t('den.case')}</th><th>{t('den.category')}</th><th>{t('den.status')}</th><th>{t('den.received')}</th><th /></tr></thead>
          <tbody>{list.map((c) => (
            <tr key={c.id}><td>{c.number}<div className="sub2">{c.channel_name}</div></td><td>{t(`den.cat_${c.category}`)}</td>
              <td><StatusBadge tone={GRIEVANCE_TONE[c.status] ?? 'gr'}>{t(`den.status_${c.status}`)}</StatusBadge>{(c.unread_messages ?? 0) > 0 && <div className="sub2">{t('den.unread', { n: c.unread_messages ?? 0 })}</div>}</td>
              <td>{formatDate(locale, c.received_on)}</td><td><button type="button" className="btn btn-sm" onClick={() => setOpen(c.id)}>{t('den.open')}</button></td></tr>
          ))}</tbody></table>
      )}
      {open && <GrievanceDetail id={open} onClose={() => setOpen(null)} onChanged={() => void load()} onError={onError} onDone={onDone} />}
    </div>
  )
}

function ChannelsTab({ onError, onDone }: { onError: (e: unknown) => void; onDone: (m: string) => void }) {
  const { t } = useT()
  const [list, setList] = useState<Channel[]>([])
  const [form, setForm] = useState({ name: '', public_slug: '', allow_anonymous: true })
  const load = useCallback(async () => { try { setList((await api.get<{ data: Channel[] }>('/complaint-channels')).data) } catch (e) { onError(e) } }, [onError])
  useEffect(() => { void load() }, [load])
  const create = async () => { try { await api.post('/complaint-channels', form); setForm({ name: '', public_slug: '', allow_anonymous: true }); onDone(t('den.done')); await load() } catch (e) { onError(e) } }
  const toggleReceiver = async (c: Channel, user: string) => {
    const ids = c.receivers.map((r) => r.user_id)
    const next = ids.includes(user) ? ids.filter((x) => x !== user) : [...ids, user]
    try { await api.request(`/complaint-channels/${c.id}`, 'PATCH', { receiver_user_ids: next }); await load() } catch (e) { onError(e) }
  }
  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
        <div><label className="form-label" htmlFor="ch-name">{t('den.channel_name')}</label><input id="ch-name" className="form-control" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} /></div>
        <div><label className="form-label" htmlFor="ch-slug">{t('den.channel_slug')}</label><input id="ch-slug" className="form-control" value={form.public_slug} onChange={(e) => setForm({ ...form, public_slug: e.target.value })} /></div>
        <label style={{ display: 'flex', gap: 6, alignItems: 'center' }}><input type="checkbox" checked={form.allow_anonymous} onChange={(e) => setForm({ ...form, allow_anonymous: e.target.checked })} />{t('den.allow_anonymous')}</label>
        <button type="button" className="btn btn-primary" disabled={!form.name || !form.public_slug} onClick={() => void create()}>{t('den.create')}</button>
      </section>
      {list.map((c) => (
        <section key={c.id} className="card" style={{ padding: 12, display: 'grid', gap: 6 }}>
          <strong>{c.name}</strong><span className="sub2">{c.public_path} · {c.is_active ? t('den.active') : t('den.inactive')} · {c.allow_anonymous ? t('den.allow_anonymous') : t('den.identified_only')}</span>
          <div className="sub2">{t('den.receivers_hint')}</div>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>{c.receiver_candidates.map((u) => (
            <label key={u.user_id} style={{ display: 'flex', gap: 4, alignItems: 'center' }}><input type="checkbox" checked={c.receivers.some((r) => r.user_id === u.user_id)} onChange={() => void toggleReceiver(c, u.user_id)} />{u.name}</label>
          ))}</div>
        </section>
      ))}
    </div>
  )
}

function CommitteeTab({ onError }: { onError: (e: unknown) => void }) {
  const { t, locale } = useT()
  const [req, setReq] = useState<Requirement[]>([])
  const [training, setTraining] = useState<Training | null>(null)
  useEffect(() => {
    api.get<{ data: { legal_entities: Requirement[] } }>('/harassment-committees/requirement').then((r) => setReq(r.data.legal_entities)).catch(onError)
    api.get<{ data: Training }>('/harassment-prevention-training').then((r) => setTraining(r.data)).catch(onError)
  }, [onError])
  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {req.map((e) => (
        <section key={e.legal_entity_id} className="card" style={{ padding: 12 }}>
          <strong>{e.legal_entity_name}</strong>{e.threshold !== null && <span className="sub2"> · {t('den.threshold', { n: e.threshold })}</span>}
          <ul>{e.sites.map((s) => (
            <li key={s.site_id ?? 'none'}>{s.site_name ?? t('den.no_site')} · {t('den.headcount', { n: s.headcount })} · {s.required_kind ? t(`den.kind_${s.required_kind}`) : t('den.pending_validation')}
              {' '}<StatusBadge tone={s.compliant ? 'ok' : 'er'}>{s.compliant ? t('den.compliant') : s.issues.map((i) => t(`den.issue_${i}`)).join(', ')}</StatusBadge></li>
          ))}</ul>
        </section>
      ))}
      {training && (
        <section className="card" style={{ padding: 12 }}>
          <h3>{t('den.training')}</h3>
          {!training.learning_enabled && <Notice tone="warn">{t('den.learning_off')}</Notice>}
          {training.not_up_to_date.length === 0 ? <p>{t('den.training_ok')}</p> : (
            <table className="table"><tbody>{training.not_up_to_date.map((r) => (
              <tr key={r.employment_id}><td>{r.name}{r.committee_member && <div className="sub2">{t('den.committee_member')}</div>}</td><td>{t(`den.training_${r.status}`)}</td><td>{formatDate(locale, r.due_on)}</td></tr>
            ))}</tbody></table>
          )}
        </section>
      )}
    </div>
  )
}

function StatsTab({ onError }: { onError: (e: unknown) => void }) {
  const { t } = useT()
  const [s, setS] = useState<Stats | null>(null)
  useEffect(() => { api.get<{ data: Stats }>('/grievance-statistics').then((r) => setS(r.data)).catch(onError) }, [onError])
  if (!s) return null
  return (
    <div style={{ display: 'grid', gap: 8 }}>
      <p>{t('den.stats_total', { n: s.total })} · <span className="sub2">{t('den.stats_min', { n: s.minimum_per_group })}</span></p>
      <table className="table"><tbody>{s.by_category.map((c) => <tr key={c.category}><td>{c.category === 'grouped' ? t('den.grouped') : t(`den.cat_${c.category}`)}</td><td>{c.cases}</td></tr>)}</tbody></table>
    </div>
  )
}
