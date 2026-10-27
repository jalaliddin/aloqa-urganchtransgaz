import { Alert, Button, CloseButton, Group, Paper, ScrollArea, SimpleGrid, Skeleton, Stack, Text } from '@mantine/core'
import { IconAlertTriangle, IconListDetails } from '@tabler/icons-react'
import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router'
import { api } from '@/api/client'
import type { CableIncident } from '@/api/types'
import { DocumentsPanel } from '@/components/common/DocumentsPanel'
import { StatusBadge } from '@/components/common/StatusBadge'
import { formatDate, formatLength } from '@/lib/format'
import { IncidentMetalTable } from './IncidentMetalTable'

/** Short summary of a stolen / missing part on the map, with its documents. */
export function SelectedIncidentPanel({ incidentId, onClose }: { incidentId: number; onClose: () => void }) {
  const { data: incident, isLoading } = useQuery({
    queryKey: ['incident', incidentId],
    queryFn: async () => (await api.get<{ data: CableIncident }>(`/incidents/${incidentId}`)).data.data,
  })

  return (
    <Paper p="md" shadow="sm" h="100%" style={{ display: 'flex', flexDirection: 'column' }} aria-label="Tanlangan hodisa">
      <Group justify="space-between" align="flex-start" wrap="nowrap" mb="xs">
        <div style={{ minWidth: 0 }}>
          <Text size="xs" c="dimmed">
            O'g'irlik / kamomad hodisasi
          </Text>
          <Text fw={600}>{incident?.number ?? '…'}</Text>
        </div>
        <CloseButton onClick={onClose} aria-label="Panelni yopish" />
      </Group>

      {isLoading || !incident ? (
        <Stack gap="xs">
          <Skeleton h={14} />
          <Skeleton h={80} />
        </Stack>
      ) : (
        <ScrollArea style={{ flex: 1 }} offsetScrollbars>
          <Stack gap="sm">
            <Group gap={6}>
              <StatusBadge enumKey="incident_status" value={incident.status} />
              <StatusBadge enumKey="incident_verification_status" value={incident.verification_status} />
            </Group>
            {(incident.basis_documents_count ?? 0) === 0 && incident.status !== 'dismissed' && (
              <Alert color="orange" variant="light" icon={<IconAlertTriangle size={16} />} p="xs">
                <Text size="xs">Tasdiqlovchi hujjat ilova qilinmagan.</Text>
              </Alert>
            )}
            <SimpleGrid cols={2} spacing="xs" verticalSpacing={6}>
              <Info label="Asosiy liniya" value={incident.line ? `${incident.line.registry_number}` : null} />
              <Info label="Uchastka" value={incident.segment?.code} />
              <Info label="Aniqlangan" value={formatDate(incident.detected_on)} />
              <Info label="Uzunlik" value={formatLength(incident.length_m)} />
              <Info label="MGQB" value={incident.organization?.short_name ?? incident.organization?.name} />
              <Info label="Mas'ul" value={incident.responsible} />
            </SimpleGrid>
            <IncidentMetalTable metal={incident.metal} compact />
            <DocumentsPanel documentableType="cable_incident" documentableId={incident.id} canUpload={false} compact />
            <Button component={Link} to={`/incidents/${incident.id}`} variant="light" leftSection={<IconListDetails size={16} />}>
              Batafsil
            </Button>
          </Stack>
        </ScrollArea>
      )}
    </Paper>
  )
}

function Info({ label, value }: { label: string; value?: string | null }) {
  return (
    <div>
      <Text size="xs" c="dimmed">
        {label}
      </Text>
      <Text size="sm">{value || '—'}</Text>
    </div>
  )
}
