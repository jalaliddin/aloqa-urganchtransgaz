import { describe, expect, it } from 'vitest'
import { INCIDENT_MAP_STATUSES, INCIDENT_STYLE } from './incidentStyle'

describe('incident map styles', () => {
  it('shows open records only by default', () => {
    expect(INCIDENT_MAP_STATUSES).toEqual(['confirmed', 'suspected', 'shortage'])
  })

  it('tells statuses apart by pattern and glyph, not by colour alone', () => {
    const styles = Object.values(INCIDENT_STYLE)
    expect(new Set(styles.map((s) => s.dashArray ?? 'solid')).size).toBe(styles.length)
    expect(new Set(styles.map((s) => s.glyph)).size).toBe(styles.length)
    expect(INCIDENT_STYLE.confirmed.dashArray).toBeUndefined()
  })
})
