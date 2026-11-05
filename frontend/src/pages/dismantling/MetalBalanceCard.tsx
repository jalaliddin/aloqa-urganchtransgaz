import { Alert, Badge, Button, Group, Modal, NumberInput, Paper, Select, SimpleGrid, Stack, Table, Text, Textarea, Title, Tooltip } from '@mantine/core'
import { useForm } from '@mantine/form'
import { IconAlertTriangle, IconInfoCircle, IconScale } from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'
import { useState } from 'react'
import { api, ApiError } from '@/api/client'
import type { DismantlingOrder, QuantityDifference } from '@/api/types'
import { notifySuccess } from '@/components/common/notify'
import { ApiErrorAlert } from '@/components/common/States'
import { QuantityValue } from '@/components/metal/MetalValue'
import { formatDateTime, formatLength, formatMaterialQuantity, formatPercent, unitLabel } from '@/lib/format'
import { useMaterialTypes } from '@/lib/meta'

function Difference({ diff, unit }: { diff: QuantityDifference; unit: string }) {
  if (diff.value === null) {
    return (
      <Text size="xs" c="dimmed">
        —
      </Text>
    )
  }
  const sign = Number(diff.value) > 0 ? '+' : ''
  const text = `${sign}${formatMaterialQuantity(diff.value, unit)}${diff.percent === null ? '' : ` (${sign}${formatPercent(diff.percent)})`}`

  return diff.exceeds ? (
    <Tooltip label="Ruxsat etilgan chegaradan katta — tekshiruv talab qilinadi">
      <Group gap={4} wrap="nowrap">
        <IconAlertTriangle size={14} color="var(--mantine-color-orange-7)" aria-label="Chegaradan oshgan" />
        <Text size="sm" fw={600} c="orange.8">
          {text}
        </Text>
      </Group>
    </Tooltip>
  ) : (
    <Text size="sm">{text}</Text>
  )
}

/**
 * Three separate figures per material — theoretical (extracted cable metres × quantity per metre), per dismantling act,
 * accepted by the warehouse — with the differences between them. Nothing is equalised or hidden.
 */
export function MetalBalanceCard({ order, onChanged }: { order: DismantlingOrder; onChanged: () => void }) {
  const [recording, setRecording] = useState(false)
  const balance = order.metal_balance
  if (!balance) return null
  const rows = Object.values(balance.materials)
  const canRecord = !!order.can?.record_event && ['in_progress', 'partially_completed', 'completed'].includes(order.status)

  return (
    <Paper p="md" mb="md" aria-label="Materiallar balansi">
      <Group justify="space-between" align="flex-start" mb="xs" wrap="wrap">
        <div>
          <Title order={3}>Materiallar balansi</Title>
          <Text size="sm" c="dimmed">
            Chiqarilgan kabel: {formatLength(balance.extracted_length_m)} (kabel-metr). Farq chegarasi: ±{balance.tolerance_percent} %.
          </Text>
        </div>
        {canRecord && (
          <Button size="xs" variant="light" leftSection={<IconScale size={14} />} onClick={() => setRecording(true)}>
            {order.act_masses.recorded_at ? 'Dalolatnoma miqdorini tuzatish' : 'Dalolatnoma miqdorini kiritish'}
          </Button>
        )}
      </Group>
      {Number(balance.unassigned_length_m) > 0 && rows.some((m) => !m.theoretical_complete) && (
        <Text size="xs" c="dimmed" mb="xs">
          {formatLength(balance.unassigned_length_m)} kabelga biriktirilmagan holda kiritilgan; kabellar tarkibi har xil bo'lsa, bu qism uchun
          nazariy miqdor noma'lum hisoblanadi.
        </Text>
      )}
      <Table.ScrollContainer minWidth={720}>
        <Table fz="sm">
          <Table.Thead>
            <Table.Tr>
              <Table.Th>Material</Table.Th>
              <Table.Th>Nazariy</Table.Th>
              <Table.Th>Dalolatnoma bo'yicha</Table.Th>
              <Table.Th>Omborga qabul qilingan</Table.Th>
              <Table.Th>Dalolatnoma − nazariy</Table.Th>
              <Table.Th>Ombor − dalolatnoma</Table.Th>
            </Table.Tr>
          </Table.Thead>
          <Table.Tbody>
            {rows.map((row) => (
              <Table.Tr key={row.code}>
                <Table.Td fw={500}>{row.name}</Table.Td>
                <Table.Td>
                  <QuantityValue
                    value={row.theoretical}
                    unit={row.unit}
                    incomplete={!row.theoretical_complete && Number(row.theoretical_known_part) > 0}
                    knownPart={row.theoretical_known_part}
                  />
                </Table.Td>
                <Table.Td>
                  <QuantityValue value={row.act} unit={row.unit} />
                </Table.Td>
                <Table.Td>
                  <QuantityValue value={row.warehouse} unit={row.unit} />
                </Table.Td>
                <Table.Td>
                  <Difference diff={row.act_vs_theoretical} unit={row.unit} />
                </Table.Td>
                <Table.Td>
                  <Difference diff={row.warehouse_vs_act} unit={row.unit} />
                </Table.Td>
              </Table.Tr>
            ))}
          </Table.Tbody>
        </Table>
      </Table.ScrollContainer>
      {order.act_masses.recorded_at && (
        <Text size="xs" c="dimmed" mt="xs">
          Dalolatnoma miqdori: {order.act_masses.recorded_by ?? '—'}, {formatDateTime(order.act_masses.recorded_at)}. Tuzatishlar audit jurnalida.
        </Text>
      )}
      {recording && <ActMassesModal order={order} onClose={() => setRecording(false)} onSaved={onChanged} />}
    </Paper>
  )
}

function ActMassesModal({ order, onClose, onSaved }: { order: DismantlingOrder; onClose: () => void; onSaved: () => void }) {
  const { composition: materials } = useMaterialTypes()
  const correction = order.act_masses.recorded_at !== null
  const acts = (order.documents ?? []).filter((d) => d.type === 'dismantling_act' && !d.voided_at)
  const recorded = new Map((order.act_masses.items ?? []).map((i) => [i.material_type_id, i.quantity]))
  const form = useForm({
    initialValues: {
      // Empty = not stated in the act (unknown); 0 = the act says none
      quantities: Object.fromEntries(materials.map((m) => [String(m.id), recorded.has(m.id) ? Number(recorded.get(m.id)) : ''])) as Record<string, number | ''>,
      document_id: order.act_masses.document_id ? String(order.act_masses.document_id) : acts[0] ? String(acts[0].id) : null,
      reason: '',
    },
    validate: {
      document_id: (v) => (!v ? 'Demontaj dalolatnomasini tanlang' : null),
      reason: (v) => (correction && v.trim().length < 5 ? 'Tuzatish sababini kiriting' : null),
      quantities: (q) => (Object.values(q).every((v) => v === '') ? "Kamida bitta material miqdorini kiriting (olinmagan bo'lsa 0)" : null),
    },
  })

  const save = useMutation({
    mutationFn: async (values: typeof form.values) =>
      api.put(`/dismantling-orders/${order.id}/act-masses`, {
        items: Object.entries(values.quantities)
          .filter(([, v]) => v !== '')
          .map(([id, v]) => ({ material_type_id: Number(id), quantity: v })),
        document_id: Number(values.document_id),
        reason: values.reason || null,
      }),
    onSuccess: () => {
      notifySuccess('Dalolatnoma miqdori saqlandi')
      onSaved()
      onClose()
    },
    onError: (e) => {
      if (e instanceof ApiError) form.setErrors(Object.fromEntries(Object.entries(e.fieldErrors).map(([k, v]) => [k, v[0]])))
    },
  })

  return (
    <Modal opened onClose={onClose} size="lg" title={<Text fw={600}>Dalolatnoma bo'yicha amalda olingan miqdor</Text>}>
      <form onSubmit={form.onSubmit((v) => save.mutate(v))} noValidate>
        <Stack gap="sm">
          <Alert variant="light" color="blue" icon={<IconInfoCircle size={18} />}>
            Miqdorlar dalolatnomadagi kabi kiritiladi va nazariy hisob bilan almashtirilmaydi. Bo'sh maydon — <b>noma'lum</b>, <b>0</b> — material
            olinmagan.
          </Alert>
          {acts.length === 0 ? (
            <Alert color="orange" icon={<IconAlertTriangle size={18} />}>
              Avval topshiriqqa demontaj dalolatnomasini biriktiring.
            </Alert>
          ) : (
            <Select
              label="Demontaj dalolatnomasi"
              required
              data={acts.map((d) => ({ value: String(d.id), label: `${d.title}${d.number ? ` № ${d.number}` : ''}` }))}
              {...form.getInputProps('document_id')}
            />
          )}
          <SimpleGrid cols={{ base: 1, sm: 3 }}>
            {materials.map((m) => (
              <NumberInput
                key={m.id}
                label={m.name}
                placeholder="noma'lum"
                min={0}
                decimalScale={3}
                allowNegative={false}
                thousandSeparator=" "
                rightSection={
                  <Text size="xs" c="dimmed">
                    {unitLabel(m.unit)}
                  </Text>
                }
                {...form.getInputProps(`quantities.${m.id}`)}
              />
            ))}
          </SimpleGrid>
          {form.errors.quantities && (
            <Text size="sm" c="red.7">
              {form.errors.quantities}
            </Text>
          )}
          {correction && (
            <>
              <Badge color="orange" variant="light">
                Avvalgi qiymatlar audit jurnalida saqlanadi
              </Badge>
              <Textarea label="Tuzatish sababi" required autosize minRows={2} {...form.getInputProps('reason')} />
            </>
          )}
          <ApiErrorAlert error={save.error} />
          <Group justify="flex-end">
            <Button variant="default" onClick={onClose}>
              Bekor qilish
            </Button>
            <Button type="submit" loading={save.isPending} disabled={acts.length === 0}>
              Saqlash
            </Button>
          </Group>
        </Stack>
      </form>
    </Modal>
  )
}
