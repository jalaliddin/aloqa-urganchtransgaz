import { Alert, Badge, Button, Checkbox, Group, Modal, MultiSelect, Paper, Select, SimpleGrid, Stack, Table, Text, Textarea, TextInput, Title } from '@mantine/core'
import { useForm } from '@mantine/form'
import { IconArrowsDiff, IconInfoCircle, IconPlus } from '@tabler/icons-react'
import { keepPreviousData, useMutation, useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { useNavigate, useSearchParams } from 'react-router'
import { api, ApiError } from '@/api/client'
import { useOrganizationOptions } from '@/api/queries'
import type { EstimateBrief, EstimateComparison, EstimateDetail } from '@/api/types'
import { useAuth } from '@/auth/AuthContext'
import { DataTable, type Column } from '@/components/common/DataTable'
import { notifySuccess } from '@/components/common/notify'
import { PageHeader } from '@/components/common/PageHeader'
import { ApiErrorAlert, ErrorState, PageSkeleton } from '@/components/common/States'
import { StatusBadge } from '@/components/common/StatusBadge'
import { useLineSearch } from '@/components/registry/useLineSearch'
import { cleanParams } from '@/components/map/useMapFeatures'
import { formatLength, formatMoney, formatMoneyPerMetre, formatMaterialQuantity } from '@/lib/format'
import { moneyRange, signedMoney } from './feasibilityFormat'
import { VerdictBadge } from './FeasibilityTab'
import { useEnum } from '@/lib/meta'

interface EstimateList {
  data: EstimateBrief[]
  meta: { total: number }
  can: { create: boolean; consolidated: boolean }
}

/** Cost total, or the known part marked as incomplete ("narx kiritilmagan" lines are not counted as 0). */
export function CostTotal({ total, known }: { total: string | null; known: string | null }) {
  if (total !== null) return <Text size="sm">{formatMoney(total)}</Text>
  return (
    <Text size="sm" c="orange.8">
      ≥ {formatMoney(known ?? '0')} (to'liq emas)
    </Text>
  )
}

/** Pre-dismantling estimates: variants of what dismantling would cost and bring to the warehouse. */
export default function EstimatesPage() {
  const navigate = useNavigate()
  const { can } = useAuth()
  const statuses = useEnum('estimate_status')
  const [filters, setFilters] = useState<{ status: string | null; q: string }>({ status: null, q: '' })
  const [page, setPage] = useState(1)
  const [creating, setCreating] = useState(false)
  const [picked, setPicked] = useState<number[]>([])

  const params = cleanParams({ status: filters.status, q: filters.q || null })
  const { data, isFetching, error, refetch } = useQuery({
    queryKey: ['estimates', params, page],
    queryFn: async () => (await api.get<EstimateList>('/estimates', { params: { ...params, page, per_page: 25 } })).data,
    placeholderData: keepPreviousData,
  })

  const toggle = (id: number) => setPicked((p) => (p.includes(id) ? p.filter((x) => x !== id) : p.length < 6 ? [...p, id] : p))
  const columns: Column<EstimateBrief>[] = [
    {
      key: 'pick',
      header: '',
      width: 40,
      alwaysVisible: true,
      render: (e) => <Checkbox aria-label={`${e.number}: taqqoslashga`} checked={picked.includes(e.id)} onClick={(ev) => ev.stopPropagation()} onChange={() => toggle(e.id)} />,
    },
    {
      key: 'number',
      header: 'Smeta',
      render: (e) => (
        <Stack gap={0}>
          <Group gap={6}>
            <Text size="sm" fw={500}>
              {e.number}
            </Text>
            {e.is_demo && (
              <Badge size="xs" color="orange">
                DEMO
              </Badge>
            )}
          </Group>
          <Text size="xs" c="dimmed">
            {e.title}
          </Text>
          {e.variant_label && (
            <Text size="xs" fw={500}>
              {e.variant_label}
            </Text>
          )}
        </Stack>
      ),
    },
    { key: 'organization', header: 'MGQB', render: (e) => e.organization },
    {
      key: 'status',
      header: 'Versiya / holat',
      render: (e) => (
        <Group gap={6} wrap="nowrap">
          <Text size="sm">v{e.version_no}</Text>
          <StatusBadge enumKey="estimate_status" value={e.status ?? ''} size="sm" />
        </Group>
      ),
    },
    { key: 'route', header: 'Trassa', align: 'right', render: (e) => formatLength(e.route_m) },
    { key: 'remaining', header: 'Qoldiq, kabel-m', align: 'right', render: (e) => formatLength(e.remaining_m) },
    { key: 'cost', header: 'Jami smeta', align: 'right', render: (e) => <CostTotal total={e.cost_total} known={e.cost_known_part} /> },
    { key: 'per_m', header: '1 kabel-metr', align: 'right', render: (e) => formatMoneyPerMetre(e.cost_per_cable_m) },
    {
      key: 'warnings',
      header: 'Ogohlantirish',
      align: 'right',
      render: (e) =>
        e.warnings_count > 0 ? (
          <Badge color="orange" variant="light">
            {e.warnings_count}
          </Badge>
        ) : (
          '—'
        ),
    },
  ]

  return (
    <>
      <PageHeader
        title="Demontaj smetalari va prognoz"
        description="SMETA / TAXMINIY HISOB-KITOB: faqat demontaj uchun qolgan kabel bo'yicha. Amaldagi xarajat va ombor kirimi alohida yuritiladi."
        actions={
          <Group gap="xs">
            <Button variant="default" leftSection={<IconArrowsDiff size={16} />} disabled={picked.length < 2} onClick={() => navigate(`/estimates/compare?ids=${picked.join(',')}`)}>
              Taqqoslash ({picked.length})
            </Button>
            {data?.can.create && can('estimates.manage') && (
              <Button leftSection={<IconPlus size={16} />} onClick={() => setCreating(true)}>
                Yangi smeta
              </Button>
            )}
          </Group>
        }
      />
      <DataTable
        columns={columns}
        rows={data?.data}
        rowKey={(e) => e.id}
        loading={isFetching}
        error={error}
        onRetry={() => void refetch()}
        total={data?.meta.total}
        page={page}
        perPage={25}
        onPageChange={setPage}
        onRowClick={(e) => navigate(`/estimates/${e.id}`)}
        storageKey="estimates"
        minWidth={1000}
        emptyTitle="Smeta tuzilmagan"
        emptyDescription="Liniya, uchastka yoki kabellarni tanlab demontajdan oldingi taxminiy hisobni tuzing."
        toolbar={
          <>
            <TextInput size="sm" aria-label="Qidiruv" placeholder="Raqam, nom, variant" value={filters.q} onChange={(e) => { setFilters({ ...filters, q: e.currentTarget.value }); setPage(1) }} w={220} />
            <Select size="sm" aria-label="Holat" placeholder="Holat" clearable data={statuses.selectData} value={filters.status} onChange={(v) => { setFilters({ ...filters, status: v }); setPage(1) }} w={200} />
          </>
        }
      />
      {creating && <CreateEstimateModal consolidated={!!data?.can.consolidated} onClose={() => setCreating(false)} />}
    </>
  )
}

function CreateEstimateModal({ consolidated, onClose }: { consolidated: boolean; onClose: () => void }) {
  const navigate = useNavigate()
  const { user } = useAuth()
  const organizations = useOrganizationOptions(true)
  const form = useForm({
    initialValues: {
      title: '',
      variant_label: '',
      organization_id: (consolidated ? null : user?.organization_id ? String(user.organization_id) : null) as string | null,
      line_ids: [] as string[],
      segment_ids: [] as string[],
      cable_ids: [] as string[],
      whole_organization: false,
      description: '',
    },
    validate: {
      title: (v) => (v.trim().length < 3 ? 'Nomini kiriting' : null),
      organization_id: (v) => (!consolidated && !v ? 'MGQB ni tanlang' : null),
    },
  })
  const lines = useLineSearch(form.values.line_ids.map(Number))
  const segments = lines.details.flatMap((l) => (l.segments ?? []).map((s) => ({ ...s, registry: l.registry_number })))
  const cables = segments.flatMap((s) => (s.cables ?? []).map((c) => ({ value: String(c.id), label: `${s.code}, ${c.name}` })))

  const save = useMutation({
    mutationFn: async (v: typeof form.values) =>
      (await api.post<{ data: EstimateDetail }>('/estimates', {
        title: v.title.trim(),
        variant_label: v.variant_label || null,
        organization_id: v.organization_id ? Number(v.organization_id) : null,
        description: v.description || null,
        // Narrowest choice wins: chosen cables, else segments, else whole lines
        selection: v.whole_organization && v.organization_id
          ? { organization_ids: [Number(v.organization_id)] }
          : v.cable_ids.length > 0
            ? { cable_ids: v.cable_ids.map(Number) }
            : v.segment_ids.length > 0
              ? { segment_ids: v.segment_ids.map(Number) }
              : { line_ids: v.line_ids.map(Number) },
      })).data.data,
    onSuccess: (e) => {
      notifySuccess(`${e.number} yaratildi — xarajat satrlarini kiriting`)
      navigate(`/estimates/${e.id}`)
    },
    onError: (e) => e instanceof ApiError && form.setErrors(Object.fromEntries(Object.entries(e.fieldErrors).map(([k, v]) => [k.replace('selection', 'line_ids'), v[0]]))),
  })

  return (
    <Modal opened onClose={onClose} size="xl" title={<Text fw={600}>Yangi smeta (taxminiy hisob-kitob)</Text>}>
      <form onSubmit={form.onSubmit((v) => save.mutate(v))} noValidate>
        <Stack gap="sm">
          <Alert variant="light" color="blue" icon={<IconInfoCircle size={18} />}>
            Smeta faqat demontaj uchun qolgan kabel bo'yicha hisoblanadi: tarixiy va platformada demontaj qilingan, hujjat bilan tasdiqlangan
            o'g'irlangan qismlar va joyida qoldirilgan kabellar avtomatik chiqariladi.
          </Alert>
          <SimpleGrid cols={{ base: 1, sm: 2 }}>
            <TextInput label="Nomi" required placeholder="Masalan: KL-2026-00002 demontaji" {...form.getInputProps('title')} />
            <TextInput label="Variant" placeholder="Masalan: A — butun liniya" {...form.getInputProps('variant_label')} />
            <Select
              label="MGQB"
              required={!consolidated}
              clearable={consolidated}
              placeholder={consolidated ? 'Umumlashtirilgan (markaziy)' : undefined}
              data={organizations}
              {...form.getInputProps('organization_id')}
            />
          </SimpleGrid>
          <Checkbox label="Tanlangan MGQB ning barcha liniyalari" disabled={!form.values.organization_id} {...form.getInputProps('whole_organization', { type: 'checkbox' })} />
          {!form.values.whole_organization && (
            <>
              <MultiSelect label="Liniyalar" searchable data={lines.options} onSearchChange={lines.setSearch} {...form.getInputProps('line_ids')} />
              <SimpleGrid cols={{ base: 1, sm: 2 }}>
                <MultiSelect
                  label="Faqat shu uchastkalar"
                  description="Bo'sh — tanlangan liniyalarning hammasi"
                  data={segments.map((s) => ({ value: String(s.id), label: `${s.code} (${s.parallel_cable_count} kabel)` }))}
                  {...form.getInputProps('segment_ids')}
                />
                <MultiSelect label="Faqat shu kabellar" description="Parallel kabellardan biri bo'yicha variant uchun" data={cables} {...form.getInputProps('cable_ids')} />
              </SimpleGrid>
            </>
          )}
          {form.errors.line_ids && (
            <Text size="sm" c="red.7">
              {form.errors.line_ids}
            </Text>
          )}
          <Textarea label="Izoh" autosize minRows={2} {...form.getInputProps('description')} />
          <ApiErrorAlert error={save.error} />
          <Group justify="flex-end">
            <Button variant="default" onClick={onClose}>
              Bekor qilish
            </Button>
            <Button type="submit" loading={save.isPending}>
              Hisoblash va yaratish
            </Button>
          </Group>
        </Stack>
      </form>
    </Modal>
  )
}

/** Variants side by side for management. */
export function EstimateComparePage() {
  const [params] = useSearchParams()
  const ids = (params.get('ids') ?? '').split(',').filter(Boolean)
  const { data, isLoading, error } = useQuery({
    queryKey: ['estimates-compare', ids],
    queryFn: async () => (await api.get<{ data: EstimateComparison[] }>('/estimates-compare', { params: { ids } })).data.data,
    enabled: ids.length >= 2,
  })
  if (isLoading) return <PageSkeleton />
  if (error || !data) return <ErrorState error={error} />

  const materials = data[0]?.materials.map((m) => m.code) ?? []
  const row = (label: string, render: (c: EstimateComparison) => React.ReactNode) => (
    <Table.Tr key={label}>
      <Table.Td c="dimmed">{label}</Table.Td>
      {data.map((c) => (
        <Table.Td key={c.id} ta="right">
          {render(c)}
        </Table.Td>
      ))}
    </Table.Tr>
  )

  return (
    <>
      <PageHeader title="Smeta variantlarini taqqoslash" description="Har bir variantning joriy versiyasi. SMETA / TAXMINIY HISOB-KITOB." />
      <Paper p="md">
        <Table.ScrollContainer minWidth={300 + data.length * 220}>
          <Table fz="sm">
            <Table.Thead>
              <Table.Tr>
                <Table.Th />
                {data.map((c) => (
                  <Table.Th key={c.id} ta="right">
                    <Title order={4}>{c.variant_label ?? c.number}</Title>
                    <Text size="xs" c="dimmed">
                      {c.number}, v{c.version_no}
                    </Text>
                    <StatusBadge enumKey="estimate_status" value={c.status} size="xs" />
                  </Table.Th>
                ))}
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {row('Trassa uzunligi', (c) => formatLength(c.totals.route_m))}
              {row('Kabellar soni', (c) => c.totals.cable_count)}
              {row("Boshlang'ich, kabel-m", (c) => formatLength(c.totals.baseline_m))}
              {row('Avval demontaj qilingan (tarixiy + platforma)', (c) => formatLength(String(Number(c.totals.historical_m) + Number(c.totals.platform_m))))}
              {row("O'g'irlangan / yo'qolgan", (c) => formatLength(c.totals.theft_m))}
              {row("O'z kuchimiz bilan demontaj", (c) => <VerdictBadge verdict={c.feasibility.own_verdict} label={c.feasibility.own_verdict_label} size="sm" />)}
              {row("1 m dan olinadi / sarflanadi", (c) => `${c.feasibility.value_complete ? '' : '≥ '}${formatMoneyPerMetre(c.feasibility.value_per_m)} / ${formatMoneyPerMetre(c.feasibility.cost_per_m)}`)}
              {row('1 m natija', (c) => signedMoney(c.feasibility.net_per_m))}
              {(['own', 'contractor', 'exchange', 'leave'] as const).map((k) =>
                row(`Sof natija: ${data[0].feasibility.variants.find((v) => v.key === k)?.label ?? k}`, (c) => {
                  const v = c.feasibility.variants.find((x) => x.key === k)
                  if (!v || v.verdict === 'not_entered') return <Text size="sm" c="dimmed">kiritilmagan</Text>
                  return (
                    <Text size="sm" fw={c.feasibility.recommended === k ? 700 : undefined} c={c.feasibility.recommended === k ? 'teal.8' : undefined}>
                      {v.net_exact ? signedMoney(v.net_lo) : moneyRange(v.net_lo, v.net_hi)}
                      {c.feasibility.recommended === k ? ' — tavsiya' : ''}
                    </Text>
                  )
                }),
              )}
              {row('Birjaga chiqarish', (c) => c.feasibility.exchange_answer_label)}
              {row('Demontaj uchun qoldiq, kabel-m', (c) => <b>{formatLength(c.totals.remaining_m)}</b>)}
              {row('Jami smeta', (c) => <CostTotal total={c.summary.cost_total} known={c.summary.cost_known_part} />)}
              {row('1 kabel-metr xarajati', (c) => formatMoneyPerMetre(c.summary.cost_per_cable_m))}
              {materials.map((code) =>
                row(`${data[0].materials.find((m) => m.code === code)?.name} (kutilayotgan)`, (c) => {
                  const m = c.materials.find((x) => x.code === code)
                  return m ? formatMaterialQuantity(m.theoretical, m.unit) : '—'
                }),
              )}
            </Table.Tbody>
          </Table>
        </Table.ScrollContainer>
      </Paper>
    </>
  )
}
