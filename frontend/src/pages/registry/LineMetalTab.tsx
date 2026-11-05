import { Alert, Anchor, Badge, Button, Group, Paper, Stack, Table, Text, Title } from '@mantine/core'
import { IconAlertTriangle, IconPlus } from '@tabler/icons-react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Fragment, useState } from 'react'
import { Link } from 'react-router'
import { api } from '@/api/client'
import type { CableLine, CableMetalRow, LineMetalContent, MaterialQuantity, SegmentMetalRow } from '@/api/types'
import { ErrorState, PageSkeleton } from '@/components/common/States'
import { CompositionFormModal, type CompositionScope, type EffectiveValue } from '@/components/metal/CompositionFormModal'
import { CompositionVersionsTable } from '@/components/metal/CompositionVersionsTable'
import { PerMetreValue, QuantityValue } from '@/components/metal/MetalValue'
import { formatDateTime, formatLength, formatMaterialQuantity } from '@/lib/format'
import { useEnum } from '@/lib/meta'

const SCOPE_LABEL: Record<string, string> = { cable_type: 'kabel turi', cable_line: 'liniya', cable_segment: 'uchastka', parallel_cable: 'kabel' }

/** Values in effect per material id, to show next to the composition form inputs. */
function effectiveOf(materials: Record<string, MaterialQuantity>): Record<number, EffectiveValue> {
  return Object.fromEntries(Object.values(materials).map((m) => [m.material_type_id, { quantity_per_m: m.quantity_per_m, scope: m.scope }]))
}

function MaterialCell({ m }: { m: MaterialQuantity | undefined }) {
  if (!m) return <Table.Td />
  return (
    <Table.Td>
      <Stack gap={2}>
        <QuantityValue value={m.theoretical} unit={m.unit} />
        <Text size="xs" c="dimmed" span>
          <PerMetreValue value={m.quantity_per_m} unit={m.unit} mixed={m.mixed} />
          {m.scope && !m.mixed ? ` (${SCOPE_LABEL[m.scope]})` : ''}
        </Text>
      </Stack>
    </Table.Td>
  )
}

/**
 * Theoretical quantity of each material in a line: cable metres (route × parallel cables) × quantity per metre,
 * per segment and per cable. Unknown values are never guessed or counted as 0.
 */
export function LineMetalTab({ line }: { line: CableLine }) {
  const queryClient = useQueryClient()
  const triggers = useEnum('metal_calculation_trigger')
  const [composing, setComposing] = useState<{ scope: CompositionScope; current?: Record<number, EffectiveValue> | null } | null>(null)
  const key = ['line-metal', line.id]
  const { data, isLoading, error } = useQuery({
    queryKey: key,
    queryFn: async () => (await api.get<{ data: LineMetalContent }>(`/cable-lines/${line.id}/metal-content`)).data.data,
  })

  if (isLoading) return <PageSkeleton />
  if (error || !data) return <ErrorState error={error} />

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: key })
    void queryClient.invalidateQueries({ queryKey: ['metal-compositions'] })
  }
  const materials = data.materials
  const fixedColumns = 4

  const segmentButton = (row: SegmentMetalRow) =>
    data.can.submit && (
      <Button
        size="compact-xs"
        variant="subtle"
        onClick={() => setComposing({ scope: { type: 'cable_segment', id: row.segment_id, label: row.code, lineId: line.id }, current: effectiveOf(row.materials) })}
      >
        Uchastka uchun qiymat
      </Button>
    )
  const cableButton = (row: SegmentMetalRow, cable: CableMetalRow) =>
    data.can.submit && (
      <Button
        size="compact-xs"
        variant="subtle"
        onClick={() =>
          setComposing({ scope: { type: 'parallel_cable', id: cable.cable_id, label: `${row.code}, ${cable.name}`, lineId: line.id }, current: effectiveOf(cable.materials) })
        }
      >
        Kabel uchun qiymat
      </Button>
    )

  return (
    <Stack gap="md">
      <Paper p="md">
        <Group justify="space-between" align="flex-start" mb="sm" wrap="wrap">
          <div>
            <Title order={3}>Nazariy miqdor</Title>
            <Text size="sm" c="dimmed" maw={760}>
              Fizik kabel uzunligi (trassa × parallel kabellar soni) × 1 metrdagi material miqdori. Qiymat kabel → uchastka → liniya → kabel turi
              tartibida olinadi. Kabel turi:{' '}
              {data.cable_type ? (
                <Anchor component={Link} to="/registry/cable-types" size="sm">
                  {data.cable_type.name}
                </Anchor>
              ) : (
                <Text span c="orange.8" size="sm">
                  tanlanmagan
                </Text>
              )}
            </Text>
          </div>
          {data.can.submit && (
            <Button
              size="xs"
              variant="light"
              leftSection={<IconPlus size={14} />}
              onClick={() =>
                setComposing({ scope: { type: 'cable_line', id: line.id, label: line.registry_number }, current: data.segments[0] ? effectiveOf(data.segments[0].materials) : null })
              }
            >
              Liniya uchun qiymat kiritish
            </Button>
          )}
        </Group>

        {!data.complete && (
          <Alert color="orange" variant="light" icon={<IconAlertTriangle size={18} />} mb="sm">
            Ayrim uchastkalarda material miqdori noma'lum. Ular 0 deb hisoblanmaydi: jami faqat ma'lum qismning yig'indisi bo'lib, ishonchli
            hisoblangan sifatida ko'rsatilmaydi.
          </Alert>
        )}

        <Table.ScrollContainer minWidth={720 + materials.length * 150}>
          <Table fz="sm">
            <Table.Thead>
              <Table.Tr>
                <Table.Th>Uchastka</Table.Th>
                <Table.Th ta="right">Trassa</Table.Th>
                <Table.Th ta="right">Kabellar</Table.Th>
                <Table.Th ta="right">Fizik uzunlik</Table.Th>
                {materials.map((m) => (
                  <Table.Th key={m.code}>{m.name}</Table.Th>
                ))}
                <Table.Th />
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {data.segments.map((row) => (
                <Fragment key={row.segment_id}>
                  <Table.Tr>
                    <Table.Td fw={500}>{row.code}</Table.Td>
                    <Table.Td ta="right">{formatLength(row.length_m)}</Table.Td>
                    <Table.Td ta="right">{row.parallel_cable_count}</Table.Td>
                    <Table.Td ta="right">{row.physical_length_m === null ? '—' : `${formatLength(row.physical_length_m)} kabel`}</Table.Td>
                    {materials.map((m) => (
                      <MaterialCell key={m.code} m={row.materials[m.code]} />
                    ))}
                    <Table.Td>{segmentButton(row)}</Table.Td>
                  </Table.Tr>
                  {/* Parallel cables: each may have its own type and composition */}
                  {row.cables.length > 1 &&
                    row.cables.map((cable) => (
                      <Table.Tr key={cable.cable_id} bg="var(--mantine-color-default-hover)">
                        <Table.Td pl="xl">
                          <Text size="sm" c="dimmed">
                            ↳ {cable.name}
                          </Text>
                        </Table.Td>
                        <Table.Td ta="right" c="dimmed">
                          {formatLength(cable.length_m)}
                        </Table.Td>
                        <Table.Td />
                        <Table.Td />
                        {materials.map((m) => (
                          <MaterialCell key={m.code} m={cable.materials[m.code]} />
                        ))}
                        <Table.Td>{cableButton(row, cable)}</Table.Td>
                      </Table.Tr>
                    ))}
                </Fragment>
              ))}
            </Table.Tbody>
            <Table.Tfoot>
              <Table.Tr>
                <Table.Th colSpan={fixedColumns}>Jami</Table.Th>
                {materials.map((m) => {
                  const total = data.totals[m.code]
                  if (!total) return <Table.Th key={m.code} />
                  return (
                    <Table.Th key={m.code}>
                      <QuantityValue value={total.complete ? total.known : null} unit={total.unit} incomplete={!total.complete} knownPart={total.known} />
                      {!total.complete && (
                        <Text size="xs" c="dimmed">
                          Noma'lum: {total.unknown_segments.join(', ')}
                        </Text>
                      )}
                    </Table.Th>
                  )
                })}
                <Table.Th />
              </Table.Tr>
            </Table.Tfoot>
          </Table>
        </Table.ScrollContainer>
      </Paper>

      <Paper p="md">
        <Title order={3} mb="sm">
          Qiymatlar va tasdiqlar
        </Title>
        <CompositionVersionsTable versions={data.versions} onChanged={refresh} />
      </Paper>

      <Paper p="md">
        <Title order={3} mb={4}>
          Hisob-kitob tarixi
        </Title>
        <Text size="sm" c="dimmed" mb="sm">
          Tarkib tasdiqlanganda, uzunlik, kabellar soni yoki kabel turi o'zgarganda nazariy miqdor qayta hisoblanadi; oldingi natijalar shu yerda
          saqlanadi.
        </Text>
        {data.history.length === 0 ? (
          <Text size="sm" c="dimmed">
            Hali hisob-kitob yozuvi yo'q.
          </Text>
        ) : (
          <Table.ScrollContainer minWidth={620 + materials.length * 120}>
            <Table fz="sm">
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>Vaqt</Table.Th>
                  <Table.Th>Uchastka</Table.Th>
                  <Table.Th>Sabab</Table.Th>
                  <Table.Th ta="right">Fizik uzunlik</Table.Th>
                  {materials.map((m) => (
                    <Table.Th key={m.code} ta="right">
                      {m.name}
                    </Table.Th>
                  ))}
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {data.history.map((h) => (
                  <Table.Tr key={h.id}>
                    <Table.Td>
                      {formatDateTime(h.created_at)}
                      <Text size="xs" c="dimmed">
                        {h.calculated_by ?? 'Tizim'}
                      </Text>
                    </Table.Td>
                    <Table.Td>
                      {h.segment_code}
                      {!h.is_complete && (
                        <Badge size="xs" ml={6} variant="outline" color="orange">
                          to'liq emas
                        </Badge>
                      )}
                    </Table.Td>
                    <Table.Td>{triggers.label(h.trigger)}</Table.Td>
                    <Table.Td ta="right">{formatLength(h.length_m)}</Table.Td>
                    {materials.map((m) => {
                      const value = h.materials?.[m.code]
                      return (
                        <Table.Td key={m.code} ta="right">
                          {value ? formatMaterialQuantity(value.theoretical, value.unit) : '—'}
                        </Table.Td>
                      )
                    })}
                  </Table.Tr>
                ))}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        )}
      </Paper>

      {composing && <CompositionFormModal scope={composing.scope} current={composing.current} onClose={() => setComposing(null)} onSaved={refresh} />}
    </Stack>
  )
}
