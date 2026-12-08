import { expect, test } from '@playwright/test'
import { login } from './helpers.ts'

/** Does dismantling pay off: one metre of cable, variants, exchange question and a written conclusion. */

test('a metal-rich line: own forces pay off, a recommendation and an exchange answer are given', async ({ page }) => {
  await login(page, 'rahbar')
  await page.goto('/estimates')
  await page.getByRole('row').filter({ hasText: 'A: butun liniya' }).click()
  await expect(page.getByRole('tab', { name: "O'zini oqlaydimi? Variantlar va xulosa" })).toHaveAttribute('aria-selected', 'true')
  await expect(page.getByRole('heading', { name: "O'zini oqlaydi", exact: true })).toBeVisible()
  await expect(page.getByText(/1 metr kabeldan/).first()).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Variantlar' })).toBeVisible()
  await expect(page.getByLabel("O'z kuchimiz bilan (xo'jalik usuli)").getByText('Tavsiya')).toBeVisible()
  await expect(page.getByLabel('Birja savdosi').getByText(/iqtisodiy jihatdan maqsadga muvofiq/)).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Xulosa' })).toBeVisible()

  const download = page.waitForEvent('download')
  await page.getByRole('button', { name: 'Asoslash PDF' }).click()
  expect((await download).suggestedFilename()).toMatch(/^iqtisodiy-asoslash-SM-.*\.pdf$/)
})

test('a thin cable: the scrap does not cover the work; leave in place, no exchange', async ({ page }) => {
  await login(page, 'rahbar')
  await page.goto('/estimates')
  await page.getByRole('row').filter({ hasText: 'kam metalli kabel' }).click()
  await expect(page.getByRole('heading', { name: "O'zini oqlamaydi", exact: true })).toBeVisible()
  await expect(page.getByRole('cell', { name: "Qora metall (po'lat zirh)" }).first()).toBeVisible()
  await expect(page.getByLabel('Joyida qoldirish').getByText('Tavsiya')).toBeVisible()
  await expect(page.getByLabel('Birja savdosi').getByText(/xaridor uchun foydasiz/)).toBeVisible()
  await expect(page.getByLabel('Zararsizlik nuqtasi').getByText(/erishib bo'lmaydi/)).toBeVisible()
})

test('variant inputs: a contractor price changes the comparison, and clearing it removes the variant', async ({ page }) => {
  await login(page, 'rahbar')
  await page.goto('/estimates')
  await page.getByRole('row').filter({ hasText: 'kam metalli kabel' }).click()
  const contractor = page.getByLabel('Pudratchi orqali')
  const setPrice = async (price: string, source: string) => {
    await page.getByRole('button', { name: "Variant ma'lumotlari" }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByLabel("1 kabel-metr narxi, so'm").fill(price)
    await dialog.getByLabel('Narx manbasi').fill(source)
    await dialog.getByRole('button', { name: 'Saqlash va qayta hisoblash' }).click()
    await expect(dialog).toHaveCount(0)
  }
  await setPrice('12000', 'E2E pudratchi taklifi')
  await expect(contractor.getByText("O'zini oqlamaydi")).toBeVisible()
  // Empty = not entered: the variant drops out of the comparison (the demo data is left as it was)
  await setPrice('', '')
  await expect(contractor.getByText("Ma'lumot kiritilmagan")).toBeVisible()
})

test('the price list is kept by accounting', async ({ page }) => {
  await login(page, 'buxgalter')
  await page.goto('/settings?tab=prices')
  await expect(page.getByRole('cell', { name: "Qora metall (po'lat zirh)" }).first()).toBeVisible()
  await expect(page.getByRole('button', { name: 'Narx kiritish' })).toBeVisible()
})

test('each MGQB keeps its own prices, its smeta uses them and other MGQBs do not see them', async ({ page }) => {
  await login(page, 'mgqb2')
  await page.goto('/settings?tab=prices')
  await expect(page.getByText('DEMO MGQB-2 narxlari')).toBeVisible()
  const steel = page.getByRole('row').filter({ hasText: "Qora metall (po'lat zirh)" }).first()
  await expect(steel.getByText(/3\s100,00/).first()).toBeVisible()
  await expect(steel.getByText('DEMO MGQB-2')).toBeVisible()
  // The form is fixed to its own organization (nothing is saved: prices are never deleted)
  await page.getByRole('button', { name: 'Narx kiritish' }).click()
  const dialog = page.getByRole('dialog')
  await expect(dialog.getByRole('combobox', { name: 'Kimning narxi' })).toBeDisabled()
  await expect(dialog.getByRole('combobox', { name: 'Kimning narxi' })).toHaveValue('DEMO MGQB-2')
  await dialog.getByRole('button', { name: 'Bekor qilish' }).click()

  // Its own smeta takes its own steel price before the company-wide one
  await page.goto('/estimates')
  await page.getByRole('row').filter({ hasText: 'kam metalli kabel' }).click()
  await expect(page.getByRole('row').filter({ hasText: "Qora metall (po'lat zirh)" }).first().getByText(/3\s100\/kg/)).toBeVisible()

  // Another MGQB, in a clean session
  await page.context().clearCookies()
  await login(page, 'mgqb1')
  await page.goto('/settings?tab=prices')
  await expect(page.getByText('DEMO MGQB-1 narxlari')).toBeVisible()
  await expect(page.getByText('DEMO MGQB-2')).toHaveCount(0)
})
