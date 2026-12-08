/**
 * Exact decimal arithmetic for previews in forms (quantity × price, norm × metres). The server computes and stores the
 * real figures with the same rule — half-up rounding at a fixed scale — so a preview never differs by a tiyin, which
 * binary floating point (0.1 × 3, 1.005 × 100) would.
 */

type Input = string | number | null | undefined | ''

interface Scaled {
  digits: bigint
  scale: number
}

function parse(value: Input): Scaled | null {
  if (value === null || value === undefined || value === '') return null
  // A number's shortest round-trip form ("1234567.891"), not toFixed, which would expose binary noise
  let text = typeof value === 'number' ? (!Number.isFinite(value) ? '' : /e/i.test(String(value)) ? value.toFixed(20) : String(value)) : value.trim().replace(/\s/g, '').replace(',', '.')
  if (!/^-?\d+(\.\d+)?$/.test(text)) return null
  const negative = text.startsWith('-')
  if (negative) text = text.slice(1)
  const [integer, fraction = ''] = text.split('.')
  const digits = BigInt(integer + fraction)
  return { digits: negative ? -digits : digits, scale: fraction.length }
}

const TEN = BigInt(10)
const pow10 = (n: number) => TEN ** BigInt(n)

/** Rounds digits / 10^drop half-up (away from zero on .5, like brick/math HALF_UP). */
function dropHalfUp(digits: bigint, drop: number): bigint {
  if (drop <= 0) return digits * pow10(-drop)
  const divisor = pow10(drop)
  const negative = digits < BigInt(0)
  const abs = negative ? -digits : digits
  let q = abs / divisor
  if ((abs % divisor) * BigInt(2) >= divisor) q += BigInt(1)
  return negative ? -q : q
}

function format(digits: bigint, scale: number): string {
  const negative = digits < BigInt(0)
  const text = (negative ? -digits : digits).toString().padStart(scale + 1, '0')
  const out = scale === 0 ? text : `${text.slice(0, -scale)}.${text.slice(-scale)}`
  return negative ? `-${out}` : out
}

/** a × b rounded half-up to `scale` decimals, as a decimal string; null when either is missing. */
export function multiply(a: Input, b: Input, scale: number): string | null {
  const x = parse(a)
  const y = parse(b)
  if (!x || !y) return null
  return format(dropHalfUp(x.digits * y.digits, x.scale + y.scale - scale), scale)
}

/** a + b + … at `scale` decimals; missing terms are skipped, null only when every term is missing. */
export function add(scale: number, ...terms: Input[]): string | null {
  const parsed = terms.map(parse).filter((t): t is Scaled => t !== null)
  if (parsed.length === 0) return null
  const top = Math.max(scale, ...parsed.map((t) => t.scale))
  const sum = parsed.reduce((acc, t) => acc + t.digits * pow10(top - t.scale), BigInt(0))
  return format(dropHalfUp(sum, top - scale), scale)
}

/** a ÷ b rounded half-up to `scale` decimals; null when either is missing or b is zero. */
export function divide(a: Input, b: Input, scale: number): string | null {
  const x = parse(a)
  const y = parse(b)
  if (!x || !y || y.digits === BigInt(0)) return null
  // a/b = (xd / 10^xs) / (yd / 10^ys); keep one extra digit for the rounding step
  const shift = scale + 1 + y.scale - x.scale
  const numerator = shift >= 0 ? x.digits * pow10(shift) : x.digits / pow10(-shift)
  return format(dropHalfUp(numerator / y.digits, 1), scale)
}

/** a × b ÷ c (e.g. a quantity scaled to another volume), rounded once at the end. */
export function scale(a: Input, b: Input, c: Input, decimals: number): string | null {
  const product = multiply(a, b, 12)
  return product === null ? null : divide(product, c, decimals)
}
