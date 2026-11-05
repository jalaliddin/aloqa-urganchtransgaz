import { screen } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import type { DismantlingExpense, DismantlingOrder, ExpenseList } from '@/api/types'
import { renderWithProviders, testUser } from '@/test/utils'
import { ExpensesPanel } from './ExpensesPanel'

const expense = (overrides: Partial<DismantlingExpense>): DismantlingExpense => ({
  id: 1,
  number: 'XR-2026-00001',
  organization_id: 1,
  dismantling_order_id: 5,
  category: { id: 3, code: 'fuel', name: "Yoqilg'i" },
  category_id: 3,
  description: 'Dizel',
  unit: { id: 6, code: 'litre', name: 'litr' },
  unit_id: 6,
  quantity: '12.500',
  unit_price: '1234.57',
  currency: 'UZS',
  amount: '15432.13',
  expense_date: '2026-10-01',
  cable_segment_id: null,
  parallel_cable_instance_id: null,
  allocation_method: 'proportional',
  allocations: [],
  responsible_person: null,
  note: null,
  status: 'approved',
  corrects_expense_id: null,
  submitted_at: null,
  approved_at: null,
  cancelled_at: null,
  cancel_reason: null,
  created_at: '2026-10-01T10:00:00Z',
  can: { update: false, submit: false, approve: false, cancel: false, correct: true, attach_documents: true },
  ...overrides,
})

let list: ExpenseList
vi.mock('@/api/client', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/client')>()
  return { ...actual, api: { get: vi.fn(async () => ({ data: list })), post: vi.fn() } }
})

const order = { id: 5, segments: [] } as unknown as DismantlingOrder

describe('ExpensesPanel', () => {
  it('shows approved and pending amounts apart and no cost per metre before anything is dismantled', async () => {
    list = {
      data: [expense({}), expense({ id: 2, number: 'XR-2026-00002', status: 'in_review', amount: '500.00', can: { update: false, submit: false, approve: true, cancel: true, correct: false, attach_documents: true } })],
      summary: {
        currency: 'UZS',
        approved_total: '15432.13',
        pending_total: '500.00',
        pending_count: 1,
        by_category: [{ category_id: 3, code: 'fuel', name: "Yoqilg'i", amount: '15432.13' }],
        allocated_total: '0.00',
        unallocated_total: '15432.13',
        dismantled_length_m: '0.00',
        cost_per_cable_m: null,
      },
      can: { create: true },
    }
    renderWithProviders(<ExpensesPanel order={order} />, { user: { ...testUser, permissions: [...testUser.permissions, 'expenses.view', 'expenses.approve'] } })

    expect(await screen.findByText("hisoblab bo'lmaydi")).toBeInTheDocument()
    expect(screen.getAllByText("15 432,13 so'm").length).toBeGreaterThan(0)
    expect(screen.getAllByText("500,00 so'm").length).toBeGreaterThan(0)
    expect(screen.getAllByText('Taqsimlanmagan: kabel-metr hali qayd etilmagan')).toHaveLength(2)
    // Only the line in review can be approved; the author's own line never offers it (server decides via "can")
    expect(screen.getAllByRole('button', { name: 'Tasdiqlash' })).toHaveLength(1)
    expect(screen.getByRole('button', { name: 'Xarajat kiritish' })).toBeInTheDocument()
  })
})
