import { Alert, Anchor, Badge, Button, Group, MultiSelect, Paper, Select, SimpleGrid, Stack, Text, TextInput, Tooltip } from '@mantine/core'
import { useDebouncedValue } from '@mantine/hooks'
import { IconAlertTriangle, IconInfoCircle, IconMapPin, IconMapPinOff, IconPlus, IconSearch } from '@tabler/icons-react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { Link, useNavigate } from 'react-router'
import { api } from '@/api/client'
import { useOrganizationOptions } from '@/api/queries'
import { METALS, type CableIncident, type IncidentSummaryRow, type MetalKey, type Paginated } from '@/api/types'
import { useAuth } from '@/auth/AuthContext'
import { DataTable, type Column } from '@/components/common/DataTable'
import { PageHeader } from '@/components/common/PageHeader'
import { StatusBadge } from '@/components/common/StatusBadge'
import { INCIDENT_STYLE } from '@/components/map/incidentStyle'
import { cleanParams } from '@/components/map/useMapFeatures'
import { MassValue } from '@/components/metal/MetalValue'
import { formatDate, formatLength } from '@/lib/format'
import { useEnum } from '@/lib/meta'

const METAL_SHORT: Record<MetalKey, string> = { aluminium: 'Al', lead: 'Pb', copper: 'Cu' }

export default function IncidentsPage() {
  const { can } = useAuth()
  const navigate = useNavigate()
  const statuses = useEnum('incident_status')
  const verification = useEnum('incident_verification_status')
  const organizations = useOrganizationOptions()
  const [status, setStatus] = useState<string[]>([])
  const [verificationStatus, setVerificationStatus] = useState<string[]>([])
  const [organization, setOrganization] = useState<string | null>(null)
  const [withoutBasis, setWithoutBasis] = useState(false)
  const [search, setSearch] = useState('')
  const [q] = useDebouncedValue(search, 350)
  const [page, setPage] = useState(1)

  const params = cleanParams({
    status, verification_status: verificationStatus, organization_id: organization, without_basis: withoutBasis ? 1 : null, q, page, per_page: 20,
  })
  const { data, isFetching, error, refetch } = useQuery({
    queryKey: ['incidents', params],
    queryFn: async () => (await api.get<Paginated<CableIncident>>('/incidents', { params })).data,
    placeholderData: keepPreviousData,
  })
  const summary = useQuery({
    queryKey: ['incidents-summary', organization],
    queryFn: async () => (await api.get<{ data: IncidentSummaryRow[] }>('/incidents/summary', { params: cleanParams({ organization_id: organization }) })).data.data,
  })

  const columns: Column<CableIncident>[] = [
    {
      key: 'number',
      header: 'Hodisa',
      alwaysVisible: true,
      width: 210,
      render: (i) => (
        <Group gap={6} wrap="nowrap" style={{ whiteSpace: 'nowrap' }}>
          <span aria-hidden className={`incident-pin incident-pin--${i.status}`} style={{ width: 18, height: 18, fontSize: 11, flexShrink: 0 }}>
            {INCIDENT_STYLE[i.status].glyph}
          </span>
          <Anchor component={Link} to={`/incidents/${i.id}`} fw={600} size="sm" onClick={(e) => e.stopPropagation()}>
            {i.number}
          </Anchor>
          {i.is_demo && (
            <Badge size="xs" color="orange">
              DEMO
            </Badge>
          )}
        </Group>
      ),
    },
    { key: 'status', header: 'Holat', width: 290, render: (i) => <StatusBadge enumKey="incident_status" value={i.status} /> },
    { key: 'verification', header: 'Tekshiruv', width: 200, render: (i) => <StatusBadge enumKey="incident_verification_status" value={i.verification_status} /> },
    {
      key: 'line',
      header: 'Asosiy liniya / uchastka',
      render: (i) => (
        <Stack gap={0}>
          <Text size="sm" lineClamp={1}>
            {i.line?.registry_number} — {i.line?.name}
          </Text>
          <Text size="xs" c="dimmed">
            {i.segment?.code}
            {i.cable_type ? `, ${i.cable_type.name}` : ''}
          </Text>
        </Stack>
      ),
    },
    { key: 'organization', header: 'MGQB', render: (i) => i.organization?.short_name ?? i.organization?.name ?? '—' },
    { key: 'detected_on', header: 'Aniqlangan', render: (i) => formatDate(i.detected_on) },
    { key: 'length', header: 'Uzunlik', align: 'right', render: (i) => formatLength(i.length_m) },
    {
      key: 'documents',
      header: 'Hujjatlar',
      render: (i) =>
        (i.basis_documents_count ?? 0) > 0 ? (
          <Text size="sm">
            {i.documents_count} ta, asoslovchi: {i.basis_documents_count}
          </Text>
        ) : (
          <Group gap={4} wrap="nowrap">
            <IconAlertTriangle size={14} color="var(--mantine-color-orange-7)" aria-hidden />
            <Text size="sm" c="orange.8">
              Asoslovchi hujjat yo'q{i.documents_count ? ` (${i.documents_count} ta boshqa)` : ''}
            </Text>
          </Group>
        ),
    },
    {
      key: 'geometry',
      header: 'Xarita',
      align: 'center',
      render: (i) =>
        i.has_geometry ? (
          <Tooltip label="Geometriya kiritilgan">
            <IconMapPin size={16} aria-label="Geometriya kiritilgan" />
          </Tooltip>
        ) : (
          <Tooltip label="Geometriya kiritilmagan">
            <IconMapPinOff size={16} color="var(--mantine-color-gray-5)" aria-label="Geometriya kiritilmagan" />
          </Tooltip>
        ),
    },
    { key: 'responsible', header: "Mas'ul", hiddenByDefault: true, render: (i) => i.responsible ?? '—' },
  ]

  return (
    <>
      <PageHeader
        title="O'g'irlik va kamomad hodisalari"
        description="Kabelning yo'qolgan qismlari asosiy liniyaga bog'lab alohida qayd etiladi. Ularning uzunligi va metali demontaj hamda ombor ko'rsatkichlariga qo'shilmaydi."
        actions={
          can('incidents.manage') && (
            <Button component={Link} to="/incidents/new" leftSection={<IconPlus size={16} />}>
              Hodisani qayd etish
            </Button>
          )
        }
      />

      <Alert variant="light" color="blue" icon={<IconInfoCircle size={18} />} mb="md">
        Tizim o'g'irlikni o'zi aniqlamaydi. Uzunlik yoki ombor farqi faqat "tekshiruv talab qiladi" deb qayd etiladi. "Hujjat bilan
        tasdiqlangan o'g'irlik" holatiga yozuv faqat asoslovchi hujjat ilova qilingach, uni qayd etmagan vakolatli shaxs tekshiruvi bilan
        o'tadi.
      </Alert>

      <SimpleGrid cols={{ base: 1, sm: 3 }} mb="md" aria-label="Holatlar bo'yicha yig'ma">
        {(summary.data ?? []).filter((row) => row.status !== 'dismissed').map((row) => (
          <Paper key={row.status} p="md" style={{ borderLeft: `4px solid ${INCIDENT_STYLE[row.status].color}` }}>
            <Group gap={6} wrap="nowrap" mb={4}>
              <span aria-hidden className={`incident-pin incident-pin--${row.status}`} style={{ width: 18, height: 18, fontSize: 11 }}>
                {INCIDENT_STYLE[row.status].glyph}
              </span>
              <Text size="sm" fw={600}>
                {statuses.label(row.status)}
              </Text>
            </Group>
            <Text fz={22} fw={600}>
              {formatLength(row.length_m)}
            </Text>
            <Text size="xs" c="dimmed" mb={6}>
              {row.count} ta hodisa{row.without_basis > 0 ? `, ${row.without_basis} tasida asoslovchi hujjat yo'q` : ''}
            </Text>
            <Group gap="md">
              {METALS.map((m) => (
                <Stack key={m} gap={0}>
                  <Text size="xs" c="dimmed">
                    {METAL_SHORT[m]}, kg
                  </Text>
                  <MassValue
                    kg={row.metals[m].complete ? row.metals[m].known_kg : null}
                    incomplete={!row.metals[m].complete && row.metals[m].known_kg !== null}
                    knownPart={row.metals[m].known_kg ?? undefined}
                  />
                </Stack>
              ))}
            </Group>
          </Paper>
        ))}
      </SimpleGrid>

      <DataTable
        columns={columns}
        rows={data?.data}
        rowKey={(i) => i.id}
        loading={isFetching}
        error={error}
        onRetry={() => void refetch()}
        total={data?.meta.total}
        page={page}
        perPage={20}
        onPageChange={setPage}
        onRowClick={(i) => navigate(`/incidents/${i.id}`)}
        storageKey="incidents"
        minWidth={1500}
        emptyTitle="Hodisa topilmadi"
        emptyDescription={can('incidents.manage') ? "Kabelning yo'qolgan qismi aniqlansa, uni asosiy liniyaga bog'lab qayd eting." : undefined}
        toolbar={
          <>
            <TextInput
              size="sm"
              aria-label="Qidiruv"
              placeholder="Hodisa raqami, liniya, uchastka"
              leftSection={<IconSearch size={16} />}
              value={search}
              onChange={(e) => {
                setSearch(e.currentTarget.value)
                setPage(1)
              }}
            />
            <MultiSelect
              size="sm"
              aria-label="Holat"
              placeholder={status.length ? undefined : 'Holat'}
              data={statuses.selectData}
              value={status}
              onChange={(v) => {
                setStatus(v)
                setPage(1)
              }}
              clearable
              w={260}
            />
            <MultiSelect
              size="sm"
              aria-label="Tekshiruv holati"
              placeholder={verificationStatus.length ? undefined : 'Tekshiruv'}
              data={verification.selectData}
              value={verificationStatus}
              onChange={(v) => {
                setVerificationStatus(v)
                setPage(1)
              }}
              clearable
              w={220}
            />
            {organizations.length > 1 && (
              <Select
                size="sm"
                aria-label="MGQB"
                placeholder="MGQB"
                data={organizations}
                value={organization}
                onChange={(v) => {
                  setOrganization(v)
                  setPage(1)
                }}
                clearable
              />
            )}
            <Button
              size="sm"
              variant={withoutBasis ? 'filled' : 'default'}
              color={withoutBasis ? 'orange' : undefined}
              leftSection={<IconAlertTriangle size={16} />}
              aria-pressed={withoutBasis}
              onClick={() => {
                setWithoutBasis((v) => !v)
                setPage(1)
              }}
            >
              Hujjati yo'qlar
            </Button>
          </>
        }
      />
    </>
  )
}
