'use client'

import Link from 'next/link'
import { useState, type FormEvent } from 'react'
import { api, ApiRequestError } from '@/lib/api'
import { useT } from '@/lib/useT'
import { ask } from '@/ui/dialogs'
import { Notice } from '@/ui/components/Notice'
import type { AiPersonalAnswer, AssistantAvailability } from './ai'

/**
 * IAR-12 · Pestaña «Mis datos» del panel de ayuda: preguntas sobre el saldo de vacaciones o la última boleta. La API
 * responde solo con datos que el usuario ya ve en Mi espacio (herramientas tipadas, nunca de otra persona); aquí solo
 * se muestra la respuesta con su explicación y el enlace a la pantalla.
 */
export function PersonalAssistantTab({ availability }: { availability: AssistantAvailability }) {
  const { t } = useT()
  const [question, setQuestion] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [answer, setAnswer] = useState<AiPersonalAnswer | null>(null)
  const [remaining, setRemaining] = useState<number | null>(availability.remaining)

  async function ask(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    try {
      const r = await api.post<{ data: AiPersonalAnswer }>('/ai/help-assistant/my-data', { question: question.trim() })
      setAnswer(r.data)
      setRemaining(r.data.remaining)
    } catch (err) {
      setError(err instanceof ApiRequestError && err.code === 'ai_question_limit_reached' ? t('ai.limit_reached') : t('help.error'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <div aria-live="polite">
      <p className="text-secondary small">{availability.notice ?? t('ai.personal_intro')}</p>
      <form className="mb-3" onSubmit={ask}>
        <label className="form-label" htmlFor="ia-mis-datos">{t('ai.question_label')}</label>
        <textarea id="ia-mis-datos" className="form-control mb-2" rows={2} minLength={3} maxLength={500} required value={question}
          placeholder={t('ai.personal_placeholder')} onChange={(e) => setQuestion(e.target.value)} />
        <div className="d-flex gap-2 align-items-center">
          <button type="submit" className="btn btn-primary btn-sm" disabled={busy || question.trim().length < 3 || remaining === 0}>{t('ai.ask')}</button>
          {remaining !== null && <span className="small text-secondary">{t('ai.remaining', { n: remaining })}</span>}
        </div>
      </form>
      {error && <Notice tone="error">{error}</Notice>}
      {answer && (
        <section aria-label={t('ai.answer')}>
          {answer.answered && answer.data ? (
            <>
              <h3 className="panel-sec">{answer.data.indicator}</h3>
              <p className="fs-5 mb-1"><b>{answer.data.value}</b> {answer.data.unit}</p>
              <p className="small text-secondary">{answer.explanation}</p>
            </>
          ) : (
            <Notice tone="info">{answer.explanation}</Notice>
          )}
          {answer.screens.length > 0 && (
            <p className="small">{answer.screens.map((s) => <Link key={s} href={s} className="me-2">{t('ai.personal_open_screen')}</Link>)}</p>
          )}
          {answer.provider_is_fake && <p className="small text-secondary mt-2">{t('ai.fake_provider')}</p>}
        </section>
      )}
    </div>
  )
}
