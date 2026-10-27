import { Checkbox, Group, Stack, Text } from '@mantine/core'
import type { IncidentStatus } from '@/api/types'
import { INCIDENT_STYLE } from '@/components/map/incidentStyle'
import { useEnum } from '@/lib/meta'

const CHOICES: IncidentStatus[] = ['confirmed', 'suspected', 'shortage', 'dismissed']

/** Which stolen / missing parts the map shows; each status keeps its own glyph next to the label. */
export function IncidentLayerFilter({ value, onChange }: { value: IncidentStatus[]; onChange: (next: IncidentStatus[]) => void }) {
  const statuses = useEnum('incident_status')

  return (
    <Checkbox.Group label="O'g'irlik va kamomad qatlami" value={value} onChange={(v) => onChange(v as IncidentStatus[])}>
      <Stack gap={6} mt={6}>
        {CHOICES.map((status) => (
          <Checkbox
            key={status}
            value={status}
            size="xs"
            label={
              <Group gap={6} wrap="nowrap">
                <span aria-hidden className={`incident-pin incident-pin--${status}`} style={{ width: 16, height: 16, fontSize: 10 }}>
                  {INCIDENT_STYLE[status].glyph}
                </span>
                <Text size="xs">{statuses.label(status)}</Text>
              </Group>
            }
          />
        ))}
      </Stack>
    </Checkbox.Group>
  )
}
