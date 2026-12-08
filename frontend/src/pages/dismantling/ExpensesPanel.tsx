import {
  ActionIcon, Alert, Badge, Button, Drawer, Group, Menu, Modal, NumberInput, Paper, SegmentedControl, Select, SimpleGrid, Stack, Table, Text,
  Textarea, TextInput, Title, Tooltip,
} from '@mantine/core'
import { DateInput } from '@mantine/dates'
import { useForm } from '@mantine/form'
import { modals } from '@mantine/modals'
import { IconAlertTriangle, IconDots, IconPaperclip, IconPlus } from '@tabler/icons-react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import dayjs from 'dayjs'
import { useState } from 'react'
import { api, ApiError } from '@/api/client'
import type { AllocationMethod, DismantlingExpense, DismantlingOrder, ExpenseCategory, ExpenseList, MeasurementUnit } from '@/api/types'
import { useAuth } from '@/auth/AuthContext'
import { DocumentsPanel } from '@/components/common/DocumentsPanel'
import { notifyError, notifySuccess } from '@/components/common/notify'
import { ReasonModal } from '@/components/common/ReasonModal'
import { Calculation } from '@/components/common/Calculation'
import { ApiErrorAlert, EmptyState, ErrorState, PageSkeleton } from '@/components/common/States'
import { StatusBadge } from '@/components/common/StatusBadge'
import { add, multiply, scale } from '@/lib/decimal'
import { formatDate, formatLength, formatMoney, formatMoneyPerMetre, formatNumber, formatTrimmed } from '@/lib/format'

const EXPENSE_DOCUMENTS = ['timesheet', 'waybill', 'fuel_receipt', 'service_act', 'contract', 'payment_document']

function useExpenseDictionaries() {
  const categories = useQuery({
    queryKey: ['expense-categories'],
    queryFn: async () => (await api.get<{ data: ExpenseCategory[] }>('/expense-categories')).data.data,
    staleTime: 60_000,
  })
  const units = useQuery({
    queryKey: ['measurement-units'],
    queryFn: async () => (await api.get<{ data: MeasurementUnit[] }>('/measurement-units')).data.data,
    staleTime: 60_000,
  })
  return { categories: categories.data ?? [], units: units.data ?? [] }
}

/** Preview with the server's rule (exact decimals, half-up to the tiyin); the server computes the stored amount. */
const previewAmount = (quantity: number | '', price: number | '') => multiply(quantity, price, 2)

/**
 * Expenses of a dismantling order: entry → review → approval (by another person) → allocation over the
 * order's segments. Approved figures are separate from metal and material values; cost per cable metre uses
 * approved lines only and is not computed while nothing has been dismantled.
 */
export function ExpensesPanel({ order }: { order: DismantlingOrder }) {
  const queryClient = useQueryClient()
  const key = ['order-expenses', order.id]
  const [editing, setEditing] = useState<DismantlingExpense | 'new' | null>(null)
  const [correcting, setCorrecting] = useState<DismantlingExpense | null>(null)
  const [documentsFor, setDocumentsFor] = useState<DismantlingExpense | null>(null)
  const [reasonFor, setReasonFor] = useState<{ expense: DismantlingExpense; action: 'cancel' | 'return' } | null>(null)
  const { data, isLoading, error, refetch } = useQuery({
    queryKey: key,
    queryFn: async () => (await api.get<ExpenseList>(`/dismantling-orders/${order.id}/expenses`)).data,
  })

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: key })
    void queryClient.invalidateQueries({ queryKey: ['dismantling-order', order.id] })
  }

  const act = async (expense: DismantlingExpense, path: string, done: string, body?: object) => {
    try {
      await api.post(`/expenses/${expense.id}/${path}`, body)
      notifySuccess(done)
      refresh()
    } catch (e) {
      notifyError(e, "Amalni bajarib bo'lmadi")
    }
  }

  const approve = (expense: DismantlingExpense) =>
    modals.openConfirmModal({
      title: `${expense.number}: tasdiqlash`,
      children: (
        <Text size="sm">
          {formatMoney(expense.amount)} tasdiqlanadi. Tasdiqlangan yozuv o'zgartirilmaydi — keyingi o'zgarish faqat tuzatish yozuvi orqali.
        </Text>
      ),
      labels: { confirm: 'Tasdiqlash', cancel: 'Bekor qilish' },
      confirmProps: { color: 'teal' },
      onConfirm: () => void act(expense, 'approve', 'Xarajat tasdiqlandi'),
    })

  if (isLoading) return <PageSkeleton />
  if (error || !data) return <ErrorState error={error} onRetry={() => void refetch()} />
  const { summary } = data

  return (
    <Paper p="md" mb="md" aria-label="Demontaj xarajatlari">
      <Group justify="space-between" align="flex-start" mb="sm" wrap="wrap">
        <div>
          <Title order={3}>Demontaj xarajatlari</Title>
          <Text size="sm" c="dimmed" maw={680}>
            Summa miqdor × birlik narxi sifatida serverda hisoblanadi. Kiritgan shaxs o'z xarajatini tasdiqlay olmaydi. Metall va material
            qiymatlariga qo'shilmaydi.
          </Text>
        </div>
        {data.can.create && (
          <Button size="xs" leftSection={<IconPlus size={14} />} onClick={() => setEditing('new')}>
            Xarajat kiritish
          </Button>
        )}
      </Group>

      <SimpleGrid cols={{ base: 1, xs: 2, md: 4 }} spacing="sm" mb="sm">
        <Figure label="Tasdiqlangan xarajat" value={formatMoney(summary.approved_total)} />
        <Figure
          label="1 kabel-metr tannarxi"
          value={formatMoneyPerMetre(summary.cost_per_cable_m)}
          hint={`${formatLength(summary.dismantled_length_m)} kabel demontaj qilingan`}
          muted={summary.cost_per_cable_m === null}
        />
        <Figure label="Tasdiqlanmagan" value={formatMoney(summary.pending_total)} hint={`${summary.pending_count} ta qoralama yoki ko'rib chiqilmoqda`} muted />
        <Figure
          label="Taqsimlanmagan"
          value={formatMoney(summary.unallocated_total)}
          hint="Uchastka bo'yicha joyi aniqlanmagan qism"
          warn={Number(summary.unallocated_total) !== 0}
        />
      </SimpleGrid>

      {summary.by_category.length > 0 && (
        <Group gap="xs" mb="sm">
          {summary.by_category.map((c) => (
            <Badge key={c.category_id} variant="light" color="steel" tt="none" size="lg" radius="sm">
              {c.name}: {formatMoney(c.amount)}
            </Badge>
          ))}
        </Group>
      )}

      {data.data.length === 0 ? (
        <EmptyState title="Xarajat kiritilmagan" description="Ish haqi, transport, yoqilg'i va boshqa xarajatlarni asos hujjati bilan kiriting." />
      ) : (
        <Table.ScrollContainer minWidth={1120}>
          <Table fz="sm" verticalSpacing={6}>
            <Table.Thead>
              <Table.Tr>
                <Table.Th>Raqam, sana</Table.Th>
                <Table.Th>Toifa va tavsif</Table.Th>
                <Table.Th ta="right">Miqdor × narx</Table.Th>
                <Table.Th ta="right">Summa</Table.Th>
                <Table.Th>Taqsimlash</Table.Th>
                <Table.Th miw={150}>Holat</Table.Th>
                <Table.Th />
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {data.data.map((e) => (
                <Table.Tr key={e.id} style={{ opacity: e.status === 'cancelled' ? 0.55 : 1 }}>
                  <Table.Td style={{ whiteSpace: 'nowrap' }}>
                    <Text size="sm" fw={500}>
                      {e.number}
                    </Text>
                    <Text size="xs" c="dimmed">
                      {formatDate(e.expense_date)}
                    </Text>
                    {e.corrects_number && (
                      <Badge size="xs" variant="outline" color="orange" tt="none">
                        {e.corrects_number} tuzatishi
                      </Badge>
                    )}
                  </Table.Td>
                  <Table.Td maw={320}>
                    <Text size="sm">{e.category?.name}</Text>
                    <Text size="xs" c="dimmed" lineClamp={2}>
                      {e.description}
                      {e.responsible_person ? ` (mas'ul: ${e.responsible_person})` : ''}
                    </Text>
                  </Table.Td>
                  <Table.Td ta="right" style={{ whiteSpace: 'nowrap' }}>
                    {formatNumber(e.quantity, 3)} {e.unit?.name} × {formatMoney(e.unit_price)}
                  </Table.Td>
                  <Table.Td ta="right" fw={600} style={{ whiteSpace: 'nowrap' }}>
                    {formatMoney(e.amount)}
                  </Table.Td>
                  <Table.Td>
                    <Allocation expense={e} />
                  </Table.Td>
                  <Table.Td miw={150}>
                    <Stack gap={4} align="flex-start">
                      <StatusBadge enumKey="expense_status" value={e.status} size="sm" />
                      {e.status === 'approved' && (
                        <Text size="xs" c="dimmed">
                          {e.approved_by}
                        </Text>
                      )}
                      {e.status === 'cancelled' && e.cancel_reason && (
                        <Text size="xs" c="dimmed" lineClamp={2}>
                          {e.cancel_reason}
                        </Text>
                      )}
                    </Stack>
                  </Table.Td>
                  <Table.Td>
                    <Group gap={4} justify="flex-end" wrap="nowrap">
                      <Tooltip label="Asos hujjatlari">
                        <Button size="compact-xs" variant="subtle" leftSection={<IconPaperclip size={14} />} onClick={() => setDocumentsFor(e)}>
                          {e.documents_count ?? 0}
                        </Button>
                      </Tooltip>
                      {e.can?.submit && (
                        <Button size="compact-xs" variant="light" onClick={() => void act(e, 'submit', "Ko'rib chiqishga yuborildi")}>
                          Yuborish
                        </Button>
                      )}
                      {e.can?.approve && (
                        <Button size="compact-xs" color="teal" onClick={() => approve(e)}>
                          Tasdiqlash
                        </Button>
                      )}
                      <Menu position="bottom-end" withinPortal>
                        <Menu.Target>
                          <ActionIcon variant="subtle" aria-label={`${e.number}: boshqa amallar`}>
                            <IconDots size={16} />
                          </ActionIcon>
                        </Menu.Target>
                        <Menu.Dropdown>
                          <Menu.Item disabled={!e.can?.update} onClick={() => setEditing(e)}>
                            Tahrirlash
                          </Menu.Item>
                          <Menu.Item disabled={!(e.can?.approve && e.status === 'in_review')} onClick={() => setReasonFor({ expense: e, action: 'return' })}>
                            Qayta ishlashga qaytarish
                          </Menu.Item>
                          <Menu.Item disabled={!e.can?.correct} onClick={() => setCorrecting(e)}>
                            Tuzatish yozuvi
                          </Menu.Item>
                          <Menu.Item color="red" disabled={!e.can?.cancel} onClick={() => setReasonFor({ expense: e, action: 'cancel' })}>
                            Bekor qilish
                          </Menu.Item>
                        </Menu.Dropdown>
                      </Menu>
                    </Group>
                  </Table.Td>
                </Table.Tr>
              ))}
            </Table.Tbody>
          </Table>
        </Table.ScrollContainer>
      )}

      {editing && <ExpenseFormModal order={order} expense={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={refresh} />}
      {correcting && <CorrectionModal expense={correcting} onClose={() => setCorrecting(null)} onSaved={refresh} />}
      <Drawer opened={documentsFor !== null} onClose={() => setDocumentsFor(null)} position="right" size="lg" title={<Text fw={600}>{documentsFor?.number}: asos hujjatlari</Text>}>
        {documentsFor && (
          <DocumentsPanel
            documentableType="dismantling_expense"
            documentableId={documentsFor.id}
            canUpload={!!documentsFor.can?.attach_documents}
            suggestedTypes={EXPENSE_DOCUMENTS}
            onChanged={refresh}
          />
        )}
      </Drawer>
      <ReasonModal
        opened={reasonFor !== null}
        onClose={() => setReasonFor(null)}
        title={reasonFor?.action === 'cancel' ? `${reasonFor.expense.number}: bekor qilish` : `${reasonFor?.expense.number}: qayta ishlashga qaytarish`}
        confirmLabel={reasonFor?.action === 'cancel' ? 'Bekor qilish' : 'Qaytarish'}
        color={reasonFor?.action === 'cancel' ? 'red' : undefined}
        onConfirm={async (reason) => {
          await api.post(`/expenses/${reasonFor!.expense.id}/${reasonFor!.action}`, { reason })
          notifySuccess(reasonFor!.action === 'cancel' ? 'Xarajat bekor qilindi' : 'Xarajat qayta ishlashga qaytarildi')
          refresh()
        }}
      />
    </Paper>
  )
}

function Figure({ label, value, hint, muted, warn }: { label: string; value: string; hint?: string; muted?: boolean; warn?: boolean }) {
  return (
    <Paper p="sm" withBorder>
      <Text size="xs" c="dimmed">
        {label}
      </Text>
      <Group gap={6} wrap="nowrap">
        {warn && <IconAlertTriangle size={16} color="var(--mantine-color-orange-7)" aria-label="Diqqat" />}
        <Text fz={18} fw={600} c={warn ? 'orange.8' : muted ? 'dimmed' : undefined}>
          {value}
        </Text>
      </Group>
      {hint && (
        <Text size="xs" c="dimmed">
          {hint}
        </Text>
      )}
    </Paper>
  )
}

function Allocation({ expense }: { expense: DismantlingExpense }) {
  const rows = expense.allocations ?? []
  if (rows.length === 0) {
    return (
      <Text size="xs" c="orange.8">
        {expense.allocation_method === 'proportional' ? "Taqsimlanmagan: kabel-metr hali qayd etilmagan" : 'Taqsimlanmagan'}
      </Text>
    )
  }
  return (
    <Stack gap={2}>
      {rows.map((a) => (
        <Tooltip key={`${a.cable_segment_id}-${a.parallel_cable_instance_id ?? 0}`} label={`${a.segment_code}: ${formatNumber(a.share_percent, 2)} %`}>
          <Group gap={6} wrap="nowrap">
            {/* Segments of one order share the line's code: the suffix is enough here */}
            <Text size="xs" c="dimmed" w={34}>
              {a.segment_code?.split('-').pop()}
            </Text>
            <Text size="xs" style={{ whiteSpace: 'nowrap' }}>
              {formatMoney(a.amount)}
            </Text>
          </Group>
        </Tooltip>
      ))}
    </Stack>
  )
}

interface ShareDraft {
  cable_segment_id: string
  parallel_cable_instance_id: string | null
  share_percent: number | ''
}

function ExpenseFormModal({ order, expense, onClose, onSaved }: { order: DismantlingOrder; expense: DismantlingExpense | null; onClose: () => void; onSaved: () => void }) {
  const { user } = useAuth()
  const { categories, units } = useExpenseDictionaries()
  const segments = order.segments ?? []

  const form = useForm({
    initialValues: {
      category_id: expense ? String(expense.category_id) : (null as string | null),
      description: expense?.description ?? '',
      unit_id: expense ? String(expense.unit_id) : (null as string | null),
      quantity: expense ? Number(expense.quantity) : ('' as number | ''),
      unit_price: expense ? Number(expense.unit_price) : ('' as number | ''),
      expense_date: expense?.expense_date ?? dayjs().format('YYYY-MM-DD'),
      allocation_method: (expense?.allocation_method ?? 'proportional') as AllocationMethod,
      cable_segment_id: expense?.cable_segment_id ? String(expense.cable_segment_id) : segments.length === 1 ? String(segments[0].id) : null,
      parallel_cable_instance_id: expense?.parallel_cable_instance_id ? String(expense.parallel_cable_instance_id) : null,
      shares: (expense?.allocation_method === 'manual'
        ? (expense.allocations ?? []).map((a) => ({ cable_segment_id: String(a.cable_segment_id), parallel_cable_instance_id: a.parallel_cable_instance_id ? String(a.parallel_cable_instance_id) : null, share_percent: Number(a.share_percent) }))
        : segments.map((s) => ({ cable_segment_id: String(s.id), parallel_cable_instance_id: null, share_percent: '' }))) as ShareDraft[],
      responsible_person: expense?.responsible_person ?? user?.name ?? '',
      note: expense?.note ?? '',
    },
    validate: {
      category_id: (v) => (!v ? 'Toifani tanlang' : null),
      unit_id: (v) => (!v ? "O'lchov birligini tanlang" : null),
      description: (v) => (v.trim().length < 3 ? 'Nima uchun xarajat qilinganini yozing' : null),
      quantity: (v) => (v === '' || v <= 0 ? 'Miqdorni kiriting' : null),
      unit_price: (v) => (v === '' || v < 0 ? 'Birlik narxini kiriting' : null),
      expense_date: (v) => (!v ? 'Sanani kiriting' : null),
      cable_segment_id: (v, values) => (values.allocation_method === 'direct' && !v ? 'Uchastkani tanlang' : null),
    },
  })

  const category = categories.find((c) => String(c.id) === form.values.category_id)
  const unitOptions = units
    .filter((u) => u.is_active && (!category || category.unit_ids.length === 0 || category.unit_ids.includes(u.id)))
    .map((u) => ({ value: String(u.id), label: u.name }))
  const shareSum = form.values.shares.reduce((sum, s) => sum + (s.share_percent === '' ? 0 : Number(s.share_percent)), 0)
  const preview = previewAmount(form.values.quantity, form.values.unit_price)
  const unitName = units.find((u) => String(u.id) === form.values.unit_id)?.name ?? 'birlik'
  const cablesOf = (segmentId: string | null) => segments.find((s) => String(s.id) === segmentId)?.cables ?? []

  const save = useMutation({
    mutationFn: async (values: typeof form.values) => {
      const payload = {
        category_id: Number(values.category_id),
        description: values.description.trim(),
        unit_id: Number(values.unit_id),
        quantity: values.quantity,
        unit_price: values.unit_price,
        expense_date: values.expense_date,
        allocation_method: values.allocation_method,
        cable_segment_id: values.allocation_method === 'direct' && values.cable_segment_id ? Number(values.cable_segment_id) : null,
        parallel_cable_instance_id: values.allocation_method === 'direct' && values.parallel_cable_instance_id ? Number(values.parallel_cable_instance_id) : null,
        shares:
          values.allocation_method === 'manual'
            ? values.shares
                .filter((s) => s.share_percent !== '' && Number(s.share_percent) > 0)
                .map((s) => ({
                  cable_segment_id: Number(s.cable_segment_id),
                  parallel_cable_instance_id: s.parallel_cable_instance_id ? Number(s.parallel_cable_instance_id) : null,
                  share_percent: s.share_percent,
                }))
            : null,
        responsible_person: values.responsible_person || null,
        note: values.note || null,
      }
      return expense ? api.put(`/expenses/${expense.id}`, payload) : api.post(`/dismantling-orders/${order.id}/expenses`, payload)
    },
    onSuccess: () => {
      notifySuccess(expense ? 'Xarajat saqlandi' : 'Xarajat qoralama sifatida kiritildi')
      onSaved()
      onClose()
    },
    onError: (e) => {
      if (e instanceof ApiError) form.setErrors(Object.fromEntries(Object.entries(e.fieldErrors).map(([k, v]) => [k, v[0]])))
    },
  })

  return (
    <Modal opened onClose={onClose} size="xl" title={<Text fw={600}>{expense ? `${expense.number}: tahrirlash` : 'Yangi xarajat'}</Text>}>
      <form onSubmit={form.onSubmit((v) => save.mutate(v))} noValidate>
        <Stack gap="sm">
          <SimpleGrid cols={{ base: 1, sm: 2 }}>
            <Select
              label="Toifa"
              required
              searchable
              data={categories.filter((c) => c.is_active || String(c.id) === form.values.category_id).map((c) => ({ value: String(c.id), label: c.name }))}
              {...form.getInputProps('category_id')}
              onChange={(v) => {
                form.setFieldValue('category_id', v)
                const picked = categories.find((c) => String(c.id) === v)
                if (picked?.default_unit_id) form.setFieldValue('unit_id', String(picked.default_unit_id))
              }}
            />
            <DateInput label="Xarajat sanasi" required valueFormat="DD.MM.YYYY" maxDate={dayjs().format('YYYY-MM-DD')} {...form.getInputProps('expense_date')} />
          </SimpleGrid>
          <TextInput label="Tavsif" required placeholder="Masalan: ekskavator ijarasi, 3-uchastka" {...form.getInputProps('description')} />
          <SimpleGrid cols={{ base: 1, sm: 3 }}>
            <Select label="O'lchov birligi" required data={unitOptions} {...form.getInputProps('unit_id')} />
            <NumberInput label={`Miqdor, ${unitName}`} required min={0} decimalScale={3} thousandSeparator=" " {...form.getInputProps('quantity')} />
            <NumberInput label={`1 ${unitName} narxi, so'm`} description="Hujjatdagi narx: chek, shartnoma, tabel" required min={0} decimalScale={2} thousandSeparator=" " {...form.getInputProps('unit_price')} />
          </SimpleGrid>
          <Calculation
            steps={[
              {
                label: 'Summa',
                expression: `${form.values.quantity === '' ? '?' : formatTrimmed(form.values.quantity, 3)} ${unitName} × ${form.values.unit_price === '' ? '?' : formatTrimmed(form.values.unit_price, 2)} so'm`,
                result: preview === null ? null : `${formatTrimmed(preview, 2)} so'm`,
                missing: 'Miqdor va narxni kiriting',
                strong: true,
              },
            ]}
            footnote="Summani qo'lda kiritib bo'lmaydi: saqlanganda server xuddi shu qoida bilan hisoblaydi (tiyingacha yaxlitlash)."
          />

          <div>
            <Text size="sm" fw={500} mb={4}>
              Uchastkalar bo'yicha taqsimlash
            </Text>
            <SegmentedControl
              size="xs"
              data={[
                { value: 'proportional', label: 'Kabel-metrga mutanosib' },
                { value: 'direct', label: 'Bitta uchastka' },
                { value: 'manual', label: "Qo'lda ulush" },
              ]}
              {...form.getInputProps('allocation_method')}
            />
          </div>
          {form.values.allocation_method === 'proportional' && (
            <Text size="xs" c="dimmed">
              Har bir uchastkada demontaj qilingan kabel-metrga qarab taqsimlanadi va yangi bajarilgan ish kiritilganda qayta hisoblanadi.
              Kabel-metr qayd etilmaguncha summa "taqsimlanmagan" bo'lib turadi.
            </Text>
          )}
          {form.values.allocation_method === 'direct' && (
            <SimpleGrid cols={{ base: 1, sm: 2 }}>
              <Select
                label="Uchastka"
                required
                data={segments.map((s) => ({ value: String(s.id), label: s.code }))}
                {...form.getInputProps('cable_segment_id')}
                onChange={(v) => {
                  form.setFieldValue('cable_segment_id', v)
                  form.setFieldValue('parallel_cable_instance_id', null)
                }}
              />
              {cablesOf(form.values.cable_segment_id).length > 1 && (
                <Select
                  label="Kabel"
                  clearable
                  placeholder="Butun uchastka"
                  data={cablesOf(form.values.cable_segment_id).map((c) => ({ value: String(c.id), label: c.name }))}
                  {...form.getInputProps('parallel_cable_instance_id')}
                />
              )}
            </SimpleGrid>
          )}
          {form.values.allocation_method === 'manual' && (
            <Stack gap={6}>
              {form.values.shares.map((share, index) => (
                <Group key={index} gap="xs" wrap="nowrap">
                  <Text size="sm" w={160}>
                    {segments.find((s) => String(s.id) === share.cable_segment_id)?.code}
                  </Text>
                  <NumberInput
                    size="xs"
                    w={140}
                    aria-label="Ulush, %"
                    min={0}
                    max={100}
                    decimalScale={4}
                    rightSection={<Text size="xs">%</Text>}
                    {...form.getInputProps(`shares.${index}.share_percent`)}
                  />
                  {preview !== null && share.share_percent !== '' && (
                    <Text size="xs" c="dimmed">
                      ≈ {formatMoney(scale(preview, share.share_percent, 100, 2))}
                    </Text>
                  )}
                </Group>
              ))}
              <Text size="sm" c={Math.abs(shareSum - 100) < 0.00005 ? 'teal.8' : 'orange.8'}>
                Yig'indi: {formatNumber(shareSum, 4)} % (100 % bo'lishi kerak; yaxlitlash qoldig'i eng katta ulushga qo'shiladi)
              </Text>
              {form.errors.shares && (
                <Text size="sm" c="red.7">
                  {form.errors.shares}
                </Text>
              )}
            </Stack>
          )}

          <SimpleGrid cols={{ base: 1, sm: 2 }}>
            <TextInput label="Mas'ul shaxs" {...form.getInputProps('responsible_person')} />
            <Textarea label="Izoh" autosize minRows={1} {...form.getInputProps('note')} />
          </SimpleGrid>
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

/** A correction of an approved line: a separate record; a negative quantity reverses part of it. */
function CorrectionModal({ expense, onClose, onSaved }: { expense: DismantlingExpense; onClose: () => void; onSaved: () => void }) {
  const form = useForm({
    initialValues: {
      description: `${expense.number} tuzatishi: `,
      quantity: '' as number | '',
      unit_price: Number(expense.unit_price),
      expense_date: dayjs().format('YYYY-MM-DD'),
      note: '',
    },
    validate: {
      quantity: (v) => (v === '' || v === 0 ? 'Miqdorni kiriting (kamaytirish uchun manfiy)' : null),
      note: (v) => (v.trim().length < 3 ? 'Tuzatish sababini yozing' : null),
    },
  })
  const save = useMutation({
    mutationFn: async (values: typeof form.values) => api.post(`/expenses/${expense.id}/corrections`, values),
    onSuccess: () => {
      notifySuccess('Tuzatish yozuvi qoralama sifatida kiritildi')
      onSaved()
      onClose()
    },
    onError: (e) => {
      if (e instanceof ApiError) form.setErrors(Object.fromEntries(Object.entries(e.fieldErrors).map(([k, v]) => [k, v[0]])))
    },
  })
  const preview = previewAmount(form.values.quantity, form.values.unit_price)

  return (
    <Modal opened onClose={onClose} size="lg" title={<Text fw={600}>{expense.number}: tuzatish yozuvi</Text>}>
      <form onSubmit={form.onSubmit((v) => save.mutate(v))} noValidate>
        <Stack gap="sm">
          <Alert variant="light" color="blue">
            Asl yozuv ({formatNumber(expense.quantity, 3)} {expense.unit?.name} × {formatMoney(expense.unit_price)} = {formatMoney(expense.amount)})
            o'zgarmaydi. Tuzatish alohida yozuv bo'lib, u ham ko'rib chiqiladi va tasdiqlanadi.
          </Alert>
          <TextInput label="Tavsif" required {...form.getInputProps('description')} />
          <SimpleGrid cols={{ base: 1, sm: 3 }}>
            <NumberInput label={`Miqdor, ${expense.unit?.name ?? ''}`} description="Kamaytirish uchun manfiy" required decimalScale={3} {...form.getInputProps('quantity')} />
            <NumberInput label="Birlik narxi, so'm" required min={0} decimalScale={2} thousandSeparator=" " {...form.getInputProps('unit_price')} />
            <DateInput label="Sana" required valueFormat="DD.MM.YYYY" maxDate={dayjs().format('YYYY-MM-DD')} {...form.getInputProps('expense_date')} />
          </SimpleGrid>
          <Calculation
            steps={[
              {
                label: 'Tuzatish',
                expression: `${form.values.quantity === '' ? '?' : formatTrimmed(form.values.quantity, 3)} ${expense.unit?.name ?? ''} × ${formatTrimmed(form.values.unit_price, 2)} so'm`,
                result: preview === null ? null : `${formatTrimmed(preview, 2)} so'm`,
                missing: 'Miqdor va narxni kiriting',
              },
              {
                label: 'Tasdiqlangandan keyin',
                expression: `asl ${formatTrimmed(expense.amount, 2)} so'm ${preview !== null && Number(preview) < 0 ? '−' : '+'} ${preview === null ? '?' : formatTrimmed(Math.abs(Number(preview)), 2)} so'm`,
                result: preview === null ? null : `${formatTrimmed(add(2, expense.amount, preview), 2)} so'm`,
                strong: true,
              },
            ]}
          />
          <Textarea label="Sabab" required autosize minRows={2} {...form.getInputProps('note')} />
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
