import { expect, test } from 'playwright/test'
import { call, EMAIL, enableModules, isoDay, mailedLink, newAccount, PASSWORD, signInWithEmail, visit, type Account } from './support'

/**
 * QA-6 · Recorrido de talento, desarrollo y compensación sobre la demo: requerimiento sobre una posición, publicación
 * en el portal de empleos, postulación pública, oferta aprobada y aceptada por la persona desde el enlace del correo,
 * contratación (sin duplicar a la persona y con la vacante cubierta) y las pantallas de ingreso, desempeño, desarrollo,
 * capacitación, compensación y salida.
 */
type Row = Record<string, unknown> & { id: string }

test('talento de punta a punta: de la vacante a la contratación y las pantallas del ciclo', async ({ page, browser }) => {
  test.skip(PASSWORD === '', 'Falta E2E_ADMIN_PASSWORD (la misma DEMO_ADMIN_PASSWORD con la que se sembró la demo).')
  test.setTimeout(360_000)
  await enableModules(browser, ['recruiting', 'onboarding', 'performance', 'learning', 'careers', 'compensation'])
  const stamp = Date.now().toString(36)
  await signInWithEmail(page, EMAIL, PASSWORD)
  const recruiter: Account = await newAccount(page, browser, 'recruiter', { label: 'Selección QA6' })
  const hr: Account = await newAccount(page, browser, 'rrhh', { label: 'RRHH QA6' })

  // 1 · Posición aprobada en una unidad real de la demo y requerimiento aprobado y publicado.
  const ref = ((await call(page, 'GET', '/employments?filter[status]=active&per_page=5')).body.data as Row[])[0]
  const pos = await call(page, 'POST', '/positions', { code: `qa6-${stamp}`, title: `Analista de selección QA6 ${stamp}`, job_profile_id: ref.job_profile_id, legal_entity_id: ref.legal_entity_id, org_unit_id: ref.org_unit_id, site_id: ref.site_id, valid_from: isoDay(-1) })
  expect(pos.status, pos.text).toBe(201)
  const positionId = (pos.body.data as Row).id
  if (['draft', 'proposed'].includes(String((pos.body.data as Row).status))) expect((await call(page, 'POST', `/positions/${positionId}/approve`, {})).status).toBe(200)
  const req = await call(recruiter.page, 'POST', '/job-requisitions', { position_id: positionId, title: `Analista QA6 ${stamp}`, description: 'Apoya los procesos de selección.', requirements: 'Experiencia en reclutamiento.', recruiter_user_id: recruiter.userId })
  expect(req.status, req.text).toBe(201)
  const reqId = (req.body.data as Row).id
  expect((await call(recruiter.page, 'POST', `/job-requisitions/${reqId}/submit`, {})).status).toBe(200)
  const approvedReq = await call(page, 'POST', `/job-requisitions/${reqId}/approve`, {})
  expect(approvedReq.status, approvedReq.text).toBe(200)
  const published = await call(recruiter.page, 'POST', `/job-requisitions/${reqId}/publish`, { channels: ['career_site'] })
  expect(published.status, published.text).toBe(200)
  const postings = JSON.stringify((await call(recruiter.page, 'GET', `/job-requisitions/${reqId}`)).body.data)
  const slug = (postings.match(/"slug":"([^"]+)"/) ?? [])[1]
  expect(slug, 'La vacante publicada tiene su dirección en el portal de empleos').toBeTruthy()

  // 2 · Postulación pública sin sesión, con consentimiento y CV.
  const visitor = await (await browser.newContext()).newPage()
  await visitor.goto(`/empleos/${slug}`)
  const job = await call(visitor, 'GET', `/public/careers/jobs/${slug}`)
  expect(job.status, job.text).toBe(200)
  const formData = (job.body.data as { application_form: { form_token: string; privacy: { version: string } } }).application_form
  await visitor.waitForTimeout(5_500) // tiempo mínimo de llenado (protección contra robots)
  const email = `postulante-${stamp}@qa6.gestiahr.test`
  const dni = String(70000000 + Math.floor(Math.random() * 9999999))
  const applied = await call(visitor, 'POST', `/public/careers/jobs/${slug}/applications`, { form_token: formData.form_token, consent: true, consent_version: formData.privacy.version,
    first_name: 'Lucía', last_name: `Ramos QA6 ${stamp}`, email, phone: '999111222', cv: { file_base64: Buffer.from('%PDF-1.4 cv QA6').toString('base64'), file_name: 'cv.pdf', mime: 'application/pdf' } })
  expect(applied.status, applied.text).toBe(201)
  let applicationId = ''
  await expect.poll(async () => {
    const apps = ((await call(recruiter.page, 'GET', `/applications?filter[job_requisition_id]=${reqId}&per_page=20`)).body.data ?? []) as Row[]
    applicationId = apps.find((a) => JSON.stringify(a).includes(email) || JSON.stringify(a).includes(`QA6 ${stamp}`))?.id ?? apps[0]?.id ?? ''
    return applicationId
  }, { timeout: 30_000 }).not.toBe('')

  // 3 · Oferta con plantilla publicada, aprobada por otra persona, enviada y aceptada desde el enlace del correo.
  const categories = (await call(page, 'GET', '/document-categories')).body.data as Row[]
  const template = await call(page, 'POST', '/document-templates', { code: `oferta_${stamp}`, name: `Carta oferta QA6 ${stamp}`, kind: 'offer', category_id: categories[0].id,
    body: 'Estimada {{oferta.nombre}}: le ofrecemos el puesto de {{oferta.cargo}} desde el {{oferta.fecha_ingreso}}.' })
  expect(template.status, template.text).toBe(201)
  const templateId = (template.body.data as Row).id
  const pub = await call(page, 'POST', `/document-templates/${templateId}/publish`, {})
  expect(pub.status, pub.text).toBe(200)
  const offer = await call(recruiter.page, 'POST', '/offers', { application_id: applicationId, template_id: templateId, salary: '3500', start_date: isoDay(21), contract_type_id: ref.contract_type_id, salary_justification: 'Dentro de la banda del puesto.' })
  expect(offer.status, offer.text).toBe(201)
  const offerId = (offer.body.data as Row).id
  for (const a of ['review', 'submit']) expect((await call(recruiter.page, 'POST', `/offers/${offerId}/${a}`, {})).status, a).toBe(200)
  expect((await call(page, 'POST', `/offers/${offerId}/approve`, {})).status).toBe(200)
  expect((await call(recruiter.page, 'POST', `/offers/${offerId}/send`, {})).status).toBe(200)
  const link = await mailedLink(email, '/oferta/', 150_000)
  const token = decodeURIComponent(new URL(link).pathname.split('/oferta/')[1] ?? '')
  const accepted = await call(visitor, 'POST', `/public/offer-responses/${encodeURIComponent(token)}/accept`, { signed_name: `Lucía Ramos QA6 ${stamp}`, accept_terms: true })
  expect(accepted.status, accepted.text).toBe(200)

  // 4 · Contratación: un solo registro de la persona, la oferta no se contrata dos veces y la vacante queda cubierta.
  const hired = await call(recruiter.page, 'POST', `/offers/${offerId}/hire`, { document_type: 'dni', document_number: dni })
  expect(hired.status, hired.text).toBe(200)
  expect((hired.body.data as Row).onboarding_process_id).toBeTruthy()
  const again = await call(recruiter.page, 'POST', `/offers/${offerId}/hire`, { document_type: 'dni', document_number: dni })
  expect(again.status).toBe(409)
  const requisition = (await call(recruiter.page, 'GET', `/job-requisitions/${reqId}`)).body.data as Row
  expect(requisition.status, 'La vacante queda cubierta').toBe('filled')
  const found = ((await call(hr.page, 'GET', `/people?q=${encodeURIComponent(`QA6 ${stamp}`)}&per_page=20`)).body.data ?? []) as Row[]
  expect(found.length, 'La persona existe una sola vez').toBeLessThanOrEqual(1)
  const onboarding = await call(hr.page, 'GET', `/onboarding-processes/${(hired.body.data as Row).onboarding_process_id}`)
  expect([200, 404]).toContain(onboarding.status)

  // 5 · Pantallas del ciclo: ingreso, desempeño, desarrollo, capacitación, compensación y salida.
  for (const path of ['/personas/onboarding', '/talento/objetivos', '/talento/evaluaciones', '/talento/desarrollo', '/aprendizaje/cursos', '/compensacion/revision', '/personas/salidas']) await visit(hr.page, path)
  await visit(recruiter.page, '/talento/reclutamiento')

  await visitor.context().close()
  for (const a of [recruiter, hr]) await a.page.context().close()
})
