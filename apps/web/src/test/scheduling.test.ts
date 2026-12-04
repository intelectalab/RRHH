import { describe, expect, it } from 'vitest'
import { addDays, cellId, daysBody, hoursLabel, isoWeekday, mondayOf, parseCell, rangeDates, segmentsLabel, weekForm } from '@/modules/time/scheduling'
import es from '../../messages/es.json'
import en from '../../messages/en.json'
import pt from '../../messages/pt.json'

describe('TUR · presentación de horarios y turnos', () => {
  it('formatea minutos y tramos sin calcular jornadas', () => {
    expect(hoursLabel(450)).toBe('7:30')
    expect(hoursLabel(480)).toBe('8:00')
    expect(segmentsLabel([{ starts_at: '2026-12-10T22:00', ends_at: '2026-12-11T06:00' }])).toBe('22:00–06:00')
  })

  it('arma semanas desde el lunes y rangos de fechas', () => {
    expect(mondayOf('2026-12-06')).toBe('2026-11-30')
    expect(mondayOf('2026-12-07')).toBe('2026-12-07')
    expect(isoWeekday('2026-12-06')).toBe(7)
    expect(addDays('2026-12-31', 1)).toBe('2027-01-01')
    expect(rangeDates('2026-12-07', '2026-12-13')).toHaveLength(7)
  })

  it('cada celda del planificador identifica persona y día', () => {
    expect(parseCell(cellId('emp-1', '2026-12-07'))).toEqual({ employmentId: 'emp-1', date: '2026-12-07' })
    expect(parseCell('basura')).toBeNull()
  })

  it('el formulario envía solo los días laborables con horas', () => {
    const rows = weekForm([{ day_index: 1, is_working: true, start_time: '08:00', end_time: '17:00', break_start: null, break_end: null, crosses_midnight: false, expected_minutes: 480 }])
    expect(rows).toHaveLength(7)
    expect(daysBody(rows)[0]).toEqual({ day_index: 1, is_working: true, start_time: '08:00', end_time: '17:00' })
    expect(daysBody(rows)[1]).toEqual({ day_index: 2, is_working: false })
  })

  it('los textos de horarios y turnos están en los tres idiomas', () => {
    const keys = Object.keys(es.tur)
    expect(Object.keys(en.tur).sort()).toEqual([...keys].sort())
    expect(Object.keys(pt.tur).sort()).toEqual([...keys].sort())
  })
})
