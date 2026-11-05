import { Badge, Button, Group, Stack, Table, Text } from '@mantine/core'
import { modals } from '@mantine/modals'
import { useState } from 'react'
import { api } from '@/api/client'
import type { MetalComposition } from '@/api/types'
import { notifyError, notifySuccess } from '@/components/common/notify'
import { ReasonModal } from '@/components/common/ReasonModal'
import { EmptyState } from '@/components/common/States'
import { StatusBadge } from '@/components/common/StatusBadge'
import { formatDate, formatDateTime } from '@/lib/format'
import { useEnum } from '@/lib/meta'
import { PerMetreValue } from './MetalValue'

const SCOPE_LABEL = { cable_type: 'Kabel turi', cable_line: 'Liniya', cable_segment: 'Uchastka', parallel_cable: 'Parallel kabel' } as const

/** Every version of per-metre values (never deleted), with approve / reject for authorised users. Materials not listed are inherited. */
export function CompositionVersionsTable({ versions, onChanged, showScope = true }: { versions: MetalComposition[]; onChanged: () => void; showScope?: boolean }) {
  const sources = useEnum('composition_source_type')
  const [rejecting, setRejecting] = useState<MetalComposition | null>(null)

  if (versions.length === 0) {
    return <EmptyState title="Qiymat kiritilmagan" description="Kabel turi, liniya, uchastka yoki kabel uchun 1 metrdagi miqdor kiritilmaguncha nazariy miqdor noma'lum." />
  }

  const approve = (version: MetalComposition) =>
    modals.openConfirmModal({
      title: 'Qiymatni tasdiqlash',
      children: (
        <Text size="sm">
          Tasdiqlangandan so'ng bu qiymat amalga kiradi, oldingi versiya eskirgan deb saqlanadi va bog'liq uchastkalar uchun nazariy massa qayta
          hisoblanib, tarixga yoziladi.
        </Text>
      ),
      labels: { confirm: 'Tasdiqlash', cancel: 'Bekor qilish' },
      confirmProps: { color: 'teal' },
      onConfirm: async () => {
        try {
          await api.post(`/metal-compositions/${version.id}/approve`)
          notifySuccess('Qiymat tasdiqlandi')
          onChanged()
        } catch (e) {
          notifyError(e, 'Tasdiqlab bo\'lmadi')
        }
      },
    })

  return (
    <>
      <Table.ScrollContainer minWidth={900}>
        <Table fz="sm">
          <Table.Thead>
            <Table.Tr>
              {showScope && <Table.Th>Daraja</Table.Th>}
              <Table.Th>Tarkib (1 metrga)</Table.Th>
              <Table.Th>Manba</Table.Th>
              <Table.Th>Kiritgan / qaror</Table.Th>
              <Table.Th>Holat</Table.Th>
            </Table.Tr>
          </Table.Thead>
          <Table.Tbody>
            {versions.map((v) => (
              <Table.Tr key={v.id} style={{ opacity: ['superseded', 'rejected'].includes(v.status) ? 0.6 : 1 }}>
                {showScope && (
                  <Table.Td>
                    <Text size="sm">{SCOPE_LABEL[v.scope_type]}</Text>
                    <Text size="xs" c="dimmed">
                      {v.scope_label}
                    </Text>
                  </Table.Td>
                )}
                <Table.Td>
                  <Stack gap={2}>
                    {v.items.map((item) => (
                      <Group key={item.material_type_id} gap={6} wrap="nowrap">
                        <Text size="sm" c="dimmed" miw={96}>
                          {item.name}
                        </Text>
                        <PerMetreValue value={item.quantity_per_m} unit={item.unit} />
                      </Group>
                    ))}
                    {v.effective_from && (
                      <Text size="xs" c="dimmed">
                        {formatDate(v.effective_from)} dan amalda
                      </Text>
                    )}
                  </Stack>
                </Table.Td>
                <Table.Td maw={260}>
                  <Text size="sm">{v.source_reference}</Text>
                  <Text size="xs" c="dimmed">
                    {sources.label(v.source_type)}
                    {v.document_title ? `, ${v.document_title}` : ''}
                  </Text>
                  {v.is_demo && (
                    <Badge size="xs" color="orange">
                      DEMO
                    </Badge>
                  )}
                </Table.Td>
                <Table.Td>
                  <Text size="xs">
                    {v.entered_by}, {formatDateTime(v.entered_at)}
                  </Text>
                  {v.decided_at && (
                    <Text size="xs" c="dimmed">
                      {v.decided_by}, {formatDateTime(v.decided_at)}
                      {v.decision_comment ? ` — ${v.decision_comment}` : ''}
                    </Text>
                  )}
                </Table.Td>
                <Table.Td>
                  <Stack gap={6} align="flex-start">
                    <StatusBadge enumKey="composition_status" value={v.status} size="sm" />
                    {v.can_decide && (
                      <Group gap={4} wrap="nowrap">
                        <Button size="compact-xs" color="teal" onClick={() => approve(v)}>
                          Tasdiqlash
                        </Button>
                        <Button size="compact-xs" variant="light" color="red" onClick={() => setRejecting(v)}>
                          Rad etish
                        </Button>
                      </Group>
                    )}
                  </Stack>
                </Table.Td>
              </Table.Tr>
            ))}
          </Table.Tbody>
        </Table>
      </Table.ScrollContainer>
      <ReasonModal
        opened={rejecting !== null}
        onClose={() => setRejecting(null)}
        title="Qiymatni rad etish"
        confirmLabel="Rad etish"
        color="red"
        onConfirm={async (reason) => {
          await api.post(`/metal-compositions/${rejecting!.id}/reject`, { reason })
          notifySuccess('Qiymat rad etildi')
          onChanged()
        }}
      />
    </>
  )
}
