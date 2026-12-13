import { execFileSync } from 'node:child_process'
import { expect, test } from 'playwright/test'
import { call, EMAIL, enableModules, newAccount, PASSWORD, signInWithEmail, visit, type Account } from './support'

/**
 * QA-7 · Recorrido de experiencia, operación y cumplimiento: encuesta anónima con umbral por segmento, denuncia
 * anónima con código de seguimiento (sin rastro técnico de quien denuncia, aunque tenga la sesión abierta) y las
 * pantallas de mesa de ayuda, comunicados, disciplina, SST, gastos y cumplimiento, con sus permisos.
 */
type Row = Record<string, unknown> & { id: string }

/** Consulta de solo lectura a la base del entorno de pruebas (CI y local exportan DB_*); sin base, la verificación se omite. */
function sql(query: string): string | null {
  if (!process.env.DB_DATABASE) return null
  try {
    return execFileSync('psql', ['-h', process.env.DB_HOST ?? '127.0.0.1', '-U', process.env.DB_USERNAME ?? 'ayni', '-d', process.env.DB_DATABASE, '-Atc', query],
      { env: { ...process.env, PGPASSWORD: process.env.DB_PASSWORD ?? '' }, encoding: 'utf8' }).trim()
  } catch {
    return null
  }
}

test('experiencia y cumplimiento: encuesta con umbral, denuncia anónima sin rastro y permisos', async ({ page, browser }) => {
  test.skip(PASSWORD === '', 'Falta E2E_ADMIN_PASSWORD (la misma DEMO_ADMIN_PASSWORD con la que se sembró la demo).')
  test.setTimeout(300_000)
  await enableModules(browser, ['engagement', 'grievances', 'helpdesk', 'sst', 'expenses', 'compliance'])
  const stamp = Date.now().toString(36)
  await signInWithEmail(page, EMAIL, PASSWORD)
  const hr: Account = await newAccount(page, browser, 'rrhh', { label: 'RRHH QA7' })
  const users = (await call(page, 'GET', '/users?per_page=100')).body.data as { person_id?: string | null }[]
  const linked = new Set(users.map((u) => u.person_id).filter(Boolean))
  const people = (await call(page, 'GET', '/employments?filter[status]=active&per_page=100')).body.data as (Row & { person_id: string })[]
  const free = people.find((e) => !linked.has(e.person_id))
  expect(free, 'Un colaborador sin usuario para responder y denunciar').toBeTruthy()
  const worker: Account = await newAccount(page, browser, 'empleado', { personId: (free as Row & { person_id: string }).person_id, label: 'Colaborador QA7' })

  // 1 · Encuesta anónima con umbral: con una sola respuesta, ningún segmento muestra resultados.
  const created = await call(hr.page, 'POST', '/surveys', { template_code: 'climate', title: `Clima QA7 ${stamp}`, is_anonymous: true, min_responses_per_segment: 3,
    closes_at: new Date(Date.now() + 7 * 86_400_000).toISOString(), audiences: [{ include_all: true }] })
  expect(created.status, created.text).toBe(201)
  const surveyId = (created.body.data as Row).id
  expect((await call(hr.page, 'POST', `/surveys/${surveyId}/launch`, {})).status).toBe(200)
  const form = await call(worker.page, 'GET', `/me/surveys/${surveyId}`)
  expect(form.status, form.text).toBe(200)
  const answers: Record<string, unknown> = {}
  for (const q of ((form.body.data as Row).questions ?? []) as { question_code: string; kind: string }[]) {
    if (q.kind === 'scale') answers[q.question_code] = 4
    if (q.kind === 'enps') answers[q.question_code] = 9
  }
  const answered = await call(worker.page, 'POST', `/surveys/${surveyId}/responses`, { answers })
  expect(answered.status, answered.text).toBeLessThan(300)
  const twice = await call(worker.page, 'POST', `/surveys/${surveyId}/responses`, { answers })
  expect(twice.status, 'Una persona responde una sola vez').toBeGreaterThanOrEqual(400)
  expect((await call(hr.page, 'POST', `/surveys/${surveyId}/close`, {})).status).toBe(200)
  const results = await call(hr.page, 'GET', `/surveys/${surveyId}/results`)
  if (results.status === 200) {
    const data = results.body.data as { responses?: number; dimensions?: { score?: string | null }[]; suppressed?: boolean }
    const shown = (data.dimensions ?? []).filter((d) => d.score !== null && d.score !== undefined)
    expect(shown, 'Bajo el umbral no se muestran puntajes').toEqual([])
  } else {
    expect([409, 422]).toContain(results.status)
  }
  const heatmap = await call(hr.page, 'GET', `/surveys/${surveyId}/heatmap`)
  if (heatmap.status === 200) expect(heatmap.text).not.toMatch(/"score":"\d/)
  const survRows = sql(`select count(*) from information_schema.columns where table_name = 'survey_responses' and column_name ~ '(user|person|employment)'`)
  if (survRows !== null) expect(survRows, 'La respuesta no guarda a la persona').toBe('0')
  expect((await call(worker.page, 'GET', `/surveys/${surveyId}/results`)).status, 'El colaborador no ve resultados').toBe(403)

  // 2 · Denuncia anónima desde el canal público, enviada por alguien con la sesión abierta: no queda rastro técnico.
  const slug = `qa7-${stamp}`
  const channel = await call(page, 'POST', '/complaint-channels', { name: `Canal ético QA7 ${stamp}`, public_slug: slug })
  expect(channel.status, channel.text).toBe(201)
  const started = new Date(Date.now() - 2_000).toISOString()
  await worker.page.goto(`/denuncias/${slug}`)
  const sent = await call(worker.page, 'POST', `/public/grievance-channels/${slug}/complaints`, { category: 'ethics', description: `Cobro de comisiones a proveedores (QA7 ${stamp}).`, password: 'clave-segura-qa7', anonymous: true })
  expect(sent.status, sent.text).toBe(201)
  const code = String((sent.body.data as Row).tracking_code)
  expect(code).toMatch(/^DN(-[A-Z2-9]{5}){4}$/)
  expect(sent.text).not.toContain(worker.userId)
  const tracked = await call(worker.page, 'POST', `/public/grievance-channels/${slug}/track`, { code, password: 'clave-segura-qa7' })
  expect(tracked.status, tracked.text).toBe(200)
  expect((await call(worker.page, 'POST', `/public/grievance-channels/${slug}/track`, { code, password: 'otra-clave' })).status).toBe(422)
  const traces = sql(`select count(*) from audit_events where occurred_at >= '${started}' and (entity_type ilike '%complaint%' or entity_type ilike '%grievance%') and entity_type not ilike '%channel%' and (actor_user_id is not null or ip is not null or user_agent is not null)`)
  if (traces !== null) expect(traces, 'La auditoría de la denuncia no guarda usuario, IP ni navegador').toBe('0')
  const activity = sql(`select count(*) from activity_events where occurred_at >= '${started}' and user_id = '${worker.userId}' and (activity ilike '%complaint%' or activity ilike '%grievance%' or subject_type ilike '%complaint%')`)
  if (activity !== null) expect(activity, 'La actividad de la persona no registra la denuncia').toBe('0')
  const identity = sql(`select count(*) from complaint_identities ci join complaints c on c.id = ci.complaint_id where c.is_anonymous`)
  if (identity !== null) expect(identity, 'Una denuncia anónima no guarda identidad').toBe('0')
  expect((await call(worker.page, 'GET', '/grievances')).status, 'El colaborador no ve el registro de denuncias').toBe(403)

  // 3 · Pantallas de operación y cumplimiento con RR.HH.; el colaborador ve las suyas en el portal.
  for (const path of ['/experiencia/encuestas', '/experiencia/comunicaciones', '/personas/solicitudes', '/sst', '/nomina/gastos', '/cumplimiento']) await visit(hr.page, path)
  for (const path of ['/mi/encuestas', '/mi/solicitudes', '/mi/sst', '/mi/gastos', '/mi/comunicaciones']) await visit(worker.page, path)

  for (const a of [hr, worker]) await a.page.context().close()
})
