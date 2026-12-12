'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { useT } from '@/lib/useT'
import { searchEmployments } from '@/modules/careers/careers'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { PersonPicker, type Person } from '@/ui/components/PersonPicker'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { useToast } from '@/ui/components/Toast'
import type { EvidenceExport, InspectionFile } from './types'

type Verify = { valid: boolean; chains: Array<{ chain_key: string; entries: number; valid: boolean; broken_seq: number | null; reason: string | null }> }

/**
 * Cumplimiento → Expedientes y libro (CUM-6, CUM-8): expediente de inspección por trabajador y rango (se arma en
 * segundo plano con los permisos de quien lo pide), verificación del libro inalterable y exportación de evidencia con
 * manifiesto de huellas verificable fuera del sistema.
 */
export function InspectionScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [files, setFiles] = useState<InspectionFile[]>([])
  const [exports, setExports] = useState<EvidenceExport[]>([])
  const [people, setPeople] = useState<Person[]>([])
  const [pick, setPick] = useState<Person | null>(null)
  const [range, setRange] = useState({ from: '', to: '' })
  const [verify, setVerify] = useState<Verify | null>(null)
  const [error, setError] = useState<string | null>(null)
  const onError = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('cum.error')), [t])

  const load = useCallback(async () => {
    try {
      if (can('compliance.inspection_files.view')) setFiles((await api.get<{ data: InspectionFile[] }>('/compliance/inspection-files')).data)
      if (can('compliance.evidence_exports.view')) setExports((await api.get<{ data: EvidenceExport[] }>('/compliance/evidence-exports')).data)
    } catch (e) { onError(e) }
  }, [can, onError])
  useEffect(() => { void load() }, [load])

  const create = async () => {
    try {
      await api.post('/compliance/inspection-files', { employment_ids: people.map((p) => p.id), period_from: range.from, period_to: range.to })
      setPeople([])
      toast(t('cum.inspection_requested'))
      await load()
    } catch (e) { onError(e) }
  }
  const download = async (path: string) => {
    try { window.open((await api.get<{ data: { url: string } }>(path)).data.url, '_blank', 'noopener') } catch (e) { onError(e) }
  }
  const exportFile = async (id: string) => {
    try { await api.post('/compliance/evidence-exports', { subject_type: 'inspection_file', subject_id: id, purpose: t('cum.export_purpose') }); toast(t('cum.exported')); await load() } catch (e) { onError(e) }
  }
  const runVerify = async () => {
    try { setVerify((await api.post<{ data: Verify }>('/compliance/ledger/verify', {})).data) } catch (e) { onError(e) }
  }

  return (
    <>
      <PageHeader title={t('cum.inspection_title')} sub={t('cum.inspection_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {can('compliance.inspection_files.create') && (
          <section className="card" style={{ padding: 16, marginBottom: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
            <h2 style={{ width: '100%' }}>{t('cum.new_inspection')}</h2>
            <PersonPicker label={t('cum.worker')} value={pick} search={searchEmployments}
              onChange={(p) => { if (p && !people.some((x) => x.id === p.id)) setPeople([...people, p]); setPick(null) }} />
            <div><label className="form-label" htmlFor="ins-from">{t('cum.period_from')}</label>
              <input id="ins-from" type="date" className="form-control" value={range.from} onChange={(e) => setRange({ ...range, from: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="ins-to">{t('cum.period_to')}</label>
              <input id="ins-to" type="date" className="form-control" value={range.to} onChange={(e) => setRange({ ...range, to: e.target.value })} /></div>
            <button type="button" className="btn btn-primary" disabled={people.length === 0} onClick={() => void create()}>{t('cum.generate')}</button>
            {people.length > 0 && <p style={{ width: '100%' }}>{people.map((p) => p.name).join(', ')}</p>}
          </section>
        )}
        {files.length === 0 ? <EmptyState title={t('cum.no_inspections')} text={t('cum.no_inspections_text')} /> : (
          <table className="table table-sm">
            <thead><tr><th>{t('cum.inspection')}</th><th>{t('cum.status')}</th><th>{t('cum.items')}</th><th>{t('cum.missing')}</th><th>{t('cum.withheld')}</th><th /></tr></thead>
            <tbody>{files.map((f) => (
              <tr key={f.id}>
                <td>{f.title}<div className="muted">{f.period_from} → {f.period_to}</div></td>
                <td><StatusBadge tone={f.status === 'failed' ? 'er' : f.status === 'building' ? 'in' : 'ok'}>{t(`cum.inspection_${f.status}`)}</StatusBadge></td>
                <td>{f.items_count}</td>
                <td>{f.missing_count}</td>
                <td>{f.withheld_sections.length > 0 ? f.withheld_sections.map((s) => t(`cum.section_${s}`)).join(', ') : '—'}</td>
                <td style={{ display: 'flex', gap: 4 }}>
                  {f.status !== 'building' && f.status !== 'failed' && <button type="button" className="btn btn-secondary" onClick={() => void download(`/compliance/inspection-files/${f.id}/download-link`)}>{t('cum.download')}</button>}
                  {f.status !== 'building' && can('compliance.evidence_exports.create') && <button type="button" className="btn btn-tertiary" onClick={() => void exportFile(f.id)}>{t('cum.export_evidence')}</button>}
                </td>
              </tr>
            ))}</tbody>
          </table>
        )}
        {can('compliance.ledger.verify') && (
          <section className="card" style={{ padding: 16, marginTop: 16 }}>
            <h2>{t('cum.ledger')}</h2>
            <p className="muted">{t('cum.ledger_note')}</p>
            <button type="button" className="btn btn-secondary" onClick={() => void runVerify()}>{t('cum.verify')}</button>
            {verify && (
              <Notice tone={verify.valid ? 'success' : 'error'}>
                {verify.valid ? t('cum.ledger_ok', { count: String(verify.chains.length) })
                  : verify.chains.filter((c) => !c.valid).map((c) => t('cum.ledger_broken', { chain: c.chain_key, seq: String(c.broken_seq ?? ''), reason: c.reason ?? '' })).join(' · ')}
              </Notice>
            )}
          </section>
        )}
        {exports.length > 0 && (
          <section className="card" style={{ padding: 16, marginTop: 16 }}>
            <h2>{t('cum.evidence_exports')}</h2>
            <table className="table table-sm">
              <thead><tr><th>{t('cum.purpose')}</th><th>{t('cum.entries')}</th><th>{t('cum.manifest')}</th><th /></tr></thead>
              <tbody>{exports.map((x) => (
                <tr key={x.id}><td>{x.purpose}</td><td>{x.entries}</td><td><code>{x.manifest_sha256.slice(0, 16)}</code></td>
                  <td><button type="button" className="btn btn-secondary" onClick={() => void download(`/compliance/evidence-exports/${x.id}/download-link`)}>{t('cum.download')}</button></td></tr>
              ))}</tbody>
            </table>
          </section>
        )}
        {toastNode}
      </main>
    </>
  )
}
