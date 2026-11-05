import { Badge, Text, Tooltip } from '@mantine/core'
import { formatMaterialQuantity, formatPerMetre } from '@/lib/format'

const UNKNOWN_HINT = "Ma'lumot noma'lum — nol deb hisoblanmaydi"

function Unknown() {
  return (
    <Tooltip label={UNKNOWN_HINT}>
      <Badge size="sm" variant="outline" color="gray" tt="none">
        noma'lum
      </Badge>
    </Tooltip>
  )
}

interface QuantityProps {
  value: string | null | undefined
  /** Material unit: kg, m, pcs */
  unit?: string
  incomplete?: boolean
  knownPart?: string
}

/** A quantity in the material's unit. Unknown (null) is shown explicitly and never as 0. */
export function QuantityValue({ value, unit = 'kg', incomplete, knownPart }: QuantityProps) {
  if (incomplete && knownPart !== undefined) {
    return (
      <Tooltip label="Ayrim uchastkalar tarkibi noma'lum: bu faqat ma'lum qismining yig'indisi, ishonchli jami emas">
        <Text size="sm" c="orange.8" span>
          ≥ {formatMaterialQuantity(knownPart, unit)} (to'liq emas)
        </Text>
      </Tooltip>
    )
  }
  if (value === null || value === undefined) return <Unknown />

  return (
    <Text size="sm" span>
      {formatMaterialQuantity(value, unit)}
    </Text>
  )
}

/** Mass in kg (kept for existing callers). */
export function MassValue({ kg, incomplete, knownPart }: { kg: string | null | undefined; incomplete?: boolean; knownPart?: string }) {
  return <QuantityValue value={kg} unit="kg" incomplete={incomplete} knownPart={knownPart} />
}

/** Quantity per metre of cable; "turlicha" when parallel cables differ. */
export function PerMetreValue({ value, unit = 'kg', mixed }: { value: string | null | undefined; unit?: string; mixed?: boolean }) {
  if (mixed) {
    return (
      <Tooltip label="Parallel kabellar tarkibi har xil: qiymat kabel bo'yicha ko'rsatiladi">
        <Text size="sm" c="dimmed" span>
          turlicha
        </Text>
      </Tooltip>
    )
  }
  if (value === null || value === undefined) return <Unknown />

  return (
    <Text size="sm" span>
      {formatPerMetre(value, unit)}
    </Text>
  )
}

export function KgPerMetreValue({ value }: { value: string | null | undefined }) {
  return <PerMetreValue value={value} unit="kg" />
}
