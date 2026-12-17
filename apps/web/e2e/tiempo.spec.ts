import { expect, test, type Page } from 'playwright/test'
import { call, EMAIL, enableModules, isoDay, newAccount, PASSWORD, signInWithEmail, visit, type Account } from './support'

/**
 * QA-3 · Recorrido de extremo a extremo de tiempo sobre la organización demo: horario asignado, marcación web, desde
 * la app y en el kiosko, corrección de una marca (la original se conserva), vacaciones y ausencia aprobadas, horas
 * extra autorizadas a la bolsa de horas, y verificación de saldo, calendario, tablero, actividad y cálculo diario.
 */
type Emp = { id: string; person_id: string; person_name: string; manager_name: string | null }
type Row = Record<string, unknown> & { id: string }
const norm = (n: string | null | undefined) => (n ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/\s+/g, ' ').trim().toLowerCase()

/** Llamada de un dispositivo (kiosko): sin sesión de usuario, con el token del equipo. */
async function deviceCall(page: Page, token: string, method: string, path: string, body?: unknown): Promise<{ status: number; text: string; body: { data?: Row; error?: { code?: string } } }> {
  return page.evaluate(async ({ token, method, path, body }) => {
    const r = await fetch(`/api/v1${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Device-Token': token, 'Idempotency-Key': crypto.randomUUID() }, body: body === undefined ? undefined : JSON.stringify(body), credentials: 'omit' })
    const text = await r.text()
    let parsed = {}
    try { parsed = JSON.parse(text) } catch { parsed = {} }
    return { status: r.status, text, body: parsed }
  }, { token, method, path, body })
}

/** Aprueba el paso pendiente del flujo de aprobación de ese objeto con la sesión de quien aprueba. */
async function approveStep(admin: Page, approver: Page, subjectId: string): Promise<void> {
  let pending: Row | undefined
  await expect.poll(async () => {
    const list = (await call(admin, 'GET', '/approval-requests?per_page=100')).body.data as Row[]
    pending = list.find((r) => r.subject_id === subjectId && r.status === 'pending')
    return pending?.id ?? null
  }, { timeout: 20_000 }).not.toBeNull()
  const step = Number((pending as Row).current_step)
  const r = await call(approver, 'POST', `/approval-requests/${(pending as Row).id}/approve`, { comment: 'Conforme (QA-3)' })
  expect(r.status, r.text).toBe(200)
  await expect.poll(async () => {
    const list = (await call(admin, 'GET', '/approval-requests?per_page=100')).body.data as Row[]
    const now = list.find((x) => x.id === (pending as Row).id)
    return now?.status !== 'pending' || Number(now?.current_step) > step
  }, { timeout: 20_000 }).toBe(true)
}

test('tiempo de punta a punta: horario, marcas, corrección, vacaciones, ausencia, horas extra y bolsa', async ({ page, browser }) => {
  test.skip(PASSWORD === '', 'Falta E2E_ADMIN_PASSWORD (la misma DEMO_ADMIN_PASSWORD con la que se sembró la demo).')
  test.setTimeout(420_000)
  await enableModules(browser, ['attendance', 'time_off'])
  const stamp = Date.now().toString(36)

  // 1 · Administrador: colaborador activo con saldo de vacaciones y jefe directo, ambos sin usuario.
  await signInWithEmail(page, EMAIL, PASSWORD)
  const users = (await call(page, 'GET', '/users?per_page=100')).body.data as { person_id?: string | null }[]
  const linked = new Set(users.map((u) => u.person_id).filter(Boolean))
  const all = (await call(page, 'GET', '/employments?filter[status]=active&per_page=100')).body.data as Emp[]
  const balances = (await call(page, 'GET', '/vacation-balances?per_page=100')).body.data as { employment_id: string; status: string; available_days: string }[]
  let employee: Emp | undefined
  let manager: Emp | undefined
  for (const b of balances) {
    if (b.status !== 'active' || Number(b.available_days) < 10) continue
    const e = all.find((x) => x.id === b.employment_id)
    const boss = e && all.find((m) => m.id !== e.id && e.manager_name && norm(m.person_name) === norm(e.manager_name))
    if (e && boss && !linked.has(e.person_id) && !linked.has(boss.person_id)) { employee = e; manager = boss; break }
  }
  expect(employee, 'La demo debe tener un colaborador con saldo y jefe directo, ambos sin usuario.').toBeTruthy()
  const emp = employee as Emp

  const worker: Account = await newAccount(page, browser, 'empleado', { personId: emp.person_id, label: 'Colaborador QA3' })
  const boss: Account = await newAccount(page, browser, 'manager', { personId: (manager as Emp).person_id, label: 'Jefe QA3' })
  const hr: Account = await newAccount(page, browser, 'rrhh', { label: 'RRHH QA3' })

  // 2 · Horario fijo de lunes a viernes asignado con vigencia desde hace un mes.
  const schedule = await call(page, 'POST', '/work-schedules', { code: `QA3${stamp}`.slice(0, 20).toUpperCase(), name: `Oficina QA3 ${stamp}`, kind: 'fixed', break_minutes: 60,
    days: [1, 2, 3, 4, 5].map((d) => ({ day_index: d, start_time: '08:00', end_time: '17:00' })) })
  expect(schedule.status, schedule.text).toBe(201)
  const assigned = await call(page, 'POST', `/employments/${emp.id}/work-schedules`, { work_schedule_id: (schedule.body.data as Row).id, effective_from: isoDay(-30) })
  expect([201, 409], assigned.text).toContain(assigned.status)
  const mySchedule = await call(worker.page, 'GET', '/me/schedule')
  expect(mySchedule.status, mySchedule.text).toBe(200)

  // 3 · Marcación web (hora del servidor) y desde la app (deduplicada por client_id).
  const webIn = await call(worker.page, 'POST', '/time-punches', { kind: 'in' })
  expect(webIn.status, webIn.text).toBe(201)
  const webPunch = webIn.body.data as Row
  expect(webPunch.method).toBe('web')
  const clientId = `qa3-${stamp}`
  const app1 = await call(worker.page, 'POST', '/me/attendance/app-punches', { kind: 'break_start', client_id: clientId })
  expect([201, 422], app1.text).toContain(app1.status)
  if (app1.status === 201) {
    const app2 = await call(worker.page, 'POST', '/me/attendance/app-punches', { kind: 'break_start', client_id: clientId })
    expect((app2.body.data as Row).id, 'La marca sin conexión repetida no se duplica').toBe((app1.body.data as Row).id)
  }
  await visit(worker.page, '/mi/asistencia')

  // 4 · Kiosko: el colaborador fija su PIN y marca con su documento en el equipo de la sede.
  const device = await call(page, 'POST', '/punch-devices', { code: `KQA3${stamp}`.slice(0, 20).toUpperCase(), name: `Kiosko QA3 ${stamp}`, kind: 'kiosk' })
  expect(device.status, device.text).toBe(201)
  const deviceRow = device.body.data as Row
  const token = String(deviceRow.device_token ?? '')
  expect(token, 'El alta del kiosko entrega su token una sola vez').not.toBe('')
  expect((await call(worker.page, 'PUT', '/me/attendance/pin', { pin: '4826', pin_confirmation: '4826' })).status).toBe(200)
  const person = (await call(page, 'GET', `/people/${emp.person_id}`)).body.data as Row
  const docNumber = String(person.document_number ?? '')
  if (docNumber !== '' && !docNumber.includes('•')) {
    const kiosk = await deviceCall(page, token, 'POST', `/kiosk/${deviceRow.id}/punches`, { document_number: docNumber, pin: '4826', kind: 'break_end' })
    expect(kiosk.status, kiosk.text).toBe(201)
    const wrong = await deviceCall(page, token, 'POST', `/kiosk/${deviceRow.id}/punches`, { document_number: docNumber, pin: '0000', kind: 'out' })
    expect(wrong.body.error?.code).toBe('invalid_credential')
  }

  // 5 · Corrección de la marca de ingreso: queda una marca nueva que referencia a la original, que no cambia.
  const correctedAt = new Date(new Date(String(webPunch.punched_at)).getTime() - 10 * 60_000).toISOString()
  const correction = await call(worker.page, 'POST', '/attendance-corrections', { kind: 'wrong_time', target_punch_id: webPunch.id, proposed_punched_at: correctedAt, reason: 'El navegador se demoró (QA-3)' })
  expect(correction.status, correction.text).toBe(201)
  const approvedCorrection = await call(boss.page, 'POST', `/attendance-corrections/${(correction.body.data as Row).id}/approve`, { reason: 'Confirmado' })
  expect(approvedCorrection.status, approvedCorrection.text).toBe(200)
  const resulting = String((approvedCorrection.body.data as Row).resulting_punch_id)
  const original = (await call(hr.page, 'GET', `/time-punches/${webPunch.id}`)).body.data as Row
  expect(original.punched_at, 'La marca original se conserva tal cual').toBe(webPunch.punched_at)
  expect(original.kind).toBe('in')
  const fixed = (await call(hr.page, 'GET', `/time-punches/${resulting}`)).body.data as Row
  expect(fixed.corrects_punch_id).toBe(webPunch.id)
  const again = await call(boss.page, 'POST', `/attendance-corrections/${(correction.body.data as Row).id}/approve`)
  expect(again.status).toBe(409)
  expect(again.body.error?.code).toBe('invalid_transition')

  // 6 · Vacaciones: solicitud, envío y aprobación en dos niveles; saldo, calendario, tablero y actividad.
  const before = Number(((await call(worker.page, 'GET', `/vacation-balances/${emp.id}`)).body.data as Row).available_days)
  const existing = (await call(worker.page, 'GET', '/vacation-requests?per_page=100')).body.data as { ends_on: string; status: string }[]
  const start = new Date(`${isoDay(45)}T00:00:00Z`)
  for (const r of existing.filter((x) => !['cancelled', 'rejected'].includes(x.status))) {
    const e = new Date(`${r.ends_on}T00:00:00Z`)
    e.setUTCDate(e.getUTCDate() + 3)
    if (e > start) start.setTime(e.getTime())
  }
  while (start.getUTCDay() !== 1) start.setUTCDate(start.getUTCDate() + 1)
  const end = new Date(start)
  end.setUTCDate(end.getUTCDate() + 4)
  const startsOn = start.toISOString().slice(0, 10)
  const vac = await call(worker.page, 'POST', '/vacation-requests', { employment_id: emp.id, starts_on: startsOn, ends_on: end.toISOString().slice(0, 10), notes: `QA3 ${stamp}` })
  expect(vac.status, vac.text).toBe(201)
  const vacId = (vac.body.data as Row).id
  expect((await call(worker.page, 'POST', `/vacation-requests/${vacId}/submit`)).status).toBe(200)
  // Primer nivel el jefe directo; mientras siga pendiente, el segundo nivel es RR.HH. (y no antes).
  await approveStep(page, boss.page, vacId)
  expect(((await call(worker.page, 'GET', `/vacation-requests/${vacId}`)).body.data as Row).status).not.toBe('approved')
  await approveStep(page, hr.page, vacId)
  await expect.poll(async () => ((await call(worker.page, 'GET', `/vacation-requests/${vacId}`)).body.data as Row).status, { timeout: 20_000 }).toBe('approved')
  const days = Number(((await call(worker.page, 'GET', `/vacation-requests/${vacId}`)).body.data as Row).days ?? 5)
  await expect.poll(async () => Number(((await call(worker.page, 'GET', `/vacation-balances/${emp.id}`)).body.data as Row).available_days)).toBe(before - days)
  const calendar = await call(hr.page, 'GET', `/calendar?from=${startsOn}&to=${startsOn}`)
  expect(calendar.status, calendar.text).toBe(200)
  const item = (calendar.body.data as Row[]).find((x) => x.id === vacId)
  expect(item, 'Las vacaciones aprobadas aparecen en el calendario').toBeTruthy()
  expect((item as Row).tone).toBe('approved')
  // Actividad: la aprobación queda en la auditoría del objeto y el colaborador recibe su aviso.
  await expect.poll(async () => (await call(page, 'GET', `/audit-logs?filter[entity_id]=${vacId}&per_page=50`)).text, { timeout: 15_000 }).toContain('approv')
  // El aviso sale por el outbox (el programador lo despacha cada minuto).
  await expect.poll(async () => (await call(worker.page, 'GET', '/notifications?per_page=50')).text, { timeout: 100_000, intervals: [5_000] }).toContain('approval.approved')
  const home = await call(hr.page, 'GET', '/home/hr')
  expect(home.status, home.text).toBe(200)
  await visit(worker.page, '/tiempo/vacaciones')
  await expect(worker.page.getByText('Aprobada (programada)').filter({ visible: true }).first()).toBeVisible()
  await visit(hr.page, '/calendario')

  // 7 · Horas extra autorizadas por el jefe a la bolsa de horas; abono de RR.HH. y saldo visible para el colaborador.
  // La política de la sede decide si se puede elegir la bolsa; si no lo permite, se pide con el destino por defecto.
  let ot = await call(worker.page, 'POST', '/overtime-requests', { date: isoDay(1), minutes: 60, compensation: 'time_bank', reason: `Cierre de inventario QA3 ${stamp}` })
  const toBank = ot.status === 201
  if (!toBank) ot = await call(worker.page, 'POST', '/overtime-requests', { date: isoDay(1), minutes: 60, reason: `Cierre de inventario QA3 ${stamp}` })
  expect(ot.status, ot.text).toBe(201)
  const otOk = await call(boss.page, 'POST', `/overtime-requests/${(ot.body.data as Row).id}/approve`, toBank ? { compensation: 'time_bank' } : {})
  expect(otOk.status, otOk.text).toBe(200)
  expect((otOk.body.data as Row).status).toBe('approved')
  const move = await call(hr.page, 'POST', '/time-bank-movements', { employment_id: emp.id, minutes: 480, reason: `Compensación acordada QA3 ${stamp}` })
  expect(move.status, move.text).toBe(201)
  const bank = await call(worker.page, 'GET', '/me/time-bank')
  expect(bank.status, bank.text).toBe(200)
  const bankBefore = bank.text

  // 8 · Ausencia de un día (de preferencia el día de compensación, que descuenta de la bolsa), aprobada por el flujo.
  type Rules = { unit?: string; requires_document?: boolean; requestable_by?: string }
  const types = ((await call(worker.page, 'GET', '/absence-types?per_page=100')).body.data as Row[])
    .filter((t) => { const r = (t.rules ?? {}) as Rules; return t.status === 'active' && r.unit === 'days' && !r.requires_document && r.requestable_by === 'employee' })
  expect(types.length, 'La demo debe tener tipos de ausencia').toBeGreaterThan(0)
  types.sort((x, y) => (x.code === 'compensacion' ? -1 : 0) - (y.code === 'compensacion' ? -1 : 0))
  const absenceDay = new Date(end)
  absenceDay.setUTCDate(absenceDay.getUTCDate() + 7)
  let absenceId = ''
  let absenceCode = ''
  for (const t of types) {
    absenceCode = String(t.code)
    const a = await call(worker.page, 'POST', '/absences', { employment_id: emp.id, absence_type_id: t.id, starts_on: absenceDay.toISOString().slice(0, 10), ends_on: absenceDay.toISOString().slice(0, 10), reason: `QA3 ${stamp}` })
    if (a.status === 201) { absenceId = (a.body.data as Row).id; break }
  }
  expect(absenceId, 'Algún tipo de ausencia se puede solicitar').not.toBe('')
  const submitted = await call(worker.page, 'POST', `/absences/${absenceId}/submit`)
  expect(submitted.status, submitted.text).toBe(200)
  if ((submitted.body.data as Row).status === 'pending') {
    await approveStep(page, boss.page, absenceId)
    if (((await call(worker.page, 'GET', `/absences/${absenceId}`)).body.data as Row).status === 'pending') await approveStep(page, hr.page, absenceId)
  }
  await expect.poll(async () => ((await call(worker.page, 'GET', `/absences/${absenceId}`)).body.data as Row).status, { timeout: 20_000 }).toBe('approved')
  if (absenceCode === 'compensacion') {
    await expect.poll(async () => (await call(worker.page, 'GET', '/me/time-bank')).text, { timeout: 15_000 }).not.toBe(bankBefore)
  }

  // 9 · Cálculo diario de hoy con las marcas y la corrección; tablero de asistencia y pantallas del módulo.
  const recalc = await call(hr.page, 'POST', '/attendance-days/recalculate', { from: isoDay(-1), to: isoDay(0), employment_id: emp.id })
  expect(recalc.status, recalc.text).toBe(200)
  const day = await call(hr.page, 'GET', `/attendance-days?filter[employment_id]=${emp.id}&filter[from]=${isoDay(-1)}&filter[to]=${isoDay(0)}`)
  expect(day.status, day.text).toBe(200)
  expect((day.body.data as Row[]).length, 'Hay día calculado para el colaborador').toBeGreaterThan(0)
  expect((await call(boss.page, 'GET', '/attendance-dashboard')).status).toBe(200)
  for (const path of ['/tiempo', '/tiempo/marcaciones', '/tiempo/asistencia', '/tiempo/horas-extra', '/tiempo/ausencias', '/tiempo/horarios', '/tiempo/dispositivos']) await visit(hr.page, path)
  await visit(boss.page, '/aprobaciones')

  // 10 · Alcance: el colaborador no ve marcas ajenas ni aprueba su propia corrección.
  const foreign = all.find((x) => x.id !== emp.id && x.id !== (manager as Emp).id)
  if (foreign) {
    const peek = await call(worker.page, 'GET', `/time-punches?filter[employment_id]=${foreign.id}`)
    expect([200, 403, 404]).toContain(peek.status)
    if (peek.status === 200) expect((peek.body.data as Row[]).every((p) => p.employment_id === emp.id)).toBe(true)
  }

  for (const a of [worker, boss, hr]) await a.page.context().close()
})
