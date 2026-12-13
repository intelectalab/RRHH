import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page } from 'playwright/test'
import { EMAIL, PASSWORD, signInWithEmail, skipTour } from './support'

/**
 * QA-10 · Accesibilidad WCAG 2.2 AA en cada cambio de interfaz: axe sobre las pantallas principales del colaborador,
 * del jefe y de RR.HH., en tema claro y oscuro. Fallan los hallazgos graves y críticos (contraste, nombres
 * accesibles, etiquetas de formularios, roles ARIA). Además, la navegación con teclado: saltar al contenido, abrir y
 * cerrar un diálogo sin ratón y volver el foco a quien lo abrió.
 */
const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']
const PUBLIC = ['/ingresar', '/activar-cuenta', '/recuperar-clave', '/denuncias', '/empleos']
const APP = ['/', '/personas', '/aprobaciones', '/tiempo/vacaciones', '/tiempo/ausencias', '/calendario', '/nomina/periodos', '/mi', '/mi/boletas', '/mi/asistencia', '/mi/solicitudes', '/configuracion']

async function audit(page: Page, path: string): Promise<string[]> {
  await page.goto(path)
  await page.waitForLoadState('networkidle')
  await skipTour(page, 1_500)
  const result = await new AxeBuilder({ page }).withTags(TAGS).analyze()
  return result.violations
    .filter((v) => v.impact === 'serious' || v.impact === 'critical')
    .map((v) => `${path} · ${v.id} (${v.impact}) · ${v.nodes.slice(0, 3).map((n) => n.target.join(' ')).join(' | ')}`)
}

for (const scheme of ['light', 'dark'] as const) {
  test(`accesibilidad AA sin hallazgos graves · tema ${scheme === 'light' ? 'claro' : 'oscuro'}`, async ({ page }) => {
    test.setTimeout(300_000)
    await page.emulateMedia({ colorScheme: scheme })
    const found: string[] = []
    for (const path of PUBLIC) found.push(...await audit(page, path))
    if (PASSWORD !== '') {
      await signInWithEmail(page, EMAIL, PASSWORD)
      for (const path of APP) found.push(...await audit(page, path))
    }
    expect(found, found.join('\n')).toEqual([])
  })
}

test('teclado: saltar al contenido, abrir un diálogo y cerrarlo sin ratón', async ({ page }) => {
  test.skip(PASSWORD === '', 'Falta E2E_ADMIN_PASSWORD.')
  await signInWithEmail(page, EMAIL, PASSWORD)
  await page.goto('/tiempo/vacaciones')
  await skipTour(page, 1_500)
  // El primer Tab lleva al enlace «Saltar al contenido»; Enter mueve el foco al contenido principal.
  await page.keyboard.press('Tab')
  await expect(page.getByRole('link', { name: 'Saltar al contenido' })).toBeFocused()
  await page.keyboard.press('Enter')
  await expect.poll(() => page.evaluate(() => document.activeElement?.closest('#contenido') !== null || location.hash === '#contenido')).toBe(true)
  // El botón principal se alcanza con Tab y abre el diálogo con Enter; Escape lo cierra y el foco vuelve al botón.
  const open = page.getByRole('button', { name: 'Solicitar vacaciones' })
  let reached = false
  for (let i = 0; i < 40 && !reached; i++) {
    await page.keyboard.press('Tab')
    reached = await open.evaluate((el) => el === document.activeElement).catch(() => false)
  }
  expect(reached, 'El botón se alcanza solo con Tab').toBe(true)
  await page.keyboard.press('Enter')
  const dialog = page.getByRole('dialog')
  await expect(dialog).toBeVisible()
  await expect.poll(() => page.evaluate(() => document.activeElement?.closest('[role="dialog"]') !== null), { message: 'El foco entra al diálogo' }).toBe(true)
  await page.keyboard.press('Escape')
  await expect(dialog).toHaveCount(0)
  await expect(open).toBeFocused()
})
