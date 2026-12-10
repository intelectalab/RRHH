'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate, localToday } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { EmptyState } from '@/ui/components/States'
import { Tag } from '@/ui/components/Status'
import type { Celebration, CelebrationPreference, CelebrationTemplate } from './types'

/**
 * CIN-4 · Cumpleaños y aniversarios de los próximos días. El servidor decide quién aparece: el cumpleaños solo si la
 * persona lo permite (y sin el año), el aniversario con los años cumplidos en la empresa. Cada persona elige aquí si
 * muestra su cumpleaños; RRHH ajusta las plantillas de las publicaciones automáticas.
 */
export function CelebrationsTab({ onError, onDone }: { onError: (e: unknown) => void; onDone: (msg: string) => void }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [items, setItems] = useState<Celebration[] | null>(null)
  const [pref, setPref] = useState<CelebrationPreference | null>(null)
  const [templates, setTemplates] = useState<CelebrationTemplate[]>([])
  const editTemplates = can('engagement.announcements.update')

  const load = useCallback(async () => {
    try {
      // Sin rango, la API devuelve los próximos 30 días desde hoy.
      setItems((await api.get<{ data: Celebration[] }>(`/celebrations?from=${localToday()}`)).data)
      setPref((await api.get<{ data: CelebrationPreference }>('/me/celebration-preferences')).data)
      if (editTemplates) setTemplates((await api.get<{ data: CelebrationTemplate[] }>('/celebration-templates')).data)
    } catch (e) { onError(e) }
  }, [editTemplates, onError])

  useEffect(() => { void load() }, [load])

  const savePref = async (show: boolean) => {
    try {
      setPref((await api.request<{ data: CelebrationPreference }>('/me/celebration-preferences', 'PUT', { show_birthday: show })).data)
      onDone(t('cin.cel_pref_saved'))
      await load()
    } catch (e) { onError(e) }
  }

  const saveTemplate = async (tpl: CelebrationTemplate) => {
    try {
      await api.request(`/celebration-templates/${tpl.id}`, 'PUT', { title_template: tpl.title_template, body_template: tpl.body_template, is_active: tpl.is_active })
      onDone(t('cin.cel_template_saved'))
    } catch (e) { onError(e) }
  }

  const edit = (id: string, patch: Partial<CelebrationTemplate>) => setTemplates((prev) => prev.map((x) => (x.id === id ? { ...x, ...patch } : x)))

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {pref && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('cin.cel_pref_title')}</h2>
          {pref.organization_hides_birthdays ? <p className="sub2">{t('cin.cel_pref_org_hides')}</p> : (
            <label style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
              <input type="checkbox" checked={pref.show_birthday} onChange={(e) => void savePref(e.target.checked)} />
              {t('cin.cel_pref_show')}
            </label>
          )}
          <p className="sub2">{t('cin.cel_pref_hint')}</p>
        </section>
      )}

      {items !== null && items.length === 0 && <EmptyState title={t('cin.cel_empty_title')} text={t('cin.cel_empty_text')} />}
      {items !== null && items.length > 0 && (
        <table className="table">
          <thead><tr><th>{t('cin.cel_date')}</th><th>{t('cin.cel_person')}</th><th>{t('cin.cel_kind')}</th></tr></thead>
          <tbody>
            {items.map((c) => (
              <tr key={`${c.kind}-${c.employment_id}-${c.date}`}>
                <td>{formatDate(locale, c.date)}</td>
                <td>{c.name}{c.legal_entity_name && <div className="sub2">{c.legal_entity_name}</div>}</td>
                <td>{c.kind === 'birthday' ? <Tag tone="pe">{t('cin.cel_birthday')}</Tag> : <Tag tone="in">{t('cin.cel_anniversary', { n: c.years ?? 0 })}</Tag>}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}

      {editTemplates && templates.length > 0 && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 12 }}>
          <h2>{t('cin.cel_templates')}</h2>
          <p className="sub2">{t('cin.cel_templates_hint', { vars: templates[0]?.variables.join(', ') ?? '' })}</p>
          {templates.map((tpl) => (
            <fieldset key={tpl.id} style={{ border: 0, padding: 0, display: 'grid', gap: 6 }}>
              <legend className="form-label">{t(tpl.kind === 'birthday' ? 'cin.cel_birthday' : 'cin.cel_anniversary_tpl')}</legend>
              <label className="form-label" htmlFor={`tpl-t-${tpl.id}`}>{t('cin.field_title')}</label>
              <input id={`tpl-t-${tpl.id}`} className="form-control" value={tpl.title_template} onChange={(e) => edit(tpl.id, { title_template: e.target.value })} />
              <label className="form-label" htmlFor={`tpl-b-${tpl.id}`}>{t('cin.field_body')}</label>
              <textarea id={`tpl-b-${tpl.id}`} className="form-control" rows={2} value={tpl.body_template} onChange={(e) => edit(tpl.id, { body_template: e.target.value })} />
              <label style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
                <input type="checkbox" checked={tpl.is_active} onChange={(e) => edit(tpl.id, { is_active: e.target.checked })} />{t('cin.cel_template_active')}
              </label>
              <div><button type="button" className="btn btn-sec" onClick={() => void saveTemplate(tpl)}>{t('cin.save')}</button></div>
            </fieldset>
          ))}
        </section>
      )}
    </div>
  )
}
