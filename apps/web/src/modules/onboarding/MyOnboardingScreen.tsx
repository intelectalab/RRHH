'use client'

import { useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import type { MyOnboarding } from './onboarding'

/**
 * Portal → Mi ingreso (ONB-5). El nuevo colaborador ve su propio avance (sobre las tareas obligatorias), las tareas
 * que le tocan y los hitos de seguimiento con su jefe. Las tareas se completan desde Pendientes; aquí solo se muestran.
 */
export function MyOnboardingScreen() {
  const { t, locale } = useT()
  const [data, setData] = useState<MyOnboarding | null | undefined>(undefined)
  useEffect(() => { void api.get<{ data: MyOnboarding | null }>('/me/onboarding').then((r) => setData(r.data)).catch(loadFailed(() => setData(null))) }, [])

  return (
    <>
      <PageHeader title={t('onb.my_title')} sub={t('onb.my_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {data === undefined ? <span className="esq" style={{ width: 240 }} /> : data === null ? <EmptyState title={t('onb.my_empty_title')} text={t('onb.my_empty_text')} /> : (
          <div style={{ display: 'grid', gap: 16 }}>
            <section className="card" style={{ padding: 16 }} aria-labelledby="my-onb-progress">
              <h2 id="my-onb-progress" className="h6">{t('onb.my_progress')}</h2>
              <div className="progress" role="progressbar" aria-valuenow={data.progress} aria-valuemin={0} aria-valuemax={100} aria-label={t('onb.my_progress')}>
                <div className="progress-bar" style={{ width: `${data.progress}%` }} />
              </div>
              <p className="sub2 mt-2">{t('onb.my_progress_detail', { done: data.tasks_done, total: data.tasks_total, pct: data.progress, date: formatDate(locale, data.reference_date) })}</p>
            </section>
            <section className="card" style={{ padding: 16 }} aria-labelledby="my-onb-tasks">
              <h2 id="my-onb-tasks" className="h6">{t('onb.my_tasks')}</h2>
              {data.my_tasks.length === 0 ? <p>{t('onb.my_tasks_none')}</p> : (
                <ul className="list-unstyled mb-0">
                  {data.my_tasks.map((task) => (
                    <li key={task.id} className="mb-2">
                      <b>{task.title}</b>{!task.is_required && <small className="text-muted ms-1">{t('onb.optional')}</small>}
                      <div className={`sub2${task.overdue ? ' text-danger' : ''}`}>{t(`onb.task_${task.status}`)}{task.due_on && <> · {formatDate(locale, task.due_on)}</>}</div>
                    </li>
                  ))}
                </ul>
              )}
            </section>
            <section className="card" style={{ padding: 16 }} aria-labelledby="my-onb-checkpoints">
              <h2 id="my-onb-checkpoints" className="h6">{t('onb.checkpoints')}</h2>
              <ul className="list-unstyled mb-0">
                {data.checkpoints.map((c) => (
                  <li key={c.day_offset}>{t('onb.checkpoint_day', { day: c.day_offset })} · {formatDate(locale, c.due_on)} · {c.status === 'held' ? t('onb.checkpoint_done') : t(`onb.checkpoint_${c.status}`)}</li>
                ))}
              </ul>
            </section>
          </div>
        )}
      </main>
    </>
  )
}
