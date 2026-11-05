import { useDebouncedValue } from '@mantine/hooks'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { api } from '@/api/client'
import type { CableLine, Paginated } from '@/api/types'

/** Searchable list of lines within the user's scope (for pickers), plus the details of chosen lines. */
export function useLineSearch(chosenIds: number[] = []) {
  const [search, setSearch] = useState('')
  const [q] = useDebouncedValue(search, 300)
  const found = useQuery({
    queryKey: ['line-picker', q],
    queryFn: async () => (await api.get<Paginated<CableLine>>('/cable-lines', { params: { q: q || undefined, per_page: 50 } })).data.data,
    placeholderData: keepPreviousData,
  })
  const chosen = useQuery({
    queryKey: ['line-picker-details', chosenIds],
    queryFn: async () => Promise.all(chosenIds.map(async (id) => (await api.get<{ data: CableLine }>(`/cable-lines/${id}`)).data.data)),
    enabled: chosenIds.length > 0,
    placeholderData: keepPreviousData,
  })
  const details = chosenIds.length > 0 ? (chosen.data ?? []) : []
  const options = [...(found.data ?? []), ...details.filter((d) => !(found.data ?? []).some((f) => f.id === d.id))].map((l) => ({
    value: String(l.id),
    label: `${l.registry_number} — ${l.name}`,
  }))

  return { search, setSearch, options, details, loading: found.isFetching || chosen.isFetching }
}
