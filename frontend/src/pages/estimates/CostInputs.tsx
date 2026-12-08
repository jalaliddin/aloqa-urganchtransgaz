import {
  Alert, Button, Group, Modal, NumberInput, Radio, SegmentedControl, Select, SimpleGrid, Stack, Text, Textarea, TextInput,
} from '@mantine/core'
import { DateInput } from '@mantine/dates'
import { useForm } from '@mantine/form'
import { IconInfoCircle } from '@tabler/icons-react'
import { useMutation, useQuery } from '@tanstack/react-query'
import type { ReactNode } from 'react'
import { api, ApiError } from '@/api/client'
import type { EstimateDetail, EstimateLine, ExpenseCategory, MeasurementUnit, RecoveryRow } from '@/api/types'
import { Calculation, type CalculationStep } from '@/components/common/Calculation'
import { ApiErrorAlert } from '@/components/common/States'
import { divide, multiply, scale } from '@/lib/decimal'
import { currencyLabel, formatTrimmed, unitLabel } from '@/lib/format'

type Method = EstimateLine['quantity_method']

/** Prefix the server gives to a recovery price taken from the price list (such a price follows the list). */
const PRICE_LIST_SOURCE = "Narxlar ma'lumotnomasi"

const fieldErrors = (err: unknown) => (err instanceof ApiError ? Object.fromEntries(Object.entries(err.fieldErrors).map(([k, v]) => [k, v[0]])) : {})

function useDictionaries() {
  const categories = useQuery({ queryKey: ['expense-categories'], queryFn: async () => (await api.get<{ data: ExpenseCategory[] }>('/expense-categories')).data.data })
  const units = useQuery({ queryKey: ['measurement-units'], queryFn: async () => (await api.get<{ data: MeasurementUnit[] }>('/measurement-units')).data.data })
  return { categories: categories.data ?? [], units: units.data ?? [] }
}

/** A numbered part of a form: the order in which the figures are found. */
function Step({ n, title, hint, children }: { n: number; title: string; hint?: ReactNode; children: ReactNode }) {
  return (
    <Stack gap={6}>
      <div>
        <Text fw={600}>
          {n}. {title}
        </Text>
        {hint && (
          <Text size="xs" c="dimmed">
            {hint}
          </Text>
        )}
      </div>
      {children}
    </Stack>
  )
}

/**
 * One cost line of an estimate: what it is for, how much (by hand, or a norm × the cable or route length that is left)
 * and at what price — with the calculation shown as it will be made.
 */
export function LineModal({ e, base, line, onClose, onSaved }: { e: EstimateDetail; base: string; line: EstimateLine | null; onClose: () => void; onSaved: (e: EstimateDetail) => void }) {
  const { categories, units } = useDictionaries()
  const totals = e.version.snapshot?.totals
  const remaining = totals?.remaining_m ?? null
  const workRoute = totals ? (totals.work_route_m !== undefined ? totals.work_route_m : totals.route_m) : null
  const currency = currencyLabel(e.version.currency)

  const form = useForm({
    initialValues: {
      category_id: line ? String(line.category_id) : (null as string | null),
      description: line?.description ?? '',
      unit_id: line ? String(line.unit_id) : (null as string | null),
      quantity_method: (line?.quantity_method ?? 'manual') as Method,
      norm_mode: 'per_metre' as 'per_metre' | 'metres_per_unit',
      norm_value: line?.norm_value ? Number(line.norm_value) : ('' as number | ''),
      metres_per_unit: '' as number | '',
      norm_source: line?.norm_source ?? '',
      quantity: line?.quantity && line.quantity_method === 'manual' ? Number(line.quantity) : ('' as number | ''),
      unit_price: line?.unit_price ? Number(line.unit_price) : ('' as number | ''),
      price_source: line?.price_source ?? '',
      price_date: line?.price_date ?? (null as string | null),
      basis: line?.basis ?? '',
      note: line?.note ?? '',
    },
    validate: {
      category_id: (v) => (!v ? 'Toifani tanlang' : null),
      unit_id: (v) => (!v ? "O'lchov birligini tanlang" : null),
      description: (v) => (v.trim().length < 3 ? 'Nima uchun xarajat ekanini yozing' : null),
      norm_value: (v, values) => (values.quantity_method !== 'manual' && values.norm_mode === 'per_metre' && (v === '' || v <= 0) ? 'Normani kiriting' : null),
      metres_per_unit: (v, values) => (values.quantity_method !== 'manual' && values.norm_mode === 'metres_per_unit' && (v === '' || v <= 0) ? 'Necha metr ekanini kiriting' : null),
      norm_source: (v, values) => (values.quantity_method !== 'manual' && v.trim() === '' ? 'Norma qaysi hujjatdan olinganini yozing' : null),
      price_source: (v, values) => (values.unit_price !== '' && v.trim() === '' ? 'Narx manbasini yozing: tarif, shartnoma, prays-list' : null),
    },
  })

  const v = form.values
  const category = categories.find((c) => String(c.id) === v.category_id)
  const unit = units.find((u) => String(u.id) === v.unit_id)?.name ?? 'birlik'
  const byNorm = v.quantity_method !== 'manual'
  const metres = v.quantity_method === 'per_physical_metre' ? remaining : v.quantity_method === 'per_route_metre' ? workRoute : null
  const metreUnit = v.quantity_method === 'per_route_metre' ? 'trassa-m' : 'kabel-m'
  const metreWord = v.quantity_method === 'per_route_metre' ? 'trassa-metr' : 'kabel-metr'
  const norm = !byNorm ? null : v.norm_mode === 'per_metre' ? (v.norm_value === '' ? null : String(v.norm_value)) : divide(1, v.metres_per_unit, 6)
  const quantity = byNorm ? multiply(norm, metres, 3) : v.quantity === '' ? null : String(v.quantity)
  const amount = multiply(quantity, v.unit_price, 2)
  const perMetre = divide(amount, remaining, 2)

  const steps: CalculationStep[] = [
    byNorm
      ? {
          label: 'Miqdor',
          expression: `${norm === null ? '?' : formatTrimmed(norm, 6)} ${unit} × ${formatTrimmed(metres, 2)} ${metreUnit}`,
          result: quantity === null ? null : `${formatTrimmed(quantity, 3)} ${unit}`,
          missing: norm === null ? 'Normani kiriting' : "Uzunlik noma'lum: miqdor hisoblanmaydi (smetani qayta hisoblang yoki reyestrda uzunlikni aniqlang)",
        }
      : { label: 'Miqdor', expression: "qo'lda kiritilgan", result: quantity === null ? null : `${formatTrimmed(quantity, 3)} ${unit}`, missing: 'Miqdor kiritilmagan: summa hisoblanmaydi' },
    {
      label: 'Summa',
      expression: `${quantity === null ? '?' : formatTrimmed(quantity, 3)} ${unit} × ${v.unit_price === '' ? '?' : formatTrimmed(v.unit_price, 2)} ${currency}`,
      result: amount === null ? null : `${formatTrimmed(amount, 2)} ${currency}`,
      missing: v.unit_price === '' ? "Narx kiritilmagan: summa hisoblanmaydi va jamiga 0 deb qo'shilmaydi" : undefined,
      strong: true,
    },
    {
      label: '1 kabel-metrga',
      expression: `${amount === null ? '?' : formatTrimmed(amount, 2)} ${currency} ÷ ${formatTrimmed(remaining, 2)} kabel-m`,
      result: perMetre === null ? null : `${formatTrimmed(perMetre, 2)} ${currency}`,
      missing: amount !== null ? "Demontaj qilinadigan uzunlik noma'lum yoki 0" : undefined,
    },
  ]

  const save = useMutation({
    mutationFn: async (values: typeof form.values) => {
      const body = {
        category_id: Number(values.category_id),
        description: values.description.trim(),
        unit_id: Number(values.unit_id),
        quantity_method: values.quantity_method,
        norm_value: byNorm ? norm : null,
        norm_source: byNorm ? values.norm_source.trim() || null : null,
        quantity: !byNorm && values.quantity !== '' ? values.quantity : null,
        unit_price: values.unit_price === '' ? null : values.unit_price,
        price_source: values.price_source.trim() || null,
        price_date: values.price_date,
        basis: values.basis.trim() || null,
        note: values.note.trim() || null,
      }
      return (line ? await api.put<{ data: EstimateDetail }>(`/estimate-lines/${line.id}`, body) : await api.post<{ data: EstimateDetail }>(`${base}/lines`, body)).data.data
    },
    onSuccess: (next) => {
      onSaved(next)
      onClose()
    },
    onError: (err) => form.setErrors(fieldErrors(err)),
  })

  const scaled = line?.needs_review ? scale(line.quantity, remaining, line.quantity_scope_m, 3) : null
  const methodCards: { value: Method; title: string; text: string; base: string | null }[] = [
    { value: 'manual', title: "Qo'lda kiritaman", text: 'Miqdorni o\'zingiz bilasiz: masalan 12 reys, 900 litr yoqilg\'i.', base: null },
    { value: 'per_physical_metre', title: 'Norma × kabel uzunligi', text: 'Kabel qancha bo\'lsa, ish shuncha: ish haqi, kabelni chiqarish va o\'rash.', base: `${formatTrimmed(remaining, 2)} kabel-m` },
    { value: 'per_route_metre', title: 'Norma × trassa uzunligi', text: 'Qazish, ekskavator: parallel kabellar bitta transheyada, trassa bir marta qaziladi.', base: `${formatTrimmed(workRoute, 2)} trassa-m` },
  ]

  return (
    <Modal opened onClose={onClose} size="xl" title={<Text fw={600}>{line ? 'Xarajat satrini tahrirlash' : 'Xarajat satri qo\'shish'}</Text>}>
      <form onSubmit={form.onSubmit((values) => save.mutate(values))} noValidate>
        <Stack gap="lg">
          {line?.needs_review && (
            <Alert color="orange" title="Miqdorni tekshiring">
              <Stack gap={6}>
                <Text size="sm">
                  {formatTrimmed(line.quantity, 3)} {line.unit} {formatTrimmed(line.quantity_scope_m, 2)} kabel-m uchun kiritilgan edi, bu smetada hajm{' '}
                  {formatTrimmed(remaining, 2)} kabel-m. Miqdor avtomatik o'zgartirilmaydi: to'g'ri bo'lsa shunchaki saqlang, bo'lmasa tuzating.
                </Text>
                {scaled !== null && (
                  <Group gap="xs">
                    <Button size="xs" variant="white" color="orange" onClick={() => form.setFieldValue('quantity', Number(scaled))}>
                      Hajmga mutanosib: {formatTrimmed(line.quantity, 3)} × {formatTrimmed(remaining, 2)} ÷ {formatTrimmed(line.quantity_scope_m, 2)} = {formatTrimmed(scaled, 3)} {line.unit}
                    </Button>
                  </Group>
                )}
              </Stack>
            </Alert>
          )}

          <Step n={1} title="Nima uchun xarajat">
            <SimpleGrid cols={{ base: 1, sm: 2 }}>
              <Select
                label="Toifa"
                required
                data={categories.filter((c) => c.is_active).map((c) => ({ value: String(c.id), label: c.name }))}
                {...form.getInputProps('category_id')}
                onChange={(val) => {
                  form.setFieldValue('category_id', val)
                  const c = categories.find((x) => String(x.id) === val)
                  if (c?.default_unit_id) form.setFieldValue('unit_id', String(c.default_unit_id))
                }}
              />
              <Select
                label="O'lchov birligi"
                description="Miqdor va narx shu birlikda"
                required
                data={units.filter((u) => u.is_active && (!category || category.unit_ids.length === 0 || category.unit_ids.includes(u.id))).map((u) => ({ value: String(u.id), label: u.name }))}
                {...form.getInputProps('unit_id')}
              />
            </SimpleGrid>
            <TextInput label="Tavsif" required placeholder="Masalan: brigada ish haqi (qazish, kabelni chiqarish)" {...form.getInputProps('description')} />
          </Step>

          <Step n={2} title="Miqdor qanday topiladi" hint="Norma tanlansa, miqdor smeta uzunligidan o'zi hisoblanadi va hajm o'zgarsa o'zi yangilanadi.">
            <Radio.Group value={v.quantity_method} onChange={(value) => form.setFieldValue('quantity_method', value as Method)} aria-label="Miqdor qanday topiladi">
              <SimpleGrid cols={{ base: 1, sm: 3 }} spacing="xs">
                {methodCards.map((m) => (
                  <Radio.Card key={m.value} value={m.value} p="sm" radius="md">
                    <Group wrap="nowrap" align="flex-start" gap="xs">
                      <Radio.Indicator mt={2} />
                      <Stack gap={2}>
                        <Text size="sm" fw={600}>
                          {m.title}
                        </Text>
                        <Text size="xs" c="dimmed">
                          {m.text}
                        </Text>
                        {m.base && (
                          <Text size="xs" fw={500}>
                            Smetada: {m.base}
                          </Text>
                        )}
                      </Stack>
                    </Group>
                  </Radio.Card>
                ))}
              </SimpleGrid>
            </Radio.Group>

            {byNorm ? (
              <Stack gap="xs">
                <div>
                  <Text size="sm" fw={500} mb={4}>
                    Normani qanday bilasiz?
                  </Text>
                  <SegmentedControl
                    size="xs"
                    value={v.norm_mode}
                    onChange={(value) => {
                      // Carry the norm over to the other way of writing it
                      if (value === 'metres_per_unit' && v.norm_value !== '') form.setFieldValue('metres_per_unit', Number(divide(1, v.norm_value, 2)))
                      if (value === 'per_metre' && norm !== null) form.setFieldValue('norm_value', Number(norm))
                      form.setFieldValue('norm_mode', value as 'per_metre' | 'metres_per_unit')
                    }}
                    data={[
                      { value: 'per_metre', label: `1 metrga necha ${unit}` },
                      { value: 'metres_per_unit', label: `1 ${unit} necha metrga yetadi` },
                    ]}
                  />
                </div>
                <SimpleGrid cols={{ base: 1, sm: 2 }}>
                  {v.norm_mode === 'per_metre' ? (
                    <NumberInput
                      label={`Norma: 1 ${metreWord} uchun, ${unit}`}
                      description={`Masalan 0,03 — 100 m ga 3 ${unit}`}
                      required
                      min={0}
                      decimalScale={6}
                      {...form.getInputProps('norm_value')}
                    />
                  ) : (
                    <NumberInput
                      label={`1 ${unit} necha ${metreWord}ga yetadi`}
                      description={norm === null ? 'Masalan: 1 kishi-kunda 33 metr' : `Norma: ${formatTrimmed(norm, 6)} ${unit} 1 ${metreWord}ga`}
                      required
                      min={0}
                      decimalScale={2}
                      thousandSeparator=" "
                      {...form.getInputProps('metres_per_unit')}
                    />
                  )}
                  <TextInput label="Norma manbasi" required placeholder="Tasdiqlangan normativ hujjat, band" {...form.getInputProps('norm_source')} />
                </SimpleGrid>
              </Stack>
            ) : (
              <SimpleGrid cols={{ base: 1, sm: 2 }}>
                <NumberInput label={`Miqdor, ${unit}`} description="Bo'sh — hali aniqlanmagan (0 deb olinmaydi)" min={0} decimalScale={3} thousandSeparator=" " {...form.getInputProps('quantity')} />
                <TextInput label="Qanday hisoblandi" placeholder="Masalan: 2 mashina × 6 reys" {...form.getInputProps('basis')} />
              </SimpleGrid>
            )}
          </Step>

          <Step n={3} title="Narx">
            <SimpleGrid cols={{ base: 1, sm: 3 }}>
              <NumberInput label={`1 ${unit} narxi, ${currency}`} description="Bo'sh — narx hali yo'q" min={0} decimalScale={2} thousandSeparator=" " {...form.getInputProps('unit_price')} />
              <TextInput label="Narx manbasi" required={v.unit_price !== ''} placeholder="Tarif, shartnoma, prays-list" {...form.getInputProps('price_source')} />
              <DateInput label="Narx sanasi" valueFormat="DD.MM.YYYY" clearable {...form.getInputProps('price_date')} />
            </SimpleGrid>
          </Step>

          <Calculation steps={steps} footnote="Saqlanganda server xuddi shu qoida bilan hisoblaydi: miqdor 3, summa 2 xonagacha yaxlitlanadi." />

          <Textarea label="Izoh" autosize minRows={1} {...form.getInputProps('note')} />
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

/** What one material gives: theoretical quantity × the share that reaches the warehouse × the confirmed price. */
export function RecoveryModal({ row, currency, onClose, onSaved }: { row: RecoveryRow; currency: string; onClose: () => void; onSaved: (e: EstimateDetail) => void }) {
  const fromList = (row.price_source ?? '').startsWith(PRICE_LIST_SOURCE)
  const form = useForm({
    initialValues: {
      expected_recovery_percent: row.expected_recovery_percent ? Number(row.expected_recovery_percent) : ('' as number | ''),
      unit_price: row.unit_price ? Number(row.unit_price) : ('' as number | ''),
      price_source: row.price_source ?? '',
      price_date: row.price_date ?? (null as string | null),
      note: row.note ?? '',
    },
    validate: {
      price_source: (v, values) => (values.unit_price !== '' && v.trim() === '' ? 'Baho manbasini yozing' : null),
      price_date: (v, values) => (values.unit_price !== '' && !v ? 'Baho sanasini kiriting' : null),
    },
  })
  const save = useMutation({
    mutationFn: async (v: typeof form.values) =>
      (await api.put<{ data: EstimateDetail }>(`/estimate-recovery/${row.id}`, {
        expected_recovery_percent: v.expected_recovery_percent === '' ? null : v.expected_recovery_percent,
        unit_price: v.unit_price === '' ? null : v.unit_price,
        price_currency: v.unit_price === '' ? null : currency,
        price_source: v.price_source.trim() || null,
        price_date: v.price_date,
        note: v.note.trim() || null,
      })).data.data,
    onSuccess: (next) => {
      onSaved(next)
      onClose()
    },
    onError: (err) => form.setErrors(fieldErrors(err)),
  })

  const v = form.values
  const unit = unitLabel(row.unit)
  const money = currencyLabel(currency)
  const warehouse = scale(row.theoretical_quantity, v.expected_recovery_percent, 100, 3)
  const value = multiply(warehouse, v.unit_price, 2)
  const priceChanged = fromList && v.unit_price !== Number(row.unit_price)

  return (
    <Modal opened onClose={onClose} size="lg" title={<Text fw={600}>{row.name}: omborga topshirish prognozi</Text>}>
      <form onSubmit={form.onSubmit((values) => save.mutate(values))} noValidate>
        <Stack gap="md">
          <Text size="sm">
            Nazariy miqdor (qoldiq kabel × 1 metrdagi tarkib):{' '}
            <b>{row.theoretical_quantity === null ? "noma'lum — tarkib yoki uzunlik noma'lum" : `${formatTrimmed(row.theoretical_quantity, 3)} ${unit}`}</b>
          </Text>
          <NumberInput
            label="Omborga yetib boradigan ulush, %"
            description="Kesish, saralash, tozalashdagi yo'qotishdan keyin qancha qoladi. Bo'sh qolsa smetada ko'rsatilmaydi, «O'zini oqlaydimi?» tahlilida 100 % deb olinadi va bu alohida aytiladi."
            min={0}
            max={100}
            decimalScale={2}
            {...form.getInputProps('expected_recovery_percent')}
          />
          <SimpleGrid cols={{ base: 1, sm: 3 }}>
            <NumberInput label={`1 ${unit} bahosi, ${money}`} description="Buxgalteriya yoki ombor tasdiqlagan" min={0} decimalScale={2} thousandSeparator=" " {...form.getInputProps('unit_price')} />
            <TextInput label="Baho manbasi" required={v.unit_price !== ''} {...form.getInputProps('price_source')} />
            <DateInput label="Baho sanasi" required={v.unit_price !== ''} valueFormat="DD.MM.YYYY" clearable {...form.getInputProps('price_date')} />
          </SimpleGrid>
          {fromList && (
            <Alert variant="light" color={priceChanged ? 'orange' : 'gray'} icon={<IconInfoCircle size={18} />}>
              {priceChanged
                ? "Baho narxlar ma'lumotnomasidan olingan edi. O'zgartirsangiz, qo'lda kiritilgan baho bo'lib qoladi va ma'lumotnoma yangilanganda o'zgarmaydi — manbasini ham yozing."
                : "Baho narxlar ma'lumotnomasidan olingan: ma'lumotnoma yangilansa, smetani qayta hisoblashda o'zi yangilanadi."}
            </Alert>
          )}
          <Calculation
            steps={[
              {
                label: 'Omborga',
                expression: `${row.theoretical_quantity === null ? '?' : formatTrimmed(row.theoretical_quantity, 3)} ${unit} × ${v.expected_recovery_percent === '' ? '?' : formatTrimmed(v.expected_recovery_percent, 2)} %`,
                result: warehouse === null ? null : `${formatTrimmed(warehouse, 3)} ${unit}`,
                missing: row.theoretical_quantity === null ? "Nazariy miqdor noma'lum" : 'Ulush kiritilmagan',
              },
              {
                label: 'Qiymat',
                expression: `${warehouse === null ? '?' : formatTrimmed(warehouse, 3)} ${unit} × ${v.unit_price === '' ? '?' : formatTrimmed(v.unit_price, 2)} ${money}`,
                result: value === null ? null : `${formatTrimmed(value, 2)} ${money}`,
                missing: v.unit_price === '' ? 'Baho kiritilmagan: qiymat hisoblanmaydi (0 deb olinmaydi)' : undefined,
                strong: true,
              },
            ]}
          />
          <Textarea label="Izoh" autosize {...form.getInputProps('note')} />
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
