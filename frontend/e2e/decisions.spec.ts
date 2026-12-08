import { expect, test } from '@playwright/test'
import { login } from './helpers.ts'

/** From the analysis to a decision on paper: commission protocol (bayonnoma) → order (buyruq). Read-only: the demo data stays as it is. */

test('estimate A: the signed protocol and the order drafted from it, both as PDF', async ({ page }) => {
  await login(page, 'rahbar')
  await page.goto('/estimates')
  await page.getByRole('row').filter({ hasText: 'A: butun liniya' }).click()
  await page.getByRole('tab', { name: 'Bayonnoma va buyruq' }).click()

  await expect(page.getByRole('heading', { name: /^Bayonnoma № BN-/ })).toBeVisible()
  await expect(page.getByText('Imzolangan', { exact: true })).toBeVisible()
  // A signed protocol is shown as the document that was signed
  await expect(page.getByText('Komissiya qaror qildi')).toBeVisible()
  await expect(page.getByText(/o'z kuchi bilan \(xo'jalik usulida\) demontaj qilinsin/).first()).toBeVisible()
  await expect(page.getByText('DEMO komissiya bayonnomasi (imzolangan skan)')).toBeVisible()
  const protocolPdf = page.waitForEvent('download')
  await page.getByRole('button', { name: 'Bayonnoma PDF' }).click()
  expect((await protocolPdf).suggestedFilename()).toMatch(/^bayonnoma-BN-.*\.pdf$/)

  // The order: items from the protocol's decisions; it cannot be registered without a signer and the signed scan
  await expect(page.getByRole('heading', { name: 'Buyruq loyihasi' })).toBeVisible()
  await expect(page.getByText("Ro'yxatga olish uchun qolgan shartlar")).toBeVisible()
  await expect(page.getByRole('button', { name: "Ro'yxatga olish" })).toBeDisabled()
  await expect(page.getByLabel('Sarlavha')).toHaveValue(/o'z kuchi bilan demontaj qilish to'g'risida/)
  await page.getByText("Hujjat ko'rinishi").last().click()
  await expect(page.getByText('BUYURAMAN:')).toBeVisible()
  const orderPdf = page.waitForEvent('download')
  await page.getByRole('button', { name: 'Buyruq PDF' }).click()
  expect((await orderPdf).suggestedFilename()).toMatch(/^buyruq-loyiha-\d+\.pdf$/)
})

test('without the decisions permission the protocol and the order are read-only', async ({ page }) => {
  await login(page, 'at')
  await page.goto('/estimates')
  await page.getByRole('row').filter({ hasText: 'A: butun liniya' }).click()
  await page.getByRole('tab', { name: 'Bayonnoma va buyruq' }).click()
  await expect(page.getByText('BUYURAMAN:')).toBeVisible()
  await expect(page.getByRole('button', { name: "Ro'yxatga olish" })).toHaveCount(0)
  await expect(page.getByRole('button', { name: 'Bekor qilish' })).toHaveCount(0)
})
