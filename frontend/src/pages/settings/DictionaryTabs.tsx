import { Badge, Button, Group, Modal, MultiSelect, NumberInput, Paper, Select, SimpleGrid, Stack, Switch, Table, Text, Textarea, TextInput } from '@mantine/core'
import { useForm } from '@mantine/form'
import { IconPlus } from '@tabler/icons-react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { api, ApiError } from '@/api/client'
import type { ExpenseCategory, MaterialTypeItem, MeasurementUnit } from '@/api/types'
import { notifySuccess } from '@/components/common/notify'
import { ApiErrorAlert } from '@/components/common/States'
import { unitLabel } from '@/lib/format'

const CATEGORY_LABEL: Record<string, string> = { metal: 'Metall', cable: 'Kabel', scrap: 'Metall chiqindi', other: 'Boshqa' }
const UNIT_OPTIONS = [
  { value: 'kg', label: 'kg' },
  { value: 'm', label: 'm' },
  { value: 'pcs', label: 'dona' },
]

const fieldErrors = (e: unknown) => (e instanceof ApiError ? Object.fromEntries(Object.entries(e.fieldErrors).map(([k, v]) => [k, v[0]])) : {})

function ActiveBadge({ active }: { active: boolean }) {
  return active ? null : (
    <Badge size="xs" color="gray" variant="outline">
      nofaol
    </Badge>
  )
}

// ── Material types ───────────────────────────────────────────────────────────

/** Materials of the cable composition and the warehouse; a new one is used everywhere without code changes. */
export function MaterialTypes() {
  const { data = [] } = useQuery({
    queryKey: ['material-types'],
    queryFn: async () => (await api.get<{ data: MaterialTypeItem[] }>('/material-types')).data.data,
  })
  const [editing, setEditing] = useState<MaterialTypeItem | 'new' | null>(null)

  return (
    <Stack gap="sm">
      <Group justify="space-between" align="flex-start">
        <Text size="sm" c="dimmed" maw={720}>
          "Kabel tarkibida" belgilangan materiallar kabel turi, liniya, uchastka va kabel uchun 1 metrdagi miqdor sifatida kiritiladi va
          nazariy hisob, dalolatnoma hamda ombor bilan solishtiriladi. Ma'lumot kiritilgan material o'chirilmaydi — nofaol qilinadi.
        </Text>
        <Button size="sm" leftSection={<IconPlus size={16} />} onClick={() => setEditing('new')}>
          Material qo'shish
        </Button>
      </Group>
      <Paper p={0}>
        <Table.ScrollContainer minWidth={720}>
          <Table fz="sm" highlightOnHover>
            <Table.Thead>
              <Table.Tr>
                <Table.Th>Nomi</Table.Th>
                <Table.Th>Kod</Table.Th>
                <Table.Th>Toifa</Table.Th>
                <Table.Th>Birlik</Table.Th>
                <Table.Th>Kabel tarkibida</Table.Th>
                <Table.Th>Ishlatilgan</Table.Th>
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {data.map((m) => (
                <Table.Tr key={m.id} onClick={() => setEditing(m)} style={{ cursor: 'pointer' }} tabIndex={0} onKeyDown={(e) => e.key === 'Enter' && setEditing(m)}>
                  <Table.Td>
                    <Group gap={6}>
                      <Text size="sm" fw={500}>
                        {m.name}
                      </Text>
                      <ActiveBadge active={m.is_active} />
                      {m.is_system && (
                        <Badge size="xs" variant="light" color="steel">
                          tizim
                        </Badge>
                      )}
                    </Group>
                  </Table.Td>
                  <Table.Td>{m.code}</Table.Td>
                  <Table.Td>{CATEGORY_LABEL[m.category] ?? m.category}</Table.Td>
                  <Table.Td>{unitLabel(m.unit)}</Table.Td>
                  <Table.Td>{m.is_composition ? `Ha, ${unitLabel(m.unit)}/m` : "Yo'q"}</Table.Td>
                  <Table.Td>{m.in_use ? 'Ha' : "Yo'q"}</Table.Td>
                </Table.Tr>
              ))}
            </Table.Tbody>
          </Table>
        </Table.ScrollContainer>
      </Paper>
      {editing && <MaterialTypeModal type={editing === 'new' ? null : editing} onClose={() => setEditing(null)} />}
    </Stack>
  )
}

function MaterialTypeModal({ type, onClose }: { type: MaterialTypeItem | null; onClose: () => void }) {
  const queryClient = useQueryClient()
  const locked = !!type && (type.in_use || type.is_system)
  const form = useForm({
    initialValues: {
      code: type?.code ?? '',
      name: type?.name ?? '',
      category: type?.category ?? 'metal',
      unit: type?.unit ?? 'kg',
      is_composition: type?.is_composition ?? true,
      is_active: type?.is_active ?? true,
      sort_order: type?.sort_order ?? ('' as number | ''),
      notes: type?.notes ?? '',
    },
    validate: {
      code: (v) => (!type && !/^[a-z][a-z0-9_]{1,31}$/.test(v) ? "Lotin kichik harflari, raqam va _ (masalan: steel_armour)" : null),
      name: (v) => (v.trim().length < 2 ? 'Nomini kiriting' : null),
    },
  })
  const save = useMutation({
    mutationFn: async (values: typeof form.values) => {
      const payload = { ...values, sort_order: values.sort_order === '' ? null : values.sort_order, notes: values.notes || null }
      return type ? api.put(`/material-types/${type.id}`, payload) : api.post('/material-types', payload)
    },
    onSuccess: () => {
      notifySuccess('Material turi saqlandi')
      void queryClient.invalidateQueries({ queryKey: ['material-types'] })
      // Forms and reports take the dictionary from /meta
      void queryClient.invalidateQueries({ queryKey: ['meta'] })
      void queryClient.invalidateQueries({ queryKey: ['reports'] })
      onClose()
    },
    onError: (e) => form.setErrors(fieldErrors(e)),
  })

  return (
    <Modal opened onClose={onClose} title={<Text fw={600}>{type?.name ?? 'Yangi material turi'}</Text>}>
      <form onSubmit={form.onSubmit((v) => save.mutate(v))} noValidate>
        <Stack gap="sm">
          <TextInput label="Nomi" required {...form.getInputProps('name')} />
          <TextInput label="Kod" required disabled={!!type} description={type ? "Kod o'zgarmaydi (hisobotlar ustuni)" : undefined} {...form.getInputProps('code')} />
          <SimpleGrid cols={2}>
            <Select
              label="Toifa"
              allowDeselect={false}
              disabled={!!type?.is_system}
              data={Object.entries(CATEGORY_LABEL).map(([value, label]) => ({ value, label }))}
              {...form.getInputProps('category')}
            />
            <Select
              label="O'lchov birligi"
              allowDeselect={false}
              disabled={locked}
              description={locked ? "Ma'lumot kiritilgan: o'zgarmaydi" : undefined}
              data={UNIT_OPTIONS}
              {...form.getInputProps('unit')}
            />
          </SimpleGrid>
          <Switch label="Kabel tarkibida hisoblanadi (1 metrga miqdor)" {...form.getInputProps('is_composition', { type: 'checkbox' })} />
          <Switch label="Faol" {...form.getInputProps('is_active', { type: 'checkbox' })} />
          <NumberInput label="Tartib raqami" min={0} max={9999} allowDecimal={false} {...form.getInputProps('sort_order')} />
          <Textarea label="Izoh" autosize {...form.getInputProps('notes')} />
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

// ── Expense categories and units ─────────────────────────────────────────────

function useUnits() {
  return useQuery({
    queryKey: ['measurement-units'],
    queryFn: async () => (await api.get<{ data: MeasurementUnit[] }>('/measurement-units')).data.data,
  })
}

export function ExpenseCategories() {
  const { data = [] } = useQuery({
    queryKey: ['expense-categories'],
    queryFn: async () => (await api.get<{ data: ExpenseCategory[] }>('/expense-categories')).data.data,
  })
  const { data: units = [] } = useUnits()
  const unitName = new Map(units.map((u) => [u.id, u.name]))
  const [editing, setEditing] = useState<ExpenseCategory | 'new' | null>(null)

  return (
    <Stack gap="sm">
      <Group justify="space-between" align="flex-start">
        <Text size="sm" c="dimmed" maw={720}>
          Demontaj xarajatlari shu toifalar bo'yicha kiritiladi va hisobotda har bir toifa alohida ustun bo'ladi. Ruxsat etilgan birliklar
          bo'sh bo'lsa, istalgan faol birlik tanlanadi.
        </Text>
        <Button size="sm" leftSection={<IconPlus size={16} />} onClick={() => setEditing('new')}>
          Toifa qo'shish
        </Button>
      </Group>
      <Paper p={0}>
        <Table.ScrollContainer minWidth={640}>
          <Table fz="sm" highlightOnHover>
            <Table.Thead>
              <Table.Tr>
                <Table.Th>Nomi</Table.Th>
                <Table.Th>Asosiy birlik</Table.Th>
                <Table.Th>Ruxsat etilgan birliklar</Table.Th>
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {data.map((c) => (
                <Table.Tr key={c.id} onClick={() => setEditing(c)} style={{ cursor: 'pointer' }} tabIndex={0} onKeyDown={(e) => e.key === 'Enter' && setEditing(c)}>
                  <Table.Td>
                    <Group gap={6}>
                      <Text size="sm" fw={500}>
                        {c.name}
                      </Text>
                      <ActiveBadge active={c.is_active} />
                    </Group>
                  </Table.Td>
                  <Table.Td>{c.default_unit ?? '—'}</Table.Td>
                  <Table.Td>{c.unit_ids.length === 0 ? 'Istalgan' : c.unit_ids.map((id) => unitName.get(id)).join(', ')}</Table.Td>
                </Table.Tr>
              ))}
            </Table.Tbody>
          </Table>
        </Table.ScrollContainer>
      </Paper>
      {editing && <CategoryModal category={editing === 'new' ? null : editing} units={units} onClose={() => setEditing(null)} />}
    </Stack>
  )
}

function CategoryModal({ category, units, onClose }: { category: ExpenseCategory | null; units: MeasurementUnit[]; onClose: () => void }) {
  const queryClient = useQueryClient()
  const form = useForm({
    initialValues: {
      code: category?.code ?? '',
      name: category?.name ?? '',
      default_unit_id: category?.default_unit_id ? String(category.default_unit_id) : (null as string | null),
      unit_ids: (category?.unit_ids ?? []).map(String),
      is_active: category?.is_active ?? true,
      sort_order: category?.sort_order ?? ('' as number | ''),
      notes: category?.notes ?? '',
    },
    validate: {
      code: (v) => (!category && !/^[a-z][a-z0-9_]{1,31}$/.test(v) ? 'Lotin kichik harflari, raqam va _ (masalan: security)' : null),
      name: (v) => (v.trim().length < 2 ? 'Nomini kiriting' : null),
    },
  })
  const save = useMutation({
    mutationFn: async (values: typeof form.values) => {
      const payload = {
        ...(category ? {} : { code: values.code }),
        name: values.name,
        default_unit_id: values.default_unit_id ? Number(values.default_unit_id) : null,
        unit_ids: values.unit_ids.map(Number),
        is_active: values.is_active,
        sort_order: values.sort_order === '' ? null : values.sort_order,
        notes: values.notes || null,
      }
      return category ? api.put(`/expense-categories/${category.id}`, payload) : api.post('/expense-categories', payload)
    },
    onSuccess: () => {
      notifySuccess('Xarajat toifasi saqlandi')
      void queryClient.invalidateQueries({ queryKey: ['expense-categories'] })
      void queryClient.invalidateQueries({ queryKey: ['reports'] })
      onClose()
    },
    onError: (e) => form.setErrors(fieldErrors(e)),
  })
  const options = units.map((u) => ({ value: String(u.id), label: u.name }))

  return (
    <Modal opened onClose={onClose} title={<Text fw={600}>{category?.name ?? 'Yangi xarajat toifasi'}</Text>}>
      <form onSubmit={form.onSubmit((v) => save.mutate(v))} noValidate>
        <Stack gap="sm">
          <TextInput label="Nomi" required {...form.getInputProps('name')} />
          {!category && <TextInput label="Kod" required {...form.getInputProps('code')} />}
          <Select label="Asosiy birlik" clearable data={options} {...form.getInputProps('default_unit_id')} />
          <MultiSelect label="Ruxsat etilgan birliklar" description="Bo'sh — istalgan birlik" data={options} searchable {...form.getInputProps('unit_ids')} />
          <Switch label="Faol" {...form.getInputProps('is_active', { type: 'checkbox' })} />
          <NumberInput label="Tartib raqami" min={0} max={9999} allowDecimal={false} {...form.getInputProps('sort_order')} />
          <Textarea label="Izoh" autosize {...form.getInputProps('notes')} />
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

export function MeasurementUnits() {
  const queryClient = useQueryClient()
  const { data = [] } = useUnits()
  const [adding, setAdding] = useState(false)
  const toggle = useMutation({
    mutationFn: async (unit: MeasurementUnit) => api.put(`/measurement-units/${unit.id}`, { name: unit.name, is_active: !unit.is_active, sort_order: unit.sort_order }),
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: ['measurement-units'] }),
  })

  return (
    <Stack gap="sm">
      <Group justify="space-between">
        <Text size="sm" c="dimmed">
          Xarajatlarda ishlatilgan birlikning nomi o'zgarmaydi; keraksizini nofaol qiling.
        </Text>
        <Button size="sm" leftSection={<IconPlus size={16} />} onClick={() => setAdding(true)}>
          Birlik qo'shish
        </Button>
      </Group>
      <Paper p={0}>
        <Table fz="sm">
          <Table.Thead>
            <Table.Tr>
              <Table.Th>Nomi</Table.Th>
              <Table.Th>Kod</Table.Th>
              <Table.Th>Faol</Table.Th>
            </Table.Tr>
          </Table.Thead>
          <Table.Tbody>
            {data.map((u) => (
              <Table.Tr key={u.id}>
                <Table.Td>{u.name}</Table.Td>
                <Table.Td>{u.code}</Table.Td>
                <Table.Td>
                  <Switch aria-label={`${u.name}: faol`} checked={u.is_active} onChange={() => toggle.mutate(u)} />
                </Table.Td>
              </Table.Tr>
            ))}
          </Table.Tbody>
        </Table>
      </Paper>
      <ApiErrorAlert error={toggle.error} />
      {adding && <UnitModal onClose={() => setAdding(false)} />}
    </Stack>
  )
}

function UnitModal({ onClose }: { onClose: () => void }) {
  const queryClient = useQueryClient()
  const form = useForm({
    initialValues: { code: '', name: '', is_active: true },
    validate: {
      code: (v) => (!/^[a-z][a-z0-9_]{0,31}$/.test(v) ? 'Lotin kichik harflari, raqam va _ (masalan: shift)' : null),
      name: (v) => (v.trim().length < 1 ? 'Nomini kiriting' : null),
    },
  })
  const save = useMutation({
    mutationFn: async (values: typeof form.values) => api.post('/measurement-units', values),
    onSuccess: () => {
      notifySuccess("O'lchov birligi qo'shildi")
      void queryClient.invalidateQueries({ queryKey: ['measurement-units'] })
      onClose()
    },
    onError: (e) => form.setErrors(fieldErrors(e)),
  })

  return (
    <Modal opened onClose={onClose} title={<Text fw={600}>Yangi o'lchov birligi</Text>}>
      <form onSubmit={form.onSubmit((v) => save.mutate(v))} noValidate>
        <Stack gap="sm">
          <TextInput label="Nomi" required placeholder="Masalan: smena" {...form.getInputProps('name')} />
          <TextInput label="Kod" required placeholder="shift" {...form.getInputProps('code')} />
          <ApiErrorAlert error={save.error} />
          <Group justify="flex-end">
            <Button variant="default" onClick={onClose}>
              Bekor qilish
            </Button>
            <Button type="submit" loading={save.isPending}>
              Qo'shish
            </Button>
          </Group>
        </Stack>
      </form>
    </Modal>
  )
}
