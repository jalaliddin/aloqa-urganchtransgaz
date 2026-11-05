import { afterEach, describe, expect, it } from 'vitest'
import { testMeta } from '@/test/utils'
import { arcgisTilemapBase, availableBaseLayers, readBaseLayer, rememberBaseLayer, resolveBaseLayer, tileAt, tilemapUrl } from './baseLayers'

const settings = testMeta.map

describe('base layers', () => {
  afterEach(() => window.localStorage.clear())

  it('offers scheme, satellite and hybrid when imagery and labels are configured', () => {
    expect(availableBaseLayers(settings).map((l) => [l.key, l.name, l.imagery])).toEqual([
      ['scheme', 'Xarita', false],
      ['satellite', "Sun'iy yo'ldosh", true],
      ['hybrid', 'Gibrid', true],
    ])
  })

  it('hides the hybrid variant without a labels layer and all imagery when satellite is switched off', () => {
    expect(availableBaseLayers({ ...settings, satellite_labels_url: null }).map((l) => l.key)).toEqual(['scheme', 'satellite'])
    expect(availableBaseLayers({ ...settings, satellite_url: null }).map((l) => l.key)).toEqual(['scheme'])
  })

  it('restores the remembered layer and falls back to the scheme map when it is no longer offered', () => {
    rememberBaseLayer('satellite')
    expect(readBaseLayer()).toBe('satellite')
    expect(resolveBaseLayer(readBaseLayer(), availableBaseLayers(settings)).key).toBe('satellite')
    expect(resolveBaseLayer(readBaseLayer(), availableBaseLayers({ ...settings, satellite_url: null })).key).toBe('scheme')
    expect(resolveBaseLayer(null, availableBaseLayers(settings)).key).toBe('scheme')
    expect(resolveBaseLayer('unknown', availableBaseLayers(settings)).key).toBe('scheme')
  })

  it('finds the coverage service of ArcGIS imagery and none for other providers', () => {
    expect(arcgisTilemapBase('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}')).toBe(
      'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tilemap',
    )
    expect(arcgisTilemapBase('https://tile.openstreetmap.org/{z}/{x}/{y}.png')).toBeNull()
  })

  it('asks the coverage of the tiles around the viewed point', () => {
    // Urganch at z17 — the tile checked against Esri while diagnosing "Map data not yet available"
    expect(tileAt(41.55, 60.63, 17)).toEqual({ x: 87610, y: 48875 })
    expect(tilemapUrl('https://x/MapServer/tilemap', 41.55, 60.63, 17)).toBe('https://x/MapServer/tilemap/17/48874/87609/3/3?f=json')
  })
})

