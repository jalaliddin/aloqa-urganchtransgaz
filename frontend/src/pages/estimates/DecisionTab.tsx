import {
  ActionIcon, Alert, Badge, Box, Button, Group, List, Modal, Paper, Radio, SegmentedControl, Select, SimpleGrid, Stack, Stepper, Table, Text, Textarea,
  TextInput, Title, Tooltip,
} from '@mantine/core'
import { DateInput } from '@mantine/dates'
import { useForm } from '@mantine/form'
import { modals } from '@mantine/modals'
import { IconBan, IconCircleCheck, IconDownload, IconFileText, IconPlus, IconRefresh, IconSignature, IconTrash } from '@tabler/icons-react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import dayjs from 'dayjs'
import { useState, type ReactNode } from 'react'
import { api, downloadFile } from '@/api/client'
import type {
  CommissionRole, DecisionIssues, EstimateDecisions, EstimateDetail, EstimateDirective, EstimateDirectiveItem, EstimateProtocol,
} from '@/api/types'
import { DocumentsPanel } from '@/components/common/DocumentsPanel'
import { notifyError, notifySuccess } from '@/components/common/notify'
import { ReasonModal } from '@/components/common/ReasonModal'
import { ApiErrorAlert, EmptyState, ErrorState, PageSkeleton } from '@/components/common/States'
import { StatusBadge } from '@/components/common/StatusBadge'
import { formatCableKm, formatDate, formatDateTime, formatMoneyPerMetre } from '@/lib/format'
import { moneyRange } from './feasibilityFormat'
import { VerdictBadge } from './FeasibilityTab'

const ROLE_LABEL: Record<CommissionRole, string> = { chair: 'Rais', member: "A'zo", secretary: 'Kotib' }
/** The order a protocol lists its commission in (as the PDF does). */
const ROLE_ORDER: Record<CommissionRole, number> = { chair: 0, member: 1, secretary: 2 }
const ROLE_OPTIONS = (Object.keys(ROLE_LABEL) as CommissionRole[]).map((value) => ({ value, label: ROLE_LABEL[value] }))
const OPINION_OPTIONS = [
  { value: 'agree', label: 'Rozi' },
  { value: 'dissent', label: 'Alohida fikr' },
]

/**
 * From the analysis to a decision on paper: the commission protocol (bayonnoma) is drafted from this version's
 * feasibility figures, signed on paper and registered with its scan; the order (buyruq) is then generated from it.
 */
export function DecisionTab({ e }: { e: EstimateDetail }) {
  const queryClient = useQueryClient()
  const v = e.version
  const { data, isLoading, error, refetch } = useQuery({
    // The checklist depends on the version's state: approval or a recalculation must refetch it
    queryKey: ['estimate-decisions', e.id, v.id, v.status, v.calculated_at],
    queryFn: async () => (await api.get<EstimateDecisions>(`/estimates/${e.id}/decisions`)).data,
  })
  const changed = () => void queryClient.invalidateQueries({ queryKey: ['estimate-decisions', e.id] })

  const create = useMutation({
    mutationFn: async () => (await api.post<{ data: EstimateProtocol }>(`/estimates/${e.id}/versions/${v.id}/protocols`, {})).data.data,
    onSuccess: (p) => {
      notifySuccess(`${p.number} bayonnoma loyihasi smeta raqamlaridan tuzildi`)
      changed()
    },
    onError: (err) => notifyError(err),
  })

  if (isLoading) return <PageSkeleton />
  if (error || !data) return <ErrorState error={error} onRetry={() => void refetch()} />

  const active = data.data.filter((p) => p.status !== 'cancelled')
  const cancelled = data.data.filter((p) => p.status === 'cancelled')
  const forThisVersion = active.find((p) => p.version.id === v.id)
  const canDraft = data.can.create && !forThisVersion && v.snapshot !== null && v.status !== 'superseded'

  return (
    <Stack gap="lg">
      <Progress protocol={forThisVersion ?? active[0]} />

      {active.length === 0 && (
        <Paper p="md">
          <EmptyState
            icon={<IconFileText size={28} />}
            title="Komissiya bayonnomasi hali tayyorlanmagan"
            description={
              v.snapshot === null
                ? "Avval smetani hisoblang: bayonnoma smetaning o'zini oqlash tahlilidan tuziladi."
                : "Bayonnoma shu versiyaning o'zini oqlash tahlilidan tuziladi: kun tartibi, eshitildi va qaror bandlari smeta raqamlaridan yoziladi, komissiya tarkibini va qarorni siz to'ldirasiz. Imzolangan bayonnoma asosida buyruq loyihasi yaratiladi."
            }
            action={
              canDraft && (
                <Button leftSection={<IconFileText size={16} />} loading={create.isPending} onClick={() => create.mutate()}>
                  Bayonnoma loyihasini tayyorlash
                </Button>
              )
            }
          />
        </Paper>
      )}

      {active.length > 0 && canDraft && (
        <Alert color="blue" title={`${v.version_no}-versiya bo'yicha bayonnoma yo'q`}>
          <Group justify="space-between" align="center">
            <Text size="sm">Quyidagi bayonnoma oldingi versiya raqamlaridan tuzilgan.</Text>
            <Button size="xs" loading={create.isPending} onClick={() => create.mutate()}>
              Shu versiya bo'yicha bayonnoma tayyorlash
            </Button>
          </Group>
        </Alert>
      )}

      {active.map((p) => (
        <ProtocolPanel key={p.id} p={p} onChanged={changed} />
      ))}

      {cancelled.length > 0 && (
        <Paper p="md">
          <Text fw={600} size="sm" mb="xs">
            Bekor qilingan loyihalar
          </Text>
          <Stack gap={4}>
            {cancelled.map((p) => (
              <Text key={p.id} size="sm" c="dimmed">
                {p.number} ({p.version.version_no}-versiya), {formatDateTime(p.cancelled_at)}: {p.cancel_reason}
              </Text>
            ))}
          </Stack>
        </Paper>
      )}
    </Stack>
  )
}

/** The four steps from figures to a registered order. */
function Progress({ protocol }: { protocol: EstimateProtocol | undefined }) {
  const directive = protocol?.directives.find((d) => d.status !== 'cancelled')
  const done = !protocol ? 0 : protocol.status === 'draft' ? 1 : !directive ? 2 : directive.status === 'draft' ? 3 : 4
  return (
    <Paper p="md">
      <Stepper active={done} size="sm" allowNextStepsSelect={false}>
        <Stepper.Step label="Bayonnoma loyihasi" description="smeta raqamlaridan" />
        <Stepper.Step label="Bayonnoma imzolandi" description="skan nusxasi bilan" />
        <Stepper.Step label="Buyruq loyihasi" description="bayonnoma asosida" />
        <Stepper.Step label="Buyruq ro'yxatga olindi" description="raqam, sana, skan" />
      </Stepper>
    </Paper>
  )
}

/** A checklist of what still blocks the next step; green when nothing does. */
function Checklist({ issues, title, ready }: { issues: DecisionIssues; title: string; ready: string }) {
  const messages = Object.values(issues).flatMap((m) => m ?? [])
  if (messages.length === 0) {
    return (
      <Alert color="teal" icon={<IconCircleCheck size={18} />}>
        {ready}
      </Alert>
    )
  }
  return (
    <Alert color="orange" title={title}>
      <List size="sm" spacing={2}>
        {messages.map((m) => (
          <List.Item key={m}>{m}</List.Item>
        ))}
      </List>
    </Alert>
  )
}

// ── Protocol ────────────────────────────────────────────────────────────────

function ProtocolPanel({ p, onChanged }: { p: EstimateProtocol; onChanged: () => void }) {
  const [mode, setMode] = useState<'edit' | 'document'>(p.can.update ? 'edit' : 'document')
  const [cancelling, setCancelling] = useState(false)
  const url = `/estimate-protocols/${p.id}`
  const directive = p.directives.find((d) => d.status !== 'cancelled')
  const editing = p.can.update && mode === 'edit'

  const refresh = () =>
    modals.openConfirmModal({
      title: 'Smeta raqamlaridan yangilash',
      children: (
        <Text size="sm">
          Kun tartibi, eshitildi va qaror bandlari smetaning joriy raqamlaridan qayta yoziladi. Ularga qo'lda kiritilgan o'zgartirishlar almashtiriladi;
          komissiya tarkibi va tanlangan variant saqlanadi.
        </Text>
      ),
      labels: { confirm: 'Yangilash', cancel: 'Bekor qilish' },
      onConfirm: async () => {
        try {
          await api.post(`${url}/refresh`)
          notifySuccess('Bayonnoma smeta raqamlaridan yangilandi')
          onChanged()
        } catch (err) {
          notifyError(err)
        }
      },
    })

  const sign = () =>
    modals.openConfirmModal({
      title: 'Bayonnomani imzolangan deb qayd etish',
      children: (
        <Text size="sm">
          Komissiya a'zolari imzolagan nusxa biriktirilgan. Qayd etilgandan keyin bayonnoma o'zgartirilmaydi va uning asosida buyruq loyihasi tayyorlanadi.
        </Text>
      ),
      labels: { confirm: 'Imzolangan deb qayd etish', cancel: 'Bekor qilish' },
      confirmProps: { color: 'teal' },
      onConfirm: async () => {
        try {
          await api.post(`${url}/sign`)
          notifySuccess(`${p.number} bayonnoma imzolangan deb qayd etildi`)
          onChanged()
        } catch (err) {
          notifyError(err)
          onChanged()
        }
      },
    })

  const createDirective = useMutation({
    mutationFn: async () => (await api.post<{ data: EstimateDirective }>(`${url}/directive`)).data.data,
    onSuccess: () => {
      notifySuccess('Buyruq loyihasi bayonnoma asosida tuzildi')
      onChanged()
    },
    onError: (err) => notifyError(err),
  })

  const ready = Object.keys(p.issues).length === 0

  return (
    <Stack gap="md">
      <Paper p="md">
        <Group justify="space-between" align="flex-start" wrap="wrap" gap="sm">
          <Stack gap={2}>
            <Group gap="xs">
              <Title order={4}>Bayonnoma № {p.number}</Title>
              <StatusBadge enumKey="estimate_protocol_status" value={p.status} />
              {p.is_demo && <Badge color="gray" variant="outline">DEMO</Badge>}
            </Group>
            <Text size="xs" c="dimmed">
              {p.version.version_no}-versiya raqamlaridan, {p.created_by ?? ''} {formatDateTime(p.created_at)}
              {p.signed_at && `. Imzolangan deb qayd etdi: ${p.signed_by ?? ''} ${formatDateTime(p.signed_at)}`}
            </Text>
          </Stack>
          <Group gap="xs">
            {p.can.update && (
              <SegmentedControl
                size="xs"
                value={mode}
                onChange={(value) => setMode(value as 'edit' | 'document')}
                data={[
                  { value: 'edit', label: 'Tahrirlash' },
                  { value: 'document', label: "Hujjat ko'rinishi" },
                ]}
              />
            )}
            <Button size="xs" variant="default" leftSection={<IconDownload size={14} />} onClick={() => void downloadFile(`${url}/pdf`).catch(notifyError)}>
              Bayonnoma PDF
            </Button>
            {p.can.update && (
              <>
                <Button size="xs" variant="default" leftSection={<IconRefresh size={14} />} onClick={refresh}>
                  Smeta raqamlaridan yangilash
                </Button>
                <Button size="xs" variant="subtle" color="red" leftSection={<IconBan size={14} />} onClick={() => setCancelling(true)}>
                  Bekor qilish
                </Button>
                <Tooltip label="Avval quyidagi shartlarni bajaring" disabled={ready}>
                  <Button size="xs" color="teal" leftSection={<IconSignature size={14} />} disabled={!ready} onClick={sign}>
                    Imzolangan deb qayd etish
                  </Button>
                </Tooltip>
              </>
            )}
          </Group>
        </Group>
      </Paper>

      {p.status === 'draft' && (
        <Checklist issues={p.issues} title="Imzolangan deb qayd etish uchun qolgan shartlar" ready="Hamma shartlar bajarilgan: bayonnomani imzolangan deb qayd etish mumkin." />
      )}

      {editing ? <ProtocolEditor key={p.updated_at} p={p} onChanged={onChanged} /> : <ProtocolDocument p={p} />}

      <Paper p="md">
        <Text fw={600} size="sm" mb={4}>
          Bayonnomaning imzolangan nusxasi
        </Text>
        <Text size="xs" c="dimmed" mb="sm">
          PDF ni chop eting, komissiya a'zolari imzolagach skan nusxasini "Komissiya bayonnomasi" turi bilan biriktiring.
        </Text>
        <DocumentsPanel documentableType="estimate_protocol" documentableId={p.id} canUpload={p.can.update} suggestedTypes={['commission_protocol']} onChanged={onChanged} compact />
      </Paper>

      {p.status === 'signed' && !directive && (
        <Paper p="md">
          <Group justify="space-between" align="center">
            <Stack gap={2}>
              <Text fw={600}>Buyruq</Text>
              <Text size="sm" c="dimmed">
                Bayonnomaning qaror bandlari buyruq bandlariga aylanadi; mas'ul va muddatlarni to'ldirasiz.
              </Text>
            </Stack>
            {p.can.create_directive && (
              <Button leftSection={<IconFileText size={16} />} loading={createDirective.isPending} onClick={() => createDirective.mutate()}>
                Buyruq loyihasini yaratish
              </Button>
            )}
          </Group>
        </Paper>
      )}

      {p.directives.map((d) => (
        <DirectivePanel key={d.id} d={d} protocol={p} onChanged={onChanged} />
      ))}

      <ReasonModal
        opened={cancelling}
        onClose={() => setCancelling(false)}
        title={`${p.number} bayonnoma loyihasini bekor qilish`}
        description="Loyiha o'chirilmaydi: bekor qilingan deb, sababi bilan saqlanadi. Keyin yangi loyiha tayyorlash mumkin."
        confirmLabel="Bekor qilish"
        color="red"
        onConfirm={async (reason) => {
          await api.post(`${url}/cancel`, { reason })
          notifySuccess('Bayonnoma loyihasi bekor qilindi')
          onChanged()
        }}
      />
    </Stack>
  )
}

interface ProtocolForm {
  meeting_date: string
  place: string
  members: { full_name: string; position: string; role: CommissionRole; opinion: 'agree' | 'dissent'; note: string }[]
  agenda: string
  heard: string
  decision_reason: string
  decisions: string[]
}

function ProtocolEditor({ p, onChanged }: { p: EstimateProtocol; onChanged: () => void }) {
  const url = `/estimate-protocols/${p.id}`
  const form = useForm<ProtocolForm>({
    initialValues: {
      meeting_date: p.meeting_date,
      place: p.place ?? '',
      members: p.members.map((m) => ({ full_name: m.full_name, position: m.position ?? '', role: m.role, opinion: m.opinion ?? 'agree', note: m.note ?? '' })),
      agenda: p.agenda,
      heard: p.heard,
      decision_reason: p.decision_reason ?? '',
      decisions: p.decisions,
    },
  })

  const payload = (values: ProtocolForm) => ({
    meeting_date: values.meeting_date,
    place: values.place.trim() || null,
    members: values.members
      .filter((m) => m.full_name.trim() !== '')
      .map((m) => ({ full_name: m.full_name.trim(), position: m.position.trim() || null, role: m.role, opinion: m.opinion, note: m.opinion === 'dissent' ? m.note.trim() || null : null })),
    agenda: values.agenda,
    heard: values.heard,
    decision_reason: values.decision_reason.trim() || null,
  })

  const save = useMutation({
    mutationFn: async (values: ProtocolForm) => api.put(url, { ...payload(values), decisions: values.decisions }),
    onSuccess: () => {
      notifySuccess('Bayonnoma saqlandi')
      onChanged()
    },
  })

  // Another variant rewrites the decision points on the server; the other unsaved fields are saved with it
  const choose = useMutation({
    mutationFn: async (variant: string) => api.put(url, { ...payload(form.getValues()), chosen_variant: variant }),
    onSuccess: () => {
      notifySuccess("Qaror bandlari tanlangan variant bo'yicha qayta yozildi")
      onChanged()
    },
    onError: (err) => notifyError(err),
  })

  const departs = p.recommended_variant !== null && p.chosen_variant !== p.recommended_variant

  return (
    <form onSubmit={form.onSubmit((values) => save.mutate(values))} noValidate>
      <Stack gap="md">
        <Paper p="md">
          <Text fw={600} mb="sm">
            Majlis
          </Text>
          <SimpleGrid cols={{ base: 1, sm: 2 }}>
            <DateInput label="Majlis sanasi" required valueFormat="DD.MM.YYYY" {...form.getInputProps('meeting_date')} />
            <TextInput label="O'tkazilgan joy" placeholder="Masalan: Urganch sh." {...form.getInputProps('place')} />
          </SimpleGrid>
        </Paper>

        <Paper p="md">
          <Group justify="space-between" mb="sm">
            <Stack gap={0}>
              <Text fw={600}>Komissiya tarkibi</Text>
              <Text size="xs" c="dimmed">
                Bitta rais, kamida bitta kotib, jami kamida 3 kishi. Qarshi bo'lgan a'zoning alohida fikri bayonnomaga yoziladi.
              </Text>
            </Stack>
            <Button
              size="xs"
              variant="light"
              leftSection={<IconPlus size={14} />}
              onClick={() => form.insertListItem('members', { full_name: '', position: '', role: 'member', opinion: 'agree', note: '' })}
            >
              A'zo qo'shish
            </Button>
          </Group>
          <Table.ScrollContainer minWidth={760}>
            <Table verticalSpacing={6}>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>F.I.Sh.</Table.Th>
                  <Table.Th>Lavozimi</Table.Th>
                  <Table.Th w={130}>Komissiyada</Table.Th>
                  <Table.Th w={150}>Fikri</Table.Th>
                  <Table.Th w={40} />
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {form.values.members.map((m, i) => (
                  <Table.Tr key={i}>
                    <Table.Td>
                      <TextInput aria-label="F.I.Sh." size="xs" {...form.getInputProps(`members.${i}.full_name`)} />
                    </Table.Td>
                    <Table.Td>
                      <TextInput aria-label="Lavozimi" size="xs" {...form.getInputProps(`members.${i}.position`)} />
                    </Table.Td>
                    <Table.Td>
                      <Select aria-label="Komissiyadagi o'rni" size="xs" data={ROLE_OPTIONS} allowDeselect={false} {...form.getInputProps(`members.${i}.role`)} />
                    </Table.Td>
                    <Table.Td>
                      <Select aria-label="Fikri" size="xs" data={OPINION_OPTIONS} allowDeselect={false} {...form.getInputProps(`members.${i}.opinion`)} />
                      {m.opinion === 'dissent' && (
                        <Textarea mt={4} size="xs" autosize minRows={1} placeholder="Alohida fikr matni" aria-label="Alohida fikr" {...form.getInputProps(`members.${i}.note`)} />
                      )}
                    </Table.Td>
                    <Table.Td>
                      <ActionIcon variant="subtle" color="red" aria-label="A'zoni olib tashlash" onClick={() => form.removeListItem('members', i)}>
                        <IconTrash size={16} />
                      </ActionIcon>
                    </Table.Td>
                  </Table.Tr>
                ))}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        </Paper>

        <Paper p="md">
          <Text fw={600}>Komissiya qarori: variant</Text>
          <Text size="xs" c="dimmed" mb="sm">
            Raqamlar bayonnoma tuzilgan paytdagi smeta tahlilidan. Variant tanlansa, qaror bandlari shu variant bo'yicha qayta yoziladi.
          </Text>
          <Radio.Group value={p.chosen_variant} onChange={(value) => value !== p.chosen_variant && choose.mutate(value)}>
            <SimpleGrid cols={{ base: 1, sm: 2 }} spacing="sm">
              {p.analysis.variants.map((variant) => (
                <Radio.Card key={variant.key} value={variant.key} p="sm" radius="md" disabled={variant.verdict === 'not_entered' || choose.isPending}>
                  <Group wrap="nowrap" align="flex-start" gap="sm">
                    <Radio.Indicator mt={2} />
                    <Stack gap={4} style={{ flex: 1 }}>
                      <Group gap={6} justify="space-between">
                        <Text fw={600} size="sm">
                          {variant.label}
                        </Text>
                        {variant.key === p.recommended_variant && (
                          <Badge size="sm" variant="outline" tt="none">
                            Tizim tavsiyasi
                          </Badge>
                        )}
                      </Group>
                      <Group gap="xs">
                        <VerdictBadge verdict={variant.verdict} label={variant.verdict_label} size="sm" />
                        {variant.verdict !== 'not_entered' && (
                          <Text size="sm" style={{ whiteSpace: 'nowrap' }}>
                            sof natija {moneyRange(variant.net_lo, variant.net_hi, variant.net_exact)}
                          </Text>
                        )}
                      </Group>
                    </Stack>
                  </Group>
                </Radio.Card>
              ))}
            </SimpleGrid>
          </Radio.Group>
          {departs && (
            <Textarea
              mt="sm"
              label="Tavsiyadan farqli qaror sababi"
              description="Komissiya tizim tavsiyasidan boshqa variantni tanladi: nima uchun ekanini yozing (bayonnomaga kiradi)."
              required
              autosize
              minRows={2}
              {...form.getInputProps('decision_reason')}
            />
          )}
        </Paper>

        <Paper p="md">
          <Stack gap="sm">
            <Textarea label="Kun tartibi" autosize minRows={2} {...form.getInputProps('agenda')} />
            <Textarea label="Eshitildi" description="Smeta raqamlaridan yozilgan; kerak bo'lsa to'ldiring." autosize minRows={6} {...form.getInputProps('heard')} />
          </Stack>
        </Paper>

        <Paper p="md">
          <Group justify="space-between" mb="sm">
            <Text fw={600}>Komissiya qaror qildi</Text>
            <Button size="xs" variant="light" leftSection={<IconPlus size={14} />} onClick={() => form.insertListItem('decisions', '', Math.max(form.values.decisions.length - 1, 0))}>
              Band qo'shish
            </Button>
          </Group>
          <Stack gap="xs">
            {form.values.decisions.map((_, i) => (
              <Group key={i} wrap="nowrap" align="flex-start" gap="xs">
                <Text size="sm" fw={600} w={24} ta="right" mt={6}>
                  {i + 1}.
                </Text>
                <Textarea style={{ flex: 1 }} autosize minRows={1} aria-label={`${i + 1}-band`} {...form.getInputProps(`decisions.${i}`)} />
                <ActionIcon mt={4} variant="subtle" color="red" aria-label={`${i + 1}-bandni olib tashlash`} onClick={() => form.removeListItem('decisions', i)}>
                  <IconTrash size={16} />
                </ActionIcon>
              </Group>
            ))}
          </Stack>
        </Paper>

        <ApiErrorAlert error={save.error} />
        <Group justify="flex-end">
          <Button variant="default" disabled={!form.isDirty()} onClick={() => form.reset()}>
            O'zgarishlarni bekor qilish
          </Button>
          <Button type="submit" loading={save.isPending} disabled={!form.isDirty()}>
            Saqlash
          </Button>
        </Group>
      </Stack>
    </form>
  )
}

/** The protocol as it is printed: what the commission signs. */
function ProtocolDocument({ p }: { p: EstimateProtocol }) {
  const chosen = p.analysis.variants.find((v) => v.key === p.chosen_variant)
  const pm = p.analysis.per_metre
  const dissent = p.members.filter((m) => m.opinion === 'dissent')
  return (
    <Sheet>
      <Text ta="center" fw={700} size="lg">
        Bayonnoma № {p.number}
      </Text>
      <Text ta="center" size="sm" mb="md">
        kabelni demontaj qilishning maqsadga muvofiqligini ko'rib chiqish bo'yicha komissiya majlisi
      </Text>
      <Group justify="space-between" mb="md">
        <Text size="sm">{p.place ?? '—'}</Text>
        <Text size="sm">{formatDate(p.meeting_date)}</Text>
      </Group>

      <DocHeading>Komissiya tarkibi</DocHeading>
      <Stack gap={2} mb="md">
        {[...p.members].sort((a, b) => ROLE_ORDER[a.role] - ROLE_ORDER[b.role]).map((m, i) => (
          <Text key={i} size="sm">
            {ROLE_LABEL[m.role]}: {m.full_name}
            {m.position ? `, ${m.position}` : ''}
          </Text>
        ))}
      </Stack>

      <DocHeading>Kun tartibi</DocHeading>
      <Text size="sm" mb="md" style={{ whiteSpace: 'pre-line' }}>
        {p.agenda}
      </Text>

      <DocHeading>Eshitildi</DocHeading>
      <Text size="sm" mb="sm" style={{ whiteSpace: 'pre-line' }}>
        {p.heard}
      </Text>
      {pm && (
        <SimpleGrid cols={{ base: 2, sm: 4 }} spacing="xs" mb="md">
          <Figure label="1 m kabel qiymati" value={formatMoneyPerMetre(pm.value_lo)} note={pm.value_complete ? undefined : 'kamida'} />
          <Figure label="1 m demontaj xarajati" value={formatMoneyPerMetre(pm.cost_lo)} note={pm.cost_complete ? undefined : 'kamida'} />
          <Figure label="1 m sof natija" value={formatMoneyPerMetre(pm.net ?? pm.net_lo)} note={pm.net === null && pm.net_lo !== null ? 'kamida' : undefined} />
          <Figure label="Demontaj qilinadigan kabel" value={formatCableKm(p.analysis.remaining_m)} />
        </SimpleGrid>
      )}

      <DocHeading>Komissiya qaror qildi</DocHeading>
      {chosen && (
        <Text size="sm" mb={6}>
          Tanlangan variant: <b>{chosen.label}</b>
          {p.chosen_variant !== p.recommended_variant && ' (tizim tavsiyasidan farqli)'}
        </Text>
      )}
      <List type="ordered" size="sm" spacing={4} mb="md">
        {p.decisions.map((d, i) => (
          <List.Item key={i}>{d}</List.Item>
        ))}
      </List>
      {p.decision_reason && p.chosen_variant !== p.recommended_variant && (
        <Text size="sm" mb="md">
          <b>Tavsiyadan farqli qaror sababi:</b> {p.decision_reason}
        </Text>
      )}
      {dissent.length > 0 && (
        <>
          <DocHeading>Alohida fikr</DocHeading>
          {dissent.map((m, i) => (
            <Text key={i} size="sm" mb={4}>
              {m.full_name}: {m.note}
            </Text>
          ))}
        </>
      )}
    </Sheet>
  )
}

// ── Order ───────────────────────────────────────────────────────────────────

function DirectivePanel({ d, protocol, onChanged }: { d: EstimateDirective; protocol: EstimateProtocol; onChanged: () => void }) {
  const [mode, setMode] = useState<'edit' | 'document'>(d.can.update ? 'edit' : 'document')
  const [issuing, setIssuing] = useState(false)
  const [cancelling, setCancelling] = useState(false)
  const url = `/estimate-directives/${d.id}`
  const ready = Object.keys(d.issues).length === 0

  if (d.status === 'cancelled') {
    return (
      <Text size="sm" c="dimmed">
        Bekor qilingan buyruq loyihasi ({formatDateTime(d.cancelled_at)}): {d.cancel_reason}
      </Text>
    )
  }

  return (
    <Stack gap="md">
      <Paper p="md">
        <Group justify="space-between" align="flex-start" wrap="wrap" gap="sm">
          <Stack gap={2}>
            <Group gap="xs">
              <Title order={4}>{d.number ? `Buyruq № ${d.number}` : 'Buyruq loyihasi'}</Title>
              <StatusBadge enumKey="estimate_directive_status" value={d.status} />
              {d.is_demo && <Badge color="gray" variant="outline">DEMO</Badge>}
            </Group>
            <Text size="xs" c="dimmed">
              {protocol.number} bayonnoma asosida
              {d.issued_at && `. Ro'yxatga oldi: ${d.issued_by ?? ''} ${formatDateTime(d.issued_at)}`}
            </Text>
          </Stack>
          <Group gap="xs">
            {d.can.update && (
              <SegmentedControl
                size="xs"
                value={mode}
                onChange={(value) => setMode(value as 'edit' | 'document')}
                data={[
                  { value: 'edit', label: 'Tahrirlash' },
                  { value: 'document', label: "Hujjat ko'rinishi" },
                ]}
              />
            )}
            <Button size="xs" variant="default" leftSection={<IconDownload size={14} />} onClick={() => void downloadFile(`${url}/pdf`).catch(notifyError)}>
              Buyruq PDF
            </Button>
            {d.can.update && (
              <>
                <Button size="xs" variant="subtle" color="red" leftSection={<IconBan size={14} />} onClick={() => setCancelling(true)}>
                  Bekor qilish
                </Button>
                <Tooltip label="Avval quyidagi shartlarni bajaring" disabled={ready}>
                  <Button size="xs" color="teal" leftSection={<IconSignature size={14} />} disabled={!ready} onClick={() => setIssuing(true)}>
                    Ro'yxatga olish
                  </Button>
                </Tooltip>
              </>
            )}
          </Group>
        </Group>
      </Paper>

      {d.status === 'draft' && (
        <Checklist issues={d.issues} title="Ro'yxatga olish uchun qolgan shartlar" ready="Hamma shartlar bajarilgan: imzolangan buyruqni raqami va sanasi bilan ro'yxatga olish mumkin." />
      )}

      {d.can.update && mode === 'edit' ? <DirectiveEditor key={d.updated_at} d={d} onChanged={onChanged} /> : <DirectiveDocument d={d} />}

      <Paper p="md">
        <Text fw={600} size="sm" mb={4}>
          Buyruqning imzolangan nusxasi
        </Text>
        <Text size="xs" c="dimmed" mb="sm">
          Rahbar imzolagan buyruq skanini biriktiring, keyin uni raqami va sanasi bilan ro'yxatga oling.
        </Text>
        <DocumentsPanel documentableType="estimate_directive" documentableId={d.id} canUpload={d.can.update} suggestedTypes={['company_order', 'uztransgaz_order']} onChanged={onChanged} compact />
      </Paper>

      {issuing && <IssueModal d={d} protocol={protocol} onClose={() => setIssuing(false)} onDone={onChanged} />}
      <ReasonModal
        opened={cancelling}
        onClose={() => setCancelling(false)}
        title="Buyruq loyihasini bekor qilish"
        description="Loyiha o'chirilmaydi: bekor qilingan deb, sababi bilan saqlanadi. Keyin bayonnoma asosida yangi loyiha yaratish mumkin."
        confirmLabel="Bekor qilish"
        color="red"
        onConfirm={async (reason) => {
          await api.post(`${url}/cancel`, { reason })
          notifySuccess('Buyruq loyihasi bekor qilindi')
          onChanged()
        }}
      />
    </Stack>
  )
}

interface DirectiveForm {
  title: string
  preamble: string
  items: { text: string; responsible: string; deadline: string | null }[]
  basis: string
  place: string
  signer_position: string
  signer_name: string
}

function DirectiveEditor({ d, onChanged }: { d: EstimateDirective; onChanged: () => void }) {
  const form = useForm<DirectiveForm>({
    initialValues: {
      title: d.title,
      preamble: d.preamble,
      items: d.items.map((i) => ({ text: i.text, responsible: i.responsible ?? '', deadline: i.deadline })),
      basis: d.basis,
      place: d.place ?? '',
      signer_position: d.signer_position ?? '',
      signer_name: d.signer_name ?? '',
    },
  })
  const save = useMutation({
    mutationFn: async (v: DirectiveForm) =>
      api.put(`/estimate-directives/${d.id}`, {
        title: v.title,
        preamble: v.preamble,
        items: v.items
          .filter((i) => i.text.trim() !== '')
          .map((i): EstimateDirectiveItem => ({ text: i.text.trim(), responsible: i.responsible.trim() || null, deadline: i.deadline || null })),
        basis: v.basis,
        place: v.place.trim() || null,
        signer_position: v.signer_position.trim() || null,
        signer_name: v.signer_name.trim() || null,
      }),
    onSuccess: () => {
      notifySuccess('Buyruq loyihasi saqlandi')
      onChanged()
    },
  })

  return (
    <form onSubmit={form.onSubmit((v) => save.mutate(v))} noValidate>
      <Stack gap="md">
        <Paper p="md">
          <Stack gap="sm">
            <TextInput label="Sarlavha" required {...form.getInputProps('title')} />
            <Textarea label="Kirish qismi" description='"BUYURAMAN:" dan oldingi matn' autosize minRows={3} {...form.getInputProps('preamble')} />
          </Stack>
        </Paper>

        <Paper p="md">
          <Group justify="space-between" mb="sm">
            <Stack gap={0}>
              <Text fw={600}>Buyuraman</Text>
              <Text size="xs" c="dimmed">
                Bayonnomaning qaror bandlaridan. Har bir bandga mas'ul va muddat yozing.
              </Text>
            </Stack>
            <Button
              size="xs"
              variant="light"
              leftSection={<IconPlus size={14} />}
              onClick={() => form.insertListItem('items', { text: '', responsible: '', deadline: null }, Math.max(form.values.items.length - 1, 0))}
            >
              Band qo'shish
            </Button>
          </Group>
          <Stack gap="md">
            {form.values.items.map((_, i) => (
              <Group key={i} wrap="nowrap" align="flex-start" gap="xs">
                <Text size="sm" fw={600} w={24} ta="right" mt={6}>
                  {i + 1}.
                </Text>
                <Stack gap={6} style={{ flex: 1 }}>
                  <Textarea autosize minRows={1} aria-label={`${i + 1}-band matni`} {...form.getInputProps(`items.${i}.text`)} />
                  <SimpleGrid cols={{ base: 1, sm: 2 }} spacing="xs">
                    <TextInput size="xs" placeholder="Mas'ul (lavozim yoki F.I.Sh.)" aria-label={`${i + 1}-band mas'uli`} {...form.getInputProps(`items.${i}.responsible`)} />
                    <DateInput size="xs" placeholder="Muddat" valueFormat="DD.MM.YYYY" clearable aria-label={`${i + 1}-band muddati`} {...form.getInputProps(`items.${i}.deadline`)} />
                  </SimpleGrid>
                </Stack>
                <ActionIcon mt={4} variant="subtle" color="red" aria-label={`${i + 1}-bandni olib tashlash`} onClick={() => form.removeListItem('items', i)}>
                  <IconTrash size={16} />
                </ActionIcon>
              </Group>
            ))}
          </Stack>
        </Paper>

        <Paper p="md">
          <Stack gap="sm">
            <Textarea label="Asos" autosize minRows={2} {...form.getInputProps('basis')} />
            <SimpleGrid cols={{ base: 1, sm: 3 }}>
              <TextInput label="Joy" {...form.getInputProps('place')} />
              <TextInput label="Imzolovchi lavozimi" {...form.getInputProps('signer_position')} />
              <TextInput label="Imzolovchi F.I.Sh." {...form.getInputProps('signer_name')} />
            </SimpleGrid>
          </Stack>
        </Paper>

        <ApiErrorAlert error={save.error} />
        <Group justify="flex-end">
          <Button variant="default" disabled={!form.isDirty()} onClick={() => form.reset()}>
            O'zgarishlarni bekor qilish
          </Button>
          <Button type="submit" loading={save.isPending} disabled={!form.isDirty()}>
            Saqlash
          </Button>
        </Group>
      </Stack>
    </form>
  )
}

function DirectiveDocument({ d }: { d: EstimateDirective }) {
  return (
    <Sheet>
      <Text ta="center" fw={700} size="lg" mb="md">
        BUYRUQ
      </Text>
      <Group justify="space-between" mb="md">
        <Text size="sm">{d.order_date ? formatDate(d.order_date) : '«___» ________ 20__ y.'}</Text>
        <Text size="sm">{d.place ?? ''}</Text>
        <Text size="sm">№ {d.number ?? '_______'}</Text>
      </Group>
      <Text ta="center" fw={600} size="sm" mb="md">
        {d.title}
      </Text>
      <Text size="sm" mb="sm" style={{ whiteSpace: 'pre-line' }}>
        {d.preamble}
      </Text>
      <Text fw={700} size="sm" mb="xs">
        BUYURAMAN:
      </Text>
      <List type="ordered" size="sm" spacing={6} mb="md">
        {d.items.map((item, i) => (
          <List.Item key={i}>
            {item.text}
            {(item.responsible || item.deadline) && (
              <Text size="xs" c="dimmed">
                {item.responsible && `Mas'ul: ${item.responsible}`}
                {item.responsible && item.deadline && '. '}
                {item.deadline && `Muddat: ${formatDate(item.deadline)}`}
              </Text>
            )}
          </List.Item>
        ))}
      </List>
      <Text size="sm" mb="lg">
        <b>Asos:</b> {d.basis}
      </Text>
      <Group justify="space-between">
        <Text size="sm" fw={600}>
          {d.signer_position ?? ''}
        </Text>
        <Text size="sm" fw={600}>
          {d.signer_name ?? '________________'}
        </Text>
      </Group>
    </Sheet>
  )
}

function IssueModal({ d, protocol, onClose, onDone }: { d: EstimateDirective; protocol: EstimateProtocol; onClose: () => void; onDone: () => void }) {
  const form = useForm({
    initialValues: { number: '', order_date: dayjs().format('YYYY-MM-DD') as string | null },
    validate: {
      number: (v) => (v.trim() === '' ? 'Buyruq raqamini kiriting' : null),
      order_date: (v) => (v ? null : 'Buyruq sanasini kiriting'),
    },
  })
  const issue = useMutation({
    mutationFn: async (v: typeof form.values) => api.post(`/estimate-directives/${d.id}/issue`, { number: v.number.trim(), order_date: v.order_date }),
    onSuccess: () => {
      notifySuccess("Buyruq ro'yxatga olindi")
      onDone()
      onClose()
    },
  })
  return (
    <Modal opened onClose={onClose} title={<Text fw={600}>Imzolangan buyruqni ro'yxatga olish</Text>}>
      <form onSubmit={form.onSubmit((v) => issue.mutate(v))} noValidate>
        <Stack gap="sm">
          <Text size="sm">Rahbar imzolagan buyruqdagi raqam va sanani kiriting. Ro'yxatga olingandan keyin buyruq o'zgartirilmaydi.</Text>
          <TextInput label="Buyruq raqami" required placeholder="Masalan: 45-b" data-autofocus {...form.getInputProps('number')} />
          <DateInput
            label="Buyruq sanasi"
            required
            valueFormat="DD.MM.YYYY"
            minDate={protocol.meeting_date}
            maxDate={dayjs().format('YYYY-MM-DD')}
            {...form.getInputProps('order_date')}
          />
          <ApiErrorAlert error={issue.error} />
          <Group justify="flex-end">
            <Button variant="default" onClick={onClose}>
              Bekor qilish
            </Button>
            <Button type="submit" color="teal" loading={issue.isPending}>
              Ro'yxatga olish
            </Button>
          </Group>
        </Stack>
      </form>
    </Modal>
  )
}

// ── Document look ───────────────────────────────────────────────────────────

/** A page of the printed document: what will be signed, before downloading the PDF. */
function Sheet({ children }: { children: ReactNode }) {
  return (
    <Paper withBorder shadow="xs" p={{ base: 'md', sm: 48 }} maw={820} w="100%" mx="auto" bg="white" c="dark.9">
      {children}
    </Paper>
  )
}

function DocHeading({ children }: { children: ReactNode }) {
  return (
    <Text fw={700} size="sm" mb={4}>
      {children}
    </Text>
  )
}

function Figure({ label, value, note }: { label: string; value: string; note?: string }) {
  return (
    <Box p="xs" style={{ border: '1px solid var(--mantine-color-gray-3)', borderRadius: 4 }}>
      <Text size="xs" c="dimmed">
        {label}
      </Text>
      <Text size="sm" fw={600} style={{ whiteSpace: 'nowrap' }}>
        {note ? `${note} ${value}` : value}
      </Text>
    </Box>
  )
}
