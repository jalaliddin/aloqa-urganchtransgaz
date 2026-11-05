import { Button, Group, Modal, NumberInput, Select, SimpleGrid, Stack, Text, Textarea, TextInput } from '@mantine/core'
import { useForm } from '@mantine/form'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { api } from '@/api/client'
import { useCableTypes } from '@/api/queries'
import type { CableSegment, ParallelCable } from '@/api/types'
import { notifySuccess } from '@/components/common/notify'
import { ApiErrorAlert } from '@/components/common/States'
import { useEnum } from '@/lib/meta'

const FOLLOW = '__segment__'

/**
 * One cable of a segment's trench: its own name, type and state. Empty type / state = follows the line
 * and the segment, so a single-type trench needs no extra input.
 */
export function ParallelCableModal({ cable, segment, lineId, onClose }: { cable: ParallelCable; segment: CableSegment; lineId: number; onClose: () => void }) {
  const queryClient = useQueryClient()
  const { data: cableTypes = [] } = useCableTypes(true)
  const condition = useEnum('technical_condition')
  const usage = useEnum('usage_status')

  const form = useForm({
    initialValues: {
      label: cable.label ?? '',
      cable_type_id: cable.cable_type_id ? String(cable.cable_type_id) : FOLLOW,
      core_count: cable.core_count ?? ('' as number | ''),
      technical_condition: cable.technical_condition ?? FOLLOW,
      usage_status: cable.usage_status ?? FOLLOW,
      notes: cable.notes ?? '',
    },
  })

  const save = useMutation({
    mutationFn: async (values: typeof form.values) =>
      api.put(`/parallel-cables/${cable.id}`, {
        label: values.label.trim() || null,
        cable_type_id: values.cable_type_id === FOLLOW ? null : Number(values.cable_type_id),
        core_count: values.core_count === '' ? null : values.core_count,
        technical_condition: values.technical_condition === FOLLOW ? null : values.technical_condition,
        usage_status: values.usage_status === FOLLOW ? null : values.usage_status,
        notes: values.notes || null,
      }),
    onSuccess: () => {
      notifySuccess('Kabel saqlandi')
      void queryClient.invalidateQueries({ queryKey: ['cable-line', lineId] })
      void queryClient.invalidateQueries({ queryKey: ['line-metal', lineId] })
      onClose()
    },
  })

  const typeOptions = [{ value: FOLLOW, label: 'Liniya turi bo\'yicha' }, ...cableTypes.map((t) => ({ value: String(t.id), label: t.name }))]
  if (cable.cable_type && !cableTypes.some((t) => t.id === cable.cable_type!.id)) typeOptions.push({ value: String(cable.cable_type.id), label: `${cable.cable_type.name} (nofaol)` })

  return (
    <Modal opened onClose={onClose} size="lg" title={<Text fw={600}>{segment.code}: {cable.name}</Text>}>
      <form onSubmit={form.onSubmit((v) => save.mutate(v))} noValidate>
        <Stack gap="sm">
          <SimpleGrid cols={{ base: 1, sm: 2 }}>
            <TextInput label="Nomi" placeholder={`${cable.sequence}-kabel`} maxLength={120} {...form.getInputProps('label')} />
            <Select
              label="Kabel turi"
              description="Boshqa marka bo'lsa, tarkib shu turdan olinadi"
              searchable
              allowDeselect={false}
              data={typeOptions}
              {...form.getInputProps('cable_type_id')}
            />
            <NumberInput label="Tomirlar soni" min={1} max={2000} allowDecimal={false} {...form.getInputProps('core_count')} />
            <Select
              label="Texnik holat"
              allowDeselect={false}
              data={[{ value: FOLLOW, label: `Uchastka bo'yicha (${condition.label(segment.technical_condition)})` }, ...condition.selectData]}
              {...form.getInputProps('technical_condition')}
            />
            <Select
              label="Aloqa tizimida foydalanish"
              description="Ishlatilmaydi holati faqat tasdiqlangan inventarizatsiya asosida"
              allowDeselect={false}
              data={[{ value: FOLLOW, label: `Uchastka bo'yicha (${usage.label(segment.usage_status)})` }, ...usage.selectData]}
              {...form.getInputProps('usage_status')}
            />
          </SimpleGrid>
          <Textarea label="Izoh" autosize minRows={2} {...form.getInputProps('notes')} />
          <ApiErrorAlert error={save.error} />
          <Group justify="flex-end">
            <Button variant="default" onClick={onClose}>
              Bekor qilish
            </Button>
            <Button type="submit" loading={save.isPending}>
              Saqlash
            </Button>
          </Group>
        </Stack>
      </form>
    </Modal>
  )
}
