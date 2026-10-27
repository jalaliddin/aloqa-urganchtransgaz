import { expect, test } from '@playwright/test'
import { login } from './helpers.ts'

// Read-only against the DEMO data: incidents are never deleted, so the suite does not add new ones.

test('incident register keeps the three statuses apart and flags missing documents', async ({ page }) => {
  await login(page, 'rahbar')
  await page.goto('/incidents')
  const summary = page.getByLabel("Holatlar bo'yicha yig'ma")
  for (const label of ["Hujjat bilan tasdiqlangan o'g'irlik", "Gumon qilinayotgan o'g'irlik", "Aniqlashtirilishi kerak bo'lgan kamomad"]) {
    await expect(summary.getByText(label, { exact: true })).toBeVisible()
  }

  // A suspicion without documents: the gap is stated and confirmation is not offered
  await page.getByRole('link', { name: 'HD-2026-0002' }).click()
  await expect(page.getByText('Tasdiqlovchi hujjat ilova qilinmagan')).toBeVisible()
  await page.getByRole('button', { name: 'Tekshirish' }).click()
  const dialog = page.getByRole('dialog')
  await expect(dialog.getByRole('radio', { name: /hujjat asosida tasdiqlandi/ })).toBeDisabled()
  await dialog.getByRole('button', { name: 'Ortga' }).click()

  // The confirmed theft carries its documents (with issuer) and the verification decision
  await page.goto('/incidents')
  await page.getByRole('link', { name: 'HD-2026-0001' }).click()
  await expect(page.getByText('DEMO IIB javob xati')).toBeVisible()
  await expect(page.getByText(/DEMO tuman IIB/)).toBeVisible()
  await expect(page.getByRole('cell', { name: /dalolatnoma va IIB javobi asosida/ })).toBeVisible()
  await expect(page.getByText("Demontaj qilingan va omborga qabul qilingan miqdorlarga qo'shilmaydi.")).toBeVisible()
})

test('registration offers only a shortage or a suspicion, never a verdict', async ({ page }) => {
  await login(page, 'mgqb1')
  await page.goto('/incidents/new')
  await expect(page.getByRole('radio')).toHaveCount(2)
  await expect(page.getByRole('radio', { name: /tasdiqlangan/ })).toHaveCount(0)
  await page.getByRole('button', { name: 'Qayd etish' }).click()
  await expect(page.getByText('Asosiy kabel liniyasini tanlang')).toBeVisible()
  await expect(page.getByText("Yo'qolgan qism uzunligini metrda kiriting")).toBeVisible()
})

test('map shows stolen and missing parts as their own layer with details on click', async ({ page }) => {
  await login(page, 'rahbar')
  await page.goto('/map')
  const legend = page.getByLabel("O'g'irlik va kamomad hodisalari")
  await expect(legend.getByText("Gumon qilinayotgan o'g'irlik")).toBeVisible()

  const confirmedPin = page.locator('.leaflet-marker-icon.incident-pin--confirmed')
  await expect(confirmedPin).toHaveCount(1)
  // The layer filter hides a status without touching the routes
  // The layer state lives in the URL, so it updates a moment after the click
  await page.getByRole('button', { name: /O'g'irlik va kamomad qatlami/ }).click()
  const confirmedToggle = page.getByRole('checkbox', { name: "Hujjat bilan tasdiqlangan o'g'irlik" })
  await confirmedToggle.click()
  await expect(confirmedToggle).not.toBeChecked()
  await expect(confirmedPin).toHaveCount(0)
  await expect(page).toHaveURL(/incidents=suspected%2Cshortage|incidents=suspected,shortage/)

  await page.locator('.leaflet-marker-icon.incident-pin--suspected').click()
  const panel = page.getByLabel('Tanlangan hodisa')
  await expect(panel).toContainText('HD-2026-0002')
  await expect(panel.getByText('Tasdiqlovchi hujjat ilova qilinmagan.')).toBeVisible()
  await expect(panel.getByText('Hujjat biriktirilmagan')).toBeVisible()
  await panel.getByRole('link', { name: 'Batafsil' }).click()
  await expect(page).toHaveURL(/\/incidents\/\d+$/)
})
