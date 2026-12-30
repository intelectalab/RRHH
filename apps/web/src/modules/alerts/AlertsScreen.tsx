'use client'

import Link from 'next/link'
import { useCallback, useEffect, useState } from 'react'
import { api, ApiRequestError } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formatDate, formatDateTime } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Modal } from '@/ui/components/Modal'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { SkeletonRows } from '@/ui/components/Skeleton'
import { EmptyState, ErrorState } from '@/ui/components/States'
import { StatusBadge, Tag, type StatusTone } from '@/ui/components/Status'
import { Tabs } from '@/ui/components/Tabs'
import { parseThreshold, recordHref, thresholdText, type Alert, type AlertRule, type TurnoverRiskRow } from './alerts'

const SEVERITY_TONE: Record<Alert['severity'], StatusTone> = { critical: 'er', warning: 'wa', info: 'in' }
const RISK_TONE: Record<TurnoverRiskRow['risk_level'], StatusTone> = { high: 'er', medium: 'wa', low: 'ok' }
type UserOption = { id: string; display_name: string }

/**
 * ALE-1 a ALE-4 · Alertas explicadas: bandeja por alcance (la API filtra los registros que cada usuario puede ver),
 * reglas del catálogo con su umbral como parámetro y el riesgo de rotación explicable. Toda alerta muestra por qué se
 * generó y enlaza a sus registros; ninguna acción toca a la persona afectada (RN-ALE-08).
 */
export function AlertsScreen() {
  const { t } = useT()
  const { can } = useSession()
  const [tab, setTab] = useState(can('alerts.alerts.view') ? 'inbox' : 'risk')
  const items = [
    ...(can('alerts.alerts.view') ? [{ id: 'inbox', label: t('alerts.tab_inbox'), content: <AlertInbox /> }] : []),
    ...(can('alerts.rules.view') ? [{ id: 'rules', label: t('alerts.tab_rules'), content: <AlertRules /> }] : []),
    ...(can('analytics.turnover_risk.view') ? [{ id: 'risk', label: t('alerts.tab_risk'), content: <TurnoverRisk /> }] : []),
  ]

  return (
    <>
      <PageHeader title={t('alerts.title')} sub={t('alerts.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <Tabs label={t('alerts.title')} value={tab} onChange={setTab} items={items} />
      </main>
    </>
  )
}

function AlertInbox() {
  const { t, locale } = useT()
  const { can } = useSession()
  const [status, setStatus] = useState('')
  const [rows, setRows] = useState<Alert[] | null>(null)
  const [failed, setFailed] = useState(false)
  const [action, setAction] = useState<{ kind: 'snooze' | 'dismiss' | 'assign'; alert: Alert } | null>(null)
  const [message, setMessage] = useState<{ tone: 'ok' | 'error'; text: string } | null>(null)

  const load = useCallback(() => {
    setFailed(false)
    setRows(null)
    api.get<{ data: Alert[] }>(`/alerts${status ? `?filter[status]=${status}` : ''}`).then((r) => setRows(r.data)).catch(() => setFailed(true))
  }, [status])
  useEffect(load, [load])

  async function run(alert: Alert, path: string, body: Record<string, unknown> = {}) {
    setMessage(null)
    try {
      const r = await api.post<{ data: Alert }>(`/alerts/${alert.id}/${path}`, body)
      setRows((list) => (list ?? []).map((a) => (a.id === alert.id ? r.data : a)))
      setMessage({ tone: 'ok', text: t('alerts.done') })
      setAction(null)
    } catch (err) {
      setMessage({ tone: 'error', text: err instanceof ApiRequestError ? err.message : t('alerts.error') })
    }
  }

  if (failed) return <ErrorState text={t('alerts.error')} onRetry={load} retryLabel={t('common.retry')} />

  return (
    <>
      <div className="d-flex gap-2 align-items-end mb-3 flex-wrap">
        <div>
          <label className="form-label" htmlFor="al-status">{t('alerts.filter_status')}</label>
          <select id="al-status" className="form-select" value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">{t('alerts.status_active')}</option>
            {(['resolved', 'dismissed'] as const).map((s) => <option key={s} value={s}>{t(`alerts.status_${s}`)}</option>)}
          </select>
        </div>
      </div>
      {message && <Notice tone={message.tone === 'ok' ? 'ok' : 'error'} onDismiss={() => setMessage(null)}>{message.text}</Notice>}
      {!rows ? <SkeletonRows /> : rows.length === 0 ? <EmptyState title={t('alerts.empty_title')} text={t('alerts.empty_text')} /> : (
        <ul className="list-unstyled d-grid gap-3">
          {rows.map((a) => (
            <li key={a.id} className="card p-3">
              <div className="d-flex justify-content-between gap-2 flex-wrap">
                <div className="d-flex gap-2 align-items-center flex-wrap">
                  <StatusBadge tone={SEVERITY_TONE[a.severity]}>{t(`alerts.severity_${a.severity}`)}</StatusBadge>
                  <b>{a.title}</b>
                  {a.is_estimate && <Tag tone="pe">{t('alerts.estimate')}</Tag>}
                </div>
                <span className="small text-secondary">{t(`alerts.status_${a.status}`)} · {formatDate(locale, a.raised_at)}</span>
              </div>
              <p className="mt-2 mb-2">{a.explanation}</p>
              {a.factors.items.length > 0 && (
                <p className="small text-secondary mb-2">{a.factors.items.map((f) => `${t(`alerts.factor_${f.code}`)}: ${f.value}`).join(' · ')}</p>
              )}
              <div className="small mb-2">
                <span className="text-secondary">{t('alerts.records')}: </span>
                {a.records.map((r) => {
                  const href = recordHref(r)
                  return href ? <Link key={`${r.type}-${r.id}`} href={href} className="me-2">{r.label}</Link> : <span key={`${r.type}-${r.id}`} className="me-2">{r.label}</span>
                })}
                {a.records_partial && <span className="text-secondary">{t('alerts.records_partial')}</span>}
              </div>
              {a.assigned_to_name && <p className="small mb-1">{t('alerts.assigned_to', { name: a.assigned_to_name })}</p>}
              {a.snoozed_until && <p className="small mb-1">{t('alerts.snoozed_until', { date: formatDate(locale, a.snoozed_until) })}</p>}
              {a.dismiss_reason && <p className="small mb-1">{t('alerts.dismissed_because', { reason: a.dismiss_reason })}</p>}
              {a.resolution === 'automatic' && <p className="small mb-1">{t('alerts.auto_resolved')}</p>}
              <div className="d-flex gap-2 flex-wrap mt-2">
                {a.allowed_actions.includes('assign') && can('alerts.alerts.assign') && <button type="button" className="btn btn-sec btn-sm" onClick={() => setAction({ kind: 'assign', alert: a })}>{t('alerts.assign')}</button>}
                {a.allowed_actions.includes('snooze') && can('alerts.alerts.snooze') && <button type="button" className="btn btn-sec btn-sm" onClick={() => setAction({ kind: 'snooze', alert: a })}>{t('alerts.snooze')}</button>}
                {a.allowed_actions.includes('resolve') && can('alerts.alerts.resolve') && <button type="button" className="btn btn-sec btn-sm" onClick={() => void run(a, 'resolve')}>{t('alerts.resolve')}</button>}
                {a.allowed_actions.includes('dismiss') && can('alerts.alerts.dismiss') && <button type="button" className="btn btn-sec btn-sm" onClick={() => setAction({ kind: 'dismiss', alert: a })}>{t('alerts.dismiss')}</button>}
                <span className="small text-secondary ms-auto align-self-center">{t('alerts.useful_q')}</span>
                <button type="button" className="btn btn-sec btn-sm" aria-pressed={a.feedback_useful === true} onClick={() => void run(a, 'feedback', { useful: true })}>{t('alerts.useful_yes')}</button>
                <button type="button" className="btn btn-sec btn-sm" aria-pressed={a.feedback_useful === false} onClick={() => void run(a, 'feedback', { useful: false })}>{t('alerts.useful_no')}</button>
              </div>
            </li>
          ))}
        </ul>
      )}
      {action && <ActionModal kind={action.kind} alert={action.alert} onClose={() => setAction(null)} onSubmit={(body) => void run(action.alert, action.kind, body)} />}
    </>
  )
}

function ActionModal({ kind, alert, onClose, onSubmit }: { kind: 'snooze' | 'dismiss' | 'assign'; alert: Alert; onClose: () => void; onSubmit: (body: Record<string, unknown>) => void }) {
  const { t } = useT()
  const [days, setDays] = useState('7')
  const [reason, setReason] = useState('')
  const [userId, setUserId] = useState('')
  const [users, setUsers] = useState<UserOption[]>([])
  useEffect(() => {
    if (kind === 'assign') api.get<{ data: UserOption[] }>('/users?per_page=100').then((r) => setUsers(r.data)).catch(loadFailed(() => setUsers([])))
  }, [kind])
  const valid = kind === 'snooze' ? days !== '' : kind === 'dismiss' ? reason.trim().length >= 5 : userId !== ''
  const body = kind === 'snooze' ? { days: Number(days) } : kind === 'dismiss' ? { reason: reason.trim() } : { user_id: userId }

  return (
    <Modal title={t(`alerts.${kind}_title`)} onClose={onClose} size="s"
      footer={<><button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button><button type="button" className="btn btn-primary" disabled={!valid} onClick={() => onSubmit(body)}>{t(`alerts.${kind}`)}</button></>}>
      <p className="small text-secondary">{alert.title}</p>
      {kind === 'snooze' && (
        <>
          <label className="form-label" htmlFor="al-days">{t('alerts.snooze_days')}</label>
          <select id="al-days" className="form-select" value={days} onChange={(e) => setDays(e.target.value)}>
            {['1', '3', '7', '14', '30'].map((d) => <option key={d} value={d}>{t('alerts.days', { n: d })}</option>)}
          </select>
          <p className="small text-secondary mt-2">{t('alerts.snooze_rule', { n: alert.snooze_count })}</p>
        </>
      )}
      {kind === 'dismiss' && (
        <>
          <label className="form-label" htmlFor="al-reason">{t('alerts.dismiss_reason')}</label>
          <textarea id="al-reason" className="form-control" rows={3} minLength={5} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} />
        </>
      )}
      {kind === 'assign' && (
        <>
          <label className="form-label" htmlFor="al-user">{t('alerts.assign_to')}</label>
          <select id="al-user" className="form-select" value={userId} onChange={(e) => setUserId(e.target.value)}>
            <option value="">{t('alerts.choose')}</option>
            {users.map((u) => <option key={u.id} value={u.id}>{u.display_name}</option>)}
          </select>
        </>
      )}
    </Modal>
  )
}

function AlertRules() {
  const { t, locale } = useT()
  const { can } = useSession()
  const [rows, setRows] = useState<AlertRule[] | null>(null)
  const [failed, setFailed] = useState(false)
  const [message, setMessage] = useState<{ tone: 'ok' | 'error'; text: string } | null>(null)
  const [editing, setEditing] = useState<AlertRule | null>(null)

  const load = useCallback(() => {
    setFailed(false)
    api.get<{ data: AlertRule[] }>('/alert-rules').then((r) => setRows(r.data)).catch(() => setFailed(true))
  }, [])
  useEffect(load, [load])

  async function toggle(rule: AlertRule) {
    try {
      const r = await api.post<{ data: AlertRule }>(`/alert-rules/${rule.id}/${rule.status === 'active' ? 'pause' : 'resume'}`)
      setRows((list) => (list ?? []).map((x) => (x.id === rule.id ? r.data : x)))
    } catch (err) {
      setMessage({ tone: 'error', text: err instanceof ApiRequestError ? err.message : t('alerts.error') })
    }
  }

  async function evaluate() {
    setMessage(null)
    try {
      const r = await api.post<{ data: { raised: number; updated: number; resolved: number } }>('/alert-rules/evaluate')
      setMessage({ tone: 'ok', text: t('alerts.evaluated', { raised: r.data.raised, updated: r.data.updated, resolved: r.data.resolved }) })
      load()
    } catch (err) {
      setMessage({ tone: 'error', text: err instanceof ApiRequestError ? err.message : t('alerts.error') })
    }
  }

  if (failed) return <ErrorState text={t('alerts.error')} onRetry={load} retryLabel={t('common.retry')} />
  if (!rows) return <SkeletonRows />

  return (
    <>
      <p className="text-secondary small">{t('alerts.rules_intro')}</p>
      {can('alerts.rules.update') && <button type="button" className="btn btn-sec btn-sm mb-3" onClick={() => void evaluate()}>{t('alerts.evaluate_now')}</button>}
      {message && <Notice tone={message.tone === 'ok' ? 'ok' : 'error'} onDismiss={() => setMessage(null)}>{message.text}</Notice>}
      <div className="table-responsive">
        <table className="table">
          <thead><tr><th>{t('alerts.rule')}</th><th>{t('alerts.severity')}</th><th>{t('alerts.threshold')}</th><th>{t('alerts.rule_status')}</th><th>{t('alerts.last_evaluated')}</th><th /></tr></thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.id}>
                <td data-label={t('alerts.rule')}><b>{r.name}</b>{r.is_estimate && <> <Tag tone="pe">{t('alerts.estimate')}</Tag></>}<div className="small text-secondary">{r.description}</div></td>
                <td data-label={t('alerts.severity')}>{t(`alerts.severity_${r.severity}`)}</td>
                <td data-label={t('alerts.threshold')}>{r.threshold ? thresholdText(r.threshold) : '—'}</td>
                <td data-label={t('alerts.rule_status')}><StatusBadge tone={r.status === 'active' ? 'ok' : 'gr'}>{t(`alerts.rule_${r.status}`)}</StatusBadge></td>
                <td data-label={t('alerts.last_evaluated')}>{r.last_evaluated_at ? formatDateTime(locale, r.last_evaluated_at) : '—'}</td>
                <td className="text-end">
                  {can('alerts.rules.update') && <button type="button" className="btn btn-sec btn-sm me-1" onClick={() => setEditing(r)}>{t('alerts.edit')}</button>}
                  {can(r.status === 'active' ? 'alerts.rules.pause' : 'alerts.rules.resume') && (
                    <button type="button" className="btn btn-sec btn-sm" onClick={() => void toggle(r)}>{t(r.status === 'active' ? 'alerts.pause' : 'alerts.resume')}</button>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      {editing && <RuleModal rule={editing} onClose={() => setEditing(null)} onSaved={(r) => { setRows((list) => (list ?? []).map((x) => (x.id === r.id ? r : x))); setEditing(null) }} />}
    </>
  )
}

function RuleModal({ rule, onClose, onSaved }: { rule: AlertRule; onClose: () => void; onSaved: (r: AlertRule) => void }) {
  const { t } = useT()
  const [severity, setSeverity] = useState(rule.severity)
  const [threshold, setThreshold] = useState(thresholdText(rule.threshold))
  const [error, setError] = useState<string | null>(null)
  const parsed = rule.threshold ? parseThreshold(threshold, rule.threshold) : null

  async function save() {
    setError(null)
    try {
      const r = await api.request<{ data: AlertRule }>(`/alert-rules/${rule.id}`, 'PATCH', { severity, ...(rule.threshold && parsed !== null ? { threshold: parsed } : {}) })
      onSaved(r.data)
    } catch (err) {
      setError(err instanceof ApiRequestError ? err.message : t('alerts.error'))
    }
  }

  return (
    <Modal title={rule.name} onClose={onClose} size="s"
      footer={<><button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button><button type="button" className="btn btn-primary" disabled={!!rule.threshold && parsed === null} onClick={() => void save()}>{t('alerts.save')}</button></>}>
      {error && <Notice tone="error">{error}</Notice>}
      <label className="form-label" htmlFor="ar-sev">{t('alerts.severity')}</label>
      <select id="ar-sev" className="form-select mb-3" value={severity} onChange={(e) => setSeverity(e.target.value as AlertRule['severity'])}>
        {(['info', 'warning', 'critical'] as const).map((s) => <option key={s} value={s}>{t(`alerts.severity_${s}`)}</option>)}
      </select>
      {rule.threshold && (
        <>
          <label className="form-label" htmlFor="ar-thr">{t('alerts.threshold')}</label>
          <input id="ar-thr" className="form-control" value={threshold} onChange={(e) => setThreshold(e.target.value)} />
          <p className="small text-secondary mt-1">{t('alerts.threshold_hint', { code: rule.threshold_parameter_code ?? '' })}</p>
        </>
      )}
    </Modal>
  )
}

function TurnoverRisk() {
  const { t, locale } = useT()
  const [rows, setRows] = useState<TurnoverRiskRow[] | null>(null)
  const [weights, setWeights] = useState<Record<string, number>>({})
  const [blocked, setBlocked] = useState(false)
  const [failed, setFailed] = useState(false)

  const load = useCallback(() => {
    setFailed(false)
    setBlocked(false)
    api.get<{ data: TurnoverRiskRow[]; meta: { weights: Record<string, number> } }>('/analytics/turnover-risk')
      .then((r) => { setRows(r.data); setWeights(r.meta.weights) })
      .catch((err) => (err instanceof ApiRequestError && err.code === 'impact_assessment_required' ? setBlocked(true) : setFailed(true)))
  }, [])
  useEffect(load, [load])

  if (blocked) return <Notice tone="warn">{t('alerts.risk_assessment_required')}</Notice>
  if (failed) return <ErrorState text={t('alerts.error')} onRetry={load} retryLabel={t('common.retry')} />
  if (!rows) return <SkeletonRows />

  return (
    <>
      <Notice tone="info">{t('alerts.risk_notice')}</Notice>
      <p className="small text-secondary">{t('alerts.risk_weights')}: {Object.entries(weights).map(([k, w]) => `${t(`alerts.risk_factor_${k}`)} ${w}`).join(' · ')}</p>
      {rows.length === 0 ? <EmptyState title={t('alerts.risk_empty_title')} text={t('alerts.risk_empty_text')} /> : (
        <div className="table-responsive">
          <table className="table">
            <thead><tr><th>{t('alerts.risk_person')}</th><th>{t('alerts.risk_level')}</th><th>{t('alerts.risk_factors')}</th><th>{t('alerts.risk_date')}</th></tr></thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.employment_id}>
                  <td data-label={t('alerts.risk_person')}><Link href={`/personas/colaboradores/${r.employment_id}`}>{r.employee_name}</Link><div className="small text-secondary">{r.org_unit_name ?? ''}</div></td>
                  <td data-label={t('alerts.risk_level')}><StatusBadge tone={RISK_TONE[r.risk_level]}>{t(`alerts.risk_${r.risk_level}`)}</StatusBadge> <Tag tone="pe">{t('alerts.estimate')}</Tag></td>
                  <td data-label={t('alerts.risk_factors')}>
                    <div className="small">{r.explanation}</div>
                    <div className="small text-secondary">{r.factors.map((f) => `${f.label}: ${t('alerts.risk_weight', { w: f.weight })}`).join(' · ')}</div>
                  </td>
                  <td data-label={t('alerts.risk_date')}>{formatDate(locale, r.computed_on)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  )
}
