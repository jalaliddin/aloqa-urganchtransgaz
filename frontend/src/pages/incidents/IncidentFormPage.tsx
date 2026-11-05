import { Alert, Button, Divider, Group, NumberInput, Paper, Radio, Select, SimpleGrid, Stack, Text, Textarea, TextInput, Title } from '@mantine/core'
import { DateInput } from '@mantine/dates'
import { useForm } from '@mantine/form'
import { useDebouncedValue } from '@mantine/hooks'
import { IconInfoCircle } from '@tabler/icons-react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import dayjs from 'dayjs'
import { useEffect, useState } from 'react'
import { useNavigate, useParams, useSearchParams } from 'react-router'
import { api, ApiError } from '@/api/client'
import { useUserDirectory } from '@/api/queries'
import type { CableIncident, CableLine, Paginated } from '@/api/types'
import { useAuth } from '@/auth/AuthContext'
import { notifySuccess } from '@/components/common/notify'
import { PageHeader } from '@/components/common/PageHeader'
import { ApiErrorAlert, PageSkeleton } from '@/components/common/States'
import { formatLength } from '@/lib/format'
import { useEnum } from '@/lib/meta'

const STATUS_HINT: Record<string, string> = {
  shortage: "Hisobdagi va joyidagi uzunlik farqi bor, sababi hali noma'lum.",
  suspected: "O'g'irlik belgilari bor, hujjatlar yig'ilmoqda.",
}

export default function IncidentFormPage() {
  const { id } = useParams()
  const editing = id !== undefined
  const [search] = useSearchParams()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const { user } = useAuth()
  const statuses = useEnum('incident_status')
  const [lineSearch, setLineSearch] = useState('')
  const [lineQuery] = useDebouncedValue(lineSearch, 300)

  const existing = useQuery({
    queryKey: ['incident', Number(id)],
    queryFn: async () => (await api.get<{ data: CableIncident }>(`/incidents/${id}`)).data.data,
    enabled: editing,
  })

  const form = useForm({
    initialValues: {
      cable_line_id: search.get('line') ?? (null as string | null),
      cable_segment_id: search.get('segment') ?? (null as string | null),
      // One of the parallel cables; empty = not known which one
      parallel_cable_instance_id: null as string | null,
      status: 'suspected',
      detected_on: dayjs().format('YYYY-MM-DD') as string | null,
      length_m: '' as number | '',
      start_point: '',
      end_point: '',
      responsible_user_id: user ? String(user.id) : (null as string | null),
      description: '',
    },
    validate: {
      cable_line_id: (v) => (!v ? 'Asosiy kabel liniyasini tanlang' : null),
      cable_segment_id: (v) => (!v ? 'Uchastkani tanlang' : null),
      detected_on: (v) => (!v ? 'Aniqlangan sanani kiriting' : null),
      length_m: (v) => (v === '' || v <= 0 ? "Yo'qolgan qism uzunligini metrda kiriting" : null),
    },
  })

  useEffect(() => {
    const incident = existing.data
    if (!incident) return
    form.setValues({
      cable_line_id: String(incident.cable_line_id),
      cable_segment_id: String(incident.cable_segment_id),
      parallel_cable_instance_id: incident.parallel_cable_instance_id ? String(incident.parallel_cable_instance_id) : null,
      status: incident.status,
      detected_on: incident.detected_on,
      length_m: Number(incident.length_m),
      start_point: incident.start_point ?? '',
      end_point: incident.end_point ?? '',
      responsible_user_id: String(incident.responsible_user_id),
      description: incident.description ?? '',
    })
    form.resetDirty()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [existing.data])

  const lineId = form.values.cable_line_id
  const lines = useQuery({
    queryKey: ['incident-line-search', lineQuery],
    queryFn: async () => (await api.get<Paginated<CableLine>>('/cable-lines', { params: { q: lineQuery || undefined, per_page: 30 } })).data.data,
    enabled: !editing,
  })
  const line = useQuery({
    queryKey: ['cable-line', Number(lineId)],
    queryFn: async () => (await api.get<{ data: CableLine }>(`/cable-lines/${lineId}`)).data.data,
    enabled: !!lineId,
  })
  const people = useUserDirectory()

  const lineOptions = (lines.data ?? []).map((l) => ({ value: String(l.id), label: `${l.registry_number} — ${l.name}` }))
  if (line.data && !lineOptions.some((o) => o.value === String(line.data.id))) {
    lineOptions.unshift({ value: String(line.data.id), label: `${line.data.registry_number} — ${line.data.name}` })
  }
  const segments = line.data?.segments ?? []
  const segment = segments.find((s) => String(s.id) === form.values.cable_segment_id)
  const bookLength = segment ? (segment.measured_length_m ?? segment.design_length_m) : null
  const cables = segment?.cables ?? []

  const save = useMutation({
    mutationFn: async (values: typeof form.values) => {
      const payload = {
        cable_segment_id: Number(values.cable_segment_id),
        parallel_cable_instance_id: values.parallel_cable_instance_id ? Number(values.parallel_cable_instance_id) : null,
        status: values.status,
        detected_on: values.detected_on,
        length_m: values.length_m,
        start_point: values.start_point.trim() || null,
        end_point: values.end_point.trim() || null,
        responsible_user_id: values.responsible_user_id ? Number(values.responsible_user_id) : null,
        description: values.description.trim() || null,
      }
      return editing
        ? (await api.put<{ data: CableIncident }>(`/incidents/${id}`, payload)).data.data
        : (await api.post<{ data: CableIncident }>('/incidents', { ...payload, cable_line_id: Number(values.cable_line_id) })).data.data
    },
    onSuccess: (incident) => {
      notifySuccess(editing ? "O'zgarishlar saqlandi" : `${incident.number} qayd etildi`)
      void queryClient.invalidateQueries({ queryKey: ['incidents'] })
      void queryClient.invalidateQueries({ queryKey: ['incidents-summary'] })
      void queryClient.invalidateQueries({ queryKey: ['incident', incident.id] })
      navigate(`/incidents/${incident.id}`)
    },
    onError: (error) => {
      if (error instanceof ApiError) form.setErrors(Object.fromEntries(Object.entries(error.fieldErrors).map(([k, v]) => [k, v[0]])))
    },
  })

  if (editing && existing.isLoading) return <PageSkeleton />

  return (
    <>
      <PageHeader
        title={editing ? `${existing.data?.number ?? ''} — tahrirlash` : "O'g'irlik yoki kamomadni qayd etish"}
        description="Yo'qolgan qism asosiy liniyaning uchastkasiga bog'lanadi. Liniyaning o'z trassasi va tarixi o'zgarmaydi."
      />
      <form onSubmit={form.onSubmit((values) => save.mutate(values))} noValidate>
        <Stack gap="md" maw={1000}>
          <Paper p="md">
            <Title order={3} mb="md">
              Qaysi kabel qismi
            </Title>
            <SimpleGrid cols={{ base: 1, sm: 2 }}>
              <Select
                label="Asosiy kabel liniyasi"
                required
                searchable
                disabled={editing}
                placeholder="Reyestr raqami yoki nomi"
                nothingFoundMessage="Liniya topilmadi"
                data={lineOptions}
                searchValue={editing ? undefined : lineSearch}
                onSearchChange={editing ? undefined : setLineSearch}
                filter={({ options }) => options}
                {...form.getInputProps('cable_line_id')}
                onChange={(v) => {
                  form.setFieldValue('cable_line_id', v)
                  form.setFieldValue('cable_segment_id', null)
                }}
              />
              <Select
                label="Uchastka"
                required
                disabled={!lineId}
                placeholder={lineId ? 'Uchastkani tanlang' : 'Avval liniyani tanlang'}
                description={
                  bookLength
                    ? `Trassa: ${formatLength(bookLength)}${segment && segment.parallel_cable_count > 1 ? `, ${segment.parallel_cable_count} ta kabel (${formatLength(segment.physical_length_m)} kabel)` : ''}`
                    : undefined
                }
                data={segments.map((s) => ({
                  value: String(s.id),
                  label: `${s.code}${s.name ? ` — ${s.name}` : ''}, ${formatLength(s.measured_length_m ?? s.design_length_m)}`,
                }))}
                {...form.getInputProps('cable_segment_id')}
                onChange={(v) => {
                  form.setFieldValue('cable_segment_id', v)
                  form.setFieldValue('parallel_cable_instance_id', null)
                }}
              />
              {cables.length > 1 && (
                <Select
                  label="Kabel"
                  clearable
                  placeholder="Qaysi kabel ekani noma'lum"
                  description="Ko'rsatilmasa, uzunlik uchastkadagi barcha kabellar uzunligi bilan solishtiriladi"
                  data={cables.map((c) => ({ value: String(c.id), label: c.name }))}
                  {...form.getInputProps('parallel_cable_instance_id')}
                />
              )}
            </SimpleGrid>
            {line.data?.cable_type_ref && (
              <Text size="sm" c="dimmed" mt="xs">
                Kabel turi: {line.data.cable_type_ref.name}
                {line.data.cable_type_ref.brand ? ` (markasi ${line.data.cable_type_ref.brand})` : ''} — hodisa bilan birga saqlanadi.
              </Text>
            )}
          </Paper>

          <Paper p="md">
            <Title order={3} mb="md">
              Hodisa
            </Title>
            <Radio.Group label="Holati" required {...form.getInputProps('status')} mb="md">
              <Stack gap="xs" mt={6}>
                {(['shortage', 'suspected'] as const).map((value) => (
                  <Radio key={value} value={value} label={statuses.label(value)} description={STATUS_HINT[value]} />
                ))}
              </Stack>
            </Radio.Group>
            <Alert variant="light" color="blue" icon={<IconInfoCircle size={16} />} mb="md">
              "Hujjat bilan tasdiqlangan o'g'irlik" holati bu yerda tanlanmaydi: u asoslovchi hujjat ilova qilingach, boshqa vakolatli shaxsning
              tekshiruvi bilan o'rnatiladi.
            </Alert>
            <SimpleGrid cols={{ base: 1, sm: 2, lg: 3 }}>
              <DateInput
                label="Aniqlangan sana"
                required
                valueFormat="DD.MM.YYYY"
                maxDate={new Date()}
                {...form.getInputProps('detected_on')}
              />
              <NumberInput
                label="Yo'qolgan qism uzunligi, m"
                required
                min={0}
                decimalScale={2}
                thousandSeparator=" "
                description="Uchastkaning boshqa hodisalardan qolgan qismidan oshmaydi"
                {...form.getInputProps('length_m')}
              />
              <Select
                label="Mas'ul foydalanuvchi"
                searchable
                data={(people.data ?? []).map((p) => ({ value: String(p.id), label: p.position ? `${p.name} (${p.position})` : p.name }))}
                {...form.getInputProps('responsible_user_id')}
              />
              <TextInput label="Boshlanish nuqtasi" placeholder="Masalan: 12-tayanch" {...form.getInputProps('start_point')} />
              <TextInput label="Tugash nuqtasi" {...form.getInputProps('end_point')} />
            </SimpleGrid>
            <Textarea label="Izoh" mt="sm" autosize minRows={3} placeholder="Qanday aniqlangan, kim xabar bergan, joyidagi holat" {...form.getInputProps('description')} />
            <Text size="xs" c="dimmed" mt="sm">
              Xaritadagi joylashuv saqlangandan so'ng hodisa sahifasida uchastka trassasi bo'ylab chiziladi.
            </Text>
          </Paper>

          <ApiErrorAlert error={save.error} />
          <Divider />
          <Group justify="flex-end">
            <Button variant="default" onClick={() => navigate(-1)}>
              Bekor qilish
            </Button>
            <Button type="submit" loading={save.isPending}>
              {editing ? "O'zgarishlarni saqlash" : 'Qayd etish'}
            </Button>
          </Group>
        </Stack>
      </form>
    </>
  )
}
