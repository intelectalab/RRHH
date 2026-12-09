'use client'

import { useCallback, useEffect, useRef, useState } from 'react'
import { api } from '@/lib/api'
import { formErrors } from '@/lib/errors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { saveBlob } from '@/modules/exports/exports'
import { useSession } from '@/modules/session/SessionProvider'
import { Card } from '@/ui/components/Card'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import {
  CERTIFICATE_TONE, ENROLLMENT_TONE, answerValue,
  type Attempt, type AttemptResult, type Certificate, type EnrollmentDetail, type LessonContent, type MyLearning,
} from './types'

/** Cada cuánto se guarda la posición del video mientras se reproduce (para retomar donde quedó). */
const SAVE_EVERY_SECONDS = 15

/**
 * Portal → Mis cursos (LMS-2 · LMS-3 · LMS-4 · LMS-6): cursos asignados con su avance y fecha límite, catálogo para
 * inscribirse, reproductor que retoma donde quedó (el contenido se abre con URL firmada de vida corta), evaluación con
 * intentos y retroalimentación, y mis certificados. La API califica y decide el estado; aquí solo se muestra.
 */
export function MyCoursesScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const [data, setData] = useState<MyLearning | null>(null)
  const [certs, setCerts] = useState<Certificate[]>([])
  const [error, setError] = useState<string | null>(null)
  const [detail, setDetail] = useState<EnrollmentDetail | null>(null)
  const [content, setContent] = useState<LessonContent | null>(null)
  const [attempt, setAttempt] = useState<Attempt | null>(null)
  const [answers, setAnswers] = useState<Record<string, string | string[]>>({})
  const [result, setResult] = useState<AttemptResult | null>(null)
  const lastSaved = useRef(0)

  const fail = useCallback((e: unknown) => {
    const f = formErrors(e, t)
    setError(f.general ?? Object.values(f.fields)[0] ?? t('lms.error'))
  }, [t])

  const load = useCallback(async () => {
    try {
      setData((await api.get<{ data: MyLearning }>('/me/courses')).data)
      setCerts((await api.get<{ data: Certificate[] }>('/me/certificates')).data)
      setError(null)
    } catch (e) { fail(e) }
  }, [fail])

  useEffect(() => { void load() }, [load])

  const openLesson = useCallback(async (enrollmentId: string, lessonId: string) => {
    try {
      setContent((await api.get<{ data: LessonContent }>(`/me/enrollments/${enrollmentId}/lessons/${lessonId}/content`)).data)
      lastSaved.current = 0
    } catch (e) { fail(e) }
  }, [fail])

  const openCourse = async (id: string) => {
    try {
      const d = (await api.get<{ data: EnrollmentDetail }>(`/me/enrollments/${id}`)).data
      setDetail(d)
      setContent(null)
      setAttempt(null)
      setResult(null)
      // Retoma donde quedó: la última lección abierta.
      if (d.status !== 'not_started' && d.last_course_lesson_id) await openLesson(d.id, d.last_course_lesson_id)
    } catch (e) { fail(e) }
  }

  const start = async () => {
    if (!detail) return
    try {
      const d = (await api.post<{ data: EnrollmentDetail }>(`/me/enrollments/${detail.id}/start`)).data
      setDetail(d)
      const first = d.lessons[0]
      if (first) await openLesson(d.id, first.id)
    } catch (e) { fail(e) }
  }

  const progress = async (body: { position_seconds?: number; seconds_spent?: number; completed?: boolean }) => {
    if (!detail || !content) return
    try {
      setDetail((await api.post<{ data: EnrollmentDetail }>(`/me/enrollments/${detail.id}/lessons/${content.lesson_id}/progress`, body)).data)
    } catch (e) { fail(e) }
  }

  const onTime = (el: HTMLVideoElement) => {
    const pos = Math.floor(el.currentTime)
    if (pos - lastSaved.current >= SAVE_EVERY_SECONDS) {
      const spent = pos - lastSaved.current
      lastSaved.current = pos
      void progress({ position_seconds: pos, seconds_spent: spent })
    }
  }

  const startAttempt = async () => {
    if (!detail) return
    try {
      setAttempt((await api.post<{ data: Attempt }>(`/me/enrollments/${detail.id}/attempts`)).data)
      setAnswers({})
      setResult(null)
      setContent(null)
    } catch (e) { fail(e) }
  }

  const submit = async () => {
    if (!detail || !attempt) return
    try {
      const payload = Object.fromEntries(attempt.questions.map((q) => [q.id, answerValue(q.kind, answers[q.id])]))
      setResult((await api.post<{ data: AttemptResult }>(`/me/enrollments/${detail.id}/attempts/${attempt.id}/submit`, { answers: payload })).data)
      setAttempt(null)
      setDetail((await api.get<{ data: EnrollmentDetail }>(`/me/enrollments/${detail.id}`)).data)
      await load()
    } catch (e) { fail(e) }
  }

  const enroll = async (courseId: string) => {
    try {
      const d = (await api.post<{ data: EnrollmentDetail }>(`/me/courses/${courseId}/enroll`)).data
      await load()
      setDetail(d)
    } catch (e) { fail(e) }
  }

  const download = async (c: Certificate) => {
    try {
      const { blob, filename } = await api.download(`/me/certificates/${c.id}/file`)
      saveBlob(blob, filename)
    } catch (e) { fail(e) }
  }

  const lessonDone = (id: string) => detail?.lessons.find((l) => l.id === id)?.status === 'completed'
  const resume = content && detail ? detail.lessons.find((l) => l.id === content.lesson_id)?.position_seconds ?? 0 : 0

  const player = detail && (
    <Card title={detail.course.title} context={t('lms.progress_of', { pct: detail.progress_pct })}>
      <div style={{ display: 'grid', gap: 8 }}>
        {detail.due_on && <p className="sub2">{t('lms.due', { date: formatDate(locale, detail.due_on) })}</p>}
        {detail.course.description && <p>{detail.course.description}</p>}
        {detail.my_actions.includes('start') && <button type="button" className="btn btn-primary" onClick={() => void start()}>{t('lms.start_course')}</button>}
        <ol className="portal-list">
          {detail.lessons.map((l) => (
            <li key={l.id}>
              <button type="button" className="btn btn-ter btn-sm" disabled={detail.status === 'not_started'} aria-current={content?.lesson_id === l.id} onClick={() => void openLesson(detail.id, l.id)}>
                {l.status === 'completed' ? '✓ ' : ''}{l.title}
              </button>
              <span className="sub2"> {t(`lms.kind_${l.kind}`)}{l.duration_minutes ? ` · ${t('lms.minutes', { n: l.duration_minutes })}` : ''}</span>
            </li>
          ))}
        </ol>
        {content && (
          <section className="card" style={{ padding: 12, display: 'grid', gap: 8 }}>
            <h3 style={{ margin: 0 }}>{content.title}</h3>
            {content.kind === 'video' && content.url && (
              <video controls preload="metadata" style={{ width: '100%', maxHeight: 420 }} src={content.url}
                onLoadedMetadata={(e) => { if (resume > 0) e.currentTarget.currentTime = resume; lastSaved.current = resume }}
                onTimeUpdate={(e) => onTime(e.currentTarget)} onEnded={() => void progress({ completed: true })} />
            )}
            {content.kind === 'pdf' && content.url && <iframe title={content.title} src={content.url} style={{ width: '100%', height: 480, border: 0 }} />}
            {(content.kind === 'link' || content.kind === 'scorm') && content.url && <a href={content.url} target="_blank" rel="noreferrer" className="btn btn-sec">{t('lms.open_content')}</a>}
            {content.kind === 'text' && <div style={{ whiteSpace: 'pre-wrap' }}>{content.content}</div>}
            {(content.kind === 'video' || content.kind === 'pdf') && <p className="sub2">{t('lms.signed_url_note')}</p>}
            {!lessonDone(content.lesson_id) && <div><button type="button" className="btn btn-sec btn-sm" onClick={() => void progress({ completed: true })}>{t('lms.mark_done')}</button></div>}
          </section>
        )}
        {detail.assessment && (
          <section className="card" style={{ padding: 12, display: 'grid', gap: 6 }}>
            <h3 style={{ margin: 0 }}>{detail.assessment.title || t('lms.assessment')}</h3>
            <p className="sub2">{t('lms.assessment_rules', {
              n: detail.assessment.question_count, score: detail.assessment.passing_score ?? '—',
              attempts: detail.assessment.max_attempts === null ? t('lms.unlimited') : `${detail.assessment.attempts_used}/${detail.assessment.max_attempts}`,
            })}{detail.assessment.time_limit_minutes ? ` · ${t('lms.minutes', { n: detail.assessment.time_limit_minutes })}` : ''}</p>
            {detail.assessment.attempts.map((a) => <div key={a.attempt_number} className="sub2">{t('lms.attempt_line', { n: a.attempt_number, score: a.score ?? '—' })} <StatusBadge tone={a.passed ? 'ok' : 'wa'}>{t(a.passed ? 'lms.passed' : 'lms.not_passed')}</StatusBadge></div>)}
            {!detail.assessment.passed && ['in_progress', 'overdue'].includes(detail.status) && !attempt && (
              <div><button type="button" className="btn btn-primary btn-sm" onClick={() => void startAttempt()}>{t(detail.assessment.open_attempt_id ? 'lms.resume_attempt' : 'lms.take_assessment')}</button></div>
            )}
          </section>
        )}
        {attempt && (
          <section className="card" style={{ padding: 12, display: 'grid', gap: 12 }}>
            <h3 style={{ margin: 0 }}>{t('lms.attempt_n', { n: attempt.attempt_number })}</h3>
            {attempt.time_limit_minutes && <Notice tone="info">{t('lms.time_limit_note', { n: attempt.time_limit_minutes })}</Notice>}
            {attempt.questions.map((q, i) => (
              <fieldset key={q.id} style={{ display: 'grid', gap: 4 }}>
                <legend><b>{`${i + 1}. ${q.text}`}</b></legend>
                {q.kind === 'single' && (q.options ?? []).map((o) => (
                  <label key={o}><input type="radio" name={q.id} checked={answers[q.id] === o} onChange={() => setAnswers({ ...answers, [q.id]: o })} /> {o}</label>
                ))}
                {q.kind === 'multiple' && (q.options ?? []).map((o) => {
                  const cur = Array.isArray(answers[q.id]) ? (answers[q.id] as string[]) : []
                  return <label key={o}><input type="checkbox" checked={cur.includes(o)} onChange={(e) => setAnswers({ ...answers, [q.id]: e.target.checked ? [...cur, o] : cur.filter((x) => x !== o) })} /> {o}</label>
                })}
                {q.kind === 'true_false' && (['true', 'false'] as const).map((v) => (
                  <label key={v}><input type="radio" name={q.id} checked={answers[q.id] === v} onChange={() => setAnswers({ ...answers, [q.id]: v })} /> {t(`lms.${v}`)}</label>
                ))}
                {q.kind === 'open' && <textarea aria-label={q.text} className="form-control" rows={3} value={typeof answers[q.id] === 'string' ? (answers[q.id] as string) : ''} onChange={(e) => setAnswers({ ...answers, [q.id]: e.target.value })} />}
              </fieldset>
            ))}
            <div><button type="button" className="btn btn-primary" onClick={() => void submit()}>{t('lms.submit_attempt')}</button></div>
          </section>
        )}
        {result && (
          <Notice tone={result.passed ? 'ok' : 'warn'} title={t(result.passed ? 'lms.result_passed' : 'lms.result_failed', { score: result.score })}>
            {result.late && <p>{t('lms.result_late')}</p>}
            {!result.passed && result.attempts_left !== null && <p>{t('lms.attempts_left', { n: result.attempts_left })}</p>}
            {result.feedback && (
              <ol>
                {result.feedback.map((f) => <li key={f.question_id}>{f.correct === null ? t('lms.not_graded') : t(f.correct ? 'lms.correct' : 'lms.incorrect')}{f.explanation ? ` — ${f.explanation}` : ''}</li>)}
              </ol>
            )}
          </Notice>
        )}
        {detail.status === 'completed' && <Notice tone="ok">{t('lms.course_completed')}</Notice>}
        <div><button type="button" className="btn btn-ter btn-sm" onClick={() => { setDetail(null); setContent(null); setAttempt(null) }}>{t('lms.back')}</button></div>
      </div>
    </Card>
  )

  return (
    <>
      <PageHeader title={t('lms.my_title')} sub={t('lms.my_sub')} />
      <main className="main portal-main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {player}
        {!detail && data && (
          <>
            <h2>{t('lms.my_assigned')}</h2>
            {data.assigned.length === 0 ? <EmptyState title={t('lms.my_empty_title')} text={t('lms.my_empty_text')} /> : (
              <div className="portal-cards">
                {data.assigned.map((e) => (
                  <Card key={e.id} title={e.course_title}>
                    <ul className="portal-list">
                      <li><StatusBadge tone={ENROLLMENT_TONE[e.status]}>{t(`lms.enrollment_status_${e.status}`)}</StatusBadge>{e.is_mandatory ? ` · ${t('lms.mandatory')}` : ''}</li>
                      <li>{t('lms.progress_of', { pct: e.progress_pct })}</li>
                      {e.due_on && <li className="sub2">{t('lms.due', { date: formatDate(locale, e.due_on) })}</li>}
                      <li><button type="button" className="btn btn-sec btn-sm" onClick={() => void openCourse(e.id)}>{t(e.status === 'not_started' ? 'lms.open' : e.status === 'completed' ? 'lms.review' : 'lms.continue')}</button></li>
                    </ul>
                  </Card>
                ))}
              </div>
            )}
            {data.available.length > 0 && (
              <>
                <h2>{t('lms.my_available')}</h2>
                <div className="portal-cards">
                  {data.available.map((c) => (
                    <Card key={c.id} title={c.title} context={c.category_name ?? undefined}>
                      <ul className="portal-list">
                        <li className="sub2">{t(`lms.modality_${c.modality}`)}{c.duration_minutes ? ` · ${t('lms.minutes', { n: c.duration_minutes })}` : ''}</li>
                        {c.description && <li>{c.description}</li>}
                        {can('learning.enrollments.complete') && <li><button type="button" className="btn btn-ter btn-sm" onClick={() => void enroll(c.id)}>{t('lms.enroll')}</button></li>}
                      </ul>
                    </Card>
                  ))}
                </div>
              </>
            )}
            <h2>{t('lms.my_certificates')}</h2>
            {certs.length === 0 ? <p className="sub2">{t('lms.no_certs_text')}</p> : (
              <div className="portal-cards">
                {certs.map((c) => (
                  <Card key={c.id} title={c.title}>
                    <ul className="portal-list">
                      <li><StatusBadge tone={CERTIFICATE_TONE[c.status]}>{t(`lms.cert_status_${c.status}`)}</StatusBadge></li>
                      <li>{t('lms.issued', { date: formatDate(locale, c.issued_on) })}{c.expires_on ? ` · ${t('lms.expires', { date: formatDate(locale, c.expires_on) })}` : ''}</li>
                      <li className="sub2">{t('lms.verification_code', { code: c.verification_code })}</li>
                      {c.has_file && <li><button type="button" className="btn btn-ter btn-sm" onClick={() => void download(c)}>{t('lms.download')}</button></li>}
                    </ul>
                  </Card>
                ))}
              </div>
            )}
          </>
        )}
      </main>
    </>
  )
}
