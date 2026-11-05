import { fireEvent, screen, waitFor, within } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { renderWithProviders } from '@/test/utils'
import { CompositionFormModal } from './CompositionFormModal'

const post = vi.fn(async () => ({ data: {} }))
vi.mock('@/api/client', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/client')>()
  return {
    ...actual,
    api: { get: vi.fn(async () => ({ data: { data: [], meta: { total: 0 } } })), post: (...args: unknown[]) => post(...(args as [])) },
  }
})

const chooseMode = (material: string, mode: string) =>
  fireEvent.click(within(screen.getByRole('radiogroup', { name: `${material}: belgilash` })).getByText(mode))

describe('CompositionFormModal', () => {
  it('lists every active material of the dictionary, sends unknown as null and keeps 0 as zero', async () => {
    renderWithProviders(<CompositionFormModal scope={{ type: 'cable_type', id: 7, label: 'MKSB' }} onClose={() => {}} onSaved={() => {}} />)

    // A material added by an administrator appears without code changes; inactive ones do not
    expect(screen.getByText("Po'lat zirh")).toBeInTheDocument()
    expect(screen.queryByText('Rux')).not.toBeInTheDocument()

    chooseMode('Alyuminiy', 'Qiymat')
    fireEvent.change(screen.getByLabelText('Alyuminiy'), { target: { value: '0.4215' } })
    chooseMode('Mis', 'Qiymat')
    fireEvent.change(screen.getByLabelText('Mis'), { target: { value: '0' } })
    fireEvent.change(screen.getByRole('textbox', { name: /^Manba\s*\*?$/ }), { target: { value: 'Kabel pasporti 17' } })
    fireEvent.click(screen.getByRole('button', { name: 'Tasdiqlashga yuborish' }))

    await waitFor(() => expect(post).toHaveBeenCalled())
    const [url, body] = post.mock.calls[0] as unknown as [string, { items: { material_type_id: number; quantity_per_m: number | null }[] }]
    expect(url).toBe('/metal-compositions')
    expect(body).toMatchObject({ scope_type: 'cable_type', scope_id: 7 })
    expect(body.items).toEqual([
      { material_type_id: 3, quantity_per_m: 0.4215 },
      { material_type_id: 4, quantity_per_m: null },
      { material_type_id: 5, quantity_per_m: 0 },
      { material_type_id: 8, quantity_per_m: null },
    ])
  })

  it('refuses a type-level version where every material is unknown', async () => {
    post.mockClear()
    renderWithProviders(<CompositionFormModal scope={{ type: 'cable_type', id: 7, label: 'MKSB' }} onClose={() => {}} onSaved={() => {}} />)
    fireEvent.change(screen.getByRole('textbox', { name: /^Manba\s*\*?$/ }), { target: { value: 'Kabel pasporti 17' } })

    fireEvent.click(screen.getByRole('button', { name: 'Tasdiqlashga yuborish' }))

    expect(await screen.findByText("Kamida bitta qiymat kiriting (material yo'q bo'lsa 0)")).toBeInTheDocument()
    expect(post).not.toHaveBeenCalled()
  })

  it('on a segment only restated materials are sent; the rest is inherited', async () => {
    post.mockClear()
    renderWithProviders(
      <CompositionFormModal
        scope={{ type: 'cable_segment', id: 12, label: 'U-1', lineId: 3 }}
        current={{ 3: { quantity_per_m: '0.42', scope: 'cable_type' } }}
        onClose={() => {}}
        onSaved={() => {}}
      />,
    )
    expect(screen.getByText('0,42 kg/m')).toBeInTheDocument()

    chooseMode('Mis', 'Qiymat')
    fireEvent.change(screen.getByLabelText('Mis'), { target: { value: '0.51' } })
    chooseMode("Qo'rg'oshin", "Noma'lum")
    fireEvent.change(screen.getByRole('textbox', { name: /^Manba\s*\*?$/ }), { target: { value: 'Tortish natijasi' } })
    fireEvent.click(screen.getByRole('button', { name: 'Tasdiqlashga yuborish' }))

    await waitFor(() => expect(post).toHaveBeenCalled())
    const [, body] = post.mock.calls[0] as unknown as [string, { items: unknown[] }]
    expect(body.items).toEqual([
      { material_type_id: 4, quantity_per_m: null },
      { material_type_id: 5, quantity_per_m: 0.51 },
    ])
  })
})
