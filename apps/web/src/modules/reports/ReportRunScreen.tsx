'use client'

import Link from 'next/link'
import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { useT } from '@/lib/useT'
import { useDateTime } from '@/modules/session/useDateTime'
import { PageHeader } from '@/ui/components/PageHeader'
import { ErrorState } from '@/ui/components/States'
import { ReportResult, type RunResult } from './ReportResult'

type Run = RunResult & { id: string; name: string; status: string; created_at: string | null; finished_at: string | null; error: string | null }

/**
 * RPT-2 · RPT-5 · Resultado de una ejecución (en segundo plano o programada). Quien recibió una entrega ve solo lo
 * que sus permisos vigentes permiten; la pantalla indica con qué permisos se ejecutó.
 */
export function ReportRunScreen({ id }: { id: string }) {
  const { t } = useT()
  const dateTime = useDateTime()
  const [run, setRun] = useState<Run | null>(null)
  const [failed, setFailed] = useState(false)

  const load = useCallback(() => {
    setFailed(false)
    void api.get<{ data: Run }>(`/report-runs/${id}`).then((r) => setRun(r.data)).catch(() => setFailed(true))
  }, [id])

  useEffect(() => { load() }, [load])
  useEffect(() => {
    if (!run || (run.status !== 'queued' && run.status !== 'running')) return
    const timer = window.setTimeout(load, 4000)
    return () => window.clearTimeout(timer)
  }, [run, load])

  return (
    <>
      <PageHeader title={run?.name ?? t('reports.run_title')} sub={run ? `${run.created_at ? dateTime(run.created_at) : '—'} · ${t(`reports.status_${run.status}`)}` : undefined}
        actions={<Link className="btn btn-ter btn-sm" href="/analitica/reportes">{t('reports.back')}</Link>} />
      <main className="main" id="contenido" tabIndex={-1}>
        {failed && <ErrorState text={t('reports.run_not_found')} retryLabel={t('common.retry')} onRetry={load} />}
        {run && run.error && <p className="err" role="alert">{run.error}</p>}
        {run && run.status === 'completed' && <section className="card" style={{ padding: 16 }}><ReportResult result={{ ...run, row_count: run.row_count ?? run.rows.length }} /></section>}
        {run && (run.status === 'queued' || run.status === 'running') && <p className="sub" role="status">{t('reports.running')}</p>}
      </main>
    </>
  )
}
