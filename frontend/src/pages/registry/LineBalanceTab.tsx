import { Alert, Anchor, Badge, Group, Paper, SimpleGrid, Stack, Table, Text, Title } from '@mantine/core'
import { IconAlertTriangle } from '@tabler/icons-react'
import { useQuery } from '@tanstack/react-query'
import { Fragment } from 'react'
import { Link } from 'react-router'
import { api } from '@/api/client'
import type { CableLine, HistoricalDismantling, LineBalance, Paginated } from '@/api/types'
import { useAuth } from '@/auth/AuthContext'
import { ErrorState, PageSkeleton } from '@/components/common/States'
import { StatusBadge } from '@/components/common/StatusBadge'
import { formatLength } from '@/lib/format'
import { historicalDate } from '@/pages/historical/HistoricalPage'

const COLUMNS: [keyof LineBalance['totals'], string][] = [
  ['baseline_m', "Boshlang'ich"],
  ['historical_m', 'Tarixiy demontaj'],
  ['platform_m', 'Platformada demontaj'],
  ['theft_m', "O'g'irlik / yo'qotish"],
  ['other_m', 'Boshqa kamaytirish'],
  ['present_m', 'Joyida mavjud'],
  ['remaining_m', 'Demontaj uchun qoldiq'],
  ['uncertain_m', 'Noaniq'],
]

/**
 * Remaining cable of a line from the single ledger: what was recorded, what left (before and on the platform),
 * what was documented as lost, and what is left. Route metres and cable metres are never added together.
 */
export function LineBalanceTab({ line }: { line: CableLine }) {
  const { can } = useAuth()
  const { data, isLoading, error } = useQuery({
    queryKey: ['line-balance', line.id],
    queryFn: async () => (await api.get<{ data: LineBalance }>(`/cable-lines/${line.id}/balance`)).data.data,
  })
  const records = useQuery({
    queryKey: ['historical', { cable_line_id: line.id }],
    queryFn: async () => (await api.get<Paginated<HistoricalDismantling>>('/historical-dismantlings', { params: { cable_line_id: line.id, per_page: 100 } })).data.data,
    enabled: can('historical.view'),
  })
  if (isLoading) return <PageSkeleton />
  if (error || !data) return <ErrorState error={error} />
  const t = data.totals

  return (
    <Stack gap="md">
      <Paper p="md">
        <Title order={3} mb={4}>
          Kabel qoldig'i
        </Title>
        <Text size="sm" c="dimmed" mb="sm" maw={760}>
          Boshlang'ich fizik uzunlik = joyida mavjud + tarixiy va platformadagi demontaj + hujjat bilan tasdiqlangan yo'qotish + boshqa asoslangan
          kamaytirish. Tasdiqlanmagan yozuvlar va gumon holatlari "noaniq" ustunida — qoldiqdan ayirilmaydi.
        </Text>
        <SimpleGrid cols={{ base: 2, sm: 4, lg: 5 }} spacing="xs" mb="sm">
          <Fig label="Trassa uzunligi" value={formatLength(t.route_m)} />
          <Fig label="Kabellar soni" value={String(t.cable_count)} />
          <Fig label="Boshlang'ich, kabel-m" value={formatLength(t.baseline_m)} />
          <Fig label="Demontaj uchun qoldiq, kabel-m" value={formatLength(t.remaining_m ?? t.known_remaining_m)} strong />
          <Fig label="Noaniq, kabel-m" value={formatLength(t.uncertain_m)} warn={Number(t.uncertain_m) > 0} />
        </SimpleGrid>
        {(t.pending_historical_count > 0 || Number(t.unassigned_m) > 0) && (
          <Alert color="orange" variant="light" icon={<IconAlertTriangle size={18} />} mb="sm">
            {t.pending_historical_count > 0 && `${t.pending_historical_count} ta tarixiy yozuv tasdiqlanmagan. `}
            {Number(t.unassigned_m) > 0 && `${formatLength(t.unassigned_m)} kabelga biriktirilmagan (qaysi kabeldan olingani noma'lum).`}
          </Alert>
        )}
        <Table.ScrollContainer minWidth={1050}>
          <Table fz="sm">
            <Table.Thead>
              <Table.Tr>
                <Table.Th>Uchastka / kabel</Table.Th>
                <Table.Th ta="right">Trassa</Table.Th>
                {COLUMNS.map(([, label]) => (
                  <Table.Th key={label} ta="right">
                    {label}
                  </Table.Th>
                ))}
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {data.segments.map((s) => (
                <Fragment key={s.segment_id}>
                  <Table.Tr>
                    <Table.Td fw={500}>{s.segment_code}</Table.Td>
                    <Table.Td ta="right">{formatLength(s.route_m)}</Table.Td>
                    {COLUMNS.map(([key]) => (
                      <Table.Td key={key} ta="right" fw={key === 'remaining_m' ? 600 : undefined}>
                        {formatLength((s as unknown as Record<string, string | null>)[key])}
                      </Table.Td>
                    ))}
                  </Table.Tr>
                  {s.cables.length > 1 &&
                    s.cables.map((c) => (
                      <Table.Tr key={c.cable_id} bg="var(--mantine-color-default-hover)">
                        <Table.Td pl="xl">
                          <Group gap={6}>
                            <Text size="sm" c="dimmed">
                              ↳ {c.cable_name}
                            </Text>
                            {c.left_in_place && (
                              <Badge size="xs" color="gray">
                                joyida qoldirilgan
                              </Badge>
                            )}
                            {Number(c.overrun_m) > 0 && (
                              <Badge size="xs" color="red" variant="light">
                                {formatLength(c.overrun_m)} ortiqcha chegirilgan
                              </Badge>
                            )}
                          </Group>
                        </Table.Td>
                        <Table.Td />
                        {COLUMNS.map(([key]) => (
                          <Table.Td key={key} ta="right" c="dimmed">
                            {formatLength((c as unknown as Record<string, string | null>)[key])}
                          </Table.Td>
                        ))}
                      </Table.Tr>
                    ))}
                </Fragment>
              ))}
            </Table.Tbody>
          </Table>
        </Table.ScrollContainer>
      </Paper>

      {can('historical.view') && (
        <Paper p="md">
          <Group justify="space-between" mb="sm">
            <Title order={3}>Tarixiy demontaj yozuvlari</Title>
            <Anchor component={Link} to="/historical" size="sm">
              Tarixiy demontaj reyestri
            </Anchor>
          </Group>
          {(records.data ?? []).length === 0 ? (
            <Text size="sm" c="dimmed">
              Bu liniya bo'yicha platformagacha demontaj qayd etilmagan.
            </Text>
          ) : (
            <Table fz="sm">
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>Raqam</Table.Th>
                  <Table.Th>Uchastka, kabel</Table.Th>
                  <Table.Th>Sana</Table.Th>
                  <Table.Th ta="right">Kabel-m</Table.Th>
                  <Table.Th>Holat</Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {records.data!.map((h) => (
                  <Table.Tr key={h.id}>
                    <Table.Td>{h.number}</Table.Td>
                    <Table.Td>
                      {h.segment?.code}, {h.cable_name}
                    </Table.Td>
                    <Table.Td>{historicalDate(h)}</Table.Td>
                    <Table.Td ta="right">{h.physical_length_m === null ? "noma'lum" : formatLength(h.physical_length_m)}</Table.Td>
                    <Table.Td>
                      <StatusBadge enumKey="historical_dismantling_status" value={h.status} size="sm" />
                    </Table.Td>
                  </Table.Tr>
                ))}
              </Table.Tbody>
            </Table>
          )}
        </Paper>
      )}
    </Stack>
  )
}

function Fig({ label, value, strong, warn }: { label: string; value: string; strong?: boolean; warn?: boolean }) {
  return (
    <Paper withBorder p="xs">
      <Text size="xs" c="dimmed">
        {label}
      </Text>
      <Text size="sm" fw={strong ? 700 : 500} c={warn ? 'orange.8' : undefined}>
        {value}
      </Text>
    </Paper>
  )
}
