import { describe, expect, it } from 'vitest'
import en from '../../messages/en.json'
import es from '../../messages/es.json'
import pt from '../../messages/pt.json'
import { parseThreshold, recordHref, thresholdText } from '@/modules/alerts/alerts'
import { helpScreenFor } from '@/modules/help/screens'

describe('ALE · IAR · alertas explicadas y asistente de IA', () => {
  it('las pantallas nuevas tienen clave de ayuda', () => {
    expect(helpScreenFor('/alertas')).toBe('alerts')
    expect(helpScreenFor('/asistente-ia')).toBe('ai.workspace')
  })

  it('los registros enlazan a la ficha o a la pantalla del registro', () => {
    expect(recordHref({ type: 'contract', id: 'c1', label: 'Juan', employment_id: 'e1' })).toBe('/personas/colaboradores/e1')
    expect(recordHref({ type: 'signature_request', id: 's1', label: 'Contrato', employment_id: 'e1' })).toBe('/documentos/firmas')
    expect(recordHref({ type: 'org_unit', id: 'u1', label: 'Operaciones', employment_id: null })).toBeNull()
  })

  it('el umbral se edita como lista de días o número y se rechaza si no es válido', () => {
    expect(thresholdText({ value: [60, 30] })).toBe('60, 30')
    expect(parseThreshold('90, 30', { value: [60] })).toEqual([90, 30])
    expect(parseThreshold('abc', { value: [60] })).toBeNull()
    expect(parseThreshold('25,5', { value: 20 })).toBe(25.5)
    expect(parseThreshold('-1', { value: 20 })).toBeNull()
  })

  it('los textos de alertas existen en los tres idiomas', () => {
    const keys = Object.keys(es.alerts).sort()
    expect(Object.keys(en.alerts).sort()).toEqual(keys)
    expect(Object.keys(pt.alerts).sort()).toEqual(keys)
  })
})
