import { expect, test, type Page } from 'playwright/test'
import { call, EMAIL, enableModules, isoDay, newAccount, PASSWORD, signInWithEmail, type Account, type Call } from './support'

/**
 * QA-9 · Pruebas de concurrencia contra el entorno real (API con varios procesos): las mismas peticiones salen a la
 * vez desde el navegador y se verifica que el efecto ocurre una sola vez. Cubre aprobaciones simultáneas, doble envío
 * con la misma clave de idempotencia, marcaciones duplicadas sin conexión, consumo de saldo de la bolsa de horas,
 * ocupación de una misma posición vacante y recálculo / envío del periodo de planilla mientras corre el cálculo.
 */
type Row = Record<string, unknown> & { id: string }
type Emp = Row & { person_id: string; person_name: string; manager_name: string | null }
const norm = (n: unknown) => String(n ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/\s+/g, ' ').trim().toLowerCase()

/** Dispara varias llamadas a la vez (mismo instante en el navegador). Con `key`, todas llevan la misma clave. */
async function burst(page: Page, n: number, method: string, path: string, body?: unknown, key?: string): Promise<Call[]> {
  return page.evaluate(async ({ n, method, path, body, key }) => {
    const xsrf = decodeURIComponent((document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN=')) ?? '').split('=')[1] ?? '')
    const one = async () => {
      const r = await fetch(`/api/v1${path}`, { method, credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf, 'Idempotency-Key': key ?? crypto.randomUUID() }, body: body === undefined ? undefined : JSON.stringify(body) })
      const text = await r.text()
      let parsed = {}
      try { parsed = JSON.parse(text) } catch { parsed = {} }
      return { status: r.status, body: parsed, text }
    }
    return Promise.all(Array.from({ length: n }, one))
  }, { n, method, path, body, key })
}
const statuses = (rs: Call[]) => rs.map((r) => r.status).sort()

test('concurrencia: un solo efecto ante peticiones simultáneas', async ({ page, browser }) => {
  test.skip(PASSWORD === '', 'Falta E2E_ADMIN_PASSWORD (la misma DEMO_ADMIN_PASSWORD con la que se sembró la demo).')
  test.setTimeout(420_000)
  await enableModules(browser, ['attendance', 'time_off', 'payroll'])
  const stamp = Date.now().toString(36)
  await signInWithEmail(page, EMAIL, PASSWORD)

  // Colaborador con saldo y jefe directo, ambos sin usuario (para la aprobación simultánea).
  const users = (await call(page, 'GET', '/users?per_page=100')).body.data as { person_id?: string | null }[]
  const linked = new Set(users.map((u) => u.person_id).filter(Boolean))
  const all = (await call(page, 'GET', '/employments?filter[status]=active&per_page=100')).body.data as Emp[]
  const balances = (await call(page, 'GET', '/vacation-balances?per_page=100')).body.data as { employment_id: string; status: string; available_days: string }[]
  let emp: Emp | undefined
  let mgr: Emp | undefined
  for (const b of balances) {
    if (b.status !== 'active' || Number(b.available_days) < 8) continue
    const e = all.find((x) => x.id === b.employment_id)
    const m = e && all.find((x) => x.id !== e.id && e.manager_name && norm(x.person_name) === norm(e.manager_name))
    if (e && m && !linked.has(e.person_id) && !linked.has(m.person_id)) { emp = e; mgr = m; break }
  }
  expect(emp, 'La demo debe tener otro colaborador con saldo y jefe directo sin usuario').toBeTruthy()
  const worker: Account = await newAccount(page, browser, 'empleado', { personId: (emp as Emp).person_id, label: 'Colaborador QA9' })
  const boss: Account = await newAccount(page, browser, 'manager', { personId: (mgr as Emp).person_id, label: 'Jefe QA9' })
  const hr: Account = await newAccount(page, browser, 'rrhh', { label: 'RRHH QA9' })
  const employmentId = (emp as Emp).id

  // 1 · Doble envío con la misma clave de idempotencia: una sola fila, las demás respuestas repiten o esperan.
  const key = crypto.randomUUID()
  const code = `Q9${stamp}`.slice(0, 18).toUpperCase()
  const created = await burst(page, 4, 'POST', '/work-schedules', { code, name: `Concurrencia ${stamp}`, kind: 'fixed', days: [1, 2, 3, 4, 5].map((d) => ({ day_index: d, start_time: '09:00', end_time: '18:00' })) }, key)
  expect(created.every((r) => [201, 409].includes(r.status)), JSON.stringify(statuses(created))).toBe(true)
  expect(created.filter((r) => r.status === 201).length).toBeGreaterThanOrEqual(1)
  const ids = new Set(created.filter((r) => r.status === 201).map((r) => (r.body.data as Row).id))
  expect(ids.size, 'Misma clave, mismo recurso').toBe(1)
  const listed = ((await call(page, 'GET', '/work-schedules?per_page=200')).body.data as Row[]).filter((s) => s.code === code)
  expect(listed.length, 'Una sola fila creada').toBe(1)

  // 2 · Marcaciones sin conexión duplicadas (mismo client_id) a la vez: una sola marca.
  const clientId = `qa9-${stamp}`
  const punches = await burst(worker.page, 4, 'POST', '/me/attendance/app-punches', { kind: 'in', client_id: clientId })
  const punched = punches.filter((r) => r.status === 201 || r.status === 200)
  if (punched.length > 0) {
    expect(new Set(punched.map((r) => (r.body.data as Row).id)).size, 'Mismo client_id, una sola marca').toBe(1)
  } else {
    // La política de la sede puede exigir geocerca o selfie para la app: entonces ninguna entra, pero ninguna duplica.
    expect(punches.every((r) => r.status === 422)).toBe(true)
  }

  // 3 · Bolsa de horas: dos consumos simultáneos del saldo completo; solo uno pasa y el saldo no queda negativo.
  expect((await call(hr.page, 'POST', '/time-bank-movements', { employment_id: employmentId, minutes: 90, reason: `Abono QA9 ${stamp}` })).status).toBe(201)
  const balanceOf = async () => {
    const r = await call(hr.page, 'GET', `/time-bank-balances?filter[employment_id]=${employmentId}`)
    const row = ((r.body.data ?? []) as Row[])[0] ?? {}
    return Number(row.balance_minutes ?? row.available_minutes ?? row.minutes ?? 0)
  }
  const available = await balanceOf()
  expect(available).toBeGreaterThanOrEqual(90)
  const debits = await burst(hr.page, 3, 'POST', '/time-bank-movements', { employment_id: employmentId, minutes: -available, reason: `Consumo QA9 ${stamp}` })
  expect(debits.filter((r) => r.status === 201).length, JSON.stringify(statuses(debits))).toBe(1)
  expect(debits.filter((r) => r.status !== 201).every((r) => r.status === 422)).toBe(true)
  expect(await balanceOf(), 'El saldo nunca queda negativo').toBe(0)

  // 4 · Aprobaciones simultáneas de la misma solicitud de vacaciones: un solo efecto por nivel y un solo descuento.
  const before = Number(((await call(worker.page, 'GET', `/vacation-balances/${employmentId}`)).body.data as Row).available_days)
  const start = new Date(`${isoDay(120)}T00:00:00Z`)
  while (start.getUTCDay() !== 1) start.setUTCDate(start.getUTCDate() + 1)
  const end = new Date(start)
  end.setUTCDate(end.getUTCDate() + 2)
  const vac = await call(worker.page, 'POST', '/vacation-requests', { employment_id: employmentId, starts_on: start.toISOString().slice(0, 10), ends_on: end.toISOString().slice(0, 10), notes: `QA9 ${stamp}` })
  expect(vac.status, vac.text).toBe(201)
  const vacId = (vac.body.data as Row).id
  const submits = await burst(worker.page, 3, 'POST', `/vacation-requests/${vacId}/submit`, {})
  expect(submits.filter((r) => r.status === 200).length, `Doble envío: ${JSON.stringify(statuses(submits))}`).toBe(1)
  const pendingApproval = async () => ((await call(page, 'GET', '/approval-requests?per_page=100')).body.data as Row[]).find((r) => r.subject_id === vacId && r.status === 'pending')
  // El motor responde igual a un doble clic de la misma persona (idempotente), pero registra una sola decisión.
  let approvalId = ''
  let levels = 0
  for (const approver of [boss.page, hr.page]) {
    let pending: Row | undefined
    await expect.poll(async () => (pending = await pendingApproval())?.id ?? null, { timeout: 20_000 }).not.toBeNull()
    approvalId = (pending as Row).id
    const results = await burst(approver, 3, 'POST', `/approval-requests/${approvalId}/approve`, { comment: 'Conforme (QA9)' })
    expect(results.some((r) => r.status === 200), JSON.stringify(statuses(results))).toBe(true)
    expect(results.every((r) => [200, 403, 409].includes(r.status)), JSON.stringify(statuses(results))).toBe(true)
    levels++
    if (((await call(worker.page, 'GET', `/vacation-requests/${vacId}`)).body.data as Row).status === 'approved') break
  }
  const decisions = ((await call(page, 'GET', `/audit-logs?filter[entity_id]=${approvalId}&per_page=100`)).body.data ?? []) as Row[]
  expect(decisions.filter((d) => d.action === 'approval_request.approved').length, 'Una decisión por nivel aunque lleguen tres clics').toBe(levels)
  await expect.poll(async () => ((await call(worker.page, 'GET', `/vacation-requests/${vacId}`)).body.data as Row).status, { timeout: 20_000 }).toBe('approved')
  const days = Number(((await call(worker.page, 'GET', `/vacation-requests/${vacId}`)).body.data as Row).days ?? 3)
  await expect.poll(async () => Number(((await call(worker.page, 'GET', `/vacation-balances/${employmentId}`)).body.data as Row).available_days)).toBe(before - days)
  const ledger = await call(hr.page, 'GET', `/vacation-balances/${employmentId}/ledger?per_page=200`)
  if (ledger.status === 200) {
    const consumptions = ((ledger.body.data ?? []) as Row[]).filter((m) => m.vacation_request_id === vacId || m.source_id === vacId || String(m.reference_id ?? '') === vacId)
    if (consumptions.length > 0) expect(consumptions.filter((m) => Number(m.days ?? m.quantity ?? 0) < 0).length, 'Un solo descuento').toBe(1)
  }

  // 5 · Dos altas simultáneas sobre la misma posición vacante: una sola ocupación.
  const detail = (await call(page, 'GET', `/employments/${employmentId}`)).body.data as Row
  const position = await call(page, 'POST', '/positions', { code: `qa9-${stamp}`, title: `Analista QA9 ${stamp}`, job_profile_id: detail.job_profile_id, legal_entity_id: detail.legal_entity_id, org_unit_id: detail.org_unit_id, site_id: detail.site_id, valid_from: isoDay(-1) })
  expect(position.status, position.text).toBe(201)
  const positionId = (position.body.data as Row).id
  if (['draft', 'proposed'].includes(String((position.body.data as Row).status))) expect((await call(page, 'POST', `/positions/${positionId}/approve`, {})).status).toBe(200)
  const hire = (n: number) => ({
    person: { first_names: `Concurrencia${n}`, paternal_surname: 'Prueba', document_type: 'dni', document_number: String(60000000 + Math.floor(Math.random() * 9999999)) },
    legal_entity_id: detail.legal_entity_id, hire_date: isoDay(0), position_id: positionId, contract_type_id: detail.contract_type_id,
  })
  const hires = await page.evaluate(async ({ bodies }) => {
    const xsrf = decodeURIComponent((document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN=')) ?? '').split('=')[1] ?? '')
    return Promise.all(bodies.map(async (b) => {
      const r = await fetch('/api/v1/employments', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf, 'Idempotency-Key': crypto.randomUUID() }, body: JSON.stringify(b) })
      return { status: r.status, text: await r.text() }
    }))
  }, { bodies: [hire(1), hire(2)] })
  expect(hires.filter((r) => r.status === 201).length, JSON.stringify(hires.map((h) => `${h.status} ${h.text.slice(0, 160)}`))).toBe(1)
  expect(hires.find((r) => r.status !== 201)?.status).toBe(422)
  const occupants = ((await call(page, 'GET', `/employments?filter[position_id]=${positionId}&per_page=10`)).body.data as Row[]).filter((e) => e.position_id === positionId)
  expect(occupants.length, 'Una sola ocupación de la plaza').toBe(1)

  // 6 · Planilla: dos «calcular» a la vez abren una sola corrida, y no se envía mientras el cálculo está en curso.
  const open = ((await call(page, 'GET', '/payroll-periods?per_page=50')).body.data as Row[]).find((p) => ['open', 'incidents_closed', 'calculated'].includes(String(p.status)) && p.kind === 'regular')
  if (open) {
    const runsBefore = ((await call(page, 'GET', `/payroll-runs?filter[payroll_period_id]=${open.id}&per_page=100`)).body.data as Row[]).filter((r) => r.payroll_period_id === open.id).length
    const calcs = await burst(page, 3, 'POST', `/payroll-periods/${open.id}/calculate`, {})
    expect(calcs.filter((r) => r.status === 200).length, JSON.stringify(calcs.map((c) => `${c.status} ${c.text.slice(0, 120)}`))).toBe(1)
    expect(calcs.filter((r) => r.status !== 200).every((r) => r.status === 409)).toBe(true)
    const runsAfter = ((await call(page, 'GET', `/payroll-runs?filter[payroll_period_id]=${open.id}&per_page=100`)).body.data as Row[]).filter((r) => r.payroll_period_id === open.id)
    expect(runsAfter.length, 'Una sola corrida nueva').toBe(runsBefore + 1)
    const busy = await call(page, 'POST', `/payroll-periods/${open.id}/submit`, {})
    if (runsAfter.some((r) => ['queued', 'running'].includes(String(r.status)))) {
      expect(busy.status).toBe(409)
      expect(busy.body.error?.code).toBe('run_in_progress')
    }
  }

  for (const a of [worker, boss, hr]) await a.page.context().close()
})
