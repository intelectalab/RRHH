'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { SurveyForm } from './SurveyForm'
import type { Form, MySurvey } from './types'

/** ENC-3 · Mis encuestas: las abiertas a las que fui invitado; cada una se responde una sola vez. */
export function MySurveysScreen() {
  const { t, locale } = useT()
  const [list, setList] = useState<MySurvey[]>([])
  const [form, setForm] = useState<Form | null>(null)
  const [error, setError] = useState<string | null>(null)

  const load = useCallback(async () => {
    try { setList((await api.get<{ data: MySurvey[] }>('/me/surveys')).data) } catch (e) { setError(e instanceof Error ? e.message : t('enc.error')) }
  }, [t])
  useEffect(() => { void load() }, [load])

  const open = async (id: string) => {
    try { setForm((await api.get<{ data: Form }>(`/me/surveys/${id}?language=${locale}`)).data) } catch (e) { setError(e instanceof Error ? e.message : t('enc.error')) }
  }

  return (
    <>
      <PageHeader title={t('enc.my_title')} sub={t('enc.my_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {form ? (
          <div style={{ display: 'grid', gap: 12 }}>
            <div><button type="button" className="btn" onClick={() => { setForm(null); void load() }}>{t('enc.back')}</button></div>
            <SurveyForm form={form} onSubmit={async (answers) => { await api.post(`/surveys/${form.survey_id}/responses`, { answers }) }} />
          </div>
        ) : list.length === 0 ? <EmptyState title={t('enc.my_empty_title')} text={t('enc.my_empty_text')} /> : (
          <ul style={{ display: 'grid', gap: 8, listStyle: 'none', padding: 0 }}>
            {list.map((s) => (
              <li key={s.id} className="card" style={{ padding: 12, display: 'flex', gap: 12, alignItems: 'center', justifyContent: 'space-between', flexWrap: 'wrap' }}>
                <div>
                  <strong>{s.title}</strong>
                  <div className="sub2">{s.is_anonymous ? t('enc.anonymous') : t('enc.identified')}{s.closes_at ? ` · ${t('enc.closes', { date: formatDate(locale, s.closes_at) })}` : ''}</div>
                </div>
                {s.has_responded ? <StatusBadge tone="ok">{t('enc.responded')}</StatusBadge>
                  : <button type="button" className="btn btn-primary" onClick={() => void open(s.id)}>{t('enc.respond')}</button>}
              </li>
            ))}
          </ul>
        )}
      </main>
    </>
  )
}
