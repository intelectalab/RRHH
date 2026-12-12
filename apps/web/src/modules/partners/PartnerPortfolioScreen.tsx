'use client'

import Link from 'next/link'
import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState, ErrorState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { errorText, lightTone } from './shared'

type Client = {
  tenant_id: string; slug: string; name: string; status: string; since: string | null; ended_on: string | null; created_by_firm: boolean
  access: 'active' | 'revoked'; headcount: number | null; payroll_period: string | null; payroll_status: string | null
  pending_filings: number | null; next_deadline: string | null; compliance: string | null
}

const EMPTY = { slug: '', name: '', legal_name: '', tax_id: '', admin_name: '', admin_email: '' }

/**
 * EST-1 · EST-2 · Cartera del estudio contable: clientes que lo autorizaron con estado de planilla, declaraciones,
 * próximo vencimiento y semáforo (sin montos); entrar a un cliente abre su organización en otra pestaña con un enlace
 * de un solo uso. El estudio también crea clientes nuevos con las plantillas del país.
 */
export function PartnerPortfolioScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const [clients, setClients] = useState<Client[] | null>(null)
  const [failed, setFailed] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [form, setForm] = useState(EMPTY)
  const [creating, setCreating] = useState(false)

  const load = useCallback(() => {
    setFailed(false)
    api.get<{ data: Client[] }>('/partner/clients').then((r) => setClients(r.data)).catch(() => setFailed(true))
  }, [])
  useEffect(load, [load])

  async function enter(id: string) {
    setError(null)
    try {
      const r = await api.post<{ data: { entry_url: string } }>(`/partner/clients/${id}/enter`, {})
      window.open(r.data.entry_url, '_blank', 'noopener')
    } catch (err) {
      setError(errorText(err, t))
    }
  }

  async function create(e: FormEvent) {
    e.preventDefault()
    setError(null)
    try {
      await api.post('/partner/clients', form)
      setForm(EMPTY)
      setCreating(false)
      load()
    } catch (err) {
      setError(errorText(err, t))
    }
  }

  const field = (key: keyof typeof EMPTY, type = 'text') => (
    <div className="col-md-4" key={key}>
      <label className="form-label" htmlFor={`pc-${key}`}>{t(`partner.f_${key}`)}</label>
      <input id={`pc-${key}`} type={type} className="form-control" value={form[key]} onChange={(e) => setForm((f) => ({ ...f, [key]: e.target.value }))} />
    </div>
  )

  return (
    <>
      <PageHeader title={t('partner.title')} sub={t('partner.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <div className="d-flex gap-2 mb-3">
          <Link className="btn btn-sec btn-sm" href="/estudio-contable/lote">{t('partner.go_batch')}</Link>
          <Link className="btn btn-sec btn-sm" href="/estudio-contable/obligaciones">{t('partner.go_obligations')}</Link>
          {can('partner.clients.create') && <button type="button" className="btn btn-primary btn-sm" onClick={() => setCreating((v) => !v)}>{t('partner.new_client')}</button>}
        </div>
        {error && <Notice tone="error">{error}</Notice>}
        {creating && (
          <section className="card mb-3">
            <form className="card-body row g-2" onSubmit={create} noValidate>
              <h2 className="h6 col-12">{t('partner.new_client')}</h2>
              {field('name')}{field('legal_name')}{field('tax_id')}{field('slug')}{field('admin_name')}{field('admin_email', 'email')}
              <div className="form-text col-12">{t('partner.new_client_help')}</div>
              <div className="col-12"><button type="submit" className="btn btn-primary">{t('partner.create')}</button></div>
            </form>
          </section>
        )}
        {failed && <ErrorState text={t('common.error')} retryLabel={t('common.retry')} onRetry={load} />}
        {clients && clients.length === 0 && <EmptyState title={t('partner.empty_title')} text={t('partner.empty')} />}
        {clients && clients.length > 0 && (
          <div className="table-responsive card">
            <table className="table mb-0">
              <thead>
                <tr>
                  <th scope="col">{t('partner.col_client')}</th>
                  <th scope="col">{t('partner.col_headcount')}</th>
                  <th scope="col">{t('partner.col_payroll')}</th>
                  <th scope="col">{t('partner.col_filings')}</th>
                  <th scope="col">{t('partner.col_deadline')}</th>
                  <th scope="col">{t('partner.col_compliance')}</th>
                  <th scope="col"><span className="visually-hidden">{t('partner.col_actions')}</span></th>
                </tr>
              </thead>
              <tbody>
                {clients.map((c) => (
                  <tr key={c.tenant_id}>
                    <td>
                      <strong>{c.name}</strong>
                      <div className="small text-secondary">{t('partner.since', { date: formatDate(locale, c.since) })}{c.ended_on ? ` · ${t('partner.ended', { date: formatDate(locale, c.ended_on) })}` : ''}</div>
                    </td>
                    <td>{c.headcount ?? '—'}</td>
                    <td>{c.payroll_period ? <>{c.payroll_period} · <StatusBadge tone="in">{t(`partner.pst_${c.payroll_status ?? 'none'}`)}</StatusBadge></> : t('partner.no_payroll')}</td>
                    <td>{c.pending_filings ?? '—'}</td>
                    <td>{c.next_deadline ? formatDate(locale, c.next_deadline) : '—'}</td>
                    <td>{c.access === 'active' ? <StatusBadge tone={lightTone(c.compliance)}>{t(`partner.light_${c.compliance ?? 'none'}`)}</StatusBadge> : <StatusBadge tone="gr">{t('partner.revoked')}</StatusBadge>}</td>
                    <td className="text-end">
                      {c.access === 'active' && can('partner.clients.enter') && <button type="button" className="btn btn-sec btn-sm" onClick={() => void enter(c.tenant_id)}>{t('partner.enter')}</button>}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </main>
    </>
  )
}
