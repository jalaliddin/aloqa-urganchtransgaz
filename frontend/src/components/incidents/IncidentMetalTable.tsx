import { Table, Text } from '@mantine/core'
import type { IncidentMetal } from '@/api/types'
import { PerMetreValue, QuantityValue } from '@/components/metal/MetalValue'

/** Theoretical materials of a missing part: length × quantity per metre. Never added to dismantled or warehouse figures. */
export function IncidentMetalTable({ metal, compact }: { metal?: IncidentMetal; compact?: boolean }) {
  if (!metal) return null

  return (
    <div>
      <Table fz="sm" withRowBorders={!compact}>
        <Table.Thead>
          <Table.Tr>
            <Table.Th>Material</Table.Th>
            {!compact && <Table.Th>1 metrga</Table.Th>}
            <Table.Th>Hisobiy miqdor</Table.Th>
          </Table.Tr>
        </Table.Thead>
        <Table.Tbody>
          {Object.values(metal.materials).map((m) => (
            <Table.Tr key={m.code}>
              <Table.Td>{m.name}</Table.Td>
              {!compact && (
                <Table.Td>
                  <PerMetreValue value={m.quantity_per_m} unit={m.unit} />
                </Table.Td>
              )}
              <Table.Td>
                <QuantityValue value={m.theoretical} unit={m.unit} />
              </Table.Td>
            </Table.Tr>
          ))}
        </Table.Tbody>
      </Table>
      <Text size="xs" c="dimmed" mt={4}>
        Demontaj qilingan va omborga qabul qilingan miqdorlarga qo'shilmaydi. Parallel kabellar tarkibi har xil bo'lsa va qaysi kabel
        ekanligi ko'rsatilmagan bo'lsa, miqdor noma'lum.
      </Text>
    </div>
  )
}
