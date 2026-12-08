import { Paper, Table, Text } from '@mantine/core'
import type { ReactNode } from 'react'

export interface CalculationStep {
  /** What is computed: "Miqdor", "Summa", "1 kabel-metrga" */
  label: string
  /** The arithmetic in the user's own units: "0,03 kishi-kun × 10 068 kabel-m" */
  expression: ReactNode
  /** The result, or null when an input is missing (shown as "—", never as 0) */
  result: string | null
  /** Why there is no result, in plain words */
  missing?: string
  strong?: boolean
}

/**
 * The calculation a form will make, step by step, while the user types — so the figures can be checked before saving.
 * The server computes the stored figures with the same rounding.
 */
export function Calculation({ steps, title = 'Hisob-kitob', footnote }: { steps: CalculationStep[]; title?: string; footnote?: ReactNode }) {
  return (
    <Paper p="sm" radius="md" bg="var(--mantine-color-blue-light)" aria-label={title}>
      <Text size="sm" fw={600} mb={4}>
        {title}
      </Text>
      <Table withRowBorders={false} verticalSpacing={3} horizontalSpacing="xs" style={{ fontVariantNumeric: 'tabular-nums' }}>
        <Table.Tbody>
          {steps.map((s) => (
            <Table.Tr key={s.label}>
              <Table.Td w={150} c="dimmed" fz="sm" style={{ verticalAlign: 'top' }}>
                {s.label}
              </Table.Td>
              <Table.Td fz="sm">
                {s.expression}
                {s.result === null && s.missing && (
                  <Text size="xs" c="orange.8">
                    {s.missing}
                  </Text>
                )}
              </Table.Td>
              <Table.Td ta="right" fz="sm" fw={s.strong ? 700 : 500} style={{ whiteSpace: 'nowrap', verticalAlign: 'top' }}>
                {s.result === null ? '—' : `= ${s.result}`}
              </Table.Td>
            </Table.Tr>
          ))}
        </Table.Tbody>
      </Table>
      {footnote && (
        <Text size="xs" c="dimmed" mt={4}>
          {footnote}
        </Text>
      )}
    </Paper>
  )
}
