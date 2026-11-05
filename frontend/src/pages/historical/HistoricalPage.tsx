import {
  Alert, Anchor, Badge, Button, Drawer, FileInput, Group, Modal, NumberInput, Paper, SegmentedControl, Select, SimpleGrid, Stack, Switch, Table, Text,
  Textarea, TextInput, Title,
} from '@mantine/core'
import { DateInput } from '@mantine/dates'
import { useForm } from '@mantine/form'
import { modals } from '@mantine/modals'
import { IconAlertTriangle, IconDownload, IconFileImport, IconInfoCircle, IconPlus } from '@tabler/icons-react'
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Link } from 'react-router'
import { api, ApiError, downloadFile } from '@/api/client'
import type { HistoricalDismantling, HistoricalImportReport, Paginated } from '@/api/types'
import { useAuth } from '@/auth/AuthContext'
import { DataTable, type Column } from '@/components/common/DataTable'
import { DocumentsPanel } from '@/components/common/DocumentsPanel'
import { notifyError, notifySuccess } from '@/components/common/notify'
import { PageHeader } from '@/components/common/PageHeader'
import { ReasonModal } from '@/components/common/ReasonModal'
import { ApiErrorAlert } from '@/components/common/States'
import { StatusBadge } from '@/components/common/StatusBadge'
import { useLineSearch } from '@/components/registry/useLineSearch'
import { cleanParams } from '@/components/map/useMapFeatures'
import { formatDate, formatDateTime, formatLength } from '@/lib/format'
import { useEnum } from '@/lib/meta'

const BASIS_TYPES = ['dismantling_act', 'company_order', 'uztransgaz_order', 'warehouse_receipt', 'write_off', 'official_decision', 'commission_protocol', 'photo', 'other']

/** Date as precisely as it is known: an unknown date stays "noma'lum". */
export function historicalDate(h: Pick<HistoricalDismantling, 'dismantled_on' | 'date_precision'>): string {
  if (h.date_precision === 'unknown' || !h.dismantled_on) return "noma'lum"
  if (h.date_precision === 'year') return h.dismantled_on.slice(0, 4)
  if (h.date_precision === 'month') return `${h.dismantled_on.slice(5, 7)}.${h.dismantled_on.slice(0, 4)}`
  return formatDate(h.dismantled_on)
}

/**
 * Dismantling done before the platform (and other justified reductions), cable by cable. A record reduces the
 * remaining cable only after a second person approves it with a basis document; overlaps are flagged for review.
 */
export default function HistoricalPage() {
  const { can } = useAuth()
  const statuses = useEnum('historical_dismantling_status')
  const kinds = useEnum('historical_dismantling_kind')
  const [filters, setFilters] = useState<{ status: string | null; kind: string | null; q: string; flagged: boolean }>({ status: null, kind: null, q: '', flagged: false })
  const [page, setPage] = useState(1)
  const [editing, setEditing] = useState<HistoricalDismantling | 'new' | null>(null)
  const [openId, setOpenId] = useState<number | null>(null)
  const [importing, setImporting] = useState(false)

  const params = cleanParams({ status: filters.status, kind: filters.kind, q: filters.q || null, flagged: filters.flagged ? 1 : null })
  const { data, isFetching, error, refetch } = useQuery({
    queryKey: ['historical', params, page],
    queryFn: async () => (await api.get<Paginated<HistoricalDismantling>>('/historical-dismantlings', { params: { ...params, page, per_page: 25 } })).data,
    placeholderData: keepPreviousData,
  })

  const columns: Column<HistoricalDismantling>[] = [
    {
      key: 'number',
      header: 'Raqam',
      render: (h) => (
        <Stack gap={2}>
          <Text size="sm" fw={500}>
            {h.number}
          </Text>
          {h.is_demo && (
            <Badge size="xs" color="orange">
              DEMO
            </Badge>
          )}
        </Stack>
      ),
    },
    {
      key: 'line',
      header: 'Liniya / uchastka / kabel',
      render: (h) => (
        <Stack gap={0}>
          <Anchor component={Link} to={`/registry/${h.cable_line_id}?tab=balance`} size="sm" onClick={(e) => e.stopPropagation()}>
            {h.line?.registry_number}
          </Anchor>
          <Text size="xs" c="dimmed">
            {h.segment?.code}, {h.cable_name}
          </Text>
        </Stack>
      ),
    },
    { key: 'kind', header: 'Turi', render: (h) => kinds.label(h.kind) },
    { key: 'date', header: 'Sana', render: (h) => historicalDate(h) },
    { key: 'span', header: "Trassa oralig'i", render: (h) => (h.from_m !== null ? `${formatLength(h.from_m)} – ${formatLength(h.to_m)}` : '—') },
    {
      key: 'length',
      header: 'Kabel, kabel-m',
      align: 'right',
      render: (h) => (h.physical_length_m === null ? <Text size="sm" c="orange.8">noma'lum</Text> : formatLength(h.physical_length_m)),
    },
    { key: 'act', header: 'Dalolatnoma / buyruq', render: (h) => [h.act_number, h.order_number].filter(Boolean).join(', ') || '—' },
    {
      key: 'status',
      header: 'Holat',
      render: (h) => (
        <Stack gap={4} align="flex-start">
          <StatusBadge enumKey="historical_dismantling_status" value={h.status} size="sm" />
          {h.review_flags.length > 0 && h.status !== 'approved' && (
            <Badge size="xs" color="red" variant="light" leftSection={<IconAlertTriangle size={10} />}>
              tekshiruv talab qiladi
            </Badge>
          )}
        </Stack>
      ),
    },
  ]

  return (
    <>
      <PageHeader
        title="Tarixiy demontaj reyestri"
        description="Platformagacha demontaj qilingan kabel qismlari kabel nusxasi bo'yicha. Qoldiqqa faqat hujjat bilan tasdiqlangan yozuv ta'sir qiladi; noma'lum sana yoki uzunlik taxmin bilan to'ldirilmaydi."
        actions={
          can('historical.manage') && (
            <Group gap="xs">
              <Button variant="default" leftSection={<IconFileImport size={16} />} onClick={() => setImporting(true)}>
                Excel import
              </Button>
              <Button leftSection={<IconPlus size={16} />} onClick={() => setEditing('new')}>
                Yozuv qo'shish
              </Button>
            </Group>
          )
        }
      />
      <DataTable
        columns={columns}
        rows={data?.data}
        rowKey={(h) => h.id}
        loading={isFetching}
        error={error}
        onRetry={() => void refetch()}
        total={data?.meta.total}
        page={page}
        perPage={25}
        onPageChange={setPage}
        onRowClick={(h) => setOpenId(h.id)}
        selectedKey={openId}
        storageKey="historical"
        minWidth={1000}
        emptyTitle="Tarixiy demontaj yozuvi yo'q"
        emptyDescription="Platformagacha demontaj qilingan kabellarni qo'lda yoki Excel shabloni orqali kiriting."
        toolbar={
          <>
            <TextInput size="sm" aria-label="Qidiruv" placeholder="Raqam, liniya, dalolatnoma" value={filters.q} onChange={(e) => { setFilters({ ...filters, q: e.currentTarget.value }); setPage(1) }} w={220} />
            <Select size="sm" aria-label="Holat" placeholder="Holat" clearable data={statuses.selectData} value={filters.status} onChange={(v) => { setFilters({ ...filters, status: v }); setPage(1) }} w={200} />
            <Select size="sm" aria-label="Turi" placeholder="Turi" clearable data={kinds.selectData} value={filters.kind} onChange={(v) => { setFilters({ ...filters, kind: v }); setPage(1) }} w={220} />
            <Switch label="Tekshiruv talab qiladi" checked={filters.flagged} onChange={(e) => { setFilters({ ...filters, flagged: e.currentTarget.checked }); setPage(1) }} />
          </>
        }
      />
      {editing && <HistoricalFormModal record={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={(h) => setOpenId(h.id)} />}
      {importing && <ImportModal onClose={() => setImporting(false)} />}
      <Drawer opened={openId !== null} onClose={() => setOpenId(null)} position="right" size="xl" title={<Text fw={600}>Tarixiy demontaj yozuvi</Text>}>
        {openId !== null && <HistoricalDetail id={openId} onEdit={(h) => setEditing(h)} />}
      </Drawer>
    </>
  )
}

function HistoricalDetail({ id, onEdit }: { id: number; onEdit: (h: HistoricalDismantling) => void }) {
  const queryClient = useQueryClient()
  const kinds = useEnum('historical_dismantling_kind')
  const [rejecting, setRejecting] = useState(false)
  const [revising, setRevising] = useState(false)
  const { data: h, refetch } = useQuery({
    queryKey: ['historical-record', id],
    queryFn: async () => (await api.get<{ data: HistoricalDismantling }>(`/historical-dismantlings/${id}`)).data.data,
  })
  if (!h) return null
  const refresh = () => {
    void refetch()
    void queryClient.invalidateQueries({ queryKey: ['historical'] })
  }
  const approve = () => {
    let resolution = ''
    modals.openConfirmModal({
      title: `${h.number}: tasdiqlash`,
      children: (
        <Stack gap="sm">
          <Text size="sm">
            Tasdiqlangach {formatLength(h.physical_length_m)} kabel shu kabel qoldig'idan ayiriladi va yangi smeta, reja va topshiriqlarda qayta
            hisoblanmaydi.
          </Text>
          {h.review_flags.length > 0 && <Textarea label="Tekshiruv natijasi (nega ikki marta hisoblanmaydi)" required onChange={(e) => (resolution = e.currentTarget.value)} />}
        </Stack>
      ),
      labels: { confirm: 'Tasdiqlash', cancel: 'Bekor qilish' },
      confirmProps: { color: 'teal' },
      onConfirm: async () => {
        try {
          await api.post(`/historical-dismantlings/${h.id}/approve`, { resolution: resolution || null })
          notifySuccess('Yozuv tasdiqlandi')
          refresh()
        } catch (e) {
          notifyError(e, "Tasdiqlab bo'lmadi")
        }
      },
    })
  }

  const rows: [string, string | null][] = [
    ['Liniya', `${h.line?.registry_number} — ${h.line?.name}`],
    ['Uchastka, kabel', `${h.segment?.code}, ${h.cable_name}`],
    ['Turi', kinds.label(h.kind)],
    ['Sana', historicalDate(h)],
    ["Trassa oralig'i", h.from_m !== null ? `${formatLength(h.from_m)} – ${formatLength(h.to_m)} (${formatLength(h.route_length_m)} trassa)` : "ko'rsatilmagan"],
    ['Kabel uzunligi', h.physical_length_m === null ? "noma'lum — qoldiqqa ta'sir qilmaydi" : `${formatLength(h.physical_length_m)} kabel`],
    ['Boshlanish / tugash joyi', [h.start_point, h.end_point].filter(Boolean).join(' — ') || null],
    ['Bajaruvchi / manba', [h.executor, h.information_source].filter(Boolean).join('; ') || null],
    ['Dalolatnoma', h.act_number ? `${h.act_number}${h.act_date ? `, ${formatDate(h.act_date)}` : ''}` : null],
    ['Buyruq', h.order_number ? `${h.order_number}${h.order_date ? `, ${formatDate(h.order_date)}` : ''}` : null],
    ['Ombor hujjati', h.warehouse_document],
    ['Xaritadagi geometriya', h.has_geometry ? 'kiritilgan (tarixiy qatlamda)' : 'kiritilmagan'],
    ['Kiritgan', `${h.created_by ?? '—'}, ${formatDateTime(h.created_at)}`],
    ['Tasdiqlagan', h.approved_at ? `${h.approved_by}, ${formatDateTime(h.approved_at)}` : null],
  ]

  return (
    <Stack gap="md">
      <Group justify="space-between">
        <Group gap="xs">
          <Title order={3}>{h.number}</Title>
          <StatusBadge enumKey="historical_dismantling_status" value={h.status} />
        </Group>
        <Group gap="xs">
          {h.can?.update && (
            <Button size="xs" variant="default" onClick={() => onEdit(h)}>
              Tahrirlash
            </Button>
          )}
          {h.can?.reject && (
            <Button size="xs" variant="light" color="red" onClick={() => setRejecting(true)}>
              Rad etish
            </Button>
          )}
          {h.can?.revise && (
            <Button size="xs" variant="light" onClick={() => setRevising(true)}>
              Qayta ko'rib chiqish
            </Button>
          )}
          {h.can?.approve && (
            <Button size="xs" color="teal" onClick={approve}>
              Tasdiqlash
            </Button>
          )}
        </Group>
      </Group>
      {h.status === 'documents_incomplete' && (
        <Alert color="orange" icon={<IconAlertTriangle size={18} />}>
          Hujjatlari to'liq emas: dalolatnoma, buyruq, ombor kirimi, hisobdan chiqarish hujjati yoki qaror biriktirilmaguncha yozuv tasdiqlanmaydi va
          qoldiqqa ta'sir qilmaydi.
        </Alert>
      )}
      {h.review_flags.length > 0 && (
        <Alert color="red" variant="light" icon={<IconAlertTriangle size={18} />} title="Tekshiruv talab qiladi">
          <Stack gap={4}>
            {h.review_flags.map((f, i) => (
              <Text key={i} size="sm">
                {f.message}
              </Text>
            ))}
            {h.review_resolution && (
              <Text size="sm" c="dimmed">
                Tekshiruv natijasi: {h.review_resolution}
              </Text>
            )}
          </Stack>
        </Alert>
      )}
      {h.status === 'rejected' && (
        <Alert color="red" variant="light">
          Rad etilgan: {h.reject_reason} ({h.rejected_by}, {formatDateTime(h.rejected_at)})
        </Alert>
      )}
      <Table fz="sm" withRowBorders={false}>
        <Table.Tbody>
          {rows.map(([label, value]) => (
            <Table.Tr key={label}>
              <Table.Td c="dimmed" w={200}>
                {label}
              </Table.Td>
              <Table.Td>{value ?? '—'}</Table.Td>
            </Table.Tr>
          ))}
        </Table.Tbody>
      </Table>
      {h.notes && <Text size="sm">{h.notes}</Text>}
      <Paper withBorder p="sm">
        <DocumentsPanel documentableType="historical_dismantling" documentableId={h.id} canUpload={!!h.can?.attach_documents} suggestedTypes={BASIS_TYPES} onChanged={refresh} />
      </Paper>
      <ReasonModal
        opened={rejecting}
        onClose={() => setRejecting(false)}
        title={`${h.number}: rad etish`}
        confirmLabel="Rad etish"
        color="red"
        onConfirm={async (reason) => {
          await api.post(`/historical-dismantlings/${h.id}/reject`, { reason })
          notifySuccess('Yozuv rad etildi')
          refresh()
        }}
      />
      {revising && <ReviseModal record={h} onClose={() => setRevising(false)} onSaved={refresh} />}
    </Stack>
  )
}

interface FormValues {
  line_id: string | null
  cable_segment_id: string | null
  parallel_cable_instance_id: string | null
  kind: string
  date_precision: string
  dismantled_on: string | null
  from_m: number | ''
  to_m: number | ''
  physical_length_m: number | ''
  start_point: string
  end_point: string
  executor: string
  information_source: string
  act_number: string
  act_date: string | null
  order_number: string
  order_date: string | null
  warehouse_document: string
  notes: string
}

const num = (v: number | '') => (v === '' ? null : v)

function payload(v: FormValues) {
  return {
    cable_segment_id: v.cable_segment_id ? Number(v.cable_segment_id) : null,
    parallel_cable_instance_id: v.parallel_cable_instance_id ? Number(v.parallel_cable_instance_id) : null,
    kind: v.kind,
    date_precision: v.date_precision,
    dismantled_on: v.date_precision === 'unknown' ? null : v.dismantled_on,
    from_m: num(v.from_m),
    to_m: num(v.to_m),
    physical_length_m: num(v.physical_length_m),
    start_point: v.start_point || null,
    end_point: v.end_point || null,
    executor: v.executor || null,
    information_source: v.information_source || null,
    act_number: v.act_number || null,
    act_date: v.act_date,
    order_number: v.order_number || null,
    order_date: v.order_date,
    warehouse_document: v.warehouse_document || null,
    notes: v.notes || null,
  }
}

/** The part of a Mantine form the shared fields use (works for both the create and the revise forms). */
interface FieldsForm {
  values: FormValues
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  getInputProps: (path: string) => any
  setFieldValue: (path: never, value: never) => void
}

function HistoricalFields({ form: anyForm }: { form: FieldsForm }) {
  const form = anyForm as FieldsForm & { setFieldValue: (path: string, value: unknown) => void }
  const kinds = useEnum('historical_dismantling_kind')
  const precisions = useEnum('date_precision')
  const lines = useLineSearch(form.values.line_id ? [Number(form.values.line_id)] : [])
  const segments = lines.details[0]?.segments ?? []
  const segment = segments.find((s) => String(s.id) === form.values.cable_segment_id)
  const cables = segment?.cables ?? []

  return (
    <Stack gap="sm">
      <SimpleGrid cols={{ base: 1, sm: 3 }}>
        <Select
          label="Kabel liniyasi"
          allowDeselect={false}
          required
          searchable
          data={lines.options}
          onSearchChange={lines.setSearch}
          {...form.getInputProps('line_id')}
          onChange={(v) => {
            form.setFieldValue('line_id', v)
            form.setFieldValue('cable_segment_id', null)
            form.setFieldValue('parallel_cable_instance_id', null)
          }}
        />
        <Select
          label="Uchastka"
          allowDeselect={false}
          required
          disabled={!form.values.line_id}
          data={segments.map((s) => ({ value: String(s.id), label: `${s.code} (${formatLength(s.measured_length_m ?? s.design_length_m)}, ${s.parallel_cable_count} kabel)` }))}
          {...form.getInputProps('cable_segment_id')}
          onChange={(v) => {
            form.setFieldValue('cable_segment_id', v)
            const next = segments.find((s) => String(s.id) === v)?.cables ?? []
            form.setFieldValue('parallel_cable_instance_id', next.length === 1 ? String(next[0].id) : null)
          }}
        />
        <Select
          label="Kabel nusxasi"
          allowDeselect={false}
          required
          description={cables.length > 1 ? "Parallel kabellardan qaysi biri olingan" : undefined}
          disabled={cables.length === 0}
          data={cables.map((c) => ({ value: String(c.id), label: c.name }))}
          {...form.getInputProps('parallel_cable_instance_id')}
        />
      </SimpleGrid>
      <SegmentedControl data={kinds.selectData} {...form.getInputProps('kind')} />
      <SimpleGrid cols={{ base: 1, sm: 3 }}>
        <Select label="Sana aniqligi" allowDeselect={false} data={precisions.selectData} {...form.getInputProps('date_precision')} />
        <DateInput
          label="Demontaj sanasi"
          valueFormat="DD.MM.YYYY"
          disabled={form.values.date_precision === 'unknown'}
          placeholder={form.values.date_precision === 'unknown' ? "noma'lum" : undefined}
          clearable
          {...form.getInputProps('dismantled_on')}
        />
        <NumberInput
          label="Demontaj qilingan kabel, kabel-m"
          description="Bo'sh — noma'lum (qoldiqqa ta'sir qilmaydi)"
          min={0}
          decimalScale={2}
          thousandSeparator=" "
          {...form.getInputProps('physical_length_m')}
        />
        <NumberInput label="Trassa bo'ylab boshi, m" min={0} decimalScale={2} {...form.getInputProps('from_m')} />
        <NumberInput label="Trassa bo'ylab oxiri, m" min={0} decimalScale={2} description="Ustma-ust tushishni aniqlash uchun" {...form.getInputProps('to_m')} />
        <TextInput label="Bajaruvchi" {...form.getInputProps('executor')} />
        <TextInput label="Boshlanish joyi" {...form.getInputProps('start_point')} />
        <TextInput label="Tugash joyi" {...form.getInputProps('end_point')} />
        <TextInput label="Ma'lumot manbasi" {...form.getInputProps('information_source')} />
        <TextInput label="Dalolatnoma raqami" {...form.getInputProps('act_number')} />
        <DateInput label="Dalolatnoma sanasi" valueFormat="DD.MM.YYYY" clearable {...form.getInputProps('act_date')} />
        <TextInput label="Ombor hujjati" {...form.getInputProps('warehouse_document')} />
        <TextInput label="Buyruq raqami" {...form.getInputProps('order_number')} />
        <DateInput label="Buyruq sanasi" valueFormat="DD.MM.YYYY" clearable {...form.getInputProps('order_date')} />
      </SimpleGrid>
      <Textarea label="Izoh" autosize minRows={2} {...form.getInputProps('notes')} />
    </Stack>
  )
}

function initialValues(r: HistoricalDismantling | null): FormValues {
  return {
    line_id: r ? String(r.cable_line_id) : null,
    cable_segment_id: r ? String(r.cable_segment_id) : null,
    parallel_cable_instance_id: r ? String(r.parallel_cable_instance_id) : null,
    kind: r?.kind ?? 'dismantled',
    date_precision: r?.date_precision ?? 'exact',
    dismantled_on: r?.dismantled_on ?? null,
    from_m: r?.from_m ? Number(r.from_m) : '',
    to_m: r?.to_m ? Number(r.to_m) : '',
    physical_length_m: r?.physical_length_m ? Number(r.physical_length_m) : '',
    start_point: r?.start_point ?? '',
    end_point: r?.end_point ?? '',
    executor: r?.executor ?? '',
    information_source: r?.information_source ?? '',
    act_number: r?.act_number ?? '',
    act_date: r?.act_date ?? null,
    order_number: r?.order_number ?? '',
    order_date: r?.order_date ?? null,
    warehouse_document: r?.warehouse_document ?? '',
    notes: r?.notes ?? '',
  }
}

function HistoricalFormModal({ record, onClose, onSaved }: { record: HistoricalDismantling | null; onClose: () => void; onSaved: (h: HistoricalDismantling) => void }) {
  const queryClient = useQueryClient()
  const form = useForm<FormValues>({
    initialValues: initialValues(record),
    validate: {
      cable_segment_id: (v) => (!v ? 'Uchastkani tanlang' : null),
      parallel_cable_instance_id: (v) => (!v ? 'Kabelni tanlang' : null),
      dismantled_on: (v, values) => (values.date_precision !== 'unknown' && !v ? "Sanani kiriting yoki \"Sana noma'lum\" ni tanlang" : null),
    },
  })
  const save = useMutation({
    mutationFn: async (values: FormValues) =>
      (record
        ? await api.put<{ data: HistoricalDismantling }>(`/historical-dismantlings/${record.id}`, payload(values))
        : await api.post<{ data: HistoricalDismantling }>('/historical-dismantlings', payload(values))
      ).data.data,
    onSuccess: (h) => {
      notifySuccess(record ? 'Yozuv saqlandi' : `${h.number} kiritildi — asos hujjatini biriktiring`)
      void queryClient.invalidateQueries({ queryKey: ['historical'] })
      void queryClient.invalidateQueries({ queryKey: ['historical-record', h.id] })
      onSaved(h)
      onClose()
    },
    onError: (e) => e instanceof ApiError && form.setErrors(Object.fromEntries(Object.entries(e.fieldErrors).map(([k, v]) => [k, v[0]]))),
  })

  return (
    <Modal opened onClose={onClose} size="xl" title={<Text fw={600}>{record ? `${record.number}: tahrirlash` : 'Tarixiy demontaj yozuvi'}</Text>}>
      <form onSubmit={form.onSubmit((v) => save.mutate(v))} noValidate>
        <Stack gap="sm">
          <Alert variant="light" color="blue" icon={<IconInfoCircle size={18} />}>
            Har bir parallel kabel uchun alohida yozuv. Noma'lum sana yoki uzunlikni taxmin bilan to'ldirmang — yozuv "noaniq" bo'lib qoladi va
            qoldiqqa ta'sir qilmaydi.
          </Alert>
          <HistoricalFields form={form as unknown as FieldsForm} />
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

/** Change of an approved record: reason and a document already attached to it. */
function ReviseModal({ record, onClose, onSaved }: { record: HistoricalDismantling; onClose: () => void; onSaved: () => void }) {
  const docs = useQuery({
    queryKey: ['documents', 'historical_dismantling', record.id],
    queryFn: async () => (await api.get<Paginated<{ id: number; title: string; voided_at: string | null }>>('/documents', { params: { documentable_type: 'historical_dismantling', documentable_id: record.id, per_page: 100 } })).data.data,
  })
  const form = useForm<FormValues & { reason: string; document_id: string | null }>({
    initialValues: { ...initialValues(record), reason: '', document_id: null },
    validate: { reason: (v) => (v.trim().length < 5 ? 'Sababni yozing' : null), document_id: (v) => (!v ? 'Asos hujjatni tanlang' : null) },
  })
  const save = useMutation({
    mutationFn: async (v: typeof form.values) => api.post(`/historical-dismantlings/${record.id}/revise`, { ...payload(v), reason: v.reason, document_id: Number(v.document_id) }),
    onSuccess: () => {
      notifySuccess("O'zgarish saqlandi va audit jurnaliga yozildi")
      onSaved()
      onClose()
    },
    onError: (e) => e instanceof ApiError && form.setErrors(Object.fromEntries(Object.entries(e.fieldErrors).map(([k, v]) => [k, v[0]]))),
  })

  return (
    <Modal opened onClose={onClose} size="xl" title={<Text fw={600}>{record.number}: tasdiqlangan yozuvni qayta ko'rib chiqish</Text>}>
      <form onSubmit={form.onSubmit((v) => save.mutate(v))} noValidate>
        <Stack gap="sm">
          <HistoricalFields form={form as unknown as FieldsForm} />
          <Select
            label="Asos hujjat"
            required
            data={(docs.data ?? []).filter((d) => !d.voided_at).map((d) => ({ value: String(d.id), label: d.title }))}
            placeholder="Avval hujjatni yozuvga biriktiring"
            {...form.getInputProps('document_id')}
          />
          <Textarea label="Sabab" required autosize minRows={2} {...form.getInputProps('reason')} />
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

const OUTCOME: Record<string, { color: string; label: string }> = {
  accepted: { color: 'teal', label: 'Qabul qilindi' },
  review: { color: 'orange', label: 'Tekshiruv talab qiladi' },
  rejected: { color: 'red', label: 'Rad etildi' },
}

/** Upload → check (nothing saved) → import. Imported rows are never approved automatically. */
function ImportModal({ onClose }: { onClose: () => void }) {
  const queryClient = useQueryClient()
  const [file, setFile] = useState<File | null>(null)
  const [report, setReport] = useState<{ dryRun: boolean; data: HistoricalImportReport } | null>(null)
  const run = useMutation({
    mutationFn: async (dryRun: boolean) => {
      const body = new FormData()
      body.append('file', file!)
      body.append('dry_run', dryRun ? '1' : '0')
      return { dryRun, data: (await api.post<{ data: HistoricalImportReport }>('/historical-dismantlings/import', body)).data.data }
    },
    onSuccess: (result) => {
      setReport(result)
      if (!result.dryRun) {
        notifySuccess(`Import: ${result.data.accepted + result.data.review} ta yozuv kiritildi, ${result.data.rejected} ta satr rad etildi`)
        void queryClient.invalidateQueries({ queryKey: ['historical'] })
      }
    },
  })

  return (
    <Modal opened onClose={onClose} size="xl" title={<Text fw={600}>Tarixiy demontajni Excel orqali import qilish</Text>}>
      <Stack gap="sm">
        <Text size="sm">
          Shablonni yuklab oling, har bir satrda liniya reyestr raqami, uchastka kodi va kabel tartib raqamini ko'rsating. Avval tekshiring: xatolar,
          takroriy satrlar va ustma-ust tushgan oraliqlar ko'rsatiladi.
        </Text>
        <Group>
          <Button variant="subtle" leftSection={<IconDownload size={16} />} onClick={() => void downloadFile('/historical-dismantlings/template', {}).catch((e) => notifyError(e, 'Shablon yuklanmadi'))}>
            Shablonni yuklab olish
          </Button>
        </Group>
        <FileInput label="Excel fayl" accept=".xlsx,.xls,.csv" value={file} onChange={(f) => { setFile(f); setReport(null) }} clearable />
        <ApiErrorAlert error={run.error} />
        {report && (
          <Paper withBorder p="sm">
            <Group gap="md" mb="xs">
              <Text size="sm" fw={600}>
                {report.dryRun ? 'Tekshiruv natijasi (saqlanmadi)' : 'Import natijasi'}
              </Text>
              <Badge color="teal" variant="light">
                qabul: {report.data.accepted}
              </Badge>
              <Badge color="orange" variant="light">
                tekshiruv: {report.data.review}
              </Badge>
              <Badge color="red" variant="light">
                rad: {report.data.rejected}
              </Badge>
            </Group>
            <Table.ScrollContainer minWidth={520} mah={300}>
              <Table fz="sm">
                <Table.Thead>
                  <Table.Tr>
                    <Table.Th>Satr</Table.Th>
                    <Table.Th>Natija</Table.Th>
                    <Table.Th>Izoh</Table.Th>
                  </Table.Tr>
                </Table.Thead>
                <Table.Tbody>
                  {report.data.rows.map((r) => (
                    <Table.Tr key={r.row}>
                      <Table.Td>{r.row}</Table.Td>
                      <Table.Td>
                        <Badge size="sm" variant="light" color={OUTCOME[r.status].color}>
                          {OUTCOME[r.status].label}
                        </Badge>
                        {r.number && (
                          <Text size="xs" c="dimmed">
                            {r.number}
                          </Text>
                        )}
                      </Table.Td>
                      <Table.Td>
                        <Text size="xs">{r.messages.join(' ') || '—'}</Text>
                      </Table.Td>
                    </Table.Tr>
                  ))}
                </Table.Tbody>
              </Table>
            </Table.ScrollContainer>
          </Paper>
        )}
        <Group justify="flex-end">
          <Button variant="default" onClick={onClose}>
            Yopish
          </Button>
          <Button variant="light" disabled={!file} loading={run.isPending && run.variables === true} onClick={() => run.mutate(true)}>
            Tekshirish
          </Button>
          <Button disabled={!file || !report?.dryRun} loading={run.isPending && run.variables === false} onClick={() => run.mutate(false)}>
            Import qilish
          </Button>
        </Group>
      </Stack>
    </Modal>
  )
}
