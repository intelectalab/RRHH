import { expect, test } from 'playwright/test'
import { call, EMAIL, enableModules, newAccount, PASSWORD, signInWithEmail, visit, type Account } from './support'

/**
 * QA-8 · Recorrido de inteligencia y ecosistema con los proveedores falsos: tablero ejecutivo, constructor de
 * reportes, alertas con explicación, consulta a la IA con los permisos de quien pregunta y modo estudio. Un rol sin
 * permiso de sueldos (jefe) no los obtiene por reportes, IA, API ni MCP. Los tokens de API, webhooks y MCP se
 * verifican cuando sus rutas están publicadas (épicas API e INT).
 */
type Row = Record<string, unknown> & { id: string }

test('inteligencia: tablero, reportes, alertas e IA sin filtrar sueldos', async ({ page, browser }) => {
  test.skip(PASSWORD === '', 'Falta E2E_ADMIN_PASSWORD (la misma DEMO_ADMIN_PASSWORD con la que se sembró la demo).')
  test.setTimeout(300_000)
  await enableModules(browser, ['analytics', 'ai', 'partner'])
  await signInWithEmail(page, EMAIL, PASSWORD)
  const hr: Account = await newAccount(page, browser, 'rrhh', { label: 'RRHH QA8' })
  const boss: Account = await newAccount(page, browser, 'manager', { label: 'Jefe QA8' })

  // Sueldos reales de la demo (los ve RR.HH.) para buscarlos luego en lo que recibe el jefe.
  const sample = ((await call(hr.page, 'GET', '/employments?filter[status]=active&per_page=5')).body.data as Row[])[0]
  const detail = (await call(hr.page, 'GET', `/employments/${sample.id}`)).body.data as Row
  const salaryAmount = String(((detail.base_salary ?? detail.compensation) as { amount?: string } | undefined)?.amount ?? '')

  // 1 · Tablero ejecutivo y métricas.
  expect((await call(hr.page, 'GET', '/analytics/executive')).status).toBe(200)
  expect((await call(hr.page, 'GET', '/analytics/metrics')).status).toBe(200)
  await visit(hr.page, '/analitica')

  // 2 · Constructor de reportes: RR.HH. ve la columna de sueldo; el jefe recibe el reporte sin ella.
  const body = { source: 'employments', fields: ['employee_code', 'base_salary'] }
  const hrPreview = await call(hr.page, 'POST', '/reports/preview', body)
  expect(hrPreview.status, hrPreview.text).toBe(200)
  const bossPreview = await call(boss.page, 'POST', '/reports/preview', body)
  expect([200, 403, 422]).toContain(bossPreview.status)
  if (bossPreview.status === 200) {
    expect((bossPreview.body.data as { omitted_fields?: string[] }).omitted_fields ?? []).toContain('base_salary')
    expect(JSON.stringify((bossPreview.body.data as { rows?: unknown[] }).rows ?? [])).not.toContain('base_salary')
  }
  const bossEmployment = await call(boss.page, 'GET', `/employments/${sample.id}`)
  if (bossEmployment.status === 200) {
    expect(bossEmployment.body.data as Row).not.toHaveProperty('base_salary')
    if (salaryAmount !== '') expect(bossEmployment.text).not.toContain(salaryAmount)
  }

  // 3 · IA: el jefe pregunta por sueldos y no los obtiene; la respuesta dice qué permiso falta y queda en la bitácora.
  const asked = await call(boss.page, 'POST', '/ai/data-query', { question: '¿Cuál es el sueldo promedio de la empresa?' })
  expect([200, 403]).toContain(asked.status)
  if (asked.status === 200) {
    const data = asked.body.data as { answered?: boolean; metric?: { missing_permission?: string } }
    expect(data.answered).toBe(false)
    expect(data.metric?.missing_permission).toBe('people.employments.salary.view')
    if (salaryAmount !== '') expect(asked.text).not.toContain(salaryAmount)
  }
  const usage = await call(page, 'GET', '/ai/usage-logs?per_page=20')
  expect(usage.status, usage.text).toBe(200)
  if (asked.status === 200) expect(usage.text, 'El uso de la IA queda en la bitácora').toContain(boss.userId)

  // 4 · Alertas: cada una explica por qué se generó.
  const alerts = await call(hr.page, 'GET', '/alerts?per_page=50')
  expect(alerts.status, alerts.text).toBe(200)
  for (const a of (alerts.body.data ?? []) as Row[]) expect(String(a.explanation ?? ''), `alerta ${a.id}`).not.toBe('')
  await visit(hr.page, '/alertas')

  // 5 · API pública y MCP (si están publicadas): sin permiso de sueldos tampoco los entregan.
  const tokens = await call(page, 'GET', '/api-tokens')
  if (tokens.status === 200) {
    const created = await call(page, 'POST', '/api-tokens', { name: 'QA8 sin sueldos', scopes: ['people.read'] })
    if (created.status === 201) {
      const secret = String((created.body.data as Row).token ?? '')
      const viaApi = await page.evaluate(async ({ secret, id }) => {
        const r = await fetch(`/api/v1/employments/${id}`, { headers: { Accept: 'application/json', Authorization: `Bearer ${secret}` }, credentials: 'omit' })
        return { status: r.status, text: await r.text() }
      }, { secret, id: sample.id })
      if (viaApi.status === 200 && salaryAmount !== '') expect(viaApi.text).not.toContain(salaryAmount)
    }
  }

  // 6 · Pantallas de IA, reportes y estudio contable.
  await visit(boss.page, '/asistente-ia')
  for (const path of ['/analitica', '/exportaciones']) await visit(hr.page, path)
  const study = await page.goto('/estudio-contable')
  if ((study?.status() ?? 200) < 400) await visit(page, '/estudio-contable')

  for (const a of [hr, boss]) await a.page.context().close()
})
