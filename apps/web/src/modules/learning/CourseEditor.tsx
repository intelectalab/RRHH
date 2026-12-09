'use client'

import { useState } from 'react'
import { api } from '@/lib/api'
import { formErrors } from '@/lib/errors'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { StatusBadge } from '@/ui/components/Status'
import { useOrgOptions, targetField, numOrNull } from './learning'
import { COURSE_TONE, FILE_KINDS, LESSON_KINDS, QUESTION_KINDS, TARGET_KINDS, moveItem, type Course, type Lesson, type Question, type QuestionKind } from './types'

type QDraft = { text: string; kind: QuestionKind; options: string; correct: string; points: string; explanation: string }

function toDraft(q: Question): QDraft {
  const correct = Array.isArray(q.correct_answer) ? q.correct_answer.join('\n') : q.correct_answer === null || q.correct_answer === undefined ? '' : String(q.correct_answer)
  return { text: q.text, kind: q.kind, options: (q.options ?? []).join('\n'), correct, points: q.points, explanation: q.explanation ?? '' }
}

function fromDraft(d: QDraft): Record<string, unknown> {
  const lines = (s: string) => s.split('\n').map((x) => x.trim()).filter(Boolean)
  const correct = d.kind === 'multiple' ? lines(d.correct) : d.kind === 'true_false' ? d.correct === 'true' : d.kind === 'open' ? null : d.correct.trim()
  return { text: d.text, kind: d.kind, options: d.kind === 'single' || d.kind === 'multiple' ? lines(d.options) : null, correct_answer: correct, points: d.points || '1', explanation: d.explanation || null }
}

/**
 * LMS-1 · LMS-3 · LMS-5 · Editor de un curso: lecciones ordenables por arrastre (o con flechas), archivo de cada lección,
 * evaluación con retroalimentación, publicar/archivar como acciones y asignación con fecha límite. La API valida todo.
 */
export function CourseEditor({ course, onChange, onError }: { course: Course; onChange: (c: Course) => void; onError: (m: string) => void }) {
  const { t } = useT()
  const { can } = useSession()
  const opts = useOrgOptions()
  const editable = can('learning.courses.update') && course.status !== 'archived'
  const [lesson, setLesson] = useState({ title: '', kind: 'text', content: '', external_url: '', duration_minutes: '' })
  const [dragging, setDragging] = useState<number | null>(null)
  const [busy, setBusy] = useState(false)
  const [a, setA] = useState({
    passing_score: course.assessment?.passing_score ?? course.passing_score ?? '', max_attempts: String(course.assessment?.max_attempts ?? ''),
    time_limit_minutes: String(course.assessment?.time_limit_minutes ?? ''), shuffle: course.assessment?.shuffle ?? false, show_feedback: course.assessment?.show_feedback ?? true,
  })
  const [questions, setQuestions] = useState<QDraft[]>((course.assessment?.questions ?? []).map(toDraft))
  const [assign, setAssign] = useState({ target_kind: 'org_unit', target_id: '', due_days: '', is_mandatory: course.is_mandatory })
  const [result, setResult] = useState<string | null>(null)
  const lessons = course.lessons ?? []

  const run = async (fn: () => Promise<{ data: Course } | void>, ok?: string) => {
    setBusy(true)
    setResult(null)
    try {
      const r = await fn()
      if (r) onChange(r.data)
      if (ok) setResult(ok)
    } catch (e) {
      const f = formErrors(e, t)
      onError(f.general ?? Object.values(f.fields)[0] ?? t('lms.error'))
    } finally { setBusy(false) }
  }

  const reorder = (from: number, to: number) => {
    const next = moveItem(lessons, from, to)
    if (next.every((l, i) => l.id === lessons[i]?.id)) return
    onChange({ ...course, lessons: next })
    void run(() => api.post<{ data: Course }>(`/courses/${course.id}/lessons/reorder`, { lesson_ids: next.map((l) => l.id) }))
  }

  const addLesson = () => void run(async () => {
    await api.post(`/courses/${course.id}/lessons`, {
      title: lesson.title, kind: lesson.kind, content: lesson.kind === 'text' ? lesson.content : undefined,
      external_url: lesson.kind === 'link' ? lesson.external_url : undefined, duration_minutes: numOrNull(lesson.duration_minutes) ?? undefined,
    })
    setLesson({ title: '', kind: 'text', content: '', external_url: '', duration_minutes: '' })
    return api.get<{ data: Course }>(`/courses/${course.id}`)
  }, t('lms.lesson_added'))

  const upload = (l: Lesson, file: File | undefined) => {
    if (!file) return
    void run(() => api.upload<{ data: Course }>(`/courses/${course.id}/lessons/${l.id}/file`, file, file.name), t('lms.file_uploaded'))
  }

  const saveAssessment = () => void run(() => api.request<{ data: Course }>(`/courses/${course.id}/assessment`, 'PUT', {
    passing_score: a.passing_score === '' ? null : a.passing_score, max_attempts: numOrNull(a.max_attempts), time_limit_minutes: numOrNull(a.time_limit_minutes),
    shuffle: a.shuffle, show_feedback: a.show_feedback, questions: questions.map(fromDraft),
  }), t('lms.assessment_saved'))

  const doAssign = () => void run(async () => {
    const field = targetField(assign.target_kind)
    const r = await api.post<{ data: { created: number; skipped: number } }>(`/courses/${course.id}/assign`, {
      target_kind: assign.target_kind, ...(field ? { [field]: assign.target_id } : {}), due_days: numOrNull(assign.due_days), is_mandatory: assign.is_mandatory,
    })
    setResult(t('lms.assigned_result', { created: r.data.created, skipped: r.data.skipped }))
    return api.get<{ data: Course }>(`/courses/${course.id}`)
  })

  const setQ = (i: number, patch: Partial<QDraft>) => setQuestions(questions.map((q, j) => (j === i ? { ...q, ...patch } : q)))
  const targetOptions = targetField(assign.target_kind) ? opts[assign.target_kind as keyof typeof opts] : []

  return (
    <section className="card" style={{ padding: 16, display: 'grid', gap: 12 }} aria-busy={busy}>
      <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
        <h2 style={{ margin: 0 }}>{course.title}</h2>
        <StatusBadge tone={COURSE_TONE[course.status]}>{t(`lms.course_status_${course.status}`)}</StatusBadge>
        <span className="sub2">{t('lms.version', { v: course.content_version })}</span>
        <span style={{ flex: 1 }} />
        {course.allowed_actions.includes('publish') && can('learning.courses.publish') && (
          <button type="button" className="btn btn-primary btn-sm" disabled={busy} onClick={() => void run(() => api.post<{ data: Course }>(`/courses/${course.id}/publish`), t('lms.published'))}>{t('lms.publish')}</button>
        )}
        {course.allowed_actions.includes('archive') && can('learning.courses.archive') && (
          <button type="button" className="btn btn-ter btn-sm" disabled={busy} onClick={() => void run(() => api.post<{ data: Course }>(`/courses/${course.id}/archive`), t('lms.archived'))}>{t('lms.archive')}</button>
        )}
      </div>
      {course.status === 'published' && <Notice tone="info">{t('lms.versioning_note')}</Notice>}
      {result && <Notice tone="ok">{result}</Notice>}

      <h3>{t('lms.lessons')}</h3>
      {lessons.length === 0 ? <p className="sub2">{t('lms.no_lessons')}</p> : (
        <ol style={{ display: 'grid', gap: 6, paddingLeft: 0, listStyle: 'none' }} aria-label={t('lms.lessons')}>
          {lessons.map((l, i) => (
            <li key={l.id} draggable={editable} className="card" style={{ padding: 8, display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap', cursor: editable ? 'grab' : undefined, opacity: dragging === i ? 0.5 : 1 }}
              onDragStart={() => setDragging(i)} onDragEnd={() => setDragging(null)} onDragOver={(e) => e.preventDefault()}
              onDrop={() => { if (dragging !== null) reorder(dragging, i); setDragging(null) }}>
              <span className="sub2">{`${i + 1}.`}</span>
              <b>{l.title}</b>
              <span className="sub2">{t(`lms.kind_${l.kind}`)}{l.duration_minutes ? ` · ${t('lms.minutes', { n: l.duration_minutes })}` : ''}</span>
              {FILE_KINDS.includes(l.kind) && !l.stored_file_id && <StatusBadge tone="wa">{t('lms.no_file')}</StatusBadge>}
              <span style={{ flex: 1 }} />
              {editable && (
                <>
                  {FILE_KINDS.includes(l.kind) && (
                    <label className="btn btn-ter btn-sm">{t(l.stored_file_id ? 'lms.replace_file' : 'lms.upload_file')}
                      <input type="file" hidden accept={l.kind === 'video' ? 'video/mp4,video/webm' : l.kind === 'pdf' ? 'application/pdf' : '.zip'} onChange={(e) => upload(l, e.target.files?.[0])} />
                    </label>
                  )}
                  <button type="button" className="btn btn-ter btn-sm" aria-label={t('lms.move_up', { title: l.title })} disabled={i === 0 || busy} onClick={() => reorder(i, i - 1)}>{'↑'}</button>
                  <button type="button" className="btn btn-ter btn-sm" aria-label={t('lms.move_down', { title: l.title })} disabled={i === lessons.length - 1 || busy} onClick={() => reorder(i, i + 1)}>{'↓'}</button>
                  <button type="button" className="btn btn-ter btn-sm" disabled={busy} onClick={() => void run(() => api.request<{ data: Course }>(`/courses/${course.id}/lessons/${l.id}`, 'DELETE'))}>{t('lms.remove')}</button>
                </>
              )}
            </li>
          ))}
        </ol>
      )}
      {editable && (
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end' }}>
          <div><label className="form-label" htmlFor="ls-title">{t('lms.lesson_title')}</label><input id="ls-title" className="form-control" value={lesson.title} onChange={(e) => setLesson({ ...lesson, title: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="ls-kind">{t('lms.lesson_kind')}</label>
            <select id="ls-kind" className="form-control" value={lesson.kind} onChange={(e) => setLesson({ ...lesson, kind: e.target.value })}>
              {LESSON_KINDS.map((k) => <option key={k} value={k}>{t(`lms.kind_${k}`)}</option>)}
            </select></div>
          <div><label className="form-label" htmlFor="ls-min">{t('lms.duration_minutes')}</label><input id="ls-min" inputMode="numeric" className="form-control" style={{ maxWidth: 110 }} value={lesson.duration_minutes} onChange={(e) => setLesson({ ...lesson, duration_minutes: e.target.value })} /></div>
          {lesson.kind === 'link' && <div style={{ flex: 1, minWidth: 220 }}><label className="form-label" htmlFor="ls-url">{t('lms.external_url')}</label><input id="ls-url" type="url" className="form-control" value={lesson.external_url} onChange={(e) => setLesson({ ...lesson, external_url: e.target.value })} /></div>}
          {lesson.kind === 'text' && <div style={{ flexBasis: '100%' }}><label className="form-label" htmlFor="ls-content">{t('lms.lesson_content')}</label><textarea id="ls-content" className="form-control" rows={4} value={lesson.content} onChange={(e) => setLesson({ ...lesson, content: e.target.value })} /></div>}
          {FILE_KINDS.includes(lesson.kind as Lesson['kind']) && <p className="sub2" style={{ flexBasis: '100%' }}>{t('lms.file_after_create')}</p>}
          <div><button type="button" className="btn btn-sec" disabled={busy || !lesson.title} onClick={addLesson}>{t('lms.add_lesson')}</button></div>
        </div>
      )}

      <h3>{t('lms.assessment')}</h3>
      {editable ? (
        <div style={{ display: 'grid', gap: 8 }}>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end' }}>
            <div><label className="form-label" htmlFor="as-pass">{t('lms.passing_score')}</label><input id="as-pass" inputMode="decimal" className="form-control" style={{ maxWidth: 110 }} value={a.passing_score} onChange={(e) => setA({ ...a, passing_score: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="as-max">{t('lms.max_attempts')}</label><input id="as-max" inputMode="numeric" className="form-control" style={{ maxWidth: 110 }} value={a.max_attempts} onChange={(e) => setA({ ...a, max_attempts: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="as-time">{t('lms.time_limit')}</label><input id="as-time" inputMode="numeric" className="form-control" style={{ maxWidth: 110 }} value={a.time_limit_minutes} onChange={(e) => setA({ ...a, time_limit_minutes: e.target.value })} /></div>
            <label><input type="checkbox" checked={a.shuffle} onChange={(e) => setA({ ...a, shuffle: e.target.checked })} /> {t('lms.shuffle')}</label>
            <label><input type="checkbox" checked={a.show_feedback} onChange={(e) => setA({ ...a, show_feedback: e.target.checked })} /> {t('lms.show_feedback')}</label>
          </div>
          {questions.map((q, i) => (
            <fieldset key={i} className="card" style={{ padding: 8, display: 'grid', gap: 6 }}>
              <legend className="sub2">{t('lms.question_n', { n: i + 1 })}</legend>
              <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                <input aria-label={t('lms.question_text')} className="form-control" style={{ flex: 1, minWidth: 220 }} value={q.text} onChange={(e) => setQ(i, { text: e.target.value })} />
                <select aria-label={t('lms.question_kind')} className="form-control" style={{ maxWidth: 200 }} value={q.kind} onChange={(e) => setQ(i, { kind: e.target.value as QuestionKind })}>
                  {QUESTION_KINDS.map((k) => <option key={k} value={k}>{t(`lms.qkind_${k}`)}</option>)}
                </select>
                <input aria-label={t('lms.points')} inputMode="decimal" className="form-control" style={{ maxWidth: 90 }} value={q.points} onChange={(e) => setQ(i, { points: e.target.value })} />
                <button type="button" className="btn btn-ter btn-sm" onClick={() => setQuestions(questions.filter((_, j) => j !== i))}>{t('lms.remove')}</button>
              </div>
              {(q.kind === 'single' || q.kind === 'multiple') && (
                <textarea aria-label={t('lms.options_hint')} placeholder={t('lms.options_hint')} className="form-control" rows={3} value={q.options} onChange={(e) => setQ(i, { options: e.target.value })} />
              )}
              {q.kind === 'true_false' ? (
                <select aria-label={t('lms.correct_answer')} className="form-control" style={{ maxWidth: 200 }} value={q.correct} onChange={(e) => setQ(i, { correct: e.target.value })}>
                  <option value="">{t('lms.choose')}</option><option value="true">{t('lms.true')}</option><option value="false">{t('lms.false')}</option>
                </select>
              ) : q.kind !== 'open' && (
                <textarea aria-label={t('lms.correct_answer')} placeholder={t(q.kind === 'multiple' ? 'lms.correct_many_hint' : 'lms.correct_answer')} className="form-control" rows={q.kind === 'multiple' ? 2 : 1} value={q.correct} onChange={(e) => setQ(i, { correct: e.target.value })} />
              )}
              {q.kind === 'open' && <p className="sub2">{t('lms.open_not_graded')}</p>}
              <input aria-label={t('lms.explanation')} placeholder={t('lms.explanation')} className="form-control" value={q.explanation} onChange={(e) => setQ(i, { explanation: e.target.value })} />
            </fieldset>
          ))}
          <div style={{ display: 'flex', gap: 8 }}>
            <button type="button" className="btn btn-ter btn-sm" onClick={() => setQuestions([...questions, { text: '', kind: 'single', options: '', correct: '', points: '1', explanation: '' }])}>{t('lms.add_question')}</button>
            <button type="button" className="btn btn-sec" disabled={busy || questions.length === 0} onClick={saveAssessment}>{t('lms.save_assessment')}</button>
          </div>
        </div>
      ) : course.assessment ? <p>{t('lms.assessment_summary', { n: course.assessment.question_count, score: course.assessment.passing_score ?? '—' })}</p> : <p className="sub2">{t('lms.no_assessment')}</p>}

      {course.status === 'published' && can('learning.enrollments.create') && (
        <>
          <h3>{t('lms.assign')}</h3>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end' }}>
            <div><label className="form-label" htmlFor="asg-kind">{t('lms.target')}</label>
              <select id="asg-kind" className="form-control" value={assign.target_kind} onChange={(e) => setAssign({ ...assign, target_kind: e.target.value, target_id: '' })}>
                {TARGET_KINDS.map((k) => <option key={k} value={k}>{t(`lms.target_${k}`)}</option>)}
              </select></div>
            {targetField(assign.target_kind) && (
              <div><label className="form-label" htmlFor="asg-id">{t(`lms.target_${assign.target_kind}`)}</label>
                <select id="asg-id" className="form-control" value={assign.target_id} onChange={(e) => setAssign({ ...assign, target_id: e.target.value })}>
                  <option value="">{t('lms.choose')}</option>
                  {targetOptions.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
                </select></div>
            )}
            <div><label className="form-label" htmlFor="asg-days">{t('lms.due_days')}</label><input id="asg-days" inputMode="numeric" className="form-control" style={{ maxWidth: 110 }} value={assign.due_days} onChange={(e) => setAssign({ ...assign, due_days: e.target.value })} /></div>
            <label><input type="checkbox" checked={assign.is_mandatory} onChange={(e) => setAssign({ ...assign, is_mandatory: e.target.checked })} /> {t('lms.mandatory')}</label>
            <button type="button" className="btn btn-primary" disabled={busy || (targetField(assign.target_kind) !== null && !assign.target_id)} onClick={doAssign}>{t('lms.assign_button')}</button>
            {can('learning.enrollments.update') && course.enrolled_count > 0 && (
              <button type="button" className="btn btn-ter" disabled={busy} onClick={() => void run(async () => {
                const r = await api.post<{ data: { sent: number } }>(`/courses/${course.id}/remind`)
                setResult(t('lms.reminded', { n: r.data.sent }))
              })}>{t('lms.remind')}</button>
            )}
          </div>
        </>
      )}
    </section>
  )
}
