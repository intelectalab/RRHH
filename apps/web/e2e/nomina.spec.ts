import { expect, test, type Page } from 'playwright/test'
import { call, EMAIL, enableModules, isoDay, newAccount, PASSWORD, signInWithEmail, visit, type Account } from './support'

/**
 * QA-4 · Recorrido de extremo a extremo de nómina sobre un periodo abierto de la demo: incidencia, cierre de
 * incidencias, simulación, cálculo, envío, aprobación por otra persona (segregación), cierre, boletas con constancia de
 * entrega, lote de pago, archivo de declaración, provisiones y asiento, más una liquidación por cese. Al final se
 * comprueba que los totales de boletas, pago y asiento coinciden y que el periodo cerrado no admite cambios.
 */
type Row = Record<string, unknown> & { id: string }
const money = (v: unknown): number => {
  if (v && typeof v === 'object' && 'amount' in (v as Record<string, unknown>)) return Number((v as { amount: string }).amount)
  return Number(v ?? 0)
}
const cents = (n: number) => Math.round(n * 100)

async function waitRun(page: Page, periodId: string): Promise<Row> {
  let run: Row | undefined
  // La corrida sale por el outbox: el programador la despacha cada minuto.
  await expect.poll(async () => {
    const p = (await call(page, 'GET', `/payroll-periods/${periodId}`)).body.data as Row
    run = p.last_run as Row | undefined
    return run?.status
  }, { timeout: 300_000, intervals: [5_000] }).toMatch(/completed|closed/)
  return run as Row
}

test('nómina de punta a punta: periodo, boletas, pago, declaración, provisiones, asiento y liquidación', async ({ page, browser }) => {
  test.skip(PASSWORD === '', 'Falta E2E_ADMIN_PASSWORD (la misma DEMO_ADMIN_PASSWORD con la que se sembró la demo).')
  test.setTimeout(900_000)
  await enableModules(browser, ['payroll'])
  const stamp = Date.now().toString(36)
  await signInWithEmail(page, EMAIL, PASSWORD)

  // 1 · Periodo regular abierto con la población más chica (el recorrido corre en minutos).
  const periods = ((await call(page, 'GET', '/payroll-periods?per_page=50')).body.data as Row[]).filter((p) => ['open', 'incidents_closed', 'calculated'].includes(String(p.status)) && p.kind === 'regular')
  expect(periods.length, 'La demo debe tener un periodo regular abierto').toBeGreaterThan(0)
  const sized: { p: Row; n: number }[] = []
  for (const p of periods) sized.push({ p, n: ((await call(page, 'GET', `/payroll-periods/${p.id}/population`)).body.data as unknown[] | undefined)?.length ?? 99 })
  sized.sort((a, b) => a.n - b.n)
  const period = sized[0].p
  const periodId = period.id
  const entityId = String(period.legal_entity_id)

  // Personas: quien opera la planilla, el contador y un colaborador de esa empresa para la constancia de la boleta.
  const operator: Account = await newAccount(page, browser, 'payroll', { label: 'Planillas QA4' })
  const accountant: Account = await newAccount(page, browser, 'contador', { label: 'Contador QA4' })
  // RN-PER-01 · aprueba alguien que no calculó, no envió ni tocó incidencias del periodo (la demo carga las suyas con el administrador).
  const approver: Account = await newAccount(page, browser, 'admin_empresa', { label: 'Aprobador QA4' })
  const users = (await call(page, 'GET', '/users?per_page=100')).body.data as { person_id?: string | null }[]
  const linked = new Set(users.map((u) => u.person_id).filter(Boolean))
  const population = (await call(page, 'GET', `/employments?filter[status]=active&filter[legal_entity_id]=${entityId}&per_page=100`)).body.data as (Row & { person_id: string })[]
  const inEntity = population.filter((e) => e.legal_entity_id === entityId)
  const free = inEntity.filter((e) => !linked.has(e.person_id))
  expect(free.length, 'La empresa del periodo debe tener colaboradores sin usuario').toBeGreaterThan(1)
  const employee: Account = await newAccount(page, browser, 'empleado', { personId: free[0].person_id, label: 'Colaborador QA4' })

  // 2 · Incidencia del periodo (bono) y cierre de incidencias.
  const concepts = (await call(operator.page, 'GET', '/payroll-concepts?per_page=200')).body.data as Row[]
  const bonus = concepts.find((c) => /bono|bonif/i.test(String(c.code)) && c.status !== 'retired' && c.kind !== 'deduction') ?? concepts.find((c) => c.kind === 'earning' && c.status === 'published')
  if (bonus && period.status === 'open') {
    const incident = await call(operator.page, 'POST', '/payroll-incidents', { payroll_period_id: periodId, employment_id: free[0].id, concept_code: bonus.code, amount: '150', notes: `Meta QA4 ${stamp}` })
    expect([201, 422], incident.text).toContain(incident.status)
    if (incident.status === 201 && (incident.body.data as Row).status === 'pending') {
      expect((await call(page, 'POST', `/payroll-incidents/${(incident.body.data as Row).id}/approve`, {})).status).toBe(200)
    }
  }
  if (period.status === 'open') {
    const closedIncidents = await call(operator.page, 'POST', `/payroll-periods/${periodId}/close-incidents`, {})
    expect(closedIncidents.status, closedIncidents.text).toBe(200)
  }

  // 3 · Simulación (no guarda) y cálculo.
  const sim = await call(operator.page, 'POST', `/payroll-periods/${periodId}/simulate`, {})
  expect(sim.status, sim.text).toBe(200)
  const calc = await call(operator.page, 'POST', `/payroll-periods/${periodId}/calculate`, {})
  expect(calc.status, calc.text).toBe(200)
  const run = await waitRun(operator.page, periodId)
  const runTotals = run.totals as { net: string; earnings: string; deductions: string; employer_cost: string; currency: string }
  expect(Number(runTotals.net)).toBeGreaterThan(0)
  await visit(operator.page, '/nomina')

  // 4 · Anomalías revisadas, envío y aprobación por otra persona (quien calcula no aprueba).
  for (const a of ((await call(operator.page, 'GET', `/payroll-periods/${periodId}/anomalies?per_page=100`)).body.data as Row[]).filter((x) => x.status === 'open')) {
    expect((await call(operator.page, 'POST', `/payroll-run-anomalies/${a.id}/review`, { note: 'Revisado en el recorrido QA4' })).status).toBe(200)
  }
  const submitted = await call(operator.page, 'POST', `/payroll-periods/${periodId}/submit`, {})
  expect(submitted.status, submitted.text).toBe(200)
  const selfApprove = await call(operator.page, 'POST', `/payroll-periods/${periodId}/approve`, {})
  expect([403, 409]).toContain(selfApprove.status)
  const approved = await call(approver.page, 'POST', `/payroll-periods/${periodId}/approve`, {})
  expect(approved.status, approved.text).toBe(200)
  const closed = await call(operator.page, 'POST', `/payroll-periods/${periodId}/close`, {})
  expect(closed.status, closed.text).toBe(200)
  expect((closed.body.data as Row).status).toBe('closed')

  // 5 · Un periodo cerrado no admite cambios: ni recálculo, ni incidencias, ni volver a cerrar incidencias.
  const recalc = await call(operator.page, 'POST', `/payroll-periods/${periodId}/calculate`, {})
  expect(recalc.status).toBe(409)
  if (bonus) {
    const late = await call(operator.page, 'POST', '/payroll-incidents', { payroll_period_id: periodId, employment_id: free[0].id, concept_code: bonus.code, amount: '10' })
    expect([409, 422], late.text).toContain(late.status)
  }
  expect((await call(operator.page, 'POST', `/payroll-periods/${periodId}/reopen-incidents`, {})).status).toBe(409)

  // 6 · Boletas: generación y publicación; el colaborador la ve y firma la constancia de recepción.
  const slips = await call(operator.page, 'POST', `/payroll-periods/${periodId}/payslips`, {})
  expect(slips.status, slips.text).toBeLessThan(300)
  await expect.poll(async () => Number(((await call(operator.page, 'GET', `/payroll-periods/${periodId}/payslip-summary`)).body.data as Row).published), { timeout: 60_000 }).toBeGreaterThan(0)
  const mine = (await call(employee.page, 'GET', '/me/payslips?per_page=20')).body.data as Row[]
  const slip = mine.find((s) => s.payroll_period_id === periodId) ?? mine[0]
  expect(slip, 'El colaborador ve su boleta publicada').toBeTruthy()
  expect((await call(employee.page, 'POST', `/me/payslips/${(slip as Row).id}/acknowledge`, {})).status).toBe(200)
  const deliveries = await call(operator.page, 'GET', `/payslips/${(slip as Row).id}/deliveries`)
  expect(deliveries.status, deliveries.text).toBe(200)
  expect(deliveries.text, 'La constancia de entrega queda registrada').toMatch(/acknowledg|recib/i)
  const summary = (await call(operator.page, 'GET', `/payroll-periods/${periodId}/payslip-summary`)).body.data as Row
  expect(Number(summary.acknowledged)).toBeGreaterThan(0)
  const allSlips = (await call(operator.page, 'GET', `/payslips?filter[payroll_period_id]=${periodId}&per_page=200`)).body.data as Row[]
  const slipsNet = allSlips.filter((s) => s.status !== 'voided').reduce((t, s) => t + money(s.net), 0)
  await visit(employee.page, '/mi/boletas')

  // 7 · Lote de pago: cuentas de sueldo registradas por planillas y aprobadas por otra persona (cuatro ojos), armado
  // del lote por banco, archivo, confirmación idempotente y periodo pagado.
  const runEmployments = ((await call(operator.page, 'GET', `/payroll-runs/${run.id}/employments?per_page=200`)).body.data ?? []) as Row[]
  for (const [i, re] of runEmployments.entries()) {
    const employmentId = String(re.employment_id ?? re.id)
    const account = await call(operator.page, 'POST', `/employments/${employmentId}/bank-accounts`, { purpose: 'salary', bank_code: 'bcp', account_type: 'savings', account_number: `19300${String(1000000 + i)}${stamp.slice(-3).replace(/\D/g, '7').padEnd(3, '7')}`, currency: 'PEN' })
    if (account.status !== 201) continue
    const ok = await call(page, 'POST', `/employments/${employmentId}/bank-accounts/${(account.body.data as Row).id}/approve`, { notes: 'Verificado (QA4)' })
    expect(ok.status, ok.text).toBe(200)
  }
  // Las cuentas rigen desde hoy: si el día de pago del periodo ya pasó (la demo paga el 28), se paga hoy.
  const payOn = [String(period.payment_date ?? isoDay(5)).slice(0, 10), isoDay(0)].sort()[1]
  const prepared = await call(operator.page, 'POST', `/payroll-periods/${periodId}/payment-batches`, { payment_date: payOn })
  expect(prepared.status, prepared.text).toBe(201)
  const batches = ((prepared.body.data as Row).batches ?? []) as Row[]
  const payTotals = (prepared.body.data as Row).totals as { period_net: string; batched: string; unassigned: string; balanced: boolean }
  expect(batches.length, prepared.text).toBeGreaterThan(0)
  expect(payTotals.balanced, 'Lote + pendientes = neto pagable').toBe(true)
  let batchesTotal = 0
  for (const b of batches) {
    batchesTotal += money(b.total_amount ?? b.total ?? b.amount)
    expect((await call(operator.page, 'POST', `/payroll-payment-batches/${b.id}/generate`, {})).status).toBe(200)
    const ref = `OP-QA4-${stamp}`
    expect((await call(operator.page, 'POST', `/payroll-payment-batches/${b.id}/confirm`, { external_reference: ref })).status).toBe(200)
    expect((await call(operator.page, 'POST', `/payroll-payment-batches/${b.id}/confirm`, { external_reference: ref })).status).toBe(200)
  }
  const paid = await call(operator.page, 'POST', `/payroll-periods/${periodId}/mark-paid`, { payment_method: 'bank_file' })
  expect(paid.status, paid.text).toBe(200)

  // 8 · Archivo de declaración (PLAME) del periodo, validado y con sus archivos.
  const decl = await call(operator.page, 'POST', '/declaration-files', { legal_entity_id: entityId, kind: 'plame', payroll_period_id: periodId })
  expect([201, 409], decl.text).toContain(decl.status)
  const declId = decl.status === 201 ? (decl.body.data as Row).id : ((await call(operator.page, 'GET', `/declaration-files?filter[kind]=plame&per_page=50`)).body.data as Row[]).find((d) => d.payroll_period_id === periodId)?.id
  expect(declId).toBeTruthy()
  const validated = await call(operator.page, 'POST', `/declaration-files/${declId}/validate`, {})
  expect(validated.status, validated.text).toBe(200)
  const files = await call(operator.page, 'GET', `/declaration-files/${declId}/files`)
  expect(files.status, files.text).toBe(200)
  expect((files.body.data as Row[]).length).toBeGreaterThan(0)
  const declRow = (await call(operator.page, 'GET', `/declaration-files/${declId}`)).body.data as Row

  // 9 · Provisiones del mes y asiento del periodo (lo genera el cierre por el outbox).
  const periodCode = `${period.period_year}-${String(period.period_number).padStart(2, '0')}`
  const prov = await call(operator.page, 'POST', '/provision-runs', { legal_entity_id: entityId, period_code: periodCode })
  expect([201, 409], prov.text).toContain(prov.status)
  expect((await call(accountant.page, 'GET', `/provisions?period=${periodCode}`)).status).toBe(200)
  let entry: Row | undefined
  await expect.poll(async () => {
    entry = (((await call(accountant.page, 'GET', `/accounting-entries?payroll_period_id=${periodId}`)).body.data ?? []) as Row[]).find((e) => e.source === 'payroll')
    return entry?.id ?? null
  }, { timeout: 300_000, intervals: [5_000] }).not.toBeNull()
  const detail = (await call(accountant.page, 'GET', `/accounting-entries/${(entry as Row).id}`)).body.data as Row
  const lines = (detail.lines ?? []) as Row[]
  const debit = lines.reduce((t, l) => t + money(l.debit), 0)
  const credit = lines.reduce((t, l) => t + money(l.credit), 0)
  expect(lines.length, 'La demo trae reglas de contabilización: el asiento tiene líneas').toBeGreaterThan(0)
  expect(detail.complete, `Conceptos sin regla: ${JSON.stringify(detail.missing_rules)}`).toBe(true)
  expect(detail.balanced).toBe(true)
  expect(cents(debit), 'El asiento cuadra').toBe(cents(credit))

  // 10 · Los totales coinciden entre boletas, corrida, pago, declaración y asiento.
  const net = Number(runTotals.net)
  expect(cents(slipsNet), 'Boletas = neto de la corrida').toBe(cents(net))
  expect(cents(Number(payTotals.period_net)), 'Neto del pago = neto de la corrida').toBe(cents(net))
  expect(cents(batchesTotal + Number(payTotals.unassigned)), 'Lotes + sin cuenta = neto de la corrida').toBe(cents(net))
  const declTotals = ((declRow.validation_report ?? {}) as { totals?: { file: { earnings: string; deductions: string }; matches_payroll: boolean } }).totals
  expect(declTotals, 'La validación de la declaración trae sus totales').toBeTruthy()
  expect(declTotals?.matches_payroll, 'Declaración = planilla').toBe(true)
  expect(cents(Number(declTotals?.file.earnings)), 'Ingresos del archivo = ingresos de la corrida').toBe(cents(Number(runTotals.earnings)))
  expect(cents(Number(declTotals?.file.deductions)), 'Descuentos del archivo = descuentos de la corrida').toBe(cents(Number(runTotals.deductions)))
  // Remuneraciones por pagar (4111): haber de ingresos menos debe de descuentos = neto de boletas y del pago.
  const payable = lines.filter((l) => String(l.account_code ?? '') === '4111')
  expect(payable.length, 'El asiento usa la cuenta de remuneraciones por pagar').toBeGreaterThan(0)
  expect(cents(payable.reduce((t, l) => t + money(l.credit) - money(l.debit), 0)), 'Remuneraciones por pagar del asiento = neto').toBe(cents(net))

  // 11 · Liquidación por cese de otra persona de la empresa: cálculo, envío, aprobación y pago.
  const leaver = free[1]
  const settlement = await call(operator.page, 'POST', '/settlements', { employment_id: leaver.id, termination_date: isoDay(20), reason_code: 'resignation' })
  expect(settlement.status, settlement.text).toBe(201)
  const sid = (settlement.body.data as Row).id
  const sc = await call(operator.page, 'POST', `/settlements/${sid}/calculate`, {})
  expect(sc.status, sc.text).toBe(200)
  const ss = await call(operator.page, 'POST', `/settlements/${sid}/submit`, {})
  expect(ss.status, ss.text).toBe(200)
  const sa = await call(page, 'POST', `/settlements/${sid}/approve`, {})
  expect(sa.status, sa.text).toBe(200)
  expect((sa.body.data as Row).status).toBe('approved')
  for (const path of ['/nomina/periodos', '/nomina/calculos', '/nomina/revision', '/nomina/boletas', '/nomina/pagos', '/nomina/declaraciones', '/nomina/liquidaciones']) await visit(operator.page, path)
  await visit(accountant.page, '/nomina/contabilidad')

  for (const a of [operator, accountant, employee]) await a.page.context().close()
})
