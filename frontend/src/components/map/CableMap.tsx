// Order matters: the global L must exist before the plugins evaluate
import L from './leafletGlobal'
import 'leaflet.markercluster'
import '@geoman-io/leaflet-geoman-free'
import '@geoman-io/leaflet-geoman-free/dist/leaflet-geoman.css'
import 'leaflet.markercluster/dist/MarkerCluster.css'
import 'leaflet/dist/leaflet.css'
import { Alert, Box, Button, Loader, Paper, Stack, Text } from '@mantine/core'
import { useNetwork } from '@mantine/hooks'
import { IconAlertTriangle, IconWifiOff } from '@tabler/icons-react'
import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import { LayerGroup, LayersControl, MapContainer, TileLayer, useMap, useMapEvents, WMSTileLayer } from 'react-leaflet'
import type { Geometry, HistoricalFeature, IncidentFeature, IncidentFeatureProperties, MapFeature, MapFeatureProperties } from '@/api/types'
import { formatLength } from '@/lib/format'
import { useEnum, useMeta } from '@/lib/meta'
import {
  arcgisTilemapBase, availableBaseLayers, readBaseLayer, rememberBaseLayer, resolveBaseLayer, tileAt, tilemapUrl, type BaseLayerDef, type BaseLayerKey,
} from './baseLayers'
import { HISTORICAL_COLOR, INCIDENT_OUTLINE, INCIDENT_STYLE } from './incidentStyle'
import { useFeatureColor, type ColorMode } from './mapColors'

export interface GeometryEditState {
  segmentId: number
  /** Geometry being edited (null = start by drawing) */
  geometry: Geometry | null
  onChange: (geometry: Geometry | null) => void
  /** Increment to start drawing an additional line */
  drawToken: number
  /** Keep the segment's own route on screen (drawing a part along it rather than redrawing it) */
  keepSegmentVisible?: boolean
}

interface CableMapProps {
  features: MapFeature[]
  colorBy: ColorMode
  selectedLineId?: number | null
  selectedSegmentId?: number | null
  onSelect?: (properties: MapFeatureProperties) => void
  /** Called with "minLng,minLat,maxLng,maxLat" after the view settles */
  onViewChange?: (bbox: string) => void
  /** Change the value to fit the map to the current features (or to the selected line) */
  fitKey?: string | number | null
  editing?: GeometryEditState | null
  loading?: boolean
  showPegs?: boolean
  children?: ReactNode
  height?: number | string
  ariaLabel?: string
  /** The cable data request failed: shown on the map, which itself stays usable */
  dataError?: unknown
  onRetryData?: () => void
  /** Shown when the loaded view holds no routes (e.g. "no cable routes in this area") */
  emptyHint?: string | null
  /** Stolen / missing parts, drawn as their own layer above the routes */
  incidents?: IncidentFeature[]
  /** Historical (pre-platform) dismantled parts, drawn as their own layer */
  historical?: HistoricalFeature[]
  selectedIncidentId?: number | null
  onSelectIncident?: (properties: IncidentFeatureProperties) => void
}

/** Keeps the latest value in a ref without writing to it during render. */
function useLatest<T>(value: T) {
  const ref = useRef(value)
  useEffect(() => {
    ref.current = value
  }, [value])
  return ref
}

const SIGNAL = '#E3B505'
const NAVY = '#1D3B53'

const toLatLngs = (geometry: Geometry): L.LatLngExpression[][] =>
  (geometry.type === 'LineString' ? [geometry.coordinates] : geometry.coordinates).map((line) => line.map(([lng, lat]) => [lat, lng] as L.LatLngTuple))

export function featureBounds(features: MapFeature[]): L.LatLngBounds | null {
  const bounds = L.latLngBounds([])
  features.forEach((f) => toLatLngs(f.geometry).forEach((line) => line.forEach((p) => bounds.extend(p))))
  return bounds.isValid() ? bounds : null
}

function bboxString(map: L.Map): string {
  const b = map.getBounds()
  const f = (n: number) => n.toFixed(5)
  return `${f(b.getWest())},${f(b.getSouth())},${f(b.getEast())},${f(b.getNorth())}`
}

function ViewWatcher({ onViewChange }: { onViewChange?: (bbox: string) => void }) {
  const timer = useRef<number | undefined>(undefined)
  const map = useMapEvents({
    moveend: () => {
      window.clearTimeout(timer.current)
      timer.current = window.setTimeout(() => onViewChange?.(bboxString(map)), 250)
    },
  })

  useEffect(() => {
    onViewChange?.(bboxString(map))
    return () => window.clearTimeout(timer.current)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  return null
}

/**
 * Deepest imagery level that actually exists around the viewed point, from the ArcGIS tilemap. Zooming beyond
 * it upscales those tiles instead of requesting empty ones ("Map data not yet available"). Rechecked only when
 * the view moves to another area; on any failure the configured level stays in force.
 */
function ImageryCoverage({ tilemapBase, from, to, onLevel }: { tilemapBase: string; from: number; to: number; onLevel: (level: number) => void }) {
  const map = useMap()
  const cache = useRef(new Map<string, boolean>())
  const area = useRef<string | null>(null)
  const timer = useRef<number | undefined>(undefined)
  const onLevelRef = useLatest(onLevel)

  const check = async (signal: AbortSignal) => {
    const { lat, lng } = map.getCenter()
    const region = tileAt(lat, lng, 12)
    const key = `${region.x}/${region.y}`
    if (area.current === key) return
    area.current = key

    for (let level = to; level >= from; level--) {
      const url = tilemapUrl(tilemapBase, lat, lng, level)
      let covered = cache.current.get(url)
      if (covered === undefined) {
        try {
          const response = await fetch(url, { signal })
          const body = (await response.json()) as { data?: number[] }
          covered = Array.isArray(body.data) && body.data.length > 0 && body.data.every((v) => v === 1)
          cache.current.set(url, covered)
        } catch {
          area.current = null // network or service problem: keep the configured level, try again on the next move
          return
        }
      }
      if (covered) {
        onLevelRef.current(level)
        return
      }
    }
    onLevelRef.current(from)
  }

  useEffect(() => {
    const controller = new AbortController()
    const schedule = () => {
      window.clearTimeout(timer.current)
      timer.current = window.setTimeout(() => void check(controller.signal), 300)
    }
    schedule()
    map.on('moveend', schedule)
    return () => {
      map.off('moveend', schedule)
      window.clearTimeout(timer.current)
      controller.abort()
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [map, tilemapBase, from, to])

  return null
}

/** Reports the base layer the user picks in the layers control. */
function BaseLayerWatcher({ layers, onChange }: { layers: BaseLayerDef[]; onChange: (key: BaseLayerKey) => void }) {
  useMapEvents({
    baselayerchange: (event) => {
      const layer = layers.find((l) => l.name === event.name)
      if (layer) onChange(layer.key)
    },
  })
  return null
}

/**
 * Cable routes as canvas polylines, coloured by the legend mode; selected line gets a signal-yellow halo.
 * On imagery every route also gets a white casing, otherwise dark status colours sink into the photo.
 */
function FeatureLayer({
  features, colorBy, selectedLineId, selectedSegmentId, onSelect, hiddenSegmentId, casing,
}: {
  features: MapFeature[]
  colorBy: ColorMode
  selectedLineId?: number | null
  selectedSegmentId?: number | null
  onSelect?: (p: MapFeatureProperties) => void
  hiddenSegmentId?: number | null
  casing?: boolean
}) {
  const map = useMap()
  const { colorOf } = useFeatureColor(colorBy)
  const renderer = useMemo(() => L.canvas({ padding: 0.5, tolerance: 6 }), [])
  const onSelectRef = useLatest(onSelect)

  useEffect(() => {
    const group = L.layerGroup()
    const visible = features.filter((f) => f.id !== hiddenSegmentId)

    // Halo first so it sits underneath the coloured line
    visible
      .filter((f) => f.properties.line_id === selectedLineId)
      .forEach((f) => {
        L.polyline(toLatLngs(f.geometry), {
          renderer, color: SIGNAL, weight: f.id === selectedSegmentId ? 14 : 11, opacity: 0.9, interactive: false,
        }).addTo(group)
      })

    if (casing) {
      visible.forEach((f) => {
        L.polyline(toLatLngs(f.geometry), {
          renderer, color: '#fff', weight: f.properties.line_id === selectedLineId ? 8 : 7, opacity: 0.85, lineCap: 'round', interactive: false,
        }).addTo(group)
      })
    }

    visible.forEach((feature) => {
      const p = feature.properties
      const selected = p.line_id === selectedLineId
      const line = L.polyline(toLatLngs(feature.geometry), {
        renderer,
        color: colorOf(p),
        weight: selected ? 5 : 4,
        opacity: selectedLineId && !selected ? 0.55 : 0.95,
        dashArray: p.is_demo ? '8 6' : undefined,
        lineCap: 'round',
      })
      line.bindTooltip(
        // The route is drawn once; several cables in the trench are stated, not drawn as extra lines
        `<strong>${escapeHtml(p.segment_code)}</strong><br/>${escapeHtml(p.line_name)}${
          p.parallel_cable_count > 1 ? `<br/>${p.parallel_cable_count} ta parallel kabel, ${escapeHtml(formatLength(p.physical_length_m))} kabel` : ''
        }${p.is_demo ? '<br/><em>DEMO geometriya</em>' : ''}`,
        { sticky: true, direction: 'top' },
      )
      line.on('click', () => onSelectRef.current?.(p))
      line.addTo(group)
    })

    group.addTo(map)
    return () => {
      group.remove()
    }
  }, [features, colorOf, selectedLineId, selectedSegmentId, hiddenSegmentId, casing, map, renderer])

  return null
}

/**
 * Stolen / missing parts in their own pane above the routes: a dark outline, the status pattern and a pin
 * with a glyph at the start (short parts stay findable when zoomed out). The routes themselves are untouched.
 */
/**
 * Dismantled before the platform: a muted dashed line over the part of the route it was taken from. The active
 * route is untouched, so a remaining parallel cable stays visible.
 */
function HistoricalLayer({ features }: { features: HistoricalFeature[] }) {
  const map = useMap()
  const statuses = useEnum('historical_dismantling_status')
  const renderer = useMemo(() => {
    if (!map.getPane('historical')) map.createPane('historical').style.zIndex = '440'
    return L.svg({ pane: 'historical' })
  }, [map])

  useEffect(() => {
    const group = L.layerGroup()
    features.forEach((f) => {
      const p = f.properties
      const line = L.polyline(toLatLngs(f.geometry), {
        renderer,
        pane: 'historical',
        color: HISTORICAL_COLOR,
        weight: 6,
        opacity: p.status === 'approved' ? 0.9 : 0.55,
        dashArray: '2 8',
        lineCap: 'round',
        className: 'historical-route',
      })
      line.bindTooltip(
        `<strong>${escapeHtml(p.number)}</strong> — tarixiy demontaj<br/>${escapeHtml(p.registry_number ?? '')}, ${escapeHtml(p.segment_code ?? '')}, ${escapeHtml(p.cable_name ?? '')}<br/>${
          p.physical_length_m ? `${escapeHtml(formatLength(p.physical_length_m))} kabel` : "uzunlik noma'lum"
        }, ${escapeHtml(statuses.label(p.status))}${p.is_demo ? '<br/><em>DEMO</em>' : ''}`,
        { sticky: true, direction: 'top' },
      )
      line.addTo(group)
    })
    group.addTo(map)
    return () => {
      group.remove()
    }
  }, [features, map, renderer, statuses])

  return null
}

function IncidentLayer({
  incidents, selectedId, onSelect,
}: {
  incidents: IncidentFeature[]
  selectedId?: number | null
  onSelect?: (p: IncidentFeatureProperties) => void
}) {
  const map = useMap()
  const statuses = useEnum('incident_status')
  const onSelectRef = useLatest(onSelect)
  const renderer = useMemo(() => {
    if (!map.getPane('incidents')) map.createPane('incidents').style.zIndex = '450'
    return L.canvas({ pane: 'incidents', padding: 0.5, tolerance: 6 })
  }, [map])

  useEffect(() => {
    const group = L.layerGroup()

    incidents.forEach((feature) => {
      const p = feature.properties
      const style = INCIDENT_STYLE[p.status]
      const selected = p.incident_id === selectedId
      const latlngs = toLatLngs(feature.geometry)
      const label = statuses.label(p.status)
      const select = (event: L.LeafletEvent) => {
        L.DomEvent.stopPropagation(event)
        onSelectRef.current?.(p)
      }

      L.polyline(latlngs, {
        renderer, color: selected ? SIGNAL : INCIDENT_OUTLINE, weight: style.weight + (selected ? 7 : 4), opacity: 0.9, interactive: false, lineCap: 'round',
      }).addTo(group)
      const line = L.polyline(latlngs, { renderer, color: style.color, weight: style.weight, dashArray: style.dashArray, lineCap: 'butt' })
      line.bindTooltip(
        `<strong>${escapeHtml(p.number)}</strong> — ${escapeHtml(label)}<br/>${escapeHtml(p.registry_number)}, ${escapeHtml(p.segment_code)}${p.is_demo ? '<br/><em>DEMO</em>' : ''}`,
        { sticky: true, direction: 'top' },
      )
      line.on('click', select)
      line.addTo(group)

      const start = latlngs[0]?.[0]
      if (start) {
        const pin = L.marker(start, {
          icon: L.divIcon({
            className: `incident-pin incident-pin--${p.status}${selected ? ' incident-pin--selected' : ''}`,
            html: `<span aria-hidden="true">${style.glyph}</span>`,
            iconSize: [22, 22],
          }),
          keyboard: true,
          title: `${p.number} — ${label}`,
          alt: `${p.number}: ${label}`,
          zIndexOffset: selected ? 1000 : 500,
        })
        pin.on('click', select)
        pin.addTo(group)
      }
    })

    group.addTo(map)
    return () => {
      group.remove()
    }
  }, [incidents, selectedId, statuses, map, renderer, onSelectRef])

  return null
}

/** Start / end route pegs, clustered when zoomed out. */
function PegLayer({ features, onSelect }: { features: MapFeature[]; onSelect?: (p: MapFeatureProperties) => void }) {
  const map = useMap()
  const onSelectRef = useLatest(onSelect)

  useEffect(() => {
    const cluster = L.markerClusterGroup({
      showCoverageOnHover: false,
      maxClusterRadius: 40,
      iconCreateFunction: (c) =>
        L.divIcon({ html: `<span>${c.getChildCount()}</span>`, className: 'marker-cluster-peg', iconSize: L.point(30, 30) }),
    })

    features.forEach((feature) => {
      const lines = toLatLngs(feature.geometry)
      const first = lines[0]?.[0]
      const lastLine = lines[lines.length - 1]
      const last = lastLine?.[lastLine.length - 1]
      const p = feature.properties
      ;[
        [first, 'route-peg', 'boshi'],
        [last, 'route-peg route-peg--end', 'oxiri'],
      ].forEach(([point, className, label]) => {
        if (!point) return
        const marker = L.marker(point as L.LatLngExpression, {
          icon: L.divIcon({ className: className as string, iconSize: [14, 14] }),
          keyboard: true,
          title: `${p.segment_code} — ${label}`,
          alt: `${p.segment_code} uchastka ${label}`,
        })
        marker.on('click', () => onSelectRef.current?.(p))
        cluster.addLayer(marker)
      })
    })

    map.addLayer(cluster)
    return () => {
      map.removeLayer(cluster)
    }
  }, [features, map])

  return null
}

function FitBounds({ features, selectedLineId, fitKey }: { features: MapFeature[]; selectedLineId?: number | null; fitKey?: string | number | null }) {
  const map = useMap()
  const featuresRef = useLatest(features)
  const selectedRef = useLatest(selectedLineId)

  // Only an explicit fitKey change moves the view; clicking a route on the map does not
  useEffect(() => {
    if (fitKey === undefined || fitKey === null) return
    const current = featuresRef.current
    const target = selectedRef.current ? current.filter((f) => f.properties.line_id === selectedRef.current) : current
    const bounds = featureBounds(target.length > 0 ? target : current)
    if (bounds) map.fitBounds(bounds, { padding: [40, 40], maxZoom: 16 })
  }, [fitKey, map, featuresRef, selectedRef])

  return null
}

/** Geoman-based editing of one segment's geometry (one or more polylines), drawn in `color`. */
function GeometryEditor({ editing, color }: { editing: GeometryEditState; color: string }) {
  const map = useMap()
  const groupRef = useRef<L.FeatureGroup | null>(null)
  const onChangeRef = useLatest(editing.onChange)
  const colorRef = useLatest(color)
  const drawLine = () =>
    map.pm.enableDraw('Line', { templineStyle: { color: colorRef.current }, hintlineStyle: { color: colorRef.current, dashArray: [5, 5] } })

  const emit = () => {
    const lines = (groupRef.current?.getLayers() ?? [])
      .filter((layer): layer is L.Polyline => layer instanceof L.Polyline)
      .map((layer) => (layer.getLatLngs() as L.LatLng[]).map((p) => [round(p.lng), round(p.lat)] as [number, number]))
      .filter((line) => line.length >= 2)

    onChangeRef.current(
      lines.length === 0 ? null : lines.length === 1 ? { type: 'LineString', coordinates: lines[0] } : { type: 'MultiLineString', coordinates: lines },
    )
  }

  // Build editable layers once per edited segment
  useEffect(() => {
    map.pm.setLang('uz' as Parameters<typeof map.pm.setLang>[0], GEOMAN_UZ, 'en')
    map.pm.setGlobalOptions({ allowSelfIntersection: true, snappable: true, snapDistance: 15 })
    const group = L.featureGroup().addTo(map)
    groupRef.current = group

    if (editing.geometry) {
      toLatLngs(editing.geometry).forEach((latlngs) => {
        const layer = L.polyline(latlngs, { color: colorRef.current, weight: 5 })
        group.addLayer(layer)
        layer.pm.enable({ allowSelfIntersection: true })
        layer.on('pm:edit pm:vertexremoved pm:vertexadded pm:markerdragend', emit)
      })
      const bounds = group.getBounds()
      if (bounds.isValid()) map.fitBounds(bounds, { padding: [60, 60], maxZoom: 17 })
    }

    const onCreate = (event: { layer: L.Layer }) => {
      const layer = event.layer as L.Polyline
      map.removeLayer(layer)
      layer.setStyle({ color: colorRef.current, weight: 5 })
      group.addLayer(layer)
      layer.pm.enable({ allowSelfIntersection: true })
      layer.on('pm:edit pm:vertexremoved pm:vertexadded pm:markerdragend', emit)
      emit()
    }
    map.on('pm:create', onCreate)

    if (!editing.geometry) drawLine()

    return () => {
      map.off('pm:create', onCreate)
      map.pm.disableDraw()
      group.eachLayer((layer) => (layer as L.Polyline).pm?.disable())
      group.remove()
      groupRef.current = null
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [editing.segmentId, map])

  useEffect(() => {
    if (editing.drawToken > 0) drawLine()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [editing.drawToken, map])

  // Switching between the scheme map and imagery mid-edit recolours the lines already drawn
  useEffect(() => {
    groupRef.current?.eachLayer((layer) => (layer as L.Polyline).setStyle({ color }))
  }, [color])

  return null
}

const round = (n: number) => Math.round(n * 1e7) / 1e7

const GEOMAN_UZ = {
  tooltips: {
    firstVertex: 'Trassa boshini belgilash uchun xaritaga bosing',
    continueLine: 'Davom ettirish uchun bosing',
    finishLine: 'Tugatish uchun oxirgi nuqtani yana bosing',
  },
} as const

function escapeHtml(value: string): string {
  return value.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]!)
}

export function CableMap({
  features, colorBy, selectedLineId, selectedSegmentId, onSelect, onViewChange, fitKey, editing, loading,
  showPegs = true, children, height = '100%', ariaLabel = 'Kabel trassalari xaritasi', incidents, selectedIncidentId, onSelectIncident,
  dataError, onRetryData, emptyHint, historical,
}: CableMapProps) {
  const { data: meta } = useMeta()
  // The user's last choice (remembered across pages); resolved against what the settings currently offer
  const [preferredBase, setPreferredBase] = useState(readBaseLayer)
  // Deepest imagery level found for the viewed area (null until known: the configured level applies)
  const [imageryLevel, setImageryLevel] = useState<number | null>(null)
  // Base tiles failing in a row since the last one that loaded
  const [tileFailures, setTileFailures] = useState(0)
  const { online } = useNetwork()
  const tileEvents = useMemo(() => ({ tileerror: () => setTileFailures((n) => n + 1), tileload: () => setTileFailures(0) }), [])

  if (!meta) {
    return (
      <Box h={height} style={{ display: 'grid', placeItems: 'center' }}>
        <Loader aria-label="Xarita yuklanmoqda" />
      </Box>
    )
  }

  const settings = meta.map
  const baseLayers = availableBaseLayers(settings)
  const base = resolveBaseLayer(preferredBase, baseLayers)
  const schemeNative = Math.min(settings.max_native_zoom, settings.max_zoom)
  const tilemapBase = settings.satellite_url ? arcgisTilemapBase(settings.satellite_url) : null
  const imageryNative = Math.min(imageryLevel ?? settings.satellite_max_native_zoom, settings.max_zoom)
  // Remounted when the native level changes: Leaflet reads maxNativeZoom only when a layer is added
  const imagery = settings.satellite_url ? (
    <TileLayer
      key={`imagery-${imageryNative}`}
      url={settings.satellite_url}
      attribution={settings.satellite_attribution ?? ''}
      maxZoom={settings.max_zoom}
      maxNativeZoom={imageryNative}
      eventHandlers={tileEvents}
    />
  ) : null
  const chooseBase = (key: BaseLayerKey) => {
    setPreferredBase(key)
    rememberBaseLayer(key)
    setTileFailures(0)
  }
  const tileHost = (() => {
    try {
      return new URL((base.imagery ? settings.satellite_url : settings.tile_url) ?? '').host
    } catch {
      return null
    }
  })()

  return (
    // isolation keeps Leaflet's internal z-indexes (400–1000) from covering the header, drawers and modals
    <Box pos="relative" h={height} role="region" aria-label={ariaLabel} style={{ isolation: 'isolate' }}>
      <MapContainer
        center={settings.default_center}
        zoom={settings.default_zoom}
        maxZoom={settings.max_zoom}
        preferCanvas
        style={{ height: '100%', width: '100%' }}
        keyboard
      >
        <LayersControl position="topright">
          <LayersControl.BaseLayer checked={base.key === 'scheme'} name="Xarita">
            <TileLayer url={settings.tile_url} attribution={settings.attribution} maxZoom={settings.max_zoom} maxNativeZoom={schemeNative} eventHandlers={tileEvents} />
          </LayersControl.BaseLayer>
          {baseLayers.some((l) => l.key === 'satellite') && (
            <LayersControl.BaseLayer checked={base.key === 'satellite'} name="Sun'iy yo'ldosh">
              {imagery}
            </LayersControl.BaseLayer>
          )}
          {baseLayers.some((l) => l.key === 'hybrid') && (
            <LayersControl.BaseLayer checked={base.key === 'hybrid'} name="Gibrid">
              <LayerGroup>
                {imagery}
                <TileLayer key={`labels-${imageryNative}`} url={settings.satellite_labels_url!} maxZoom={settings.max_zoom} maxNativeZoom={imageryNative} />
              </LayerGroup>
            </LayersControl.BaseLayer>
          )}
          {settings.wms_layers.map((layer) => (
            <LayersControl.Overlay key={layer.name} name={layer.name}>
              <WMSTileLayer
                url={layer.url}
                params={{ layers: layer.layers, format: layer.format ?? 'image/png', transparent: layer.transparent ?? true }}
                attribution={layer.attribution}
              />
            </LayersControl.Overlay>
          ))}
        </LayersControl>
        <BaseLayerWatcher layers={baseLayers} onChange={chooseBase} />
        {base.imagery && tilemapBase && (
          <ImageryCoverage tilemapBase={tilemapBase} from={Math.max(1, settings.satellite_max_native_zoom - 4)} to={settings.max_zoom} onLevel={setImageryLevel} />
        )}
        <ViewWatcher onViewChange={onViewChange} />
        <FeatureLayer
          features={features}
          colorBy={colorBy}
          selectedLineId={selectedLineId}
          selectedSegmentId={selectedSegmentId}
          onSelect={editing ? undefined : onSelect}
          hiddenSegmentId={editing && !editing.keepSegmentVisible ? editing.segmentId : undefined}
          casing={base.imagery}
        />
        {showPegs && !editing && <PegLayer features={features} onSelect={onSelect} />}
        {historical && historical.length > 0 && <HistoricalLayer features={historical} />}
        {incidents && incidents.length > 0 && (
          <IncidentLayer incidents={incidents} selectedId={selectedIncidentId} onSelect={editing ? undefined : onSelectIncident} />
        )}
        <FitBounds features={features} selectedLineId={selectedLineId} fitKey={fitKey} />
        {editing && <GeometryEditor key={editing.segmentId} editing={editing} color={base.imagery ? SIGNAL : NAVY} />}
      </MapContainer>
      {loading && (
        <Paper pos="absolute" top={10} left={56} px="xs" py={4} style={{ zIndex: 500 }} aria-live="polite">
          <Loader size="xs" />
        </Paper>
      )}
      {/* Each cause gets its own message; already loaded routes stay on the map */}
      <Stack pos="absolute" bottom={36} left="50%" w="min(460px, calc(100% - 20px))" gap={6} style={{ zIndex: 600, transform: 'translateX(-50%)' }} aria-live="polite">
        {!online ? (
          <Alert color="orange" variant="filled" icon={<IconWifiOff size={16} />} p="xs">
            <Text size="sm">Internet aloqasi yo'q: fon xarita yuklanmaydi. Oldin yuklangan trassalar ko'rinib turibdi.</Text>
          </Alert>
        ) : (
          tileFailures >= 4 && (
            <Alert color="orange" variant="filled" icon={<IconAlertTriangle size={16} />} p="xs">
              <Text size="sm">
                Fon xarita tile'lari yuklanmadi{tileHost ? ` (${tileHost})` : ''}. Boshqa asosiy qatlamni tanlang yoki keyinroq urinib ko'ring.
              </Text>
            </Alert>
          )
        )}
        {dataError != null && online && (
          <Alert color="red" icon={<IconAlertTriangle size={16} />} p="xs">
            <Text size="sm">
              Kabel trassalari yuklanmadi{dataError instanceof Error && dataError.message ? `: ${dataError.message}` : ''}. Fon xarita ishlayapti.
            </Text>
            {onRetryData && (
              <Button size="compact-xs" variant="light" color="red" mt={6} onClick={onRetryData}>
                Qayta urinish
              </Button>
            )}
          </Alert>
        )}
        {emptyHint && dataError == null && (
          <Paper px="sm" py={6} shadow="xs">
            <Text size="sm" c="dimmed">
              {emptyHint}
            </Text>
          </Paper>
        )}
      </Stack>
      {children}
    </Box>
  )
}
