import { Table, Text } from '@mantine/core'
import { METALS, type IncidentMetal, type MetalKey } from '@/api/types'
import { KgPerMetreValue, MassValue } from '@/components/metal/MetalValue'

const METAL_LABEL: Record<MetalKey, string> = { aluminium: 'Alyuminiy', lead: "Qo'rg'oshin", copper: 'Mis' }

/** Theoretical metal of a missing part: length × kg/m. Never added to dismantled or warehouse masses. */
export function IncidentMetalTable({ metal, compact }: { metal?: IncidentMetal; compact?: boolean }) {
  if (!metal) return null

  return (
    <div>
      <Table fz="sm" withRowBorders={!compact}>
        <Table.Thead>
          <Table.Tr>
            <Table.Th>Metall</Table.Th>
            {!compact && <Table.Th>kg/m</Table.Th>}
            <Table.Th>Hisobiy massa</Table.Th>
          </Table.Tr>
        </Table.Thead>
        <Table.Tbody>
          {METALS.map((m) => (
            <Table.Tr key={m}>
              <Table.Td>{METAL_LABEL[m]}</Table.Td>
              {!compact && (
                <Table.Td>
                  <KgPerMetreValue value={metal.metals[m].kg_per_m} />
                </Table.Td>
              )}
              <Table.Td>
                <MassValue kg={metal.metals[m].theoretical_kg} />
              </Table.Td>
            </Table.Tr>
          ))}
        </Table.Tbody>
      </Table>
      <Text size="xs" c="dimmed" mt={4}>
        Demontaj qilingan va omborga qabul qilingan miqdorlarga qo'shilmaydi.
      </Text>
    </div>
  )
}
