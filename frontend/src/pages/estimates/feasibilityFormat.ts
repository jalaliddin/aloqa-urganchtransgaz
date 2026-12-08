import type { FeasibilityVerdict } from '@/api/types'
import { formatMoney } from '@/lib/format'

/**
 * A money figure that may be a range: unknown parts make it a lower bound ("≥"), an unknown upper part leaves it open.
 * An exact figure is shown as is; nothing unknown is ever shown as 0.
 */
export function moneyRange(lo: string | null | undefined, hi: string | null | undefined, exact = false): string {
  if (exact || (lo != null && lo === hi)) return formatMoney(lo)
  if (lo == null && hi == null) return '—'
  if (hi == null) return `≥ ${formatMoney(lo)}`
  if (lo == null) return `≤ ${formatMoney(hi)}`
  return `${formatMoney(lo)} … ${formatMoney(hi)}`
}

/** Status colour and wording of a verdict: colour never carries the meaning alone (an icon and a label go with it). */
export const VERDICT_STYLE: Record<FeasibilityVerdict, { color: string; tone: 'good' | 'warning' | 'critical' | 'neutral' }> = {
  profitable: { color: 'teal', tone: 'good' },
  marginal: { color: 'orange', tone: 'warning' },
  unprofitable: { color: 'red', tone: 'critical' },
  indeterminate: { color: 'gray', tone: 'neutral' },
  not_entered: { color: 'gray', tone: 'neutral' },
  baseline: { color: 'steel', tone: 'neutral' },
}

export const EXCHANGE_COLOR: Record<'yes' | 'conditional' | 'no' | 'unknown', string> = {
  yes: 'teal',
  conditional: 'orange',
  no: 'red',
  unknown: 'gray',
}

/** Signed money for a net result: "+1 200 so'm" / "−1 200 so'm". */
export function signedMoney(value: string | null | undefined): string {
  if (value == null) return '—'
  const n = Number(value)
  const text = formatMoney(String(Math.abs(n)))
  return n > 0 ? `+${text}` : n < 0 ? `−${text}` : text
}

/** The server's recommendation sentence starts with "Tavsiya: <variant>"; where the variant is already named, the rest is enough. */
export function recommendationDetail(text: string, label: string | undefined): string {
  const prefix = label ? `Tavsiya: ${label}` : null
  if (!prefix || !text.startsWith(prefix)) return text
  const rest = text.slice(prefix.length).replace(/^(\.|\s—)\s*/, '')
  return rest.charAt(0).toUpperCase() + rest.slice(1)
}
