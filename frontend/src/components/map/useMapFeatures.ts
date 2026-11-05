import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { api } from '@/api/client'
import type { IncidentFeature, MapFeatureCollection } from '@/api/types'

export type CableFilters = Record<string, string | string[] | number | boolean | null | undefined>

/** Removes empty values so they are not sent as query parameters. */
export function cleanParams(filters: CableFilters): Record<string, unknown> {
  return Object.fromEntries(
    Object.entries(filters).filter(([, v]) => v !== undefined && v !== null && v !== '' && !(Array.isArray(v) && v.length === 0)),
  )
}

export function useMapFeatures(filters: CableFilters, bbox?: string | null, enabled = true) {
  return useQuery({
    queryKey: ['map-features', filters, bbox ?? null],
    // The signal cancels the request of a viewport that is no longer shown
    queryFn: async ({ signal }) =>
      (await api.get<MapFeatureCollection>('/map/features', { params: { ...cleanParams(filters), bbox: bbox ?? undefined }, signal })).data,
    placeholderData: keepPreviousData,
    enabled,
  })
}

export interface MissingGeometryRow {
  id: number
  code: string
  name: string | null
  line_id: number
  registry_number: string
  line_name: string
  organization: string | null
  location_description: string | null
  dismantling_status: string
}

export function useMissingGeometry(filters: CableFilters) {
  return useQuery({
    queryKey: ['map-missing', filters],
    queryFn: async () => (await api.get<{ data: MissingGeometryRow[] }>('/map/missing-geometry', { params: cleanParams(filters) })).data.data,
  })
}

/** Stolen / missing parts for the map layer; an empty status list turns the layer off. */
export function useMapIncidents(params: { status: string[]; line_id?: number | null; bbox?: string | null }, enabled = true) {
  return useQuery({
    queryKey: ['map-incidents', params],
    queryFn: async ({ signal }) =>
      (await api.get<{ type: 'FeatureCollection'; features: IncidentFeature[] }>('/map/incidents', { params: cleanParams(params), signal })).data.features,
    placeholderData: keepPreviousData,
    enabled: enabled && params.status.length > 0,
  })
}

/** Historical (pre-platform) dismantled parts with a drawn geometry, inside the viewport. */
export function useMapHistorical(params: { bbox?: string | null; line_id?: number | null }, enabled = true) {
  return useQuery({
    queryKey: ['map-historical', params],
    queryFn: async ({ signal }) =>
      (await api.get<{ type: 'FeatureCollection'; features: import('@/api/types').HistoricalFeature[] }>('/historical-dismantlings/features', {
        params: cleanParams({ bbox: params.bbox, cable_line_id: params.line_id }),
        signal,
      })).data.features,
    placeholderData: keepPreviousData,
    enabled,
  })
}
