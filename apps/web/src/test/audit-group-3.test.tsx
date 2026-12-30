import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it, vi } from 'vitest'
import { fieldLabel } from '@/modules/audit/labels'
import { translate } from '@/lib/i18n'
import { answerDialog, ask, askConfirm, askText, cancelDialogs, checkField, currentDialog, type AskField } from '@/ui/dialogs'
import en from '../../messages/en.json'
import es from '../../messages/es.json'
import pt from '../../messages/pt.json'

const SRC = join(__dirname, '..')
const files = (dir: string): string[] => readdirSync(dir).flatMap((n) => {
  const p = join(dir, n)
  if (statSync(p).isDirectory()) return n === 'test' ? [] : files(p)
  return /\.tsx?$/.test(n) ? [p] : []
})
const answer = (v: Record<string, string> | null) => answerDialog(currentDialog()?.id ?? -1, v)

describe('P-13 · sin ventanas del navegador', () => {
  it('ninguna pantalla usa window.prompt, confirm ni alert', () => {
    const found = files(SRC).filter((f) => /\bwindow\.(prompt|confirm|alert)\(|(?<![\w.])(prompt|confirm|alert)\(\s*(t\(|`|')/.test(readFileSync(f, 'utf8')))
    expect(found.map((f) => f.slice(SRC.length))).toEqual([])
  })

  it('ningún campo de texto pide el código interno de una persona, postulación, unidad, plantilla o documento', () => {
    const raw = /<input(?![^>]*type="(?:radio|checkbox|hidden)")[^>]*value=\{[\w.?[\]]*(?:employment_id|application_id|template_id|org_unit_id|person_id|document_id|interviewer_ids)\}/
    expect(files(SRC).filter((f) => raw.test(readFileSync(f, 'utf8'))).map((f) => f.slice(SRC.length))).toEqual([])
  })

  it('ningún texto pide un formato de fecha escrito a mano ni un identificador interno', () => {
    for (const m of [es, en, pt]) {
      const text = JSON.stringify({ ...m, ask: {} })
      expect(text).not.toMatch(/\((AAAA-MM-DD|YYYY-MM-DD|AAAAMM|YYYYMM)\)/)
      expect(text).not.toMatch(/\((id|identificador|identifier)\)"/)
      expect(text).not.toMatch(/\((Cancelar|Cancel) =/)
    }
  })
})

describe('P-13 · preguntas de la aplicación', () => {
  it('cancelar devuelve null y no un texto vacío', async () => {
    const p = askText('Motivo')
    answer(null)
    expect(await p).toBeNull()
    const c = askConfirm('¿Seguro?')
    answer(null)
    expect(await c).toBe(false)
  })

  it('responder entrega el valor y las preguntas van una detrás de otra', async () => {
    const first = askText('Motivo')
    const second = ask({ title: 'Pago', fields: [{ name: 'paid_on', label: 'Fecha', type: 'date' }] })
    expect(currentDialog()?.title).toBe('Motivo')
    answer({ value: 'Cambio de plan' })
    expect(await first).toBe('Cambio de plan')
    expect(currentDialog()?.title).toBe('Pago')
    answer({ paid_on: '2026-12-30' })
    expect(await second).toEqual({ paid_on: '2026-12-30' })
    expect(currentDialog()).toBeNull()
  })

  it('cambiar de pantalla cancela lo pendiente', async () => {
    const all = Promise.all([askText('Uno'), askConfirm('Dos')])
    cancelDialogs()
    expect(await all).toEqual([null, false])
  })

  it('valida cada tipo de dato antes de enviarlo', () => {
    const f = (type: AskField['type'], extra: Partial<AskField> = {}): AskField => ({ name: 'x', label: 'X', type, ...extra })
    expect(checkField(f('text'), '  ')).toEqual({ value: '', problem: 'required' })
    expect(checkField(f('text', { optional: true }), ' ')).toEqual({ value: '', problem: null })
    expect(checkField(f('money'), '1,250.50')).toEqual({ value: '1250.50', problem: null })
    expect(checkField(f('money'), '12,5').problem).toBe('money')
    expect(checkField(f('money'), '-3').problem).toBe('money')
    expect(checkField(f('period'), '2026-11')).toEqual({ value: '202611', problem: null })
    expect(checkField(f('period'), '2026-13').problem).toBe('period')
    expect(checkField(f('number', { integer: true, min: 0, max: 100 }), '101').problem).toBe('range')
    expect(checkField(f('number', { integer: true }), '1.5').problem).toBe('number')
    expect(checkField(f('date'), '30/12/2026').problem).toBe('date')
  })
})

describe('P-02 · campos de la auditoría', () => {
  it('los campos vistos en la demo tienen nombre en los tres idiomas', () => {
    for (const l of ['es', 'en', 'pt'] as const) {
      const t = vi.fn((k: string) => translate(l, k))
      for (const f of ['document_number_masked', 'document_type', 'assignee_role_id', 'role_id']) {
        expect(fieldLabel(t, f)).toBe(translate(l, `afield.${f}`))
        expect(translate(l, `afield.${f}`)).not.toBe(`afield.${f}`)
      }
    }
  })
})
