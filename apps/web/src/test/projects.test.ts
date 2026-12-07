import { describe, expect, it } from 'vitest'
import { projectBody } from '@/modules/timesheets/projects'

/** TSH-1 · El formulario de proyecto envía los vacíos como null y las horas como texto decimal. */
describe('cuerpo del proyecto', () => {
  it('normaliza vacíos y decimales', () => {
    expect(projectBody({ code: ' IMPL-01 ', name: 'ERP', client_name: '', cost_center_id: '', manager_employment_id: 'm1', starts_on: '2026-03-01', ends_on: '', budget_hours: '320,5', billable: true }))
      .toEqual({ code: 'IMPL-01', name: 'ERP', client_name: null, cost_center_id: null, manager_employment_id: 'm1', starts_on: '2026-03-01', ends_on: null, budget_hours: '320.5', billable: true })
  })
})
