'use client'

import { useSearchParams } from 'next/navigation'
import { useCallback, useEffect, useState } from 'react'
import { api, ApiRequestError } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { ticketTone } from '@/modules/selfservice/portal'
import { TicketDetail } from '@/modules/selfservice/TicketDetail'
import type { SlaState, Ticket, TicketCategory } from '@/modules/selfservice/types'
import { useSession } from '@/modules/session/SessionProvider'
import { CategoryHelpdeskFields, KbCategoriesPanel, QueuesPanel, ReportPanel, SlaPanel, TemplatesPanel, WorkloadPanel, type Queue } from './helpdesk'
import { Card } from '@/ui/components/Card'
import { Modal } from '@/ui/components/Modal'
import { PageHeader } from '@/ui/components/PageHeader'
import { SkeletonBlock } from '@/ui/components/Skeleton'
import { EmptyState, ErrorState } from '@/ui/components/States'
import { StatusBadge, Tag } from '@/ui/components/Status'
import { Tabs } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'

const VIEWS = { open: 'new,in_progress,waiting_info', resolved: 'resolved', closed: 'closed' } as const
type View = keyof typeof VIEWS | 'mine'

/**
 * ESS-5 · Solicitudes a RRHH: la bandeja de quien atiende (abiertas, asignadas a mí, resueltas y cerradas)
 * con el detalle y sus acciones, y la configuración de los tipos de solicitud (helpdesk.settings.update).
 * HSD-1 a HSD-7 · Con la mesa de ayuda: filtros por cola y SLA, colas, políticas de SLA, respuestas predefinidas,
 * categorías de la base de conocimiento, carga por agente y reportes.
 */
export function TicketsAdminScreen() {
  const { t, locale } = useT()
  const params = useSearchParams()
  const { toast, node: toastNode } = useToast()
  const [tab, setTab] = useState('tickets')
  const [view, setView] = useState<View>('open')
  const [rows, setRows] = useState<Ticket[] | null>(null)
  const { can } = useSession()
  const [meta, setMeta] = useState<{ can_manage_categories: boolean; is_staff: boolean; helpdesk_enabled?: boolean } | null>(null)
  const [queueFilter, setQueueFilter] = useState('')
  const [slaFilter, setSlaFilter] = useState<'' | 'breached' | 'at_risk' | 'paused'>('')
  const [queues, setQueues] = useState<Queue[]>([])
  const [categories, setCategories] = useState<TicketCategory[] | null>(null)
  const [failed, setFailed] = useState(false)
  const [open, setOpen] = useState<Ticket | null>(null)
  const [editing, setEditing] = useState<Partial<TicketCategory> | null>(null)
  const [busy, setBusy] = useState(false)

  const load = useCallback(async () => {
    try {
      const q = (view === 'mine' ? '?filter[assigned_to_me]=true' : `?filter[status]=${VIEWS[view]}`)
        + (queueFilter ? `&filter[queue_id]=${queueFilter}` : '') + (slaFilter ? `&filter[sla]=${slaFilter}` : '')
      const res = await api.get<{ data: Ticket[]; meta: { can_manage_categories: boolean; is_staff: boolean; helpdesk_enabled?: boolean } }>(`/tickets${q}`)
      setRows(res.data)
      setMeta(res.meta)
      if (res.meta.can_manage_categories) {
        setCategories((await api.get<{ data: TicketCategory[] }>('/ticket-categories?include_archived=true')).data)
      }
      setFailed(false)
    } catch {
      setFailed(true)
    }
  }, [view, queueFilter, slaFilter])

  const helpdesk = Boolean(meta?.helpdesk_enabled)
  useEffect(() => {
    if (helpdesk && can('helpdesk.tickets.update')) api.get<{ data: Queue[] }>('/ticket-queues').then((r) => setQueues(r.data)).catch(loadFailed())
  }, [helpdesk, can])

  useEffect(() => { void load() }, [load])

  const openTicket = useCallback(async (id: string) => {
    try {
      setOpen((await api.get<{ data: Ticket }>(`/tickets/${id}`)).data)
    } catch (e) {
      toast(e instanceof ApiRequestError ? e.message : t('common.error'), 'error')
    }
  }, [toast, t])

  const deepLink = params?.get('id') ?? null
  useEffect(() => { if (deepLink) void openTicket(deepLink) }, [deepLink, openTicket])

  async function saveCategory(e: React.FormEvent) {
    e.preventDefault()
    if (!editing) return
    setBusy(true)
    try {
      const base = { name: editing.name, description: editing.description ?? null, requires_attachment: Boolean(editing.requires_attachment), is_confidential: Boolean(editing.is_confidential) }
      const body = helpdesk
        ? { ...base, ticket_queue_id: editing.ticket_queue_id ?? null, sla_policy_id: editing.sla_policy_id ?? null, default_priority: editing.default_priority ?? 'normal', form: editing.form ?? [] }
        : base
      if (editing.id) await api.request(`/ticket-categories/${editing.id}`, 'PATCH', body)
      else await api.post('/ticket-categories', { ...body, code: editing.code })
      setEditing(null)
      toast(t('tickets.category_saved'))
      await load()
    } catch (err) {
      toast(err instanceof ApiRequestError ? err.message : t('common.error'), 'error')
    } finally {
      setBusy(false)
    }
  }

  async function toggle(c: TicketCategory) {
    try {
      await api.request(`/ticket-categories/${c.id}`, 'PATCH', { status: c.status === 'active' ? 'archived' : 'active' })
      await load()
    } catch (err) {
      toast(err instanceof ApiRequestError ? err.message : t('common.error'), 'error')
    }
  }

  const list = (
    <>
      <div className="chips mb-3" role="group" aria-label={t('tickets.filter')}>
        {(['open', 'mine', 'resolved', 'closed'] as View[]).map((v) => (
          <button key={v} type="button" className={`chip${view === v ? ' on' : ''}`} aria-pressed={view === v} onClick={() => setView(v)}>{t(`tickets.view_${v}`)}</button>
        ))}
      </div>
      {helpdesk && (
        <div className="d-flex gap-2 mb-3">
          {queues.length > 0 && (
            <select className="form-select" aria-label={t('hsd.queue')} value={queueFilter} onChange={(e) => setQueueFilter(e.target.value)}>
              <option value="">{t('hsd.all_queues')}</option>
              {queues.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
            </select>
          )}
          <select className="form-select" aria-label={t('hsd.sla')} value={slaFilter} onChange={(e) => setSlaFilter(e.target.value as typeof slaFilter)}>
            <option value="">{t('hsd.sla_any')}</option>
            {(['breached', 'at_risk', 'paused'] as SlaState[]).map((s) => <option key={s} value={s}>{t(`hsd.sla_${s}`)}</option>)}
          </select>
        </div>
      )}
      {!rows ? <SkeletonBlock height={240} /> : rows.length === 0 ? <EmptyState title={t('tickets.admin_empty_title')} text={t('tickets.admin_empty_text')} /> : (
        <Card flush>
          <table className="table">
            <thead><tr>
              <th>{t('tickets.number')}</th><th>{t('tickets.subject')}</th><th>{t('tickets.requester')}</th>
              {helpdesk && <th>{t('hsd.queue')}</th>}<th>{t('tickets.assignee')}</th><th>{t('tickets.state')}</th><th>{t('tickets.created')}</th>
            </tr></thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.id}>
                  <td><button type="button" className="btn btn-ter btn-sm" onClick={() => void openTicket(r.id)}>{r.number}</button></td>
                  <td>{r.subject}<span className="sub2"> · {r.category_name}</span></td>
                  <td>{r.person_name ?? r.requester_name ?? '—'}</td>
                  {helpdesk && <td>{r.queue_name ?? '—'}</td>}
                  <td>{r.assignee_name ?? t('tickets.unassigned')}</td>
                  <td>
                    <StatusBadge tone={ticketTone(r.status)}>{t(`tickets.status_${r.status}`)}</StatusBadge>{' '}
                    {r.overdue && <StatusBadge tone="er">{t('tickets.overdue')}</StatusBadge>}
                    {helpdesk && (r.sla_state === 'at_risk' || r.sla_state === 'breached') && !r.overdue && <StatusBadge tone={r.sla_state === 'breached' ? 'er' : 'wa'}>{t(`hsd.sla_${r.sla_state}`)}</StatusBadge>}
                  </td>
                  <td>{formatDate(locale, r.created_at)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </Card>
      )}
    </>
  )

  const types = (
    <Card title={t('tickets.categories')} actions={<button type="button" className="btn btn-primary btn-sm" onClick={() => setEditing({ code: '', name: '', requires_attachment: false, is_confidential: false })}>{t('tickets.new_category')}</button>}>
      {!categories ? <SkeletonBlock height={160} /> : (
        <ul className="portal-list">
          {categories.map((c) => (
            <li key={c.id}>
              <div className="portal-link">
                <b>{c.name}</b>
                {c.description && <span className="sub2">{c.description}</span>}
                <span>
                  {c.requires_attachment && <Tag>{t('tickets.requires_attachment')}</Tag>}{' '}
                  {c.ticket_queue_name && <Tag tone="in">{c.ticket_queue_name}</Tag>}{' '}
                  {c.sla_policy_name && <Tag tone="oc">{c.sla_policy_name}</Tag>}{' '}
                  {(c.form ?? []).length > 0 && <Tag>{t('hsd.fields_count', { n: (c.form ?? []).length })}</Tag>}{' '}
                  {c.is_confidential && <Tag tone="pe">{t('tickets.confidential')}</Tag>}{' '}
                  {c.status === 'archived' && <Tag tone="gr">{t('tickets.archived')}</Tag>}
                </span>
              </div>
              <span>
                <button type="button" className="btn btn-ter btn-sm" onClick={() => setEditing(c)}>{t('common.edit')}</button>{' '}
                <button type="button" className="btn btn-ter btn-sm" onClick={() => void toggle(c)}>{c.status === 'active' ? t('tickets.archive') : t('tickets.restore')}</button>
              </span>
            </li>
          ))}
        </ul>
      )}
    </Card>
  )

  const settings = helpdesk && can('helpdesk.settings.update')
  const tabs = [
    { id: 'tickets', label: t('tickets.tab_inbox'), content: list },
    ...(meta?.can_manage_categories ? [{ id: 'types', label: t('tickets.categories'), content: types }] : []),
    ...(settings ? [
      { id: 'queues', label: t('hsd.queues'), content: <QueuesPanel toast={toast} /> },
      { id: 'sla', label: t('hsd.sla'), content: <SlaPanel toast={toast} /> },
      { id: 'templates', label: t('hsd.templates'), content: <TemplatesPanel toast={toast} /> },
      { id: 'kb', label: t('hsd.kb'), content: <KbCategoriesPanel toast={toast} /> },
    ] : []),
    ...(helpdesk && can('helpdesk.tickets.assign') ? [{ id: 'workload', label: t('hsd.workload'), content: <WorkloadPanel /> }] : []),
    ...(helpdesk && can('helpdesk.settings.update') ? [{ id: 'report', label: t('hsd.report'), content: <ReportPanel /> }] : []),
  ]

  return (
    <>
      <PageHeader title={t('tickets.admin_title')} sub={t('tickets.admin_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {failed ? <ErrorState text={t('common.load_error')} retryLabel={t('common.retry')} onRetry={() => void load()} />
          : tabs.length > 1 ? <Tabs items={tabs} value={tab} onChange={setTab} label={t('tickets.admin_title')} /> : list}
      </main>
      {open && <TicketDetail ticket={open} staff helpdesk={helpdesk} toast={toast} onClose={() => setOpen(null)} onChange={(tk) => { setOpen(tk); void load() }} />}
      {editing && (
        <Modal title={editing.id ? t('tickets.edit_category') : t('tickets.new_category')} onClose={() => setEditing(null)} footer={
          <>
            <button type="button" className="btn btn-sec" onClick={() => setEditing(null)}>{t('common.cancel')}</button>
            <button type="submit" form="form-category" className="btn btn-primary" disabled={busy || !editing.name?.trim() || (!editing.id && !editing.code?.trim())}>{t('common.save')}</button>
          </>
        }>
          <form id="form-category" onSubmit={(e) => void saveCategory(e)}>
            {!editing.id && (
              <>
                <label className="form-label" htmlFor="cat-code">{t('tickets.code')}</label>
                <input id="cat-code" className="form-control" required pattern="[a-z0-9_]+" maxLength={40} value={editing.code ?? ''} onChange={(e) => setEditing((c) => ({ ...c, code: e.target.value }))} />
              </>
            )}
            <label className="form-label mt-2" htmlFor="cat-name">{t('tickets.name')}</label>
            <input id="cat-name" className="form-control" required maxLength={120} value={editing.name ?? ''} onChange={(e) => setEditing((c) => ({ ...c, name: e.target.value }))} />
            <label className="form-label mt-2" htmlFor="cat-desc">{t('tickets.description')}</label>
            <input id="cat-desc" className="form-control" maxLength={500} value={editing.description ?? ''} onChange={(e) => setEditing((c) => ({ ...c, description: e.target.value }))} />
            <label className="form-check mt-2">
              <input type="checkbox" className="form-check-input" checked={Boolean(editing.requires_attachment)} onChange={(e) => setEditing((c) => ({ ...c, requires_attachment: e.target.checked }))} />{' '}
              {t('tickets.requires_attachment')}
            </label>
            <label className="form-check">
              <input type="checkbox" className="form-check-input" checked={Boolean(editing.is_confidential)} onChange={(e) => setEditing((c) => ({ ...c, is_confidential: e.target.checked }))} />{' '}
              {t('tickets.confidential')}
            </label>
            {helpdesk && <CategoryHelpdeskFields value={editing} onChange={setEditing} />}
          </form>
        </Modal>
      )}
      {toastNode}
    </>
  )
}
