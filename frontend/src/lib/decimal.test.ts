import { describe, expect, it } from 'vitest'
import { add, divide, multiply, scale } from './decimal'

describe('exact decimal previews (same half-up rule as the server)', () => {
  it('multiplies norm × metres and quantity × price without float noise', () => {
    expect(multiply('0.030000', '10068.00', 3)).toBe('302.040')
    expect(multiply('302.040', 320000, 2)).toBe('96652800.00')
    expect(multiply(0.1, 3, 2)).toBe('0.30')
    expect(multiply(1234567.891, 1, 3)).toBe('1234567.891')
  })

  it('rounds half-up at the given scale', () => {
    expect(multiply('1.005', '1', 2)).toBe('1.01')
    expect(multiply('0.0025', '1', 3)).toBe('0.003')
    expect(multiply('-1.005', '1', 2)).toBe('-1.01')
    expect(multiply('2.675', 1, 2)).toBe('2.68')
  })

  it('divides for per-metre figures and the "1 unit per N metres" norm', () => {
    expect(divide('164246400.00', '10068.00', 2)).toBe('16313.71')
    expect(divide(1, 33, 6)).toBe('0.030303')
    expect(divide(1, 0, 2)).toBeNull()
    expect(divide(2, 3, 2)).toBe('0.67')
  })

  it('scales a hand-entered quantity to another volume, rounding once', () => {
    expect(scale(6, '950.00', '1250.00', 3)).toBe('4.560')
    expect(scale(12, '2132', '10068', 3)).toBe('2.541')
  })

  it('adds money exactly, skipping a term that was not entered', () => {
    expect(add(2, '211428000.00', 0.1, 0.2)).toBe('211428000.30')
    expect(add(2, '100', '')).toBe('100.00')
    expect(add(2, '', null)).toBeNull()
  })

  it('missing inputs give no result, never 0', () => {
    expect(multiply('', 5, 2)).toBeNull()
    expect(multiply(null, 5, 2)).toBeNull()
    expect(multiply('abc', 5, 2)).toBeNull()
  })
})
