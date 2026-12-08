import {
  Alert, Badge, Box, Button, Grid, Group, List, Modal, NumberInput, Paper, SegmentedControl, SimpleGrid, Stack, Table, Text, Textarea, TextInput,
  ThemeIcon, Title, Tooltip, type TableTdProps,
} from '@mantine/core'
import { useForm } from '@mantine/form'
import {
  IconAlertTriangle, IconCircleCheck, IconCircleX, IconDownload, IconHelpCircle, IconInfoCircle, IconMinus, IconSettings,
} from '@tabler/icons-react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState, type ReactNode } from 'react'
import { api, ApiError, downloadFile } from '@/api/client'
import type { EstimateDetail, FeasibilityAnalysis, FeasibilityCheck, FeasibilityMaterial, FeasibilityVariant, FeasibilityVerdict } from '@/api/types'
import { notifyError, notifySuccess } from '@/components/common/notify'
import { ApiErrorAlert, ErrorState, PageSkeleton } from '@/components/common/States'
import { SERIES } from '@/lib/chartPalette'
import { Calculation } from '@/components/common/Calculation'
import { add, multiply } from '@/lib/decimal'
import { formatLength, formatMoney, formatMoneyPerMetre, formatNumber, formatPercent, formatTrimmed, unitLabel } from '@/lib/format'
import { EXCHANGE_COLOR, moneyRange, recommendationDetail, signedMoney, VERDICT_STYLE } from './feasibilityFormat'

interface Response {
  data: FeasibilityAnalysis
  can: { update: boolean; export: boolean }
}

const VERDICT_ICON: Record<FeasibilityVerdict, ReactNode> = {
  profitable: <IconCircleCheck size={18} />,
  marginal: <IconAlertTriangle size={18} />,
  unprofitable: <IconCircleX size={18} />,
  indeterminate: <IconHelpCircle size={18} />,
  not_entered: <IconMinus size={18} />,
  baseline: <IconMinus size={18} />,
}

/** A bold figure in running text, kept on one line. */
function Fig({ children }: { children: ReactNode }) {
  return <b style={{ whiteSpace: 'nowrap' }}>{children}</b>
}

/** Numeric cell: right-aligned and never broken across lines ("12 345 678" must stay one figure). */
function NumTd(props: TableTdProps) {
  return <Table.Td ta="right" {...props} style={{ whiteSpace: 'nowrap' }} />
}

export function VerdictBadge({ verdict, label, size = 'md' }: { verdict: FeasibilityVerdict; label: string; size?: 'sm' | 'md' | 'lg' }) {
  return (
    <Badge color={VERDICT_STYLE[verdict].color} variant="light" size={size} tt="none" leftSection={VERDICT_ICON[verdict]} radius="sm">
      {label}
    </Badge>
  )
}

/**
 * Does dismantling pay off? One metre of cable — what it gives against what it takes — then the variants (own forces,
 * contractor, exchange sale, leave in place), the break-even point, the exchange question and a written conclusion.
 */
export function FeasibilityTab({ e }: { e: EstimateDetail }) {
  const v = e.version
  const base = `/estimates/${e.id}/versions/${v.id}`
  const key = ['estimate-feasibility', v.id]
  const queryClient = useQueryClient()
  const [editing, setEditing] = useState(false)
  const { data, isLoading, error, refetch } = useQuery({
    queryKey: key,
    queryFn: async () => (await api.get<Response>(`${base}/feasibility`)).data,
  })
  if (isLoading) return <PageSkeleton />
  if (error || !data) return <ErrorState error={error} onRetry={() => void refetch()} />
  const f = data.data
  const exportAs = (format: 'pdf' | 'xlsx') => void downloadFile(`${base}/feasibility/export`, { format }).catch((err) => notifyError(err, 'Eksport bajarilmadi'))
  const recommended = f.variants.find((x) => x.key === f.recommended)

  return (
    <Stack gap="md">
      <Paper p="md" withBorder style={{ borderLeft: `4px solid var(--mantine-color-${VERDICT_STYLE[f.own_verdict].color}-6)` }}>
        <Grid gap="md" align="flex-start">
          <Grid.Col span={{ base: 12, lg: 7 }}>
            <Stack gap={6}>
              <Text size="sm" c="dimmed">
                O'z kuchimiz bilan demontaj qilsak
              </Text>
              <Group gap="sm">
                <ThemeIcon size={36} radius="xl" variant="light" color={VERDICT_STYLE[f.own_verdict].color}>
                  {VERDICT_ICON[f.own_verdict]}
                </ThemeIcon>
                <Title order={2}>{f.own_verdict_label}</Title>
              </Group>
              <Text size="md">
                1 metr kabeldan <Fig>{f.per_metre.value_complete ? '' : 'kamida '}{formatMoney(f.per_metre.value_lo)}</Fig> olinadi, 1 metrni demontaj
                qilishga <Fig>{f.per_metre.cost_complete ? '' : 'kamida '}{formatMoney(f.per_metre.cost_lo)}</Fig> sarflanadi
                {f.per_metre.net !== null ? (
                  <>
                    {' '}— har metrdan <Fig>{signedMoney(f.per_metre.net)}</Fig>
                    {f.per_metre.coverage_percent !== null && ` (qoplash ${formatPercent(f.per_metre.coverage_percent)})`}
                  </>
                ) : (
                  f.per_metre.net_lo !== null && (
                    <>
                      {' '}— ma'lum materiallar bo'yicha har metrdan <Fig>{signedMoney(f.per_metre.net_lo)}</Fig>, noma'lum materiallar bu natijani faqat
                      yaxshilaydi
                    </>
                  )
                )}
                .
              </Text>
              <Text size="xs" c="dimmed">
                {formatLength(f.remaining_m)} kabel demontaj uchun qolgan ({f.cable_count} kabel, trassa {formatLength(f.route_m)}). Qiymat{' '}
                {f.value_basis === 'cable_whole' ? 'butun kabel narxi' : "kabel tarkibidagi materiallar narxi"} bo'yicha.
              </Text>
            </Stack>
          </Grid.Col>
          <Grid.Col span={{ base: 12, lg: 5 }}>
            <Stack gap="xs">
              <Group gap="xs" justify="flex-end">
                {data.can.update && (
                  <Button variant="light" size="xs" leftSection={<IconSettings size={14} />} onClick={() => setEditing(true)}>
                    Variant ma'lumotlari
                  </Button>
                )}
                {data.can.export && (
                  <>
                    <Button variant="default" size="xs" leftSection={<IconDownload size={14} />} onClick={() => exportAs('pdf')}>
                      Asoslash PDF
                    </Button>
                    <Button variant="default" size="xs" leftSection={<IconDownload size={14} />} onClick={() => exportAs('xlsx')}>
                      Excel
                    </Button>
                  </>
                )}
              </Group>
              <Paper p="sm" withBorder bg={recommended ? 'var(--mantine-color-teal-light)' : undefined} aria-label="Tavsiya">
                <Text size="xs" c="dimmed">
                  Tavsiya etiladigan variant
                </Text>
                <Text size="md" fw={700}>
                  {recommended ? recommended.label : "Aniqlab bo'lmaydi"}
                </Text>
                <Text size="sm" mt={2}>
                  {recommendationDetail(f.recommendation, recommended?.label)}
                </Text>
              </Paper>
            </Stack>
          </Grid.Col>
        </Grid>
        {f.missing.length > 0 && (
          <Alert mt="sm" color="orange" variant="light" icon={<IconAlertTriangle size={18} />} title="Xulosa uchun yetishmayotgan ma'lumot">
            <Text size="sm">{f.missing.join('; ')}.</Text>
            <Text size="xs" c="dimmed" mt={4}>
              Noma'lum qiymat 0 deb olinmaydi: ko'rsatilgan raqamlar — ma'lum qismi ("kamida"). Narxlar: Sozlamalar → Material narxlari yoki
              "Materiallar va ombor prognozi" bo'limi.
            </Text>
          </Alert>
        )}
      </Paper>

      <Paper p="md">
        <Title order={3} mb={4}>
          1 metr kabel: nima olinadi va nima sarflanadi
        </Title>
        <MetreBars f={f} />
        <SimpleGrid cols={{ base: 1, lg: 2 }} spacing="lg" mt="md">
          <div>
            <Text fw={600} size="sm" mb={4}>
              Olinadi (1 m dan)
            </Text>
            <Table.ScrollContainer minWidth={520}>
            <Table fz="sm" verticalSpacing={4}>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>Material</Table.Th>
                  <Table.Th ta="right">1 m da</Table.Th>
                  <Table.Th ta="right">Narx</Table.Th>
                  <Table.Th ta="right">So'm/m</Table.Th>
                  <Table.Th ta="right">Xarajatni qoplaydi</Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {f.materials.map((m) => (
                  <Table.Tr key={m.code}>
                    <Table.Td>
                      <Text size="sm">{m.name}</Text>
                      <Text size="xs" c={m.recovery_assumed ? 'orange.8' : 'dimmed'}>
                        omborga {formatPercent(Number(m.recovery_percent))}
                        {m.recovery_assumed ? ' (faraz)' : ''}
                      </Text>
                    </Table.Td>
                    <NumTd>{materialQuantity(m)}</NumTd>
                    <NumTd>
                      {m.price === null ? (
                        <Badge color="orange" variant="light" tt="none" size="sm">
                          narx yo'q
                        </Badge>
                      ) : (
                        <Tooltip label={m.price_source ?? ''} disabled={!m.price_source}>
                          <Text size="sm" span>
                            {formatNumber(m.price, 0)}/{unitLabel(m.unit)}
                          </Text>
                        </Tooltip>
                      )}
                    </NumTd>
                    <NumTd>{materialValue(m)}</NumTd>
                    <NumTd fw={500}>
                      {m.cost_share_percent === null ? (m.complete ? '—' : <Text size="sm" c="dimmed" span>noma'lum</Text>) : formatPercent(m.cost_share_percent)}
                    </NumTd>
                  </Table.Tr>
                ))}
              </Table.Tbody>
              <Table.Tfoot>
                <Table.Tr>
                  <Table.Th>Jami olinadi</Table.Th>
                  <Table.Th />
                  <Table.Th />
                  <Table.Th ta="right" style={{ whiteSpace: 'nowrap' }}>
                    {f.per_metre.value_complete ? '' : '≥ '}
                    {formatNumber(f.per_metre.value_lo, 2)}
                  </Table.Th>
                  <Table.Th ta="right">{f.per_metre.coverage_percent === null ? '—' : formatPercent(f.per_metre.coverage_percent)}</Table.Th>
                </Table.Tr>
              </Table.Tfoot>
            </Table>
            </Table.ScrollContainer>
            {f.per_metre.alternative?.per_m != null && (
              <Text size="xs" c="dimmed" mt={4}>
                {f.per_metre.alternative.basis === 'cable_whole' ? 'Butun kabel sifatida' : 'Metallarga ajratib'} topshirilsa:{' '}
                {f.per_metre.alternative.complete ? '' : 'kamida '}
                {formatMoneyPerMetre(f.per_metre.alternative.per_m)}
              </Text>
            )}
          </div>
          <div>
            <Text fw={600} size="sm" mb={4}>
              Sarflanadi (1 m ga)
            </Text>
            <Table fz="sm" verticalSpacing={4}>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>Xarajat</Table.Th>
                  <Table.Th ta="right">So'm/m</Table.Th>
                  <Table.Th ta="right">Ulushi</Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {f.costs.map((c) => (
                  <Table.Tr key={c.name}>
                    <Table.Td>{c.name}</Table.Td>
                    <NumTd>
                      {c.per_m === null ? (
                        <Text size="sm" c="orange.8" span>
                          to'liq emas
                        </Text>
                      ) : (
                        formatNumber(c.per_m, 2)
                      )}
                    </NumTd>
                    <NumTd>{c.share_percent === null ? '—' : formatPercent(c.share_percent)}</NumTd>
                  </Table.Tr>
                ))}
              </Table.Tbody>
              <Table.Tfoot>
                <Table.Tr>
                  <Table.Th>Jami sarflanadi</Table.Th>
                  <Table.Th ta="right" style={{ whiteSpace: 'nowrap' }}>
                    {f.per_metre.cost_complete ? '' : '≥ '}
                    {formatNumber(f.per_metre.cost_lo, 2)}
                  </Table.Th>
                  <Table.Th />
                </Table.Tr>
              </Table.Tfoot>
            </Table>
          </div>
        </SimpleGrid>
      </Paper>

      <Paper p="md">
        <Title order={3} mb="sm">
          Variantlar
        </Title>
        <SimpleGrid cols={{ base: 1, sm: 2, xl: 4 }} spacing="sm">
          {f.variants.map((x) => (
            <VariantCard key={x.key} v={x} recommended={f.recommended === x.key} />
          ))}
        </SimpleGrid>
      </Paper>

      <SimpleGrid cols={{ base: 1, lg: 2 }} spacing="md">
        <ExchangePanel f={f} />
        <BreakEvenPanel f={f} />
      </SimpleGrid>

      {f.sensitivity && <SensitivityPanel f={f} />}
      {f.segments.length > 1 && <SegmentsPanel f={f} />}

      <Paper p="md">
        <Title order={3} mb="xs">
          Xulosa
        </Title>
        <List type="ordered" spacing={6} size="sm">
          {f.conclusions.map((c) => (
            <List.Item key={c}>{c}</List.Item>
          ))}
        </List>
        <Text size="sm" fw={600} mt="md" mb={4}>
          Hisob-kitob quyidagi farazlarga tayanadi
        </Text>
        <List spacing={4} size="xs" c="dimmed">
          {f.assumptions.map((a) => (
            <List.Item key={a}>{a}</List.Item>
          ))}
        </List>
      </Paper>

      {editing && (
        <InputsModal
          base={base}
          inputs={f.inputs}
          remaining={f.remaining_m}
          ownCostPerM={f.per_metre.cost_complete ? f.per_metre.cost_lo : null}
          ownCost={f.variants.find((x) => x.key === 'own')?.cost_hi ?? null}
          onClose={() => setEditing(false)}
          onSaved={(next) => {
            queryClient.setQueryData(key, next)
            void queryClient.invalidateQueries({ queryKey: ['estimates'] })
          }}
        />
      )}
    </Stack>
  )
}

/** Quantity of a material in one metre; unknown composition is never shown as 0. */
function materialQuantity(m: FeasibilityMaterial) {
  if (m.quantity_per_m === null) return '—'
  const unknown = m.theoretical === null
  if (unknown && Number(m.quantity_per_m) === 0) return <Text size="sm" c="dimmed" span>noma'lum</Text>
  return `${unknown ? '≥ ' : ''}${formatNumber(m.quantity_per_m, 4)} ${unitLabel(m.unit)}`
}

function materialValue(m: FeasibilityMaterial) {
  if (m.value_per_m === null) return '—'
  if (!m.complete && Number(m.value_per_m) === 0) return <Text size="sm" c="dimmed" span>noma'lum</Text>
  return `${m.complete ? '' : '≥ '}${formatNumber(m.value_per_m, 2)}`
}

/** Two bars on one scale: what one metre gives (by material) and what it takes (by cost category). */
function MetreBars({ f }: { f: FeasibilityAnalysis }) {
  const value = f.materials.filter((m) => m.value_per_m !== null && Number(m.value_per_m) > 0).map((m) => ({ label: m.name, amount: Number(m.value_per_m) }))
  const cost = f.costs.filter((c) => c.per_m !== null && Number(c.per_m) > 0).map((c) => ({ label: c.name, amount: Number(c.per_m) }))
  const total = (list: { amount: number }[]) => list.reduce((s, x) => s + x.amount, 0)
  const scale = Math.max(total(value), total(cost), 1)
  if (value.length === 0 && cost.length === 0) return null

  const bar = (label: string, parts: { label: string; amount: number }[], color: string, open: boolean) => (
    <Group gap="sm" wrap="nowrap" align="center">
      <Text size="sm" w={110} style={{ flexShrink: 0 }}>
        {label}
      </Text>
      <Box style={{ flex: 1, display: 'flex', gap: 2, height: 22 }} role="img" aria-label={`${label}: ${parts.map((p) => `${p.label} ${formatNumber(p.amount, 0)}`).join(', ')}`}>
        {parts.map((p, i) => (
          <Tooltip key={p.label} label={`${p.label}: ${formatMoneyPerMetre(String(p.amount))}`}>
            <Box
              style={{
                width: `${(p.amount / scale) * 100}%`,
                background: color,
                opacity: 1 - i * 0.18,
                borderRadius: i === parts.length - 1 ? '0 4px 4px 0' : 0,
                minWidth: 2,
              }}
            />
          </Tooltip>
        ))}
        {open && <Box style={{ width: 18, borderTop: `2px dashed ${color}`, borderBottom: `2px dashed ${color}`, alignSelf: 'center', height: 10 }} aria-hidden />}
      </Box>
      <Text size="sm" fw={600} w={150} ta="right" style={{ flexShrink: 0 }}>
        {open ? '≥ ' : ''}
        {formatMoneyPerMetre(String(total(parts)))}
      </Text>
    </Group>
  )

  return (
    <Stack gap={6} mt="xs" aria-label="1 metr: qiymat va xarajat">
      {bar('Olinadi', value, SERIES.registry, !f.per_metre.value_complete)}
      {bar('Sarflanadi', cost, SERIES.dismantled, !f.per_metre.cost_complete)}
      <Text size="xs" c="dimmed">
        Bo'laklar — materiallar va xarajat toifalari (sichqonchani olib boring); aniq raqamlar quyidagi jadvallarda. Shtrix — noma'lum qism bor.
      </Text>
    </Stack>
  )
}

function VariantCard({ v, recommended }: { v: FeasibilityVariant; recommended: boolean }) {
  // Label above the figure: a card is narrow and "kamida 12 345 678 so'm" must not wrap mid-number
  const row = (label: string, value: string, sub?: string) => (
    <div>
      <Text size="xs" c="dimmed">
        {label}
      </Text>
      <Text size="sm" style={{ whiteSpace: 'nowrap' }}>
        {value}
      </Text>
      {sub && (
        <Text size="xs" c="dimmed" style={{ whiteSpace: 'nowrap' }}>
          {sub}
        </Text>
      )}
    </div>
  )
  const maxLo = v.max_price_lo ?? null
  const buyerLoses = maxLo !== null && Number(maxLo) < 0 && v.start_price_exact === true
  const hasStart = !!v.start_price && Number(v.start_price) > 0 && v.verdict !== 'unprofitable'
  return (
    <Paper p="sm" withBorder style={recommended ? { borderColor: 'var(--mantine-color-teal-6)', borderWidth: 2 } : undefined} aria-label={v.label}>
      <Group justify="space-between" align="flex-start" mb={4} wrap="nowrap">
        <Text fw={600} size="sm">
          {v.label}
        </Text>
        {recommended && (
          <Badge color="teal" size="sm" style={{ flexShrink: 0 }}>
            Tavsiya
          </Badge>
        )}
      </Group>
      <VerdictBadge verdict={v.verdict} label={v.verdict_label} size="sm" />
      <Text size="xs" c="dimmed" mt={6} mb={6}>
        {v.description}
      </Text>
      {v.verdict !== 'not_entered' && (
        <Stack gap={2}>
          {v.key === 'exchange' ? (
            <>
              {buyerLoses
                ? row('Xaridor zarari (material demontajini qoplamaydi)', formatMoney(String(Math.abs(Number(maxLo)))))
                : row("Xaridor to'lashi mumkin bo'lgan eng yuqori narx", moneyRange(maxLo, null, v.start_price_exact === true))}
              {hasStart
                ? row("Boshlang'ich narx", `${v.start_price_exact ? '' : 'kamida '}${formatMoney(v.start_price)}`, formatMoneyPerMetre(v.start_price_per_m))
                : row("Boshlang'ich narx", '—')}
            </>
          ) : (
            <>
              {row('Material qiymati', moneyRange(v.income_lo, v.income_hi))}
              {row('Xarajat', moneyRange(v.cost_lo, v.cost_hi))}
            </>
          )}
          <div style={{ marginTop: 4 }}>
            <Text size="xs" fw={600}>
              {v.key === 'exchange' ? 'Bizga tushum' : 'Sof natija'}
            </Text>
            <Text size="md" fw={700} style={{ whiteSpace: 'nowrap' }} c={v.net_exact && v.net_lo !== null ? (Number(v.net_lo) >= 0 ? 'teal.8' : 'red.8') : undefined}>
              {v.net_exact ? signedMoney(v.net_lo) : moneyRange(v.net_lo, v.net_hi)}
            </Text>
          </div>
          {v.net_exact && v.net_per_m_lo !== null && v.key !== 'leave' && row('1 metrga', signedMoney(v.net_per_m_lo))}
        </Stack>
      )}
      {v.notes.length > 0 && (
        <List size="xs" c="dimmed" mt={6} spacing={2}>
          {v.notes.map((n) => (
            <List.Item key={n}>{n}</List.Item>
          ))}
        </List>
      )}
    </Paper>
  )
}

const CHECK_STYLE: Record<FeasibilityCheck['status'], { color: string; icon: ReactNode; label: string }> = {
  ok: { color: 'teal', icon: <IconCircleCheck size={16} />, label: 'bajarilgan' },
  warning: { color: 'orange', icon: <IconAlertTriangle size={16} />, label: 'diqqat' },
  blocker: { color: 'red', icon: <IconCircleX size={16} />, label: "to'siq" },
  info: { color: 'gray', icon: <IconInfoCircle size={16} />, label: "ma'lumot" },
}

function ExchangePanel({ f }: { f: FeasibilityAnalysis }) {
  const x = f.exchange
  return (
    <Paper p="md" aria-label="Birja savdosi">
      <Title order={3} mb="xs">
        Birja savdosiga chiqarish mumkinmi?
      </Title>
      <Badge color={EXCHANGE_COLOR[x.answer]} variant="light" size="lg" tt="none" radius="sm" mb="xs">
        {x.answer_label}
      </Badge>
      <Text size="sm">{x.text}</Text>
      {x.start_price !== null && (
        <Text size="sm" mt={6}>
          Taxminiy boshlang'ich narx: <Fig>{x.start_price_exact ? '' : 'kamida '}{formatMoney(x.start_price)}</Fig> ({formatMoneyPerMetre(x.start_price_per_m)})
          {x.lot_metal_kg !== null && `; lotda ${x.lot_metal_complete ? '' : 'kamida '}${formatNumber(x.lot_metal_kg, 0)} kg metall`}.
        </Text>
      )}
      <Stack gap={4} mt="sm">
        {x.checklist.map((c) => (
          <Group key={c.key} gap={8} wrap="nowrap" align="flex-start">
            <ThemeIcon size={22} radius="xl" variant="light" color={CHECK_STYLE[c.status].color} aria-label={CHECK_STYLE[c.status].label}>
              {CHECK_STYLE[c.status].icon}
            </ThemeIcon>
            <div>
              <Text size="sm">{c.label}</Text>
              <Text size="xs" c="dimmed">
                {c.detail}
              </Text>
            </div>
          </Group>
        ))}
      </Stack>
      <Text size="xs" c="dimmed" mt="sm">
        {x.disclaimer}
      </Text>
    </Paper>
  )
}

function BreakEvenPanel({ f }: { f: FeasibilityAnalysis }) {
  const b = f.break_even
  return (
    <Paper p="md" aria-label="Zararsizlik nuqtasi">
      <Title order={3} mb="xs">
        Zararsizlik nuqtasi
      </Title>
      {b === null ? (
        <Text size="sm" c="dimmed">
          Demontaj xarajati to'liq ma'lum bo'lganda hisoblanadi.
        </Text>
      ) : (
        <Stack gap="sm">
          {!b.value_complete && (
            <Text size="xs" c="orange.8">
              Faqat ma'lum materiallar bo'yicha hisoblangan: noma'lum materiallar qiymati qo'shilsa, zararsizlik nuqtasi bundan yaxshiroq bo'ladi.
            </Text>
          )}
          <Figure
            label="1 metrga ruxsat etiladigan eng katta demontaj xarajati"
            value={`${b.value_complete ? '' : 'kamida '}${formatMoneyPerMetre(b.max_cost_per_m)}`}
            hint={`Hozirgi xarajat: ${formatMoneyPerMetre(b.cost_per_m)}`}
          />
          <Figure
            label="Material narxlari qancha o'zgarsa qiymat = xarajat"
            value={b.price_change_percent === null ? '—' : `${b.price_change_percent > 0 ? '+' : ''}${formatPercent(b.price_change_percent)}`}
            hint={
              b.price_change_percent !== null && b.price_change_percent > 0
                ? b.value_complete ? 'Narxlar shuncha oshishi kerak' : "Narxlar ko'pi bilan shuncha oshishi kerak"
                : 'Narxlar shuncha tushsa ham qoplanadi'
            }
          />
          <Figure
            label="Omborga kamida yetib borishi kerak bo'lgan ulush"
            value={b.recovery_percent === null ? '—' : formatPercent(b.recovery_percent)}
            hint={
              b.recovery_percent !== null && b.recovery_percent > 100
                ? b.value_complete ? "100 % dan ortiq — erishib bo'lmaydi" : "Ma'lum materiallar bilan erishib bo'lmaydi — natija noma'lum materiallarga bog'liq"
                : 'Kesish, saralash yo\'qotishlari shundan oshmasligi kerak'
            }
            warn={b.value_complete && b.recovery_percent !== null && b.recovery_percent > 100}
          />
        </Stack>
      )}
    </Paper>
  )
}

function Figure({ label, value, hint, warn }: { label: string; value: string; hint?: string; warn?: boolean }) {
  return (
    <div>
      <Text size="xs" c="dimmed">
        {label}
      </Text>
      <Text size="lg" fw={700} c={warn ? 'red.8' : undefined}>
        {value}
      </Text>
      {hint && (
        <Text size="xs" c="dimmed">
          {hint}
        </Text>
      )}
    </div>
  )
}

const SENSITIVITY_LEGEND = { profitable: "O'zini oqlaydi", marginal: 'Chegarada', unprofitable: "O'zini oqlamaydi", indeterminate: 'Aniqlab bo\'lmaydi' } as const

function SensitivityPanel({ f }: { f: FeasibilityAnalysis }) {
  const s = f.sensitivity!
  const signed = (n: number) => `${n > 0 ? '+' : ''}${n} %`
  return (
    <Paper p="md" aria-label="Sezgirlik">
      <Title order={3} mb={4}>
        Narx va xarajat o'zgarsa
      </Title>
      <Text size="sm" c="dimmed" mb="sm">
        O'z kuchimiz bilan demontajning sof natijasi: qatorlar — material narxlari, ustunlar — demontaj xarajati. Joriy holat — markazdagi katak.
        {!s.value_complete && " Noma'lum materiallar hisobga olinmagan: raqamlar — eng yomon holat, kulrang katak — natijani noma'lum materiallar hal qiladi."}
      </Text>
      <Table.ScrollContainer minWidth={640}>
        <Table fz="sm" withColumnBorders>
          <Table.Thead>
            <Table.Tr>
              <Table.Th>Narx \ xarajat</Table.Th>
              {s.cost_steps.map((c) => (
                <Table.Th key={c} ta="right">
                  {signed(c)}
                </Table.Th>
              ))}
            </Table.Tr>
          </Table.Thead>
          <Table.Tbody>
            {s.rows.map((row) => (
              <Table.Tr key={row.price_change}>
                <Table.Th>{signed(row.price_change)}</Table.Th>
                {row.cells.map((cell, i) => {
                  const current = row.price_change === 0 && s.cost_steps[i] === 0
                  return (
                    <Table.Td
                      key={i}
                      ta="right"
                      style={{ whiteSpace: 'nowrap', ...(current ? { outline: '2px solid var(--mantine-color-steel-6)', outlineOffset: -2 } : {}) }}
                      bg={`var(--mantine-color-${VERDICT_STYLE[cell.verdict].color}-light)`}
                      fw={current ? 700 : undefined}
                    >
                      {s.value_complete ? '' : '≥ '}
                      {signedMoney(cell.net)}
                    </Table.Td>
                  )
                })}
              </Table.Tr>
            ))}
          </Table.Tbody>
        </Table>
      </Table.ScrollContainer>
      <Group gap="md" mt={6}>
        {(s.value_complete ? (['profitable', 'marginal', 'unprofitable'] as const) : (['profitable', 'indeterminate'] as const)).map((k) => (
          <VerdictBadge key={k} verdict={k} label={SENSITIVITY_LEGEND[k]} size="sm" />
        ))}
      </Group>
    </Paper>
  )
}

function SegmentsPanel({ f }: { f: FeasibilityAnalysis }) {
  return (
    <Paper p="md" aria-label="Uchastkalar bo'yicha">
      <Title order={3} mb={4}>
        Uchastkalar bo'yicha
      </Title>
      <Text size="sm" c="dimmed" mb="sm">
        Xarajat 1 kabel-metr bo'yicha o'rtacha taqsimlangan; murakkab uchastkalarda haqiqiy xarajat yuqori bo'lishi mumkin. Foydali uchastkalar
        uchun alohida variant (smeta) tuzish mumkin.
      </Text>
      <Table.ScrollContainer minWidth={760}>
        <Table fz="sm">
          <Table.Thead>
            <Table.Tr>
              <Table.Th>Uchastka</Table.Th>
              <Table.Th ta="right">Qoldiq</Table.Th>
              <Table.Th ta="right">1 m qiymati</Table.Th>
              <Table.Th ta="right">Material qiymati</Table.Th>
              <Table.Th ta="right">Xarajat</Table.Th>
              <Table.Th ta="right">Natija</Table.Th>
              <Table.Th>Xulosa</Table.Th>
            </Table.Tr>
          </Table.Thead>
          <Table.Tbody>
            {f.segments.map((s) => (
              <Table.Tr key={s.segment_code}>
                <Table.Td>
                  <Text size="sm">{s.segment_code}</Text>
                  {s.is_complex && (
                    <Badge size="xs" color="orange" variant="light">
                      murakkab
                    </Badge>
                  )}
                </Table.Td>
                <NumTd>{formatLength(s.remaining_m)}</NumTd>
                <NumTd>
                  {s.value === null && s.value_per_m !== null ? '≥ ' : ''}
                  {formatMoneyPerMetre(s.value_per_m)}
                </NumTd>
                <NumTd>{s.value === null ? `≥ ${formatMoney(s.value_known_part)}` : formatMoney(s.value)}</NumTd>
                <NumTd>{formatMoney(s.cost)}</NumTd>
                <NumTd>{s.net !== null ? signedMoney(s.net) : s.net_lo !== null ? `≥ ${signedMoney(s.net_lo)}` : '—'}</NumTd>
                <Table.Td>
                  <VerdictBadge verdict={s.verdict} label={s.verdict_label} size="sm" />
                </Table.Td>
              </Table.Tr>
            ))}
          </Table.Tbody>
        </Table>
      </Table.ScrollContainer>
    </Paper>
  )
}

const toNum = (v: string | number | null | undefined) => (v === null || v === undefined || v === '' ? ('' as const) : Number(v))

/** Inputs of the variants: what a contractor asks, exchange terms, cost of leaving the cable in place. */
function InputsModal({
  base, inputs, remaining, ownCostPerM, ownCost, onClose, onSaved,
}: { base: string; inputs: FeasibilityAnalysis['inputs']; remaining: string | null; ownCostPerM: string | null; ownCost: string | null; onClose: () => void; onSaved: (r: Response) => void }) {
  const form = useForm({
    initialValues: {
      value_basis: inputs.value_basis,
      margin_percent: toNum(inputs.margin_percent),
      contractor_price_per_m: toNum(inputs.contractor_price_per_m),
      contractor_price_source: inputs.contractor_price_source ?? '',
      contractor_supervision_cost: toNum(inputs.contractor_supervision_cost),
      exchange_commission_percent: toNum(inputs.exchange_commission_percent),
      exchange_own_costs: toNum(inputs.exchange_own_costs),
      exchange_buyer_cost_per_m: toNum(inputs.exchange_buyer_cost_per_m),
      exchange_buyer_margin_percent: toNum(inputs.exchange_buyer_margin_percent),
      leave_annual_cost: toNum(inputs.leave_annual_cost),
      leave_years: toNum(inputs.leave_years),
      note: inputs.note ?? '',
    },
    validate: {
      contractor_price_source: (v, values) => (values.contractor_price_per_m !== '' && v.trim() === '' ? 'Narx qayerdan olinganini yozing: taklif, tender' : null),
      leave_years: (v, values) => (values.leave_annual_cost !== '' && v === '' ? 'Necha yil qoldirilishini kiriting' : null),
    },
  })
  const save = useMutation({
    mutationFn: async (values: typeof form.values) => {
      const body = Object.fromEntries(Object.entries(values).map(([k, val]) => [k, val === '' ? null : val]))
      return (await api.put<Response>(`${base}/feasibility`, body)).data
    },
    onSuccess: (next) => {
      notifySuccess('Variant ma\'lumotlari saqlandi')
      onSaved(next)
      onClose()
    },
    onError: (err) => err instanceof ApiError && form.setErrors(Object.fromEntries(Object.entries(err.fieldErrors).map(([k, v]) => [k, v[0]]))),
  })
  const money = (field: keyof typeof form.values, label: string, description?: string) => (
    <NumberInput label={label} description={description} min={0} decimalScale={2} thousandSeparator=" " {...form.getInputProps(field)} />
  )
  const v = form.values
  const m = formatTrimmed(remaining, 2)
  const q = (x: string | number | '' | null) => (x === '' || x === null ? '?' : formatTrimmed(x, 2))

  // The same arithmetic the analysis makes, shown while typing (the analysis itself is computed on the server)
  const contractorWork = multiply(v.contractor_price_per_m, remaining, 2)
  const contractorTotal = contractorWork === null ? null : add(2, contractorWork, v.contractor_supervision_cost)
  // Not entered: the analysis takes the buyer's cost equal to our whole estimate (not a rounded per-metre figure)
  const buyerOwn = v.exchange_buyer_cost_per_m === ''
  const buyerTotal = buyerOwn ? ownCost : multiply(v.exchange_buyer_cost_per_m, remaining, 2)
  const leaveTotal = multiply(v.leave_annual_cost, v.leave_years, 2)

  return (
    <Modal opened onClose={onClose} size="xl" title={<Text fw={600}>Variantlarni solishtirish uchun ma'lumotlar</Text>}>
      <form onSubmit={form.onSubmit((values) => save.mutate(values))} noValidate>
        <Stack gap="lg">
          <Alert variant="light" color="blue" icon={<IconInfoCircle size={18} />}>
            Bo'sh maydon — kiritilmagan: bu xarajat yo'q (0) deb olinmaydi, xulosada alohida aytiladi. Narx va tariflarni tizim o'ylab topmaydi —
            ularni tasdiqlangan manbadan kiriting. Hisob {m} kabel-m demontaj qilinadigan kabel uchun.
          </Alert>
          <SimpleGrid cols={{ base: 1, sm: 2 }}>
            <div>
              <Text size="sm" fw={500}>
                Material qiymati qanday hisoblanadi
              </Text>
              <Text size="xs" c="dimmed" mb={4}>
                Metallarga ajratib — mis, qo'rg'oshin va boshqalar alohida topshiriladi. Butun kabel — kabel kesilmasdan sotiladi.
              </Text>
              <SegmentedControl
                fullWidth
                data={[
                  { value: 'metals', label: 'Metallarga ajratib' },
                  { value: 'cable_whole', label: 'Butun kabel' },
                ]}
                {...form.getInputProps('value_basis')}
              />
            </div>
            <NumberInput
              label="Xulosa chegarasi, ±%"
              description="Material qiymati xarajatdan shu foizdan kam farq qilsa, natija «chegarada» deyiladi (aniq ha/yo'q emas)"
              min={0}
              max={50}
              decimalScale={2}
              {...form.getInputProps('margin_percent')}
            />
          </SimpleGrid>

          <Section title="B. Pudratchi orqali — ishni pudratchi bajaradi, materiallar bizda qoladi">
            <SimpleGrid cols={{ base: 1, sm: 3 }}>
              {money('contractor_price_per_m', "1 kabel-metr narxi, so'm", 'Pudratchi taklifi yoki tender natijasi')}
              <TextInput label="Narx manbasi" required={v.contractor_price_per_m !== ''} placeholder="Taklif, tender, shartnoma" {...form.getInputProps('contractor_price_source')} />
              {money('contractor_supervision_cost', "Bizning nazorat xarajatimiz, so'm", 'Texnik nazorat, ishni qabul qilish — jami summa')}
            </SimpleGrid>
            <Box mt="xs">
              <Calculation
                title="Pudratchi varianti xarajati"
                steps={[
                  { label: 'Pudratchiga', expression: `${q(v.contractor_price_per_m)} so'm × ${m} kabel-m`, result: contractorWork === null ? null : `${formatTrimmed(contractorWork, 2)} so'm`, missing: v.contractor_price_per_m === '' ? 'Narx kiritilmagan: variant taqqoslanmaydi' : "Uzunlik noma'lum" },
                  { label: 'Jami xarajat', expression: `+ nazorat ${v.contractor_supervision_cost === '' ? "(kiritilmagan — hisobga olinmaydi)" : `${q(v.contractor_supervision_cost)} so'm`}`, result: contractorTotal === null ? null : `${formatTrimmed(contractorTotal, 2)} so'm`, strong: true },
                ]}
              />
            </Box>
          </Section>

          <Section title="C. Birja savdosi — kabel joyida sotiladi, xaridor o'zi demontaj qiladi">
            <SimpleGrid cols={{ base: 1, sm: 2 }}>
              {money('exchange_buyer_cost_per_m', "Xaridorning 1 kabel-metr demontaj xarajati, so'm", ownCostPerM === null ? "Bo'sh — bizning smetaga teng deb olinadi" : `Bo'sh — bizning smetaga teng: ${formatTrimmed(ownCostPerM, 2)} so'm/m`)}
              <NumberInput label="Xaridor kutadigan foyda, %" description="Boshlang'ich narx shuncha past qo'yiladi, aks holda xaridor qatnashmaydi" min={0} max={99} decimalScale={2} {...form.getInputProps('exchange_buyer_margin_percent')} />
              <NumberInput label="Birja yig'imi, %" description="Sotuv narxidan ushlanadi" min={0} max={100} decimalScale={4} {...form.getInputProps('exchange_commission_percent')} />
              {money('exchange_own_costs', "Bizning tayyorlash va nazorat xarajatimiz, so'm", 'Lot hujjatlari, baholash, demontajni nazorat — jami summa')}
            </SimpleGrid>
            <Box mt="xs">
              <Calculation
                title="Xaridor nima to'lashi mumkin"
                steps={[
                  {
                    label: 'Xaridor xarajati',
                    expression: buyerOwn ? 'bizning smetamizga teng (xarajat satrlari jami)' : `${q(v.exchange_buyer_cost_per_m)} so'm × ${m} kabel-m`,
                    result: buyerTotal === null ? null : `${formatTrimmed(buyerTotal, 2)} so'm`,
                    missing: "Xaridor xarajati noma'lum: smeta satrlarini to'ldiring yoki 1 kabel-metr xarajatini kiriting",
                  },
                ]}
                footnote="Eng yuqori narx = material qiymati − xaridor xarajati. Boshlang'ich narx = eng yuqori narx × (1 − xaridor foydasi). Bizga tushum = boshlang'ich narx − birja yig'imi − bizning xarajat."
              />
            </Box>
          </Section>

          <Section title="D. Joyida qoldirish — demontaj qilinmaydi, kabel qo'riqlanadi">
            <SimpleGrid cols={{ base: 1, sm: 2 }}>
              {money('leave_annual_cost', "Yillik nazorat / qo'riqlash xarajati, so'm", "Kiritilmasa 0 deb ko'rsatiladi va bu xulosada aytiladi")}
              <NumberInput label="Necha yil" description="Kabel qancha vaqt joyida turadi" required={v.leave_annual_cost !== ''} min={1} max={50} allowDecimal={false} {...form.getInputProps('leave_years')} />
            </SimpleGrid>
            <Box mt="xs">
              <Calculation
                title="Joyida qoldirish xarajati"
                steps={[{ label: 'Jami', expression: `${q(v.leave_annual_cost)} so'm × ${v.leave_years === '' ? '?' : v.leave_years} yil`, result: leaveTotal === null ? null : `${formatTrimmed(leaveTotal, 2)} so'm`, missing: "Kiritilmagan: 0 deb ko'rsatiladi", strong: true }]}
              />
            </Box>
          </Section>
          <Textarea label="Izoh" autosize minRows={2} {...form.getInputProps('note')} />
          <ApiErrorAlert error={save.error} />
          <Group justify="flex-end">
            <Button variant="default" onClick={onClose}>
              Bekor qilish
            </Button>
            <Button type="submit" loading={save.isPending}>
              Saqlash va qayta hisoblash
            </Button>
          </Group>
        </Stack>
      </form>
    </Modal>
  )
}

function Section({ title, children }: { title: string; children: ReactNode }) {
  return (
    <div>
      <Text size="sm" fw={600} mb={4}>
        {title}
      </Text>
      {children}
    </div>
  )
}
