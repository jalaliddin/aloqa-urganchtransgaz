import { Alert, Button, Group, Modal, NumberInput, SegmentedControl, Select, SimpleGrid, Stack, Table, Text, Textarea, TextInput } from '@mantine/core'
import { DateInput } from '@mantine/dates'
import { useForm } from '@mantine/form'
import { IconInfoCircle } from '@tabler/icons-react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { api, ApiError } from '@/api/client'
import type { CompositionScope as ScopeType, DocumentItem, Paginated } from '@/api/types'
import { notifySuccess } from '@/components/common/notify'
import { ApiErrorAlert } from '@/components/common/States'
import { formatPerMetre, unitLabel } from '@/lib/format'
import { useEnum, useMaterialTypes } from '@/lib/meta'

export interface CompositionScope {
  type: ScopeType
  id: number
  label: string
  /** For a segment or a cable, documents of its line may also be used as the source */
  lineId?: number
}

/** Value currently in effect for a material, shown next to the input. */
export interface EffectiveValue {
  quantity_per_m: string | null
  /** Where the value comes from (cable_type, cable_line, …); null = nowhere */
  scope?: string | null
}

interface Props {
  scope: CompositionScope
  /** material_type_id → value in effect now */
  current?: Record<number, EffectiveValue> | null
  onClose: () => void
  onSaved: () => void
}

type Mode = 'inherit' | 'unknown' | 'value'
interface Row {
  mode: Mode
  value: number | ''
}

const SCOPE_LABEL: Record<string, string> = {
  cable_type: 'kabel turi',
  cable_line: 'liniya',
  cable_segment: 'uchastka',
  parallel_cable: 'kabel',
}

/**
 * Enters a new composition version for the materials of the dictionary.
 * On the cable type every material is either a value (0 = checked, none) or unknown. On a line, segment or
 * cable a material may also be "inherited" — not restated, taken from the less specific level.
 * The version becomes effective only after another authorised person approves it.
 */
export function CompositionFormModal({ scope, current, onClose, onSaved }: Props) {
  const sources = useEnum('composition_source_type')
  const docTypes = useEnum('document_type')
  const { composition: materials } = useMaterialTypes()
  const isBase = scope.type === 'cable_type'

  const documents = useQuery({
    queryKey: ['documents', 'composition-sources', scope.type, scope.id, scope.lineId ?? null],
    queryFn: async () => {
      // A cable has no documents of its own: its segment's line holds them
      const owners: [string, number][] = scope.type === 'parallel_cable' ? [] : [[scope.type, scope.id]]
      if (scope.lineId) owners.push(['cable_line', scope.lineId])
      const lists = await Promise.all(
        owners.map(async ([type, id]) =>
          (await api.get<Paginated<DocumentItem>>('/documents', { params: { documentable_type: type, documentable_id: id, per_page: 100 } })).data.data,
        ),
      )
      return lists.flat()
    },
  })

  const initialRows = Object.fromEntries(
    materials.map((m) => {
      const value = current?.[m.id]?.quantity_per_m
      if (!isBase) return [String(m.id), { mode: 'inherit', value: '' } satisfies Row]
      return [String(m.id), value === null || value === undefined ? { mode: 'unknown', value: '' } : { mode: 'value', value: Number(value) }] as const
    }),
  ) as Record<string, Row>

  const form = useForm({
    initialValues: {
      rows: initialRows,
      source_type: 'cable_passport',
      source_reference: '',
      document_id: null as string | null,
      effective_from: null as string | null,
      note: '',
    },
    validate: {
      source_reference: (v) => (v.trim().length < 3 ? 'Manbani kiriting (hujjat nomi, raqami, sanasi)' : null),
      document_id: (v, values) => (values.source_type === 'supporting_document' && !v ? 'Tasdiqlovchi hujjatni tanlang' : null),
      rows: (rows) => {
        const list = Object.values(rows)
        if (list.some((r) => r.mode === 'value' && r.value === '')) return "Qiymat tanlangan materialga son kiriting (yo'q bo'lsa 0)"
        if (isBase && !list.some((r) => r.mode === 'value')) return "Kamida bitta qiymat kiriting (material yo'q bo'lsa 0)"
        if (!isBase && list.every((r) => r.mode === 'inherit')) return "Kamida bitta materialni shu darajada qayta belgilang"
        return null
      },
    },
  })

  const save = useMutation({
    mutationFn: async (values: typeof form.values) =>
      api.post('/metal-compositions', {
        scope_type: scope.type,
        scope_id: scope.id,
        // Not listed = inherited; listed with null = unknown at this level; 0 = checked, none
        items: Object.entries(values.rows)
          .filter(([, r]) => r.mode !== 'inherit')
          .map(([id, r]) => ({ material_type_id: Number(id), quantity_per_m: r.mode === 'value' ? r.value : null })),
        source_type: values.source_type,
        source_reference: values.source_reference.trim(),
        document_id: values.document_id ? Number(values.document_id) : null,
        effective_from: values.effective_from || null,
        note: values.note || null,
      }),
    onSuccess: () => {
      notifySuccess('Qiymat kiritildi — boshqa vakolatli shaxs tasdiqlagach amalga kiradi')
      onSaved()
      onClose()
    },
    onError: (e) => {
      if (e instanceof ApiError) form.setErrors(Object.fromEntries(Object.entries(e.fieldErrors).map(([k, v]) => [k, v[0]])))
    },
  })

  const modes = [
    ...(isBase ? [] : [{ value: 'inherit', label: 'Meros' }]),
    { value: 'unknown', label: "Noma'lum" },
    { value: 'value', label: 'Qiymat' },
  ]

  return (
    <Modal opened onClose={onClose} size="xl" title={<Text fw={600}>Kabel tarkibi — {scope.label}</Text>}>
      <form onSubmit={form.onSubmit((values) => save.mutate(values))} noValidate>
        <Stack gap="sm">
          <Alert variant="light" color="blue" icon={<IconInfoCircle size={18} />}>
            {isBase ? (
              <>
                Har bir material uchun 1 metr kabeldagi miqdor. <b>0</b> — tekshirilgan, material yo'q. <b>Noma'lum</b> — hisob-kitobda 0 deb
                olinmaydi.
              </>
            ) : (
              <>
                <b>Meros</b> — qiymat kamroq aniq darajadan olinadi (kabel → uchastka → liniya → kabel turi). <b>Noma'lum</b> — shu darajada
                aniq emas, 0 deb olinmaydi. <b>Qiymat</b> — shu {SCOPE_LABEL[scope.type]} uchun o'lchangan yoki hujjatdagi miqdor.
              </>
            )}
          </Alert>

          <Table.ScrollContainer minWidth={560}>
            <Table fz="sm" verticalSpacing={6}>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>Material</Table.Th>
                  {!isBase && <Table.Th>Hozir amalda</Table.Th>}
                  <Table.Th>Belgilash</Table.Th>
                  <Table.Th w={200}>1 metrga</Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {materials.map((m) => {
                  const key = String(m.id)
                  const row = form.values.rows[key]
                  const effective = current?.[m.id]
                  return (
                    <Table.Tr key={m.id}>
                      <Table.Td fw={500}>{m.name}</Table.Td>
                      {!isBase && (
                        <Table.Td>
                          <Text size="sm">{formatPerMetre(effective?.quantity_per_m, m.unit)}</Text>
                          {effective?.scope && (
                            <Text size="xs" c="dimmed">
                              {SCOPE_LABEL[effective.scope] ?? effective.scope} bo'yicha
                            </Text>
                          )}
                        </Table.Td>
                      )}
                      <Table.Td>
                        <SegmentedControl
                          size="xs"
                          aria-label={`${m.name}: belgilash`}
                          data={modes}
                          value={row?.mode ?? 'unknown'}
                          onChange={(mode) => form.setFieldValue(`rows.${key}.mode`, mode as Mode)}
                        />
                      </Table.Td>
                      <Table.Td>
                        <NumberInput
                          aria-label={m.name}
                          size="xs"
                          placeholder={row?.mode === 'value' ? '0' : row?.mode === 'unknown' ? "noma'lum" : 'meros'}
                          disabled={row?.mode !== 'value'}
                          min={0}
                          max={1000}
                          decimalScale={6}
                          allowNegative={false}
                          rightSection={
                            <Text size="xs" c="dimmed">
                              {unitLabel(m.unit)}/m
                            </Text>
                          }
                          rightSectionWidth={52}
                          value={row?.value ?? ''}
                          onChange={(v) => form.setFieldValue(`rows.${key}.value`, v === '' ? '' : Number(v))}
                        />
                      </Table.Td>
                    </Table.Tr>
                  )
                })}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
          {form.errors.rows && (
            <Text size="sm" c="red.7">
              {form.errors.rows}
            </Text>
          )}
          {form.errors.items && (
            <Text size="sm" c="red.7">
              {form.errors.items}
            </Text>
          )}

          <SimpleGrid cols={{ base: 1, sm: 3 }}>
            <Select label="Manba turi" required data={sources.selectData} allowDeselect={false} {...form.getInputProps('source_type')} />
            <Select
              label="Manba hujjati"
              clearable
              searchable
              placeholder={documents.data?.length ? 'Tanlang' : "Biriktirilgan hujjat yo'q"}
              data={(documents.data ?? []).map((d) => ({ value: String(d.id), label: `${d.title} (${docTypes.label(d.type)})` }))}
              {...form.getInputProps('document_id')}
            />
            <DateInput label="Amal qilish sanasi" clearable valueFormat="DD.MM.YYYY" {...form.getInputProps('effective_from')} />
          </SimpleGrid>
          <TextInput label="Manba" required placeholder="Masalan: Kabel pasporti № 17, 1968; GOST jadvali 3" {...form.getInputProps('source_reference')} />
          <Textarea label="Izoh" autosize minRows={2} {...form.getInputProps('note')} />
          <ApiErrorAlert error={save.error} />
          <Group justify="flex-end">
            <Button variant="default" onClick={onClose}>
              Bekor qilish
            </Button>
            <Button type="submit" loading={save.isPending}>
              Tasdiqlashga yuborish
            </Button>
          </Group>
        </Stack>
      </form>
    </Modal>
  )
}
