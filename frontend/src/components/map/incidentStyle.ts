import type { IncidentStatus } from '@/api/types'

/** Statuses shown on the map by default; dismissed records are not missing cable any more. */
export const INCIDENT_MAP_STATUSES: IncidentStatus[] = ['confirmed', 'suspected', 'shortage']

export interface IncidentStyle {
  color: string
  weight: number
  /** Leaflet dash pattern; a confirmed theft is solid */
  dashArray?: string
  /** Glyph on the map pin and in the legend */
  glyph: string
}

/**
 * A confirmed theft, a suspicion and an unexplained shortage must never look alike: each differs
 * by line pattern and pin glyph as well as colour (colour is never the only cue).
 */
export const INCIDENT_STYLE: Record<IncidentStatus, IncidentStyle> = {
  confirmed: { color: '#c92a2a', weight: 6, glyph: '!' },
  suspected: { color: '#e8590c', weight: 5, dashArray: '12 8', glyph: '?' },
  shortage: { color: '#6741d9', weight: 5, dashArray: '2 9', glyph: '−' },
  dismissed: { color: '#868e96', weight: 4, dashArray: '6 6', glyph: '×' },
}

/** Dark outline under every incident line, so it stands apart from the status-coloured cable routes. */
export const INCIDENT_OUTLINE = '#1f2933'

/** Parts dismantled before the platform: muted and dashed, drawn over the route they were taken from. */
export const HISTORICAL_COLOR = '#5c636e'
