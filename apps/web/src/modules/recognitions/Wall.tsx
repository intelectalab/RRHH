'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { relativeTime } from '@/lib/format'
import { useT } from '@/lib/useT'
import { askText } from '@/ui/dialogs'
import { searchEmployments } from '@/modules/careers/careers'
import { useSession } from '@/modules/session/SessionProvider'
import { Card } from '@/ui/components/Card'
import { PersonPicker, type Person } from '@/ui/components/PersonPicker'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { REACTIONS, type CompanyValue, type Recognition } from './types'

type Props = { onError: (e: unknown) => void; onDone: (msg: string) => void }

/**
 * REC-2 · REC-3 · Reconocer a uno o varios compañeros con un valor, insignia y mensaje, y el muro con reacciones,
 * comentarios y moderación. Qué se ve lo decide la API (privado, equipo, muro desactivado, personas cesadas).
 */
export function Wall({ onError, onDone }: Props) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [rows, setRows] = useState<Recognition[]>([])
  const [values, setValues] = useState<CompanyValue[]>([])
  const [filterValue, setFilterValue] = useState('')
  const [hiddenOnly, setHiddenOnly] = useState(false)
  const [people, setPeople] = useState<Person[]>([])
  const [picker, setPicker] = useState<Person | null>(null)
  const [form, setForm] = useState({ company_value_id: '', recognition_badge_id: '', message: '', visibility: 'public' })
  const [comment, setComment] = useState<Record<string, string>>({})

  const load = useCallback(async () => {
    const p = new URLSearchParams()
    if (filterValue) p.set('filter[company_value_id]', filterValue)
    if (hiddenOnly) p.set('filter[status]', 'hidden')
    try { setRows((await api.get<{ data: Recognition[] }>(`/recognitions?${p.toString()}`)).data) } catch (e) { onError(e) }
  }, [filterValue, hiddenOnly, onError])
  useEffect(() => { void load() }, [load])
  useEffect(() => { api.get<{ data: CompanyValue[] }>('/company-values').then((r) => setValues(r.data)).catch(onError) }, [onError])

  const addPerson = (p: Person | null) => {
    if (p && !people.some((x) => x.id === p.id)) setPeople([...people, p])
    setPicker(null)
  }

  const give = async () => {
    try {
      await api.post('/recognitions', { recipient_employment_ids: people.map((p) => p.id), company_value_id: form.company_value_id,
        recognition_badge_id: form.recognition_badge_id || null, message: form.message, visibility: form.visibility })
      setPeople([]); setForm({ ...form, message: '', recognition_badge_id: '' }); onDone(t('rec.given')); await load()
    } catch (e) { onError(e) }
  }

  const replace = (r: Recognition) => setRows((rs) => rs.map((x) => (x.id === r.id ? r : x)))
  const toggle = async (r: Recognition, kind: string) => {
    try {
      const res = r.my_reactions.includes(kind)
        ? await api.request<{ data: Recognition }>(`/recognitions/${r.id}/reactions/${kind}`, 'DELETE')
        : await api.post<{ data: Recognition }>(`/recognitions/${r.id}/reactions`, { kind })
      replace(res.data)
    } catch (e) { onError(e) }
  }
  const sendComment = async (r: Recognition) => {
    try { replace((await api.post<{ data: Recognition }>(`/recognitions/${r.id}/comments`, { body: comment[r.id] ?? '' })).data); setComment({ ...comment, [r.id]: '' }) } catch (e) { onError(e) }
  }
  const hide = async (path: string) => {
    const reason = await askText(t('rec.prompt_hide'))
    if (!reason) return
    try { await api.post(path, { reason }); onDone(t('rec.hidden_done')); await load() } catch (e) { onError(e) }
  }

  const badges = values.find((v) => v.id === form.company_value_id)?.badges.filter((b) => b.status === 'active') ?? []

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {can('engagement.recognitions.create') && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('rec.give_title')}</h2>
          <PersonPicker label={t('rec.recipients')} value={picker} onChange={addPerson} search={searchEmployments} />
          {people.length > 0 && (
            <p>{people.map((p) => (
              <button key={p.id} type="button" className="btn btn-tertiary" aria-label={t('rec.remove_person', { name: p.name })} onClick={() => setPeople(people.filter((x) => x.id !== p.id))}>{p.name} ×</button>
            ))}</p>
          )}
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
            <div><label className="form-label" htmlFor="rec-value">{t('rec.value')}</label>
              <select id="rec-value" className="form-control" value={form.company_value_id} onChange={(e) => setForm({ ...form, company_value_id: e.target.value, recognition_badge_id: '' })}>
                <option value="">{t('rec.choose')}</option>
                {values.map((v) => <option key={v.id} value={v.id}>{v.name}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="rec-badge">{t('rec.badge')}</label>
              <select id="rec-badge" className="form-control" value={form.recognition_badge_id} disabled={badges.length === 0} onChange={(e) => setForm({ ...form, recognition_badge_id: e.target.value })}>
                <option value="">{t('rec.no_badge')}</option>
                {badges.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="rec-vis">{t('rec.visibility')}</label>
              <select id="rec-vis" className="form-control" value={form.visibility} onChange={(e) => setForm({ ...form, visibility: e.target.value })}>
                {(['public', 'team', 'private'] as const).map((v) => <option key={v} value={v}>{t(`rec.vis_${v}`)}</option>)}
              </select></div>
          </div>
          <label className="form-label" htmlFor="rec-msg">{t('rec.message')}</label>
          <textarea id="rec-msg" className="form-control" rows={3} value={form.message} onChange={(e) => setForm({ ...form, message: e.target.value })} />
          <div><button type="button" className="btn btn-primary" disabled={people.length === 0 || !form.company_value_id || !form.message.trim()} onClick={() => void give()}>{t('rec.give')}</button></div>
        </section>
      )}

      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
        <div><label className="form-label" htmlFor="rec-filter">{t('rec.value')}</label>
          <select id="rec-filter" className="form-control" value={filterValue} onChange={(e) => setFilterValue(e.target.value)}>
            <option value="">{t('rec.all')}</option>
            {values.map((v) => <option key={v.id} value={v.id}>{v.name}</option>)}
          </select></div>
        {can('engagement.recognitions.hide') && (
          <label><input type="checkbox" checked={hiddenOnly} onChange={(e) => setHiddenOnly(e.target.checked)} /> {t('rec.hidden_only')}</label>
        )}
      </div>

      {rows.length === 0 ? <EmptyState title={t('rec.empty_title')} text={t('rec.empty_text')} /> : rows.map((r) => (
        <Card key={r.id} title={r.recipients.map((p) => p.name).join(', ')}>
          <p className="sub2">{t('rec.by', { name: r.giver_name ?? '—', when: relativeTime(locale, r.created_at) })} · {t(`rec.vis_${r.visibility}`)}</p>
          <p>{r.company_value && <StatusBadge tone="in">{r.company_value.name}</StatusBadge>} {r.badge && <StatusBadge tone="ok">{r.badge.name}</StatusBadge>}</p>
          <p>{r.message}</p>
          {r.status === 'hidden' && <p className="sub2">{t('rec.hidden_with', { reason: r.hidden_reason ?? '' })}</p>}
          {r.status === 'visible' && (
            <p>{REACTIONS.map((k) => (
              <button key={k} type="button" className={`btn ${r.my_reactions.includes(k) ? 'btn-secondary' : 'btn-tertiary'}`} aria-pressed={r.my_reactions.includes(k)} onClick={() => void toggle(r, k)}>
                {t(`rec.react_${k}`)} {r.reactions[k] ?? 0}
              </button>
            ))}</p>
          )}
          {r.comments.map((c) => (
            <p key={c.id} className={c.hidden ? 'sub2' : undefined}>
              <strong>{c.user_name}</strong>: {c.hidden ? t('rec.comment_hidden', { reason: c.hidden_reason ?? '' }) : c.body}
              {c.allowed_actions.includes('hide') && <button type="button" className="btn btn-tertiary" onClick={() => void hide(`/recognition-comments/${c.id}/hide`)}>{t('rec.hide')}</button>}
            </p>
          ))}
          {r.status === 'visible' && can('engagement.recognitions.create') && (
            <div style={{ display: 'flex', gap: 8 }}>
              <label className="sr-only" htmlFor={`rec-c-${r.id}`}>{t('rec.comment')}</label>
              <input id={`rec-c-${r.id}`} className="form-control" placeholder={t('rec.comment')} value={comment[r.id] ?? ''} onChange={(e) => setComment({ ...comment, [r.id]: e.target.value })} />
              <button type="button" className="btn btn-secondary" disabled={!(comment[r.id] ?? '').trim()} onClick={() => void sendComment(r)}>{t('rec.send')}</button>
            </div>
          )}
          {r.allowed_actions.includes('hide') && <button type="button" className="btn btn-tertiary" onClick={() => void hide(`/recognitions/${r.id}/hide`)}>{t('rec.hide')}</button>}
        </Card>
      ))}
    </div>
  )
}
