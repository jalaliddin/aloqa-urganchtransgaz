import { describe, expect, it } from 'vitest'
import { historicalDate } from './HistoricalPage'

describe('historicalDate', () => {
  it('shows a date only as precisely as it is known and never invents one', () => {
    expect(historicalDate({ dismantled_on: '2019-04-01', date_precision: 'month' })).toBe('04.2019')
    expect(historicalDate({ dismantled_on: '2016-01-01', date_precision: 'year' })).toBe('2016')
    expect(historicalDate({ dismantled_on: '2019-03-15', date_precision: 'exact' })).toBe('15.03.2019')
    expect(historicalDate({ dismantled_on: null, date_precision: 'unknown' })).toBe("noma'lum")
  })
})
