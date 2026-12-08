import { expect, test, type Page } from '@playwright/test'
import { login } from './helpers.ts'

/** v3: parallel cables, dynamic materials, dismantling expenses and map messages. */

/** Routes are drawn on a canvas; their start/end pegs (or clusters of them) are DOM markers. */
const routesShown = (page: Page) => page.locator('.leaflet-marker-pane .leaflet-marker-icon').first()

const imageryZooms = async (page: Page) =>
  (await page.locator('img.leaflet-tile[src*="World_Imagery"]').evaluateAll((imgs) => imgs.map((img) => (img as HTMLImageElement).src)))
    .map((src) => Number(/\/tile\/(\d+)\//.exec(src)?.[1]))
    .filter((z) => !Number.isNaN(z))

test('dashboard keeps route km and physical cable-km as two figures', async ({ page }) => {
  await login(page, 'rahbar')
  await expect(page.getByText('Jami trassa uzunligi', { exact: true })).toBeVisible()
  await expect(page.getByText('Fizik kabel uzunligi', { exact: true })).toBeVisible()
  await expect(page.getByText(/kabel-km$/).first()).toBeVisible()
  // Materials come from the dictionary
  await expect(page.getByRole('heading', { name: 'Kabel tarkibidagi materiallar' })).toBeVisible()
  await expect(page.getByRole('cell', { name: 'Alyuminiy' })).toBeVisible()
})

test('a trench with two cables shows each cable and its own composition', async ({ page }) => {
  await login(page, 'at')
  await page.goto('/registry/8?tab=segments')
  await expect(page.getByText('↳ Zaxira kabel').first()).toBeVisible()
  await expect(page.getByText('↳ Asosiy kabel').first()).toBeVisible()

  await page.goto('/registry/8?tab=metal')
  await expect(page.getByRole('columnheader', { name: 'Fizik uzunlik' }).first()).toBeVisible()
  await expect(page.getByText('↳ Zaxira kabel').first()).toBeVisible()
  // The reserve cable is of another brand: the segment has no single value per metre
  await expect(page.getByText('turlicha').first()).toBeVisible()
})

test('order expenses: approved total, cost per cable metre and pending lines apart', async ({ page }) => {
  await login(page, 'rahbar')
  await page.goto('/dismantling/1')
  const panel = page.getByLabel('Demontaj xarajatlari')
  await expect(panel.getByRole('heading', { name: 'Demontaj xarajatlari' })).toBeVisible()
  await expect(panel.getByText('1 kabel-metr tannarxi')).toBeVisible()
  await expect(panel.getByText(/so'm\/m$/)).toBeVisible()
  await expect(panel.getByText('Tasdiqlanmagan', { exact: true })).toBeVisible()
  await expect(panel.getByText('Ish haqi: ', { exact: false }).first()).toBeVisible()
})

test('an MGQB user enters an expense as a draft; the amount is computed', async ({ page }) => {
  await login(page, 'mgqb1')
  await page.goto('/dismantling/1')
  const panel = page.getByLabel('Demontaj xarajatlari')
  await panel.getByRole('button', { name: 'Xarajat kiritish' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByRole('combobox', { name: 'Toifa' }).click()
  await page.getByRole('option', { name: 'Asbob-uskunalar' }).click()
  await dialog.getByRole('textbox', { name: 'Tavsif' }).fill('E2E: kabel kesgich ijarasi')
  await dialog.getByRole('textbox', { name: /^Miqdor,/ }).fill('2')
  await dialog.getByRole('textbox', { name: /narxi, so'm/ }).fill('150000')
  // The amount is shown as the calculation it is, in the expense's own unit
  const calc = dialog.getByLabel('Hisob-kitob')
  await expect(calc.getByText(/^2 .+ × 150 000 so'm$/)).toBeVisible()
  await expect(calc.getByText("= 300 000 so'm")).toBeVisible()
  await dialog.getByRole('button', { name: 'Saqlash' }).click()
  await expect(panel.getByText('E2E: kabel kesgich ijarasi').first()).toBeVisible()
})

test('users without expense rights do not see amounts', async ({ page }) => {
  await login(page, 'at')
  await page.goto('/dismantling/1')
  await expect(page.getByLabel('Materiallar balansi')).toBeVisible()
  await expect(page.getByLabel('Demontaj xarajatlari')).toHaveCount(0)
})

test('cost report has a column per category and exports to PDF', async ({ page }) => {
  await login(page, 'buxgalter')
  await page.goto('/reports?report=dismantling_costs')
  await expect(page.getByRole('heading', { name: 'Demontaj xarajatlari va 1 kabel-metr tannarxi' })).toBeVisible()
  await expect(page.getByRole('columnheader', { name: /Ish haqi/ })).toBeVisible()
  await expect(page.getByRole('columnheader', { name: /1 kabel-metr tannarxi/ })).toBeVisible()
  await expect(page.getByRole('combobox', { name: 'Xarajat toifasi' })).toBeVisible()
  const download = page.waitForEvent('download')
  await page.getByRole('button', { name: 'PDF' }).click()
  expect((await download).suggestedFilename()).toMatch(/^dismantling_costs-.*\.pdf$/)
})

test('administrator sees the material dictionary in settings', async ({ page }) => {
  await login(page, 'admin')
  await page.goto('/settings?tab=materials')
  await expect(page.getByRole('cell', { name: "Qo'rg'oshin" })).toBeVisible()
  await expect(page.getByRole('button', { name: "Material qo'shish" })).toBeVisible()
})

test.describe('map', () => {
  test('high zoom on satellite never requests imagery levels that do not exist', async ({ page }) => {
    await login(page, 'at')
    await page.goto('/map')
    const control = page.locator('.leaflet-control-layers')
    await control.hover()
    await control.getByLabel("Sun'iy yo'ldosh").check()
    await expect(page.locator('img.leaflet-tile[src*="World_Imagery"]').first()).toBeAttached()

    const zoomIn = page.locator('.leaflet-control-zoom-in')
    for (let i = 0; i < 12 && !(await zoomIn.evaluate((el) => el.classList.contains('leaflet-disabled'))); i++) {
      await zoomIn.click()
      await page.waitForTimeout(350)
    }
    await page.waitForTimeout(1500)
    const zooms = await imageryZooms(page)
    expect(zooms.length).toBeGreaterThan(0)
    // Esri World Imagery ends at z17 in Khorezm: deeper levels are upscaled, never fetched
    expect(Math.max(...zooms)).toBeLessThanOrEqual(17)
    await expect(page.getByText(/Map data not yet available/)).toHaveCount(0)
  })

  test('a failing tile server is reported while the routes stay on the map', async ({ page }) => {
    await page.route('**/World_Imagery/**', (route) => route.abort())
    await login(page, 'at')
    await page.goto('/map')
    await expect(routesShown(page)).toBeAttached()
    const control = page.locator('.leaflet-control-layers')
    await control.hover()
    await control.getByLabel("Sun'iy yo'ldosh").check()
    await expect(page.getByText(/Fon xarita tile'lari yuklanmadi/)).toBeVisible()
    await expect(routesShown(page)).toBeAttached()
  })

  test('an API error is reported separately and can be retried; the base map keeps working', async ({ page }) => {
    let fail = true
    await page.route('**/api/map/features**', (route) => (fail ? route.fulfill({ status: 500, body: '{"message":"Server xatosi"}', contentType: 'application/json' }) : route.continue()))
    await login(page, 'at')
    await page.goto('/map')
    await expect(page.getByText(/Kabel trassalari yuklanmadi/)).toBeVisible({ timeout: 20_000 })
    await expect(page.locator('img.leaflet-tile').first()).toBeAttached()
    fail = false
    await page.getByRole('button', { name: 'Qayta urinish' }).click()
    await expect(routesShown(page)).toBeAttached()
    await expect(page.getByText(/Kabel trassalari yuklanmadi/)).toHaveCount(0)
  })

  test('offline: a clear message, and already loaded routes stay visible', async ({ page, context }) => {
    await login(page, 'at')
    await page.goto('/map')
    await expect(routesShown(page)).toBeAttached()
    await context.setOffline(true)
    await expect(page.getByText(/Internet aloqasi yo'q/)).toBeVisible()
    await expect(routesShown(page)).toBeAttached()
    await context.setOffline(false)
  })
})
