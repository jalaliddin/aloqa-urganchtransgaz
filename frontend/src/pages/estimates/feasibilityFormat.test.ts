import { describe, expect, it } from 'vitest'
import { moneyRange, recommendationDetail, signedMoney } from './feasibilityFormat'

describe('feasibility figures', () => {
  it('shows an exact figure as is and a figure with unknown parts as a lower bound, never as 0', () => {
    expect(moneyRange('20000000.00', '20000000.00')).toBe("20 000 000,00 so'm")
    expect(moneyRange('10000000.00', null)).toBe("≥ 10 000 000,00 so'm")
    expect(moneyRange(null, null)).toBe('—')
    expect(moneyRange('1.00', '2.00')).toBe("1,00 so'm … 2,00 so'm")
  })

  it('signs a net result', () => {
    expect(signedMoney('5000.00')).toBe("+5 000,00 so'm")
    expect(signedMoney('-14121.10')).toBe("−14 121,10 so'm")
    expect(signedMoney(null)).toBe('—')
  })

  it('drops the variant name from the recommendation where the box already shows it', () => {
    expect(recommendationDetail("Tavsiya: O'z kuchimiz bilan. Sof natija 20 000 000 so'm.", "O'z kuchimiz bilan")).toBe("Sof natija 20 000 000 so'm.")
    expect(recommendationDetail('Tavsiya: Joyida qoldirish — barcha variantlar zararli.', 'Joyida qoldirish')).toBe('Barcha variantlar zararli.')
    expect(recommendationDetail("Eng yaxshi variantni aniqlab bo'lmaydi.", undefined)).toBe("Eng yaxshi variantni aniqlab bo'lmaydi.")
  })
})
