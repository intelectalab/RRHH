'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { SurveyDetail } from './SurveyDetail'
import { SURVEY_TONE, type Survey, type Template } from './types'

/**
 * ENC-1 · ENC-2 · Lista de encuestas con su participación y creación desde una plantilla de fábrica o propia. El
 * detalle (constructor, ciclo de vida, distribución y resultados) se abre debajo.
 */
export function SurveysTab({ onError, onDone }: { onError: (e: unknown) => void; onDone: (msg: string) => void }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [surveys, setSurveys] = useState<Survey[]>([])
  const [templates, setTemplates] = useState<Template[]>([])
  const [status, setStatus] = useState('')
  const [form, setForm] = useState({ template: 'climate', title: '', is_anonymous: true, closes_at: '' })
  const [open, setOpen] = useState<string | null>(null)

  const load = useCallback(async () => {
    try {
      const q = status ? `?filter[status]=${status}` : ''
      setSurveys((await api.get<{ data: Survey[] }>(`/surveys${q}`)).data)
    } catch (e) { onError(e) }
  }, [status, onError])
  useEffect(() => { void load() }, [load])
  useEffect(() => { api.get<{ data: Template[] }>('/survey-templates').then((r) => setTemplates(r.data)).catch(onError) }, [onError])

  const create = async () => {
    const tpl = templates.find((x) => (x.template_code ?? x.id) === form.template)
    try {
      const r = await api.post<{ data: Survey }>('/surveys', {
        ...(tpl?.is_system ? { template_code: tpl.template_code } : { survey_template_id: tpl?.id }),
        title: form.title, is_anonymous: form.is_anonymous, closes_at: form.closes_at ? `${form.closes_at}T23:59:00` : undefined,
        audiences: [{ include_all: true }],
      })
      setForm({ ...form, title: '', closes_at: '' }); setOpen(r.data.id)
      onDone(t('enc.created')); await load()
    } catch (e) { onError(e) }
  }

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {can('engagement.surveys.create') && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('enc.new')}</h2>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
            <div><label className="form-label" htmlFor="enc-tpl">{t('enc.template')}</label>
              <select id="enc-tpl" className="form-control" value={form.template} onChange={(e) => setForm({ ...form, template: e.target.value })}>
                {templates.map((x) => <option key={x.template_code ?? x.id ?? x.name} value={x.template_code ?? x.id ?? ''}>{x.name}{x.is_system ? '' : ` · ${t('enc.template_own')}`}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="enc-title">{t('enc.title')}</label><input id="enc-title" className="form-control" value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="enc-closes">{t('enc.closes_at')}</label><input id="enc-closes" type="date" className="form-control" value={form.closes_at} onChange={(e) => setForm({ ...form, closes_at: e.target.value })} /></div>
            <label style={{ display: 'flex', gap: 6, alignItems: 'center' }}><input type="checkbox" checked={form.is_anonymous} onChange={(e) => setForm({ ...form, is_anonymous: e.target.checked })} />{t('enc.anonymous')}</label>
            <button type="button" className="btn btn-primary" disabled={!form.title} onClick={() => void create()}>{t('enc.create')}</button>
          </div>
          {templates.find((x) => (x.template_code ?? x.id) === form.template)?.description && <p className="sub2">{templates.find((x) => (x.template_code ?? x.id) === form.template)?.description}</p>}
        </section>
      )}

      <div>
        <label className="form-label" htmlFor="enc-status">{t('enc.status')}</label>
        <select id="enc-status" className="form-control" value={status} onChange={(e) => setStatus(e.target.value)}>
          <option value="">{t('enc.all')}</option>
          {(['draft', 'scheduled', 'open', 'closed', 'results_published', 'archived'] as const).map((s) => <option key={s} value={s}>{t(`enc.status_${s}`)}</option>)}
        </select>
      </div>
      {surveys.length === 0 ? <EmptyState title={t('enc.empty_title')} text={t('enc.empty_text')} /> : (
        <table className="table">
          <thead><tr><th>{t('enc.title')}</th><th>{t('enc.kind')}</th><th>{t('enc.status')}</th><th>{t('enc.participation')}</th><th /></tr></thead>
          <tbody>
            {surveys.map((s) => (
              <tr key={s.id}>
                <td>{s.title}<div className="sub2">{t('enc.version', { n: s.version })}{s.closes_at ? ` · ${t('enc.closes', { date: formatDate(locale, s.closes_at) })}` : ''}</div></td>
                <td>{t(`enc.kind_${s.kind}`)}{s.is_anonymous && <div className="sub2">{t('enc.anonymous')}</div>}</td>
                <td><StatusBadge tone={SURVEY_TONE[s.status]}>{t(`enc.status_${s.status}`)}</StatusBadge></td>
                <td>{t('enc.participation_value', { responded: s.participation.responded, invited: s.participation.invited, pct: s.participation.participation_pct })}</td>
                <td><button type="button" className="btn btn-sm" onClick={() => setOpen(s.id)}>{t('enc.open')}</button></td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
      {open && <SurveyDetail id={open} onClose={() => setOpen(null)} onChanged={() => void load()} onOpen={setOpen} onError={onError} onDone={onDone} />}
    </div>
  )
}
