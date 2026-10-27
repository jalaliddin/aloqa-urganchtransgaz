import { expect, type Cookie, type Page } from '@playwright/test'

export const DEMO_PASSWORD = process.env.DEMO_PASSWORD ?? 'Demo12345'

/**
 * Session cookies per demo user, reused across tests in this worker. nginx limits login attempts
 * (brute-force protection), and the whole suite would otherwise hit that limit within a minute.
 */
const sessions = new Map<string, Cookie[]>()

export async function login(page: Page, user: string) {
  const navigation = page.getByRole('navigation', { name: 'Asosiy menyu' })
  const cached = sessions.get(user)
  if (cached) {
    await page.context().addCookies(cached)
    await page.goto('/')
    const signedIn = await navigation.waitFor({ state: 'visible', timeout: 5000 }).then(() => true, () => false)
    if (signedIn) return
    // The session ended (e.g. after a logout): sign in again below
    sessions.delete(user)
    await page.context().clearCookies()
  }

  await page.goto('/login')
  await page.getByLabel('Elektron pochta').fill(`${user}@demo.aloqa.local`)
  await page.getByLabel('Parol').fill(DEMO_PASSWORD)
  await page.getByRole('button', { name: 'Kirish' }).click()
  await expect(navigation).toBeVisible()
  sessions.set(user, await page.context().cookies())
}
