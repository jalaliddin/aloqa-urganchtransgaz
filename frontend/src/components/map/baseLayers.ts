import type { MapSettings } from '@/api/types'

export type BaseLayerKey = 'scheme' | 'satellite' | 'hybrid'

export interface BaseLayerDef {
  key: BaseLayerKey
  /** Label in the layers control; Leaflet reports the choice back by this name */
  name: string
  /** Photo background: routes get a light casing so their colours stay readable */
  imagery: boolean
}

const STORAGE_KEY = 'map-base-layer'

/** Base layers offered by the current map settings; satellite variants disappear when switched off. */
export function availableBaseLayers(settings: MapSettings): BaseLayerDef[] {
  const layers: BaseLayerDef[] = [{ key: 'scheme', name: 'Xarita', imagery: false }]
  if (settings.satellite_url) {
    layers.push({ key: 'satellite', name: "Sun'iy yo'ldosh", imagery: true })
    if (settings.satellite_labels_url) layers.push({ key: 'hybrid', name: 'Gibrid', imagery: true })
  }
  return layers
}

/** The preferred layer when it is still offered, otherwise the scheme map. */
export function resolveBaseLayer(preferred: string | null, available: BaseLayerDef[]): BaseLayerDef {
  return available.find((layer) => layer.key === preferred) ?? available[0]
}

export function readBaseLayer(): string | null {
  try {
    return window.localStorage.getItem(STORAGE_KEY)
  } catch {
    return null
  }
}

export function rememberBaseLayer(key: BaseLayerKey) {
  try {
    window.localStorage.setItem(STORAGE_KEY, key)
  } catch {
    // Storage may be unavailable (private mode) — the choice simply is not remembered
  }
}

/**
 * Cached ArcGIS map services (Esri World Imagery and the like) publish /tilemap/{level}/{row}/{col}/{h}/{w}
 * telling which tiles actually hold data. Beyond the imagery depth of an area they otherwise answer HTTP 200
 * with a "Map data not yet available" picture. null for providers without such a service.
 */
export function arcgisTilemapBase(url: string): string | null {
  const match = url.match(/^(https?:\/\/[^?#]+\/MapServer)\/tile\/\{z\}\/\{y\}\/\{x\}/)
  return match ? `${match[1]}/tilemap` : null
}

/** Web-mercator tile containing a point at a zoom level. */
export function tileAt(lat: number, lng: number, level: number): { x: number; y: number } {
  const n = 2 ** level
  const rad = (lat * Math.PI) / 180
  return {
    x: Math.min(n - 1, Math.max(0, Math.floor(((lng + 180) / 360) * n))),
    y: Math.min(n - 1, Math.max(0, Math.floor(((1 - Math.asinh(Math.tan(rad)) / Math.PI) / 2) * n))),
  }
}

/** Tilemap request for the 3 × 3 tiles around a point (the area being looked at). */
export function tilemapUrl(base: string, lat: number, lng: number, level: number): string {
  const { x, y } = tileAt(lat, lng, level)
  const n = 2 ** level
  const left = Math.max(0, Math.min(n - 3, x - 1))
  const top = Math.max(0, Math.min(n - 3, y - 1))
  return `${base}/${level}/${top}/${left}/3/3?f=json`
}
