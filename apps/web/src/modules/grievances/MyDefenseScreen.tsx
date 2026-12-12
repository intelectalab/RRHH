'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { DISCIPLINE_TONE } from './types'

type Own = { id: string; number: string; status: string; charge_notified_on: string | null; defense_due_on: string | null; defense_submitted_on: string | null
  facts: string; internal_rule_reference: string | null; can_submit_defense: boolean; measure: { kind: string; effective_on: string; suspension_days: number | null } | null }

/** DIS-2 · Mis descargos: imputaciones notificadas con su plazo y presentación de descargos con su sustento. */
export function MyDefenseScreen() {
  const { t, locale } = useT()
  const [list, setList] = useState<Own[]>([])
  const [error, setError] = useState<string | null>(null)
  const [done, setDone] = useState<string | null>(null)
  const [text, setText] = useState<Record<string, string>>({})
  const [files, setFiles] = useState<Record<string, File | null>>({})
  const load = useCallback(async () => { try { setList((await api.get<{ data: Own[] }>('/me/disciplinary-cases')).data) } catch (e) { setError(e instanceof Error ? e.message : t('dis.error')) } }, [t])
  useEffect(() => { void load() }, [load])
  const submit = async (id: string) => {
    const body = new FormData(); body.append('statement', text[id] ?? ''); const f = files[id]; if (f) body.append('file', f)
    try { await api.postForm(`/me/disciplinary-cases/${id}/defense`, body); setDone(t('dis.defense_sent')); await load() } catch (e) { setError(e instanceof Error ? e.message : t('dis.error')) }
  }
  return (
    <>
      <PageHeader title={t('dis.my_title')} sub={t('dis.my_sub')} />
      <main className="main" id="contenido" tabIndex={-1} style={{ display: 'grid', gap: 12 }}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {done && <Notice tone="ok" onDismiss={() => setDone(null)}>{done}</Notice>}
        {list.length === 0 ? <EmptyState title={t('dis.my_empty')} text={t('dis.my_empty_text')} /> : list.map((c) => (
          <section key={c.id} className="card" style={{ padding: 12, display: 'grid', gap: 6 }}>
            <div><strong>{c.number}</strong> <StatusBadge tone={DISCIPLINE_TONE[c.status] ?? 'gr'}>{t(`dis.status_${c.status}`)}</StatusBadge></div>
            <p style={{ whiteSpace: 'pre-wrap' }}>{c.facts}</p>
            {c.internal_rule_reference && <p className="sub2">{c.internal_rule_reference}</p>}
            <p className="sub2">{t('dis.notified_on', { date: formatDate(locale, c.charge_notified_on) })}{c.defense_due_on ? ` · ${t('dis.due_on', { date: formatDate(locale, c.defense_due_on) })}` : ''}</p>
            {c.measure && <Notice tone="info">{t(`dis.measure_${c.measure.kind}`)} · {formatDate(locale, c.measure.effective_on)}</Notice>}
            {c.can_submit_defense && (
              <div style={{ display: 'grid', gap: 6 }}>
                <label className="form-label" htmlFor={`def-${c.id}`}>{t('dis.statement')}</label>
                <textarea id={`def-${c.id}`} className="form-control" rows={4} value={text[c.id] ?? ''} onChange={(e) => setText({ ...text, [c.id]: e.target.value })} />
                <input aria-label={t('dis.attachment')} type="file" accept=".pdf,.png,.jpg,.jpeg" onChange={(e) => setFiles({ ...files, [c.id]: e.target.files?.[0] ?? null })} />
                <div><button type="button" className="btn btn-primary" disabled={!text[c.id]} onClick={() => void submit(c.id)}>{t('dis.send_defense')}</button></div>
              </div>
            )}
          </section>
        ))}
      </main>
    </>
  )
}
