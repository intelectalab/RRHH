import { describe, expect, it } from 'vitest'
import { groupPending, hm, type OvertimeRecordRow } from '@/modules/attendance/attendance'

const row = (over: Partial<OvertimeRecordRow>): OvertimeRecordRow => ({
  id: 'r', employment_id: 'e1', person_name: 'Juan', date: '2026-10-05', tier: 'tier1', minutes: 120, compensation: 'pay', status: 'pending', ...over,
})

describe('ASI-8 · BHO-2 · presentación del cálculo (sin recalcular nada en el navegador)', () => {
  it('formatea minutos como h:mm', () => {
    expect(hm(0)).toBe('0:00')
    expect(hm(190)).toBe('3:10')
    expect(hm(null)).toBe('0:00')
  })

  it('agrupa el sobretiempo pendiente por persona y día, sumando los tramos que entregó la API', () => {
    const groups = groupPending([
      row({ id: 'a' }), row({ id: 'b', tier: 'tier2', minutes: 70 }),
      row({ id: 'c', date: '2026-10-10', tier: 'rest_day', minutes: 330 }),
      row({ id: 'd', employment_id: 'e2', person_name: 'Ana', minutes: 45 }),
    ])
    expect(groups.map((g) => `${g.date}:${g.person_name}:${g.minutes}`)).toEqual(['2026-10-10:Juan:330', '2026-10-05:Ana:45', '2026-10-05:Juan:190'])
    expect(groups[2]?.tiers.map((t) => t.tier)).toEqual(['tier1', 'tier2'])
  })
})
