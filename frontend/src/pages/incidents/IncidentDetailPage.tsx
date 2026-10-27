import {
  Alert, Anchor, Badge, Button, Grid, Group, Modal, Paper, Radio, Select, SimpleGrid, Stack, Table, Text, Textarea, TextInput, Title, Tooltip,
} from '@mantine/core'
import { useDisclosure } from '@mantine/hooks'
import { IconAlertTriangle, IconDeviceFloppy, IconEdit, IconGavel, IconInfoCircle, IconPencil, IconPlus, IconTrash, IconX } from '@tabler/icons-react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState, type ReactNode } from 'react'
import { Link, useParams } from 'react-router'
import { api } from '@/api/client'
import type { CableIncident, Geometry } from '@/api/types'
import { DocumentsPanel } from '@/components/common/DocumentsPanel'
import { notifySuccess } from '@/components/common/notify'
import { PageHeader } from '@/components/common/PageHeader'
import { ReasonModal } from '@/components/common/ReasonModal'
import { ApiErrorAlert, ErrorState, PageSkeleton } from '@/components/common/States'
import { StatusBadge } from '@/components/common/StatusBadge'
import { IncidentMetalTable } from '@/components/incidents/IncidentMetalTable'
import { CableMap } from '@/components/map/CableMap'
import { useMapFeatures, useMapIncidents } from '@/components/map/useMapFeatures'
import { formatDate, formatDateTime, formatLength } from '@/lib/format'
import { approxLength } from '@/lib/geometry'
import { useEnum } from '@/lib/meta'

/** Documents that can support a theft as established (mirrors DocumentType::incidentBasis on the server). */
const BASIS_TYPES = ['incident_act', 'comparison_act', 'authority_response', 'official_decision']
const SUGGESTED_TYPES = [...BASIS_TYPES, 'authority_appeal', 'photo', 'video', 'other']

interface EditState {
  geometry: Geometry | null
  drawToken: number
}

export default function IncidentDetailPage() {
  const { id } = useParams()
  const queryClient = useQueryClient()
  const documentTypes = useEnum('document_type')
  const decisions = useEnum('incident_review_decision')
  const [reviewOpened, reviewModal] = useDisclosure(false)
  const [saveOpened, saveModal] = useDisclosure(false)
  const [clearOpened, clearModal] = useDisclosure(false)
  const [editing, setEditing] = useState<EditState | null>(null)

  const { data: incident, isLoading, error, refetch } = useQuery({
    queryKey: ['incident', Number(id)],
    queryFn: async () => (await api.get<{ data: CableIncident }>(`/incidents/${id}`)).data.data,
  })
  const route = useMapFeatures({ line_id: incident?.cable_line_id ?? null }, null, !!incident)
  const lineIncidents = useMapIncidents({ status: ['confirmed', 'suspected', 'shortage', 'dismissed'], line_id: incident?.cable_line_id ?? null }, !!incident)

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['incident', Number(id)] })
    void queryClient.invalidateQueries({ queryKey: ['incidents'] })
    void queryClient.invalidateQueries({ queryKey: ['incidents-summary'] })
    void queryClient.invalidateQueries({ queryKey: ['map-incidents'] })
  }

  if (isLoading) return <PageSkeleton />
  if (error || !incident) return <ErrorState error={error} onRetry={() => void refetch()} />

  const open = incident.status !== 'dismissed'
  const missingBasis = (incident.basis_documents_count ?? 0) === 0
  const lastReview = incident.reviews?.[0]
  const segmentHasRoute = incident.segment?.has_geometry ?? false
  const shownIncidents = (lineIncidents.data ?? []).filter((f) => !(editing && f.properties.incident_id === incident.id))

  return (
    <>
      <PageHeader
        title={incident.number}
        description={`${incident.line?.registry_number ?? ''} — ${incident.line?.name ?? ''}, ${incident.segment?.code ?? ''}`}
        badges={
          <Group gap={6}>
            <StatusBadge enumKey="incident_status" value={incident.status} />
            <StatusBadge enumKey="incident_verification_status" value={incident.verification_status} />
            {incident.is_demo && <Badge color="orange">DEMO</Badge>}
          </Group>
        }
        actions={
          <Group gap="xs">
            {incident.can.update && (
              <Button component={Link} to={`/incidents/${incident.id}/edit`} variant="default" leftSection={<IconEdit size={16} />}>
                Tahrirlash
              </Button>
            )}
            {incident.can.verify && open && (
              <Button leftSection={<IconGavel size={16} />} onClick={reviewModal.open}>
                Tekshirish
              </Button>
            )}
          </Group>
        }
      />

      <Stack gap="md">
        {open && missingBasis && (
          <Alert color="orange" icon={<IconAlertTriangle size={18} />} title="Tasdiqlovchi hujjat ilova qilinmagan">
            O'g'irlikni tasdiqlash uchun kamida bitta asoslovchi hujjat kerak: {BASIS_TYPES.map((t) => documentTypes.label(t)).join(', ')}.
            Hujjat yo'qligi tekshiruv talab qiladigan holat sifatida qayd etiladi.
          </Alert>
        )}
        {incident.verification_status === 'returned' && lastReview && (
          <Alert color="orange" variant="light" icon={<IconInfoCircle size={18} />} title="Qayta ishlashga qaytarilgan">
            {lastReview.comment} — {lastReview.decided_by}, {formatDateTime(lastReview.decided_at)}
          </Alert>
        )}

        <Grid gap="md">
          <Grid.Col span={{ base: 12, md: 7 }}>
            <Paper p="md" h="100%">
              <Title order={3} mb="sm">
                Ma'lumotlar
              </Title>
              <SimpleGrid cols={{ base: 1, sm: 2 }} spacing="sm" verticalSpacing="sm">
                <Info label="Asosiy liniya">
                  <Anchor component={Link} to={`/registry/${incident.cable_line_id}`} size="sm">
                    {incident.line?.registry_number} — {incident.line?.name}
                  </Anchor>
                </Info>
                <Info label="Uchastka">
                  {incident.segment?.code}
                  {incident.segment?.book_length_m ? `, ${formatLength(incident.segment.book_length_m)}` : ''}
                </Info>
                <Info label="MGQB">{incident.organization?.name}</Info>
                <Info label="Kabel turi (qayd etilgan paytdagi)">
                  {incident.cable_type ? `${incident.cable_type.name}${incident.cable_type.brand ? ` (${incident.cable_type.brand})` : ''}` : '—'}
                </Info>
                <Info label="Aniqlangan sana">{formatDate(incident.detected_on)}</Info>
                <Info label="Yo'qolgan qism uzunligi">
                  {formatLength(incident.length_m)}
                  {incident.geometry_length_m && (
                    <Text size="xs" c="dimmed">
                      Xaritada chizilgani: {formatLength(incident.geometry_length_m)}
                    </Text>
                  )}
                </Info>
                <Info label="Boshlanish / tugash">{[incident.start_point, incident.end_point].filter(Boolean).join(' — ') || '—'}</Info>
                <Info label="Mas'ul">{incident.responsible}</Info>
                <Info label="Qayd etgan">
                  {incident.created_by}, {formatDateTime(incident.created_at)}
                </Info>
                <Info label="Tekshirgan">{incident.verified_by ? `${incident.verified_by}, ${formatDateTime(incident.verified_at)}` : '—'}</Info>
              </SimpleGrid>
              {incident.description && (
                <Text size="sm" mt="md" style={{ whiteSpace: 'pre-wrap' }}>
                  {incident.description}
                </Text>
              )}
            </Paper>
          </Grid.Col>
          <Grid.Col span={{ base: 12, md: 5 }}>
            <Paper p="md" h="100%">
              <Title order={3} mb={4}>
                Hisobiy metall miqdori
              </Title>
              <Text size="sm" c="dimmed" mb="sm">
                Uzunlik × kabel turining tasdiqlangan kg/m qiymati
              </Text>
              <IncidentMetalTable metal={incident.metal} />
            </Paper>
          </Grid.Col>
        </Grid>

        <Paper p="md">
          <Group justify="space-between" align="flex-start" mb="sm" wrap="wrap">
            <div>
              <Title order={3}>Xaritadagi joylashuv</Title>
              <Text size="sm" c="dimmed">
                Qism uchastka trassasi bo'ylab chiziladi; asosiy trassa o'zgarmaydi. Koordinatalar faqat dala o'lchovi yoki tekshirilgan
                ma'lumotdan kiritiladi.
              </Text>
            </div>
            {incident.can.update && segmentHasRoute && !editing && (
              <Group gap="xs">
                <Button size="xs" leftSection={<IconPencil size={14} />} onClick={() => setEditing({ geometry: incident.geometry ?? null, drawToken: 0 })}>
                  {incident.has_geometry ? 'Geometriyani tahrirlash' : 'Xaritada chizish'}
                </Button>
                {incident.has_geometry && (
                  <Button size="xs" variant="subtle" color="red" leftSection={<IconTrash size={14} />} onClick={clearModal.open}>
                    Geometriyani o'chirish
                  </Button>
                )}
              </Group>
            )}
          </Group>
          {!segmentHasRoute && (
            <Alert color="gray" variant="light" mb="sm" icon={<IconInfoCircle size={16} />}>
              Uchastka trassasi xaritada kiritilmagan — qismni trassaga bog'lab chizib bo'lmaydi.{' '}
              <Anchor component={Link} to={`/map?selected=${incident.cable_line_id}&segment=${incident.cable_segment_id}&edit=1`} size="sm">
                Uchastka trassasini kiritish
              </Anchor>
            </Alert>
          )}
          {!incident.has_geometry && segmentHasRoute && !editing && (
            <Text size="sm" c="dimmed" mb="sm">
              Geometriya kiritilmagan.
            </Text>
          )}
          {editing && (
            <Paper p="sm" mb="sm" withBorder style={{ borderTop: '3px solid var(--app-signal)' }}>
              <Group justify="space-between" wrap="wrap" gap="xs">
                <Text size="sm">
                  {editing.geometry
                    ? `Chizilgan uzunlik (taxminiy): ${formatLength(approxLength(editing.geometry))}. Qayd etilgan: ${formatLength(incident.length_m)}.`
                    : "Trassa ustida yo'qolgan qismning boshini bosing, oxirini ikki marta bosib tugating."}
                </Text>
                <Group gap="xs">
                  <Button size="xs" variant="default" leftSection={<IconPlus size={14} />} onClick={() => setEditing((e) => e && { ...e, drawToken: e.drawToken + 1 })}>
                    Chiziq qo'shish
                  </Button>
                  <Button size="xs" leftSection={<IconDeviceFloppy size={14} />} disabled={!editing.geometry} onClick={saveModal.open}>
                    Saqlash
                  </Button>
                  <Button size="xs" variant="subtle" color="gray" leftSection={<IconX size={14} />} onClick={() => setEditing(null)}>
                    Bekor qilish
                  </Button>
                </Group>
              </Group>
            </Paper>
          )}
          <CableMap
            features={route.data?.features ?? []}
            colorBy="dismantling_status"
            selectedLineId={incident.cable_line_id}
            selectedSegmentId={incident.cable_segment_id}
            fitKey={route.data ? `incident-${incident.id}` : null}
            height={440}
            loading={route.isFetching}
            showPegs={false}
            incidents={shownIncidents}
            selectedIncidentId={incident.id}
            ariaLabel="Hodisa joylashuvi xaritasi"
            editing={
              editing
                ? {
                    segmentId: incident.cable_segment_id,
                    geometry: editing.geometry,
                    drawToken: editing.drawToken,
                    keepSegmentVisible: true,
                    onChange: (geometry) => setEditing((e) => e && { ...e, geometry }),
                  }
                : null
            }
          />
        </Paper>

        <Paper p="md">
          <DocumentsPanel
            documentableType="cable_incident"
            documentableId={incident.id}
            canUpload={incident.can.attach_documents}
            suggestedTypes={SUGGESTED_TYPES}
            onChanged={refresh}
          />
        </Paper>

        <Paper p="md">
          <Title order={3} mb="sm">
            Tekshiruv tarixi
          </Title>
          {(incident.reviews ?? []).length === 0 ? (
            <Text size="sm" c="dimmed">
              Hali tekshirilmagan.
            </Text>
          ) : (
            <Table.ScrollContainer minWidth={560}>
              <Table fz="sm">
                <Table.Thead>
                  <Table.Tr>
                    <Table.Th>Qaror</Table.Th>
                    <Table.Th>Holat</Table.Th>
                    <Table.Th>Sabab</Table.Th>
                    <Table.Th>Kim, qachon</Table.Th>
                  </Table.Tr>
                </Table.Thead>
                <Table.Tbody>
                  {incident.reviews!.map((r) => (
                    <Table.Tr key={r.id}>
                      <Table.Td>
                        <StatusBadge enumKey="incident_review_decision" value={r.decision} />
                      </Table.Td>
                      <Table.Td>
                        <StatusBadge enumKey="incident_status" value={r.status_after} />
                      </Table.Td>
                      <Table.Td>{r.comment}</Table.Td>
                      <Table.Td>
                        {r.decided_by}
                        <Text size="xs" c="dimmed">
                          {formatDateTime(r.decided_at)}
                        </Text>
                      </Table.Td>
                    </Table.Tr>
                  ))}
                </Table.Tbody>
              </Table>
            </Table.ScrollContainer>
          )}
        </Paper>
      </Stack>

      <ReviewModal
        opened={reviewOpened}
        onClose={reviewModal.close}
        incident={incident}
        decisionLabel={decisions.label}
        onDone={refresh}
      />
      {editing && (
        <SaveIncidentGeometryModal
          opened={saveOpened}
          onClose={saveModal.close}
          incident={incident}
          geometry={editing.geometry}
          onSaved={() => {
            setEditing(null)
            refresh()
          }}
        />
      )}
      <ReasonModal
        opened={clearOpened}
        onClose={clearModal.close}
        title="Geometriyani o'chirish"
        description="Hodisa yozuvi qoladi, faqat xaritadagi joylashuvi o'chiriladi. O'zgarish audit jurnaliga yoziladi."
        confirmLabel="O'chirish"
        color="red"
        reasonRequired={false}
        onConfirm={async () => {
          await api.put(`/incidents/${incident.id}`, { geometry: null })
          notifySuccess('Geometriya o\'chirildi')
          refresh()
        }}
      />
    </>
  )
}

function Info({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div>
      <Text size="xs" c="dimmed">
        {label}
      </Text>
      <Text size="sm" component="div">
        {children || '—'}
      </Text>
    </div>
  )
}

/** Verification: confirm (needs a supporting document), dismiss or return — always with the reason. */
function ReviewModal({
  opened, onClose, incident, decisionLabel, onDone,
}: { opened: boolean; onClose: () => void; incident: CableIncident; decisionLabel: (v: string) => string; onDone: () => void }) {
  const canConfirm = (incident.basis_documents_count ?? 0) > 0 && incident.status !== 'confirmed'
  const editable = incident.status === 'shortage' || incident.status === 'suspected'
  const [decision, setDecision] = useState<string>(canConfirm ? 'confirm' : 'return')
  const [comment, setComment] = useState('')
  const review = useMutation({
    mutationFn: async () => api.post(`/incidents/${incident.id}/review`, { decision, comment }),
    onSuccess: () => {
      notifySuccess(decisionLabel(decision))
      setComment('')
      onClose()
      onDone()
    },
  })

  return (
    <Modal opened={opened} onClose={onClose} title={<Text fw={600}>{incident.number} — tekshiruv</Text>} size="lg">
      <Stack gap="sm">
        <Radio.Group label="Qaror" value={decision} onChange={setDecision}>
          <Stack gap="xs" mt={6}>
            <Tooltip label="Avval asoslovchi hujjat ilova qilinishi kerak" disabled={canConfirm || !editable}>
              <div>
                <Radio value="confirm" disabled={!canConfirm || !editable} label={decisionLabel('confirm')} description="Ilova qilingan hujjat(lar) asosida" />
              </div>
            </Tooltip>
            <Radio value="dismiss" label={decisionLabel('dismiss')} description="Masalan, o'lchov xatosi yoki qism topildi — yozuv yopiladi" />
            <Radio value="return" disabled={!editable} label={decisionLabel('return')} description="Hujjat yoki ma'lumot yetarli emas — qayd etgan shaxsga qaytariladi" />
          </Stack>
        </Radio.Group>
        <Textarea
          label="Sabab / asos"
          required
          autosize
          minRows={3}
          placeholder="Qaror asosi: hujjat raqami, xulosa, nima yetishmaydi"
          value={comment}
          onChange={(e) => setComment(e.currentTarget.value)}
        />
        <Text size="xs" c="dimmed">
          Hodisani qayd etgan yoki unga mas'ul shaxs uni o'zi tekshira olmaydi. Qaror, sana-vaqt va sabab saqlanadi.
        </Text>
        <ApiErrorAlert error={review.error} />
        <Group justify="flex-end">
          <Button variant="default" onClick={onClose}>
            Ortga
          </Button>
          <Button color={decision === 'confirm' ? 'red' : undefined} loading={review.isPending} disabled={comment.trim().length < 5} onClick={() => review.mutate()}>
            Qarorni saqlash
          </Button>
        </Group>
      </Stack>
    </Modal>
  )
}

function SaveIncidentGeometryModal({
  opened, onClose, incident, geometry, onSaved,
}: { opened: boolean; onClose: () => void; incident: CableIncident; geometry: Geometry | null; onSaved: () => void }) {
  const [source, setSource] = useState<string>('manual')
  const [note, setNote] = useState('')
  const save = useMutation({
    mutationFn: async () => api.put(`/incidents/${incident.id}`, { geometry, geometry_source: source, geometry_source_note: note || null }),
    onSuccess: () => {
      notifySuccess(`${incident.number} geometriyasi saqlandi`)
      onClose()
      onSaved()
    },
  })

  return (
    <Modal opened={opened} onClose={onClose} title={<Text fw={600}>Geometriyani saqlash — {incident.number}</Text>}>
      <Stack gap="sm">
        {geometry && (
          <Text size="sm">
            Chizilgan uzunlik (taxminiy): <b>{formatLength(approxLength(geometry))}</b>. Qayd etilgan uzunlik: {formatLength(incident.length_m)}.
          </Text>
        )}
        <Select
          label="Ma'lumot manbasi"
          data={[
            { value: 'gps', label: "GPS dala o'lchovi" },
            { value: 'manual', label: "Tekshirilgan ma'lumot asosida xaritada chizilgan" },
          ]}
          value={source}
          onChange={(v) => setSource(v ?? 'manual')}
          allowDeselect={false}
        />
        <TextInput label="Manba izohi" placeholder="Masalan: dalolatnoma ilovasidagi sxema, GPS o'lchov sanasi" value={note} onChange={(e) => setNote(e.currentTarget.value)} />
        <Text size="xs" c="dimmed">
          Server geometriya uchastka trassasi bo'ylab ekanini tekshiradi; trassadan uzoqlashgan chizma qabul qilinmaydi.
        </Text>
        <ApiErrorAlert error={save.error} />
        <Group justify="flex-end">
          <Button variant="default" onClick={onClose}>
            Ortga
          </Button>
          <Button loading={save.isPending} onClick={() => save.mutate()}>
            Saqlash
          </Button>
        </Group>
      </Stack>
    </Modal>
  )
}
