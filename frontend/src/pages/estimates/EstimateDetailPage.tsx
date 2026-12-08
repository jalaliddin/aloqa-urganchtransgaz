import {
  ActionIcon, Alert, Badge, Button, Group, Modal, MultiSelect, NumberInput, Paper, Select, SimpleGrid, Stack, Table, Tabs, Text, Textarea,
  TextInput, Timeline, Title, Tooltip,
} from '@mantine/core'
import { DateInput } from '@mantine/dates'
import { useForm } from '@mantine/form'
import { modals } from '@mantine/modals'
import { IconAlertTriangle, IconDownload, IconEdit, IconInfoCircle, IconPlus, IconRefresh, IconTrash } from '@tabler/icons-react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { useNavigate, useParams, useSearchParams } from 'react-router'
import { api, ApiError, downloadFile } from '@/api/client'
import type { DismantlingOrder, EstimateDetail, EstimateLine, ExpenseCategory, MeasurementUnit, Paginated, PlanVsFact, RecoveryRow } from '@/api/types'
import { notifyError, notifySuccess } from '@/components/common/notify'
import { PageHeader } from '@/components/common/PageHeader'
import { ReasonModal } from '@/components/common/ReasonModal'
import { ApiErrorAlert, ErrorState, PageSkeleton } from '@/components/common/States'
import { StatusBadge } from '@/components/common/StatusBadge'
import { QuantityValue } from '@/components/metal/MetalValue'
import { useLineSearch } from '@/components/registry/useLineSearch'
import { formatDate, formatDateTime, formatLength, formatMoney, formatMoneyPerMetre, formatNumber, formatPercent, unitLabel } from '@/lib/format'
import { useEnum } from '@/lib/meta'
import { CostTotal } from './EstimatesPage'
import { DecisionTab } from './DecisionTab'
import { FeasibilityTab } from './FeasibilityTab'

type Action = { path: string; label: string; done: string; color?: string; comment?: boolean }

export default function EstimateDetailPage() {
  const { id } = useParams()
  const [params, setParams] = useSearchParams()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const versionId = params.get('version')
  const key = ['estimate', Number(id), versionId]
  const [returning, setReturning] = useState(false)
  const [variant, setVariant] = useState(false)
  const { data: e, isLoading, error, refetch } = useQuery({
    queryKey: key,
    queryFn: async () => (await api.get<{ data: EstimateDetail }>(`/estimates/${id}`, { params: { version: versionId ?? undefined } })).data.data,
  })
  if (isLoading) return <PageSkeleton />
  if (error || !e) return <ErrorState error={error} onRetry={() => void refetch()} />

  const v = e.version
  const base = `/estimates/${e.id}/versions/${v.id}`
  const set = (next: EstimateDetail) => {
    queryClient.setQueryData(key, next)
    void queryClient.invalidateQueries({ queryKey: ['estimate-feasibility', next.version.id] })
    void queryClient.invalidateQueries({ queryKey: ['estimates'] })
  }
  const run = (action: Action) => {
    let comment = ''
    modals.openConfirmModal({
      title: action.label,
      children: action.comment ? <Textarea label="Izoh" autosize minRows={2} onChange={(ev) => (comment = ev.currentTarget.value)} /> : <Text size="sm">Davom etilsinmi?</Text>,
      labels: { confirm: action.label, cancel: 'Bekor qilish' },
      confirmProps: { color: action.color },
      onConfirm: async () => {
        try {
          set((await api.post<{ data: EstimateDetail }>(`${base}/${action.path}`, action.comment ? { comment: comment || null } : {})).data.data)
          notifySuccess(action.done)
        } catch (err) {
          notifyError(err, "Amalni bajarib bo'lmadi")
        }
      },
    })
  }
  const newVersion = async () => {
    try {
      const next = (await api.post<{ data: EstimateDetail }>(`/estimates/${e.id}/versions`)).data.data
      notifySuccess(`${next.version.version_no}-versiya yaratildi va bugungi reyestr bo'yicha hisoblandi`)
      setParams({ version: String(next.version.id) })
      void queryClient.invalidateQueries({ queryKey: ['estimate', e.id] })
    } catch (err) {
      notifyError(err, "Yangi versiya yaratilmadi")
    }
  }
  const exportAs = (format: 'pdf' | 'xlsx') => void downloadFile(`${base}/export`, { format }).catch((err) => notifyError(err, 'Eksport bajarilmadi'))
  const t = v.snapshot?.totals

  return (
    <>
      <PageHeader
        title={`${e.number} — ${e.title}`}
        description={`${e.organization}${e.variant_label ? `, variant: ${e.variant_label}` : ''}. Hisob-kitob: ${formatDateTime(v.calculated_at)}`}
        badges={
          <Group gap={6}>
            <Badge color="steel" variant="filled" radius="sm">
              SMETA / TAXMINIY HISOB-KITOB
            </Badge>
            <StatusBadge enumKey="estimate_status" value={v.status} />
            {e.is_demo && <Badge color="orange">DEMO</Badge>}
          </Group>
        }
        actions={
          <Group gap="xs">
            <Select
              size="sm"
              aria-label="Versiya"
              w={190}
              allowDeselect={false}
              data={e.versions.map((x) => ({ value: String(x.id), label: `${x.version_no}-versiya` }))}
              value={String(v.id)}
              onChange={(val) => setParams({ version: val ?? '' })}
            />
            {e.can.export && (
              <>
                <Button variant="default" leftSection={<IconDownload size={16} />} onClick={() => exportAs('pdf')}>
                  PDF
                </Button>
                <Button variant="default" leftSection={<IconDownload size={16} />} onClick={() => exportAs('xlsx')}>
                  Excel
                </Button>
              </>
            )}
          </Group>
        }
      />

      <Paper p="md" mb="md">
        <Group justify="space-between" align="flex-start" wrap="wrap" mb="sm">
          <div>
            <Title order={3}>Tanlangan obyektlar</Title>
            <Text size="sm" c="dimmed" maw={760}>
              {[...v.selection_labels.organizations.map((o) => `${o} (barcha liniyalar)`), ...v.selection_labels.lines, ...v.selection_labels.segments, ...v.selection_labels.cables].join('; ')}
            </Text>
          </div>
          <Group gap="xs">
            {e.can.update && (
              <Button size="xs" variant="light" leftSection={<IconRefresh size={14} />} onClick={async () => {
                try {
                  set((await api.post<{ data: EstimateDetail }>(`${base}/calculate`)).data.data)
                  notifySuccess('Qayta hisoblandi')
                } catch (err) {
                  notifyError(err, "Hisoblab bo'lmadi")
                }
              }}>
                Qayta hisoblash
              </Button>
            )}
            {e.can.submit && (
              <Button size="xs" onClick={() => run({ path: 'submit', label: 'Tekshiruvga yuborish', done: 'Tekshiruvga yuborildi' })}>
                Tekshiruvga yuborish
              </Button>
            )}
            {e.can.check_technical && (
              <Button size="xs" variant="light" onClick={() => run({ path: 'technical-check', label: 'Texnik tekshiruv', done: 'Texnik tekshiruv qayd etildi', comment: true })}>
                Texnik tekshiruv
              </Button>
            )}
            {e.can.check_prices && (
              <Button size="xs" variant="light" onClick={() => run({ path: 'price-check', label: 'Narxlarni tekshirish', done: 'Narx tekshiruvi qayd etildi', comment: true })}>
                Narxlarni tekshirish
              </Button>
            )}
            {e.can.approve && (
              <Button size="xs" color="teal" onClick={() => run({ path: 'approve', label: 'Tasdiqlash', done: 'Smeta tasdiqlandi', color: 'teal', comment: true })}>
                Tasdiqlash
              </Button>
            )}
            {e.can.return && (
              <Button size="xs" variant="light" color="orange" onClick={() => setReturning(true)}>
                Qaytarish
              </Button>
            )}
            {e.can.new_version && (
              <Button size="xs" variant="default" onClick={() => void newVersion()}>
                Yangi versiya
              </Button>
            )}
            {e.can.variant && (
              <Button size="xs" variant="default" onClick={() => setVariant(true)}>
                Boshqa variant
              </Button>
            )}
          </Group>
        </Group>
        {t && (
          <SimpleGrid cols={{ base: 2, sm: 4, lg: 8 }} spacing="xs">
            <Figure label="Trassa uzunligi" value={formatLength(t.route_m)} />
            <Figure label="Kabellar soni" value={String(t.cable_count)} />
            <Figure label="Boshlang'ich, kabel-m" value={formatLength(t.baseline_m)} />
            <Figure label="Tarixiy demontaj" value={formatLength(t.historical_m)} />
            <Figure label="Platformada demontaj" value={formatLength(t.platform_m)} />
            <Figure label="O'g'irlangan / yo'qolgan" value={formatLength(t.theft_m)} />
            <Figure label="Demontaj uchun qoldiq" value={formatLength(t.remaining_m)} strong />
            <Figure label="Noaniq" value={formatLength(t.uncertain_m)} warn={Number(t.uncertain_m) > 0} />
          </SimpleGrid>
        )}
        {(v.snapshot?.warnings ?? []).length > 0 && (
          <Alert mt="sm" color="orange" variant="light" icon={<IconAlertTriangle size={18} />} title="Hisob-kitob ogohlantirishlari">
            <Stack gap={2}>
              {v.snapshot!.warnings.map((w, i) => (
                <Text key={i} size="sm" c={w.level === 'info' ? 'dimmed' : undefined}>
                  {w.message}
                </Text>
              ))}
            </Stack>
          </Alert>
        )}
        {v.status === 'returned' && v.return_reason && (
          <Alert mt="sm" color="orange">
            Qaytarilgan: {v.return_reason} ({v.returned_by}, {formatDateTime(v.returned_at)})
          </Alert>
        )}
      </Paper>

      <Tabs defaultValue="feasibility" keepMounted={false}>
        <Tabs.List mb="md">
          <Tabs.Tab value="feasibility">O'zini oqlaydimi? Variantlar va xulosa</Tabs.Tab>
          <Tabs.Tab value="costs">1. Xarajatlar smetasi</Tabs.Tab>
          <Tabs.Tab value="materials">2. Materiallar va ombor prognozi</Tabs.Tab>
          <Tabs.Tab value="objects">Kabellar ({t?.cable_count ?? 0})</Tabs.Tab>
          <Tabs.Tab value="fact">Smeta va fakt</Tabs.Tab>
          <Tabs.Tab value="approvals">Tekshiruv va tasdiq</Tabs.Tab>
          <Tabs.Tab value="decision">Bayonnoma va buyruq</Tabs.Tab>
        </Tabs.List>
        <Tabs.Panel value="feasibility">
          <FeasibilityTab e={e} />
        </Tabs.Panel>
        <Tabs.Panel value="costs">
          <CostsTab e={e} base={base} onChange={set} />
        </Tabs.Panel>
        <Tabs.Panel value="materials">
          <MaterialsTab e={e} onChange={set} />
        </Tabs.Panel>
        <Tabs.Panel value="objects">
          <ObjectsTab e={e} />
        </Tabs.Panel>
        <Tabs.Panel value="fact">
          <PlanFactTab e={e} />
        </Tabs.Panel>
        <Tabs.Panel value="approvals">
          <ApprovalsTab e={e} />
        </Tabs.Panel>
        <Tabs.Panel value="decision">
          <DecisionTab e={e} />
        </Tabs.Panel>
      </Tabs>

      <ReasonModal
        opened={returning}
        onClose={() => setReturning(false)}
        title="Smetani qayta ishlashga qaytarish"
        confirmLabel="Qaytarish"
        color="orange"
        onConfirm={async (reason) => {
          set((await api.post<{ data: EstimateDetail }>(`${base}/return`, { reason })).data.data)
          notifySuccess('Smeta qaytarildi')
        }}
      />
      {variant && <VariantModal e={e} base={base} onClose={() => setVariant(false)} onCreated={(next) => navigate(`/estimates/${next.id}`)} />}
    </>
  )
}

function Figure({ label, value, strong, warn }: { label: string; value: string; strong?: boolean; warn?: boolean }) {
  return (
    <Paper withBorder p="xs">
      <Text size="xs" c="dimmed" lineClamp={1}>
        {label}
      </Text>
      <Text size="sm" fw={strong ? 700 : 500} c={warn ? 'orange.8' : undefined}>
        {value}
      </Text>
    </Paper>
  )
}

function CostsTab({ e, base, onChange }: { e: EstimateDetail; base: string; onChange: (e: EstimateDetail) => void }) {
  const v = e.version
  const methods = useEnum('estimate_quantity_method')
  const [editing, setEditing] = useState<EstimateLine | 'new' | null>(null)
  const s = v.summary
  const remove = (line: EstimateLine) =>
    modals.openConfirmModal({
      title: 'Satrni o\'chirish',
      children: <Text size="sm">{line.description}</Text>,
      labels: { confirm: "O'chirish", cancel: 'Bekor qilish' },
      confirmProps: { color: 'red' },
      onConfirm: async () => {
        try {
          onChange((await api.delete<{ data: EstimateDetail }>(`/estimate-lines/${line.id}`)).data.data)
        } catch (err) {
          notifyError(err, "O'chirib bo'lmadi")
        }
      },
    })

  return (
    <Paper p="md">
      <Group justify="space-between" mb="sm">
        <Text size="sm" c="dimmed" maw={720}>
          Har bir xarajat alohida satr: miqdor qo'lda yoki tasdiqlangan norma × metr, birlik narxi manbasi bilan. Narx kiritilmagan satr
          summaga 0 deb qo'shilmaydi.
        </Text>
        {e.can.update && (
          <Button size="xs" leftSection={<IconPlus size={14} />} onClick={() => setEditing('new')}>
            Satr qo'shish
          </Button>
        )}
      </Group>
      <Table.ScrollContainer minWidth={1050}>
        <Table fz="sm" verticalSpacing={6}>
          <Table.Thead>
            <Table.Tr>
              <Table.Th>Toifa va tavsif</Table.Th>
              <Table.Th>Hisoblash</Table.Th>
              <Table.Th ta="right">Miqdor</Table.Th>
              <Table.Th ta="right">Birlik narxi</Table.Th>
              <Table.Th ta="right">Summa</Table.Th>
              <Table.Th>Narx manbasi</Table.Th>
              <Table.Th />
            </Table.Tr>
          </Table.Thead>
          <Table.Tbody>
            {v.lines.map((l) => (
              <Table.Tr key={l.id}>
                <Table.Td maw={280}>
                  <Text size="sm" fw={500}>
                    {l.category}
                  </Text>
                  <Text size="xs" c="dimmed">
                    {l.description}
                    {l.responsible_organization ? ` (${l.responsible_organization})` : ''}
                  </Text>
                </Table.Td>
                <Table.Td maw={260}>
                  <Text size="xs">{methods.label(l.quantity_method)}</Text>
                  <Text size="xs" c="dimmed">
                    {l.formula}
                  </Text>
                  {l.norm_source && (
                    <Text size="xs" c="dimmed">
                      Norma: {l.norm_source}
                    </Text>
                  )}
                </Table.Td>
                <Table.Td ta="right" style={{ whiteSpace: 'nowrap' }}>
                  {l.quantity === null ? <Text size="sm" c="orange.8">noma'lum</Text> : `${formatNumber(l.quantity, 3)} ${l.unit ?? ''}`}
                </Table.Td>
                <Table.Td ta="right">
                  {l.unit_price === null ? (
                    <Badge color="orange" variant="light" tt="none">
                      narx kiritilmagan
                    </Badge>
                  ) : (
                    formatMoney(l.unit_price)
                  )}
                </Table.Td>
                <Table.Td ta="right" fw={600} style={{ whiteSpace: 'nowrap' }}>
                  {l.amount === null ? '—' : formatMoney(l.amount)}
                </Table.Td>
                <Table.Td>
                  <Text size="xs">{l.price_source ?? '—'}</Text>
                  {l.price_date && (
                    <Text size="xs" c="dimmed">
                      {formatDate(l.price_date)}
                    </Text>
                  )}
                </Table.Td>
                <Table.Td>
                  {e.can.update && (
                    <Group gap={2} wrap="nowrap" justify="flex-end">
                      <ActionIcon variant="subtle" aria-label={`${l.description}: tahrirlash`} onClick={() => setEditing(l)}>
                        <IconEdit size={16} />
                      </ActionIcon>
                      <ActionIcon variant="subtle" color="red" aria-label={`${l.description}: o'chirish`} onClick={() => remove(l)}>
                        <IconTrash size={16} />
                      </ActionIcon>
                    </Group>
                  )}
                </Table.Td>
              </Table.Tr>
            ))}
          </Table.Tbody>
        </Table>
      </Table.ScrollContainer>
      <Table fz="sm" mt="md" maw={720}>
        <Table.Thead>
          <Table.Tr>
            <Table.Th>Toifa</Table.Th>
            <Table.Th ta="right">Summa</Table.Th>
            <Table.Th ta="right">1 fizik kabel-metrga</Table.Th>
          </Table.Tr>
        </Table.Thead>
        <Table.Tbody>
          {s.by_category.map((c) => (
            <Table.Tr key={c.category_id}>
              <Table.Td>{c.name}</Table.Td>
              <Table.Td ta="right">
                <CostTotal total={c.amount} known={c.known_part} />
              </Table.Td>
              <Table.Td ta="right">{formatMoneyPerMetre(c.per_cable_m)}</Table.Td>
            </Table.Tr>
          ))}
        </Table.Tbody>
        <Table.Tfoot>
          <Table.Tr>
            <Table.Th>Jami smeta</Table.Th>
            <Table.Th ta="right">
              <CostTotal total={s.cost_total} known={s.cost_known_part} />
            </Table.Th>
            <Table.Th ta="right">{formatMoneyPerMetre(s.cost_per_cable_m)}</Table.Th>
          </Table.Tr>
        </Table.Tfoot>
      </Table>
      {editing && <LineModal e={e} base={base} line={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={onChange} />}
    </Paper>
  )
}

function useDictionaries() {
  const categories = useQuery({ queryKey: ['expense-categories'], queryFn: async () => (await api.get<{ data: ExpenseCategory[] }>('/expense-categories')).data.data })
  const units = useQuery({ queryKey: ['measurement-units'], queryFn: async () => (await api.get<{ data: MeasurementUnit[] }>('/measurement-units')).data.data })
  return { categories: categories.data ?? [], units: units.data ?? [] }
}

function LineModal({ e, base, line, onClose, onSaved }: { e: EstimateDetail; base: string; line: EstimateLine | null; onClose: () => void; onSaved: (e: EstimateDetail) => void }) {
  const methods = useEnum('estimate_quantity_method')
  const { categories, units } = useDictionaries()
  const form = useForm({
    initialValues: {
      category_id: line ? String(line.category_id) : (null as string | null),
      description: line?.description ?? '',
      unit_id: line ? String(line.unit_id) : (null as string | null),
      quantity_method: line?.quantity_method ?? 'manual',
      norm_value: line?.norm_value ? Number(line.norm_value) : ('' as number | ''),
      norm_source: line?.norm_source ?? '',
      quantity: line?.quantity && line.quantity_method === 'manual' ? Number(line.quantity) : ('' as number | ''),
      unit_price: line?.unit_price ? Number(line.unit_price) : ('' as number | ''),
      price_source: line?.price_source ?? '',
      price_date: line?.price_date ?? (null as string | null),
      basis: line?.basis ?? '',
      note: line?.note ?? '',
    },
    validate: {
      category_id: (v) => (!v ? 'Toifani tanlang' : null),
      unit_id: (v) => (!v ? 'Birlikni tanlang' : null),
      description: (v) => (v.trim().length < 3 ? 'Tavsifni kiriting' : null),
    },
  })
  const category = categories.find((c) => String(c.id) === form.values.category_id)
  const remaining = e.version.snapshot?.totals.remaining_m
  const route = e.version.snapshot?.totals.route_m
  const save = useMutation({
    mutationFn: async (v: typeof form.values) => {
      const body = {
        category_id: Number(v.category_id),
        description: v.description.trim(),
        unit_id: Number(v.unit_id),
        quantity_method: v.quantity_method,
        norm_value: v.quantity_method === 'manual' || v.norm_value === '' ? null : v.norm_value,
        norm_source: v.quantity_method === 'manual' ? null : v.norm_source || null,
        quantity: v.quantity_method === 'manual' && v.quantity !== '' ? v.quantity : null,
        unit_price: v.unit_price === '' ? null : v.unit_price,
        price_source: v.price_source || null,
        price_date: v.price_date,
        basis: v.basis || null,
        note: v.note || null,
      }
      return (line ? await api.put<{ data: EstimateDetail }>(`/estimate-lines/${line.id}`, body) : await api.post<{ data: EstimateDetail }>(`${base}/lines`, body)).data.data
    },
    onSuccess: (next) => {
      onSaved(next)
      onClose()
    },
    onError: (err) => err instanceof ApiError && form.setErrors(Object.fromEntries(Object.entries(err.fieldErrors).map(([k, v]) => [k, v[0]]))),
  })

  return (
    <Modal opened onClose={onClose} size="xl" title={<Text fw={600}>{line ? 'Satrni tahrirlash' : 'Xarajat satri'}</Text>}>
      <form onSubmit={form.onSubmit((v) => save.mutate(v))} noValidate>
        <Stack gap="sm">
          <SimpleGrid cols={{ base: 1, sm: 2 }}>
            <Select
              label="Toifa"
              required
              data={categories.filter((c) => c.is_active).map((c) => ({ value: String(c.id), label: c.name }))}
              {...form.getInputProps('category_id')}
              onChange={(val) => {
                form.setFieldValue('category_id', val)
                const c = categories.find((x) => String(x.id) === val)
                if (c?.default_unit_id) form.setFieldValue('unit_id', String(c.default_unit_id))
              }}
            />
            <Select
              label="O'lchov birligi"
              required
              data={units.filter((u) => u.is_active && (!category || category.unit_ids.length === 0 || category.unit_ids.includes(u.id))).map((u) => ({ value: String(u.id), label: u.name }))}
              {...form.getInputProps('unit_id')}
            />
          </SimpleGrid>
          <TextInput label="Tavsif" required placeholder="Masalan: brigada ish haqi, 4 kishi" {...form.getInputProps('description')} />
          <Select label="Miqdorni aniqlash" allowDeselect={false} data={methods.selectData} {...form.getInputProps('quantity_method')} />
          {form.values.quantity_method === 'manual' ? (
            <NumberInput label="Miqdor" description="Bo'sh — hali aniqlanmagan" min={0} decimalScale={3} thousandSeparator=" " {...form.getInputProps('quantity')} />
          ) : (
            <SimpleGrid cols={{ base: 1, sm: 2 }}>
              <NumberInput
                label={form.values.quantity_method === 'per_physical_metre' ? 'Norma, 1 kabel-metrga' : 'Norma, 1 trassa-metrga'}
                description={`× ${form.values.quantity_method === 'per_physical_metre' ? `${formatLength(remaining)} kabel` : `${formatLength(route)} trassa`}`}
                required
                min={0}
                decimalScale={6}
                {...form.getInputProps('norm_value')}
              />
              <TextInput label="Norma manbasi" required placeholder="Tasdiqlangan normativ hujjat" {...form.getInputProps('norm_source')} />
            </SimpleGrid>
          )}
          <SimpleGrid cols={{ base: 1, sm: 3 }}>
            <NumberInput label={`Birlik narxi, ${e.version.currency}`} description="Bo'sh — narx kiritilmagan" min={0} decimalScale={2} thousandSeparator=" " {...form.getInputProps('unit_price')} />
            <TextInput label="Narx manbasi" placeholder="Tarif, shartnoma, prays-list" {...form.getInputProps('price_source')} />
            <DateInput label="Narx amal qilish sanasi" valueFormat="DD.MM.YYYY" clearable {...form.getInputProps('price_date')} />
          </SimpleGrid>
          <TextInput label="Hisoblash asosi" placeholder="Masalan: 4 kishi × 6 kun" {...form.getInputProps('basis')} />
          <Textarea label="Izoh" autosize minRows={1} {...form.getInputProps('note')} />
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

function MaterialsTab({ e, onChange }: { e: EstimateDetail; onChange: (e: EstimateDetail) => void }) {
  const [editing, setEditing] = useState<RecoveryRow | null>(null)
  const s = e.version.summary

  return (
    <Paper p="md">
      <Alert variant="light" color="blue" icon={<IconInfoCircle size={18} />} mb="sm">
        Nazariy miqdor = qoldiq kabel-metr × 1 metrdagi tarkib. Omborga kutilayotgan miqdor faqat siz kiritgan qaytarish foizi bilan, qiymat
        faqat buxgalteriya tasdiqlagan baho bilan hisoblanadi. Amalda ajratib olingan va ombor qabul qilgan miqdor "Smeta va fakt" bo'limida.
      </Alert>
      <Table.ScrollContainer minWidth={900}>
        <Table fz="sm">
          <Table.Thead>
            <Table.Tr>
              <Table.Th>Material</Table.Th>
              <Table.Th ta="right">Nazariy miqdor</Table.Th>
              <Table.Th ta="right">Qaytarish, %</Table.Th>
              <Table.Th ta="right">Omborga kutilayotgan</Table.Th>
              <Table.Th ta="right">Birlik bahosi</Table.Th>
              <Table.Th ta="right">Qiymat</Table.Th>
              <Table.Th />
            </Table.Tr>
          </Table.Thead>
          <Table.Tbody>
            {e.version.recovery.map((r) => (
              <Table.Tr key={r.id}>
                <Table.Td fw={500}>{r.name}</Table.Td>
                <Table.Td ta="right">
                  <QuantityValue value={r.theoretical_quantity} unit={r.unit} incomplete={r.theoretical_quantity === null && Number(r.theoretical_known_part) > 0} knownPart={r.theoretical_known_part ?? undefined} />
                </Table.Td>
                <Table.Td ta="right">{r.expected_recovery_percent === null ? <Text size="sm" c="dimmed">kiritilmagan</Text> : formatPercent(Number(r.expected_recovery_percent))}</Table.Td>
                <Table.Td ta="right">{r.expected_warehouse_quantity === null ? '—' : <QuantityValue value={r.expected_warehouse_quantity} unit={r.unit} />}</Table.Td>
                <Table.Td ta="right">
                  {r.unit_price === null ? (
                    <Text size="sm" c="dimmed">
                      baho kiritilmagan
                    </Text>
                  ) : (
                    <Tooltip label={`${r.price_source ?? ''}, ${formatDate(r.price_date)}`}>
                      <Text size="sm">
                        {formatNumber(r.unit_price, 2)} {r.price_currency}/{unitLabel(r.unit)}
                      </Text>
                    </Tooltip>
                  )}
                </Table.Td>
                <Table.Td ta="right">{r.value === null ? '—' : formatMoney(r.value)}</Table.Td>
                <Table.Td>
                  {e.can.update && (
                    <ActionIcon variant="subtle" aria-label={`${r.name}: prognozni tahrirlash`} onClick={() => setEditing(r)}>
                      <IconEdit size={16} />
                    </ActionIcon>
                  )}
                </Table.Td>
              </Table.Tr>
            ))}
          </Table.Tbody>
        </Table>
      </Table.ScrollContainer>
      <SimpleGrid cols={{ base: 1, sm: 3 }} mt="md">
        <Figure label="Kutilayotgan material qiymati" value={s.recovery_value_total === null ? `≥ ${formatMoney(s.recovery_value_known_part)} (to'liq emas)` : formatMoney(s.recovery_value_total)} />
        <Figure label="Demontaj xarajati (smeta)" value={s.cost_total === null ? `≥ ${formatMoney(s.cost_known_part)} (to'liq emas)` : formatMoney(s.cost_total)} />
        <Figure label="Sof natija (alohida ko'rsatkich)" value={s.net_result === null ? "ko'rsatilmaydi" : formatMoney(s.net_result)} />
      </SimpleGrid>
      {s.net_result === null && s.net_result_reason && (
        <Text size="xs" c="dimmed" mt={4}>
          {s.net_result_reason}
        </Text>
      )}
      {editing && <RecoveryModal row={editing} currency={e.version.currency} onClose={() => setEditing(null)} onSaved={onChange} />}
    </Paper>
  )
}

function RecoveryModal({ row, currency, onClose, onSaved }: { row: RecoveryRow; currency: string; onClose: () => void; onSaved: (e: EstimateDetail) => void }) {
  const form = useForm({
    initialValues: {
      expected_recovery_percent: row.expected_recovery_percent ? Number(row.expected_recovery_percent) : ('' as number | ''),
      unit_price: row.unit_price ? Number(row.unit_price) : ('' as number | ''),
      price_source: row.price_source ?? '',
      price_date: row.price_date ?? (null as string | null),
      note: row.note ?? '',
    },
  })
  const save = useMutation({
    mutationFn: async (v: typeof form.values) =>
      (await api.put<{ data: EstimateDetail }>(`/estimate-recovery/${row.id}`, {
        expected_recovery_percent: v.expected_recovery_percent === '' ? null : v.expected_recovery_percent,
        unit_price: v.unit_price === '' ? null : v.unit_price,
        price_currency: v.unit_price === '' ? null : currency,
        price_source: v.price_source || null,
        price_date: v.price_date,
        note: v.note || null,
      })).data.data,
    onSuccess: (next) => {
      onSaved(next)
      onClose()
    },
    onError: (err) => err instanceof ApiError && form.setErrors(Object.fromEntries(Object.entries(err.fieldErrors).map(([k, v]) => [k, v[0]]))),
  })

  return (
    <Modal opened onClose={onClose} title={<Text fw={600}>{row.name}: omborga topshirish prognozi</Text>}>
      <form onSubmit={form.onSubmit((v) => save.mutate(v))} noValidate>
        <Stack gap="sm">
          <NumberInput label="Omborga yetib borishi kutilayotgan ulush, %" description="Bo'sh — kiritilmagan (taxmin qilinmaydi)" min={0} max={100} decimalScale={2} {...form.getInputProps('expected_recovery_percent')} />
          <NumberInput label={`Birlik bahosi, ${currency}/${unitLabel(row.unit)}`} description="Faqat buxgalteriya yoki ombor tasdiqlagan baho" min={0} decimalScale={2} thousandSeparator=" " {...form.getInputProps('unit_price')} />
          <TextInput label="Baho manbasi" {...form.getInputProps('price_source')} />
          <DateInput label="Baho sanasi" valueFormat="DD.MM.YYYY" clearable {...form.getInputProps('price_date')} />
          <Textarea label="Izoh" autosize {...form.getInputProps('note')} />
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

function ObjectsTab({ e }: { e: EstimateDetail }) {
  const cables = e.version.snapshot?.cables ?? []
  const materials = Object.entries(e.version.snapshot?.materials ?? {})

  return (
    <Paper p="md">
      <Text size="sm" c="dimmed" mb="sm">
        Hisob-kitob paytidagi holat (snapshot): keyingi reyestr o'zgarishlari bu versiyani o'zgartirmaydi.
      </Text>
      <Table.ScrollContainer minWidth={1100}>
        <Table fz="sm">
          <Table.Thead>
            <Table.Tr>
              <Table.Th>Liniya / uchastka / kabel</Table.Th>
              <Table.Th>Kabel turi</Table.Th>
              <Table.Th ta="right">Trassa</Table.Th>
              <Table.Th ta="right">Boshlang'ich</Table.Th>
              <Table.Th ta="right">Tarixiy</Table.Th>
              <Table.Th ta="right">Platforma</Table.Th>
              <Table.Th ta="right">O'g'irlik</Table.Th>
              <Table.Th ta="right">Qoldiq</Table.Th>
              {materials.map(([code, m]) => (
                <Table.Th key={code} ta="right">
                  {m.name}, {unitLabel(m.unit)}/m
                </Table.Th>
              ))}
            </Table.Tr>
          </Table.Thead>
          <Table.Tbody>
            {cables.map((c) => (
              <Table.Tr key={c.cable_id}>
                <Table.Td>
                  <Text size="sm">
                    {c.segment_code}, {c.cable_name}
                  </Text>
                  {c.left_in_place && (
                    <Badge size="xs" color="gray">
                      joyida qoldirilgan
                    </Badge>
                  )}
                </Table.Td>
                <Table.Td>{c.cable_type ?? '—'}</Table.Td>
                <Table.Td ta="right">{formatLength(c.route_m)}</Table.Td>
                <Table.Td ta="right">{formatLength(c.baseline_m)}</Table.Td>
                <Table.Td ta="right">{formatLength(c.historical_m)}</Table.Td>
                <Table.Td ta="right">{formatLength(c.platform_m)}</Table.Td>
                <Table.Td ta="right">{formatLength(c.theft_m)}</Table.Td>
                <Table.Td ta="right" fw={600}>
                  {formatLength(c.remaining_m)}
                </Table.Td>
                {materials.map(([code]) => (
                  <Table.Td key={code} ta="right">
                    {c.per_metre[code] === null ? <Text size="sm" c="orange.8">noma'lum</Text> : formatNumber(c.per_metre[code], 4)}
                  </Table.Td>
                ))}
              </Table.Tr>
            ))}
          </Table.Tbody>
        </Table>
      </Table.ScrollContainer>
      <Stack gap={2} mt="sm">
        {Object.values(e.version.snapshot?.formulas ?? {}).map((f) => (
          <Text key={f} size="xs" c="dimmed">
            {f}
          </Text>
        ))}
      </Stack>
    </Paper>
  )
}

function PlanFactTab({ e }: { e: EstimateDetail }) {
  const queryClient = useQueryClient()
  const key = ['estimate-plan-fact', e.id]
  const { data } = useQuery({ queryKey: key, queryFn: async () => (await api.get<{ data: PlanVsFact }>(`/estimates/${e.id}/plan-vs-fact`)).data.data })
  const orders = useQuery({
    queryKey: ['estimate-order-options', e.organization_id],
    queryFn: async () => (await api.get<Paginated<DismantlingOrder>>('/dismantling-orders', { params: { per_page: 100, organization_id: e.organization_id ?? undefined } })).data.data,
    enabled: e.can.link_orders,
  })
  const [picked, setPicked] = useState<string[] | null>(null)
  const chosen = picked ?? e.orders.map((o) => String(o.id))
  const save = async (path: string, body: object) => {
    try {
      queryClient.setQueryData(key, (await api.put<{ data: PlanVsFact }>(`/estimates/${e.id}/${path}`, body)).data.data)
      notifySuccess('Saqlandi')
    } catch (err) {
      notifyError(err, "Saqlab bo'lmadi")
    }
  }
  if (!data) return <PageSkeleton />
  const rows = [...data.costs, data.length]

  return (
    <Paper p="md">
      <Text size="sm" c="dimmed" mb="sm">
        Reja — {data.version_no}-versiya ({data.version_status === 'approved' ? 'tasdiqlangan' : 'hali tasdiqlanmagan'}); fakt — bog'langan demontaj
        topshiriqlarining tasdiqlangan xarajatlari, chiqarilgan kabel-metr, dalolatnoma va ombor miqdorlari.
      </Text>
      {e.can.link_orders && (
        <Group align="flex-end" mb="md">
          <MultiSelect
            label="Smetani bajaruvchi demontaj topshiriqlari"
            searchable
            w={480}
            data={(orders.data ?? []).map((o) => ({ value: String(o.id), label: `${o.number}${o.line ? ` — ${o.line.registry_number}` : ''}` }))}
            value={chosen}
            onChange={setPicked}
          />
          <Button variant="light" onClick={() => void save('orders', { order_ids: chosen.map(Number) })}>
            Bog'lash
          </Button>
        </Group>
      )}
      <Table.ScrollContainer minWidth={900}>
        <Table fz="sm">
          <Table.Thead>
            <Table.Tr>
              <Table.Th>Ko'rsatkich</Table.Th>
              <Table.Th ta="right">Reja</Table.Th>
              <Table.Th ta="right">Fakt</Table.Th>
              <Table.Th ta="right">Farq</Table.Th>
              <Table.Th>Farq sababi</Table.Th>
            </Table.Tr>
          </Table.Thead>
          <Table.Tbody>
            {rows.map((r) => {
              const fmt = (x: string | null) => (r.type === 'length' ? formatLength(x) : x === null ? "to'liq emas" : formatMoney(x))
              return (
                <Table.Tr key={r.key}>
                  <Table.Td fw={r.key === 'cost:total' ? 600 : undefined}>{r.label}</Table.Td>
                  <Table.Td ta="right">{fmt(r.plan)}</Table.Td>
                  <Table.Td ta="right">{fmt(r.fact)}</Table.Td>
                  <Table.Td ta="right">
                    {r.difference === null ? '—' : `${fmt(r.difference)}${r.percent === null ? '' : ` (${formatPercent(r.percent)})`}`}
                  </Table.Td>
                  <Table.Td>
                    <TextInput
                      size="xs"
                      aria-label={`${r.label}: farq sababi`}
                      defaultValue={r.note ?? ''}
                      readOnly={!e.can.link_orders}
                      onBlur={(ev) => ev.currentTarget.value !== (r.note ?? '') && void save('variance-notes', { key: r.key, note: ev.currentTarget.value || null })}
                    />
                  </Table.Td>
                </Table.Tr>
              )
            })}
          </Table.Tbody>
        </Table>
      </Table.ScrollContainer>
      <Title order={4} mt="md" mb="xs">
        Materiallar: kutilgan va haqiqiy
      </Title>
      <Table.ScrollContainer minWidth={800}>
        <Table fz="sm">
          <Table.Thead>
            <Table.Tr>
              <Table.Th>Material</Table.Th>
              <Table.Th ta="right">Nazariy (smeta)</Table.Th>
              <Table.Th ta="right">Omborga kutilgan</Table.Th>
              <Table.Th ta="right">Dalolatnoma bo'yicha</Table.Th>
              <Table.Th ta="right">Ombor qabul qilgan</Table.Th>
              <Table.Th ta="right">Farq (ombor − nazariy)</Table.Th>
            </Table.Tr>
          </Table.Thead>
          <Table.Tbody>
            {data.materials.map((m) => (
              <Table.Tr key={m.key}>
                <Table.Td>{m.label}</Table.Td>
                <Table.Td ta="right"><QuantityValue value={m.expected} unit={m.unit} /></Table.Td>
                <Table.Td ta="right">{m.expected_warehouse === null ? '—' : <QuantityValue value={m.expected_warehouse} unit={m.unit} />}</Table.Td>
                <Table.Td ta="right"><QuantityValue value={m.act} unit={m.unit} /></Table.Td>
                <Table.Td ta="right"><QuantityValue value={m.warehouse} unit={m.unit} /></Table.Td>
                <Table.Td ta="right">{m.difference === null ? '—' : <QuantityValue value={m.difference} unit={m.unit} />}</Table.Td>
              </Table.Tr>
            ))}
          </Table.Tbody>
        </Table>
      </Table.ScrollContainer>
    </Paper>
  )
}

function ApprovalsTab({ e }: { e: EstimateDetail }) {
  const v = e.version
  const steps: [string, string | null, string | null, string | null][] = [
    ['Tayyorladi', v.prepared_by, v.created_at, v.notes],
    ['Tekshiruvga yuborildi', null, v.submitted_at, null],
    ['Texnik tekshiruv (uzunlik, kabellar, tarkib)', v.technical_checked_by, v.technical_checked_at, v.technical_comment],
    ['Narx tekshiruvi (buxgalteriya)', v.prices_checked_by, v.prices_checked_at, v.prices_comment],
    ['Tasdiqlandi', v.approved_by, v.approved_at, v.approval_comment],
  ]
  return (
    <Paper p="md">
      <Timeline bulletSize={18} lineWidth={2} active={steps.filter((s) => s[2]).length - 1}>
        {steps.map(([label, who, when, comment]) => (
          <Timeline.Item key={label} title={<Text size="sm" fw={600}>{label}</Text>}>
            <Text size="xs" c="dimmed">
              {when ? `${who ?? ''} ${formatDateTime(when)}` : 'kutilmoqda'}
            </Text>
            {comment && <Text size="sm">{comment}</Text>}
          </Timeline.Item>
        ))}
      </Timeline>
      {v.returned_at && (
        <Alert color="orange" mt="sm">
          Qaytarilgan: {v.return_reason} ({v.returned_by}, {formatDateTime(v.returned_at)})
        </Alert>
      )}
    </Paper>
  )
}

/** Another variant from this version: a different scope, the same cost lines and inputs. */
function VariantModal({ e, base, onClose, onCreated }: { e: EstimateDetail; base: string; onClose: () => void; onCreated: (e: EstimateDetail) => void }) {
  const form = useForm({
    initialValues: { variant_label: '', line_ids: e.version.selection.line_ids.map(String), segment_ids: [] as string[], cable_ids: [] as string[] },
    validate: { variant_label: (v) => (v.trim().length < 1 ? 'Variant nomini kiriting' : null) },
  })
  const lines = useLineSearch(form.values.line_ids.map(Number))
  const segments = lines.details.flatMap((l) => l.segments ?? [])
  const save = useMutation({
    mutationFn: async (v: typeof form.values) =>
      (await api.post<{ data: EstimateDetail }>(`${base}/variant`, {
        variant_label: v.variant_label,
        selection: v.cable_ids.length ? { cable_ids: v.cable_ids.map(Number) } : v.segment_ids.length ? { segment_ids: v.segment_ids.map(Number) } : { line_ids: v.line_ids.map(Number) },
      })).data.data,
    onSuccess: (next) => {
      notifySuccess(`${next.number} — yangi variant yaratildi`)
      onCreated(next)
    },
  })
  return (
    <Modal opened onClose={onClose} size="lg" title={<Text fw={600}>Boshqa variant (alohida smeta)</Text>}>
      <form onSubmit={form.onSubmit((v) => save.mutate(v))} noValidate>
        <Stack gap="sm">
          <TextInput label="Variant nomi" required placeholder="Masalan: B — faqat 1-uchastka" {...form.getInputProps('variant_label')} />
          <MultiSelect label="Liniyalar" searchable data={lines.options} onSearchChange={lines.setSearch} {...form.getInputProps('line_ids')} />
          <MultiSelect label="Faqat shu uchastkalar" data={segments.map((s) => ({ value: String(s.id), label: s.code }))} {...form.getInputProps('segment_ids')} />
          <MultiSelect label="Faqat shu kabellar" data={segments.flatMap((s) => (s.cables ?? []).map((c) => ({ value: String(c.id), label: `${s.code}, ${c.name}` })))} {...form.getInputProps('cable_ids')} />
          <ApiErrorAlert error={save.error} />
          <Group justify="flex-end">
            <Button variant="default" onClick={onClose}>
              Bekor qilish
            </Button>
            <Button type="submit" loading={save.isPending}>
              Yaratish
            </Button>
          </Group>
        </Stack>
      </form>
    </Modal>
  )
}
