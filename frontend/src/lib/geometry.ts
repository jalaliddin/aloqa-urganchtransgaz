import type { Geometry } from '@/api/types'

/** Rough client-side length for live feedback while drawing; the server computes the stored value. */
export function approxLength(geometry: Geometry): number {
  const lines = geometry.type === 'LineString' ? [geometry.coordinates] : geometry.coordinates
  const r = 6371008.8
  const rad = (d: number) => (d * Math.PI) / 180
  let total = 0
  lines.forEach((line) => {
    for (let i = 1; i < line.length; i++) {
      const [lng1, lat1] = line[i - 1]
      const [lng2, lat2] = line[i]
      const h = Math.sin(rad(lat2 - lat1) / 2) ** 2 + Math.cos(rad(lat1)) * Math.cos(rad(lat2)) * Math.sin(rad(lng2 - lng1) / 2) ** 2
      total += 2 * r * Math.asin(Math.min(1, Math.sqrt(h)))
    }
  })
  return total
}
