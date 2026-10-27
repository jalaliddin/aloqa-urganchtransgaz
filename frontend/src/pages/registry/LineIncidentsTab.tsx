import { Anchor, Button, Group, Paper, Table, Text } from '@mantine/core'
import { IconAlertTriangle, IconPlus } from '@tabler/icons-react'
import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router'
import { api } from '@/api/client'
import type { CableIncident, CableLine, Paginated } from '@/api/types'
import { useAuth } from '@/auth/AuthContext'
import { EmptyState } from '@/components/common/States'
import { StatusBadge } from '@/components/common/StatusBadge'
import { formatDate, formatLength } from '@/lib/format'

/** Stolen / missing parts of this line — recorded next to its segments, never instead of them. */
export function LineIncidentsTab({ line }: { line: CableLine }) {
  const { can } = useAuth()
  const { data, isLoading } = useQuery({
    queryKey: ['incidents', { cable_line_id: line.id }],
    queryFn: async () => (await api.get<Paginated<CableIncident>>('/incidents', { params: { cable_line_id: line.id, per_page: 100 } })).data.data,
  })

  return (
    <Paper p="md">
      <Group justify="space-between" mb="sm" wrap="wrap">
        <Text size="sm" c="dimmed" maw={640}>
          Liniyaning umumiy tarixi va trassasi o'zgarmaydi. Yo'qolgan qismlarning uzunligi va metali demontaj va ombor ko'rsatkichlariga
          qo'shilmaydi.
        </Text>
        {can('incidents.manage') && (
          <Button size="xs" component={Link} to={`/incidents/new?line=${line.id}`} leftSection={<IconPlus size={14} />}>
            Hodisani qayd etish
          </Button>
        )}
      </Group>
      {!isLoading && (data ?? []).length === 0 ? (
        <EmptyState title="Hodisa qayd etilmagan" description="Bu liniya bo'yicha o'g'irlik yoki kamomad qayd etilmagan." />
      ) : (
        <Table.ScrollContainer minWidth={720}>
          <Table fz="sm" highlightOnHover>
            <Table.Thead>
              <Table.Tr>
                <Table.Th>Hodisa</Table.Th>
                <Table.Th>Uchastka</Table.Th>
                <Table.Th>Aniqlangan</Table.Th>
                <Table.Th ta="right">Uzunlik</Table.Th>
                <Table.Th>Holat</Table.Th>
                <Table.Th>Tekshiruv</Table.Th>
                <Table.Th>Hujjatlar</Table.Th>
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {(data ?? []).map((i) => (
                <Table.Tr key={i.id}>
                  <Table.Td>
                    <Anchor component={Link} to={`/incidents/${i.id}`} size="sm" fw={600}>
                      {i.number}
                    </Anchor>
                  </Table.Td>
                  <Table.Td>{i.segment?.code}</Table.Td>
                  <Table.Td>{formatDate(i.detected_on)}</Table.Td>
                  <Table.Td ta="right">{formatLength(i.length_m)}</Table.Td>
                  <Table.Td>
                    <StatusBadge enumKey="incident_status" value={i.status} />
                  </Table.Td>
                  <Table.Td>
                    <StatusBadge enumKey="incident_verification_status" value={i.verification_status} />
                  </Table.Td>
                  <Table.Td>
                    {(i.basis_documents_count ?? 0) > 0 ? (
                      `${i.documents_count} ta`
                    ) : (
                      <Group gap={4} wrap="nowrap">
                        <IconAlertTriangle size={14} color="var(--mantine-color-orange-7)" aria-hidden />
                        <Text size="sm" c="orange.8">
                          Asoslovchi hujjat yo'q
                        </Text>
                      </Group>
                    )}
                  </Table.Td>
                </Table.Tr>
              ))}
            </Table.Tbody>
          </Table>
        </Table.ScrollContainer>
      )}
    </Paper>
  )
}
