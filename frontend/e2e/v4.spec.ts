import { expect, test } from '@playwright/test'
import { login } from './helpers.ts'

/** v4: remaining-cable ledger, historical dismantling register, pre-dismantling estimates. */

test('dashboard shows historical dismantling, the remaining cable and estimates', async ({ page }) => {
  await login(page, 'rahbar')
  await expect(page.getByText('Oldin demontaj qilingan (tarixiy)', { exact: true })).toBeVisible()
  await expect(page.getByText('Demontaj uchun qoldiq', { exact: true })).toBeVisible()
  await expect(page.getByText('Smetalar', { exact: true })).toBeVisible()
})

test('historical register: approved, pending and unknown records; details with documents', async ({ page }) => {
  await login(page, 'rahbar')
  await page.goto('/historical')
  await expect(page.getByRole('heading', { name: 'Tarixiy demontaj reyestri' })).toBeVisible()
  const rows = page.getByRole('row')
  await expect(rows.filter({ hasText: 'Tasdiqlangan' }).first()).toBeVisible()
  await expect(rows.filter({ hasText: "Hujjatlari to'liq emas" }).first()).toBeVisible()
  await expect(rows.filter({ hasText: "noma'lum" }).first()).toBeVisible()

  await rows.filter({ hasText: 'Tasdiqlangan' }).first().click()
  const drawer = page.getByRole('dialog')
  await expect(drawer.getByText('Tarixiy demontaj yozuvi')).toBeVisible()
  await expect(drawer.getByText('DEMO 2019 demontaj dalolatnomasi (skan)')).toBeVisible()
})

test('an MGQB user records a historical dismantling with an unknown date', async ({ page }) => {
  await login(page, 'mgqb1')
  await page.goto('/historical')
  await page.getByRole('button', { name: "Yozuv qo'shish" }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByRole('combobox', { name: 'Kabel liniyasi' }).click()
  await page.getByRole('option').first().click()
  await dialog.getByRole('combobox', { name: 'Uchastka' }).click()
  await page.getByRole('option').first().click()
  await dialog.getByRole('combobox', { name: 'Kabel nusxasi' }).click()
  await page.getByRole('option').first().click()
  await dialog.getByRole('combobox', { name: 'Sana aniqligi' }).click()
  await page.getByRole('option', { name: "Sana noma'lum" }).click()
  await dialog.getByLabel("Ma'lumot manbasi").fill("E2E: sobiq xodim ma'lumoti")
  await dialog.getByRole('button', { name: 'Saqlash' }).click()
  // Saved, waiting for documents; the detail drawer opens
  await expect(page.getByRole('dialog').getByText("Hujjatlari to'liq emas").first()).toBeVisible()
})

test('line balance: route and cable metres apart, historical record listed', async ({ page }) => {
  await login(page, 'at')
  await page.goto('/registry/8?tab=balance')
  await expect(page.getByRole('heading', { name: "Kabel qoldig'i" })).toBeVisible()
  await expect(page.getByText('Demontaj uchun qoldiq, kabel-m').first()).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Tarixiy demontaj yozuvlari' })).toBeVisible()
  await expect(page.getByRole('cell', { name: 'Tasdiqlangan' }).first()).toBeVisible()
})

test('approved estimate: SMETA marking, cost per cable-metre, materials forecast and PDF', async ({ page }) => {
  await login(page, 'rahbar')
  await page.goto('/estimates')
  await page.getByRole('row').filter({ hasText: 'A: butun liniya' }).click()
  await expect(page.getByText('SMETA / TAXMINIY HISOB-KITOB')).toBeVisible()
  await expect(page.getByText('Demontaj uchun qoldiq').first()).toBeVisible()
  // The estimate opens on the pay-off analysis; the cost lines are the next tab
  await page.getByRole('tab', { name: '1. Xarajatlar smetasi' }).click()
  await expect(page.getByText('Jami smeta', { exact: true }).first()).toBeVisible()
  await expect(page.getByText(/so'm\/m$/).first()).toBeVisible()

  await page.getByRole('tab', { name: '2. Materiallar va ombor prognozi' }).click()
  await expect(page.getByRole('cell', { name: 'Kabel (butun)' })).toBeVisible()
  await expect(page.getByText('baho kiritilmagan').first()).toBeVisible()

  await page.getByRole('tab', { name: 'Tekshiruv va tasdiq' }).click()
  await expect(page.getByText('Narx tekshiruvi (buxgalteriya)')).toBeVisible()

  const download = page.waitForEvent('download')
  await page.getByRole('button', { name: 'PDF' }).click()
  expect((await download).suggestedFilename()).toMatch(/^smeta-SM-.*\.pdf$/)
})

test('a new estimate is calculated on the remaining cable; a line without price stays unpriced', async ({ page }) => {
  await login(page, 'mgqb1')
  await page.goto('/estimates')
  await page.getByRole('button', { name: 'Yangi smeta' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByRole('textbox', { name: 'Nomi' }).fill('E2E smeta')
  await dialog.getByRole('textbox', { name: 'Liniyalar' }).or(dialog.getByRole('combobox', { name: 'Liniyalar' })).first().click()
  await page.getByRole('option').first().click()
  await dialog.getByRole('button', { name: 'Hisoblash va yaratish' }).click()
  await expect(page.getByText('SMETA / TAXMINIY HISOB-KITOB')).toBeVisible()

  await page.getByRole('tab', { name: '1. Xarajatlar smetasi' }).click()
  await page.getByRole('button', { name: "Satr qo'shish" }).click()
  const line = page.getByRole('dialog')
  await line.getByRole('combobox', { name: 'Toifa' }).click()
  await page.getByRole('option', { name: 'Avtotransport' }).click()
  await line.getByRole('textbox', { name: 'Tavsif' }).fill('E2E transport')
  await line.getByRole('textbox', { name: 'Miqdor, reys' }).fill('3')
  const calc = line.getByLabel('Hisob-kitob')
  await expect(calc.getByText('= 3 reys')).toBeVisible()
  await expect(calc.getByText(/Narx kiritilmagan: summa hisoblanmaydi/)).toBeVisible()
  await line.getByRole('button', { name: 'Saqlash' }).click()
  await expect(page.getByText('narx kiritilmagan').first()).toBeVisible()
  await expect(page.getByText(/to'liq emas/).first()).toBeVisible()
  await expect(page.getByText("3 reys (qo'lda kiritilgan)")).toBeVisible()

  // A norm known as "1 man-day per 33 m" is turned into the norm per metre, and the calculation is shown before saving
  await page.getByRole('button', { name: "Satr qo'shish" }).click()
  await line.getByRole('combobox', { name: 'Toifa' }).click()
  await page.getByRole('option', { name: 'Ish haqi' }).click()
  await line.getByRole('textbox', { name: 'Tavsif' }).fill('E2E brigada')
  await line.getByRole('radio', { name: /Norma × kabel uzunligi/ }).click()
  await line.getByText(/necha metrga yetadi/).click()
  await line.getByRole('textbox', { name: /necha kabel-metrga yetadi/ }).fill('33')
  await expect(line.getByText(/Norma: 0,030303/)).toBeVisible()
  await line.getByRole('textbox', { name: 'Norma manbasi' }).fill('E2E norma')
  await line.getByRole('textbox', { name: /narxi, so'm/ }).fill('320000')
  await line.getByRole('textbox', { name: 'Narx manbasi' }).fill('E2E tarif')
  await expect(calc.getByText(/^0,030303 .+ × .+ kabel-m$/)).toBeVisible()
  await line.getByRole('button', { name: 'Saqlash' }).click()
  await expect(line).toHaveCount(0)
  await expect(page.getByText(/^0,030303 .+ × .+ kabel-m = /)).toBeVisible()
})

test('variants are compared side by side', async ({ page }) => {
  await login(page, 'rahbar')
  await page.goto('/estimates')
  await page.getByRole('checkbox', { name: /taqqoslashga/ }).nth(0).check()
  await page.getByRole('checkbox', { name: /taqqoslashga/ }).nth(1).check()
  await page.getByRole('button', { name: /Taqqoslash/ }).click()
  await expect(page.getByRole('heading', { name: 'Smeta variantlarini taqqoslash' })).toBeVisible()
  await expect(page.getByRole('cell', { name: 'Demontaj uchun qoldiq, kabel-m' })).toBeVisible()
})

test('historical layer is drawn on the map and can be switched off', async ({ page }) => {
  await login(page, 'at')
  await page.goto('/map')
  await expect(page.locator('path.historical-route').first()).toBeAttached({ timeout: 20_000 })
  await page.getByRole('button', { name: 'Tarixiy demontaj qatlami' }).click()
  await expect(page.locator('path.historical-route')).toHaveCount(0)
})
