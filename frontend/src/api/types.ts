/** API resource shapes (mirrors backend/app/Http/Resources). Lengths are metres as decimal strings. */

export type Decimal = string

export interface Paginated<T> {
  data: T[]
  meta: { current_page: number; last_page: number; per_page: number; total: number }
}

export interface EnumOption {
  value: string
  label: string
  color: string
}

export interface MapSettings {
  tile_url: string
  attribution: string
  max_zoom: number
  default_center: [number, number]
  default_zoom: number
  /** null = satellite base layer switched off */
  satellite_url: string | null
  satellite_attribution: string | null
  satellite_max_native_zoom: number
  /** Deepest level the scheme tile server serves; closer levels upscale */
  max_native_zoom: number
  /** Place names over the imagery ("Gibrid"); null = no hybrid variant */
  satellite_labels_url: string | null
  wms_layers: WmsLayer[]
}

export interface WmsLayer {
  name: string
  url: string
  layers: string
  format?: string
  transparent?: boolean
  attribution?: string
}

/** Material dictionary entry (metals of the cable composition, cable and scrap for the warehouse). */
export interface MaterialTypeItem {
  id: number
  code: string
  name: string
  category: 'metal' | 'cable' | 'scrap' | 'other'
  /** Same values as the warehouse unit: kg | m | pcs */
  unit: string
  is_composition: boolean
  is_active: boolean
  sort_order?: number
  is_system?: boolean
  notes?: string | null
  in_use?: boolean
}

export interface Meta {
  enums: Record<string, EnumOption[]>
  material_types: MaterialTypeItem[]
  roles: { value: string; label: string }[]
  map: MapSettings
  tolerance: { length_m: number; length_percent: number; material_percent: number; metal_percent: number }
  documents: { max_kb: number; allowed_extensions: string[]; required: Record<string, string[]> }
}

export interface OrganizationBrief {
  id: number
  name: string
  short_name: string | null
}

export interface Organization extends OrganizationBrief {
  parent_id: number | null
  type: string
  code: string
  address: string | null
  is_active: boolean
  is_demo: boolean
}

export interface CurrentUser {
  id: number
  name: string
  email: string
  position: string | null
  organization_id: number | null
  organization: OrganizationBrief | null
  roles: { name: string; label: string }[]
  permissions: string[]
  can_view_all_organizations: boolean
  demo_data_present: boolean
}

export interface UserRow {
  id: number
  name: string
  email: string
  phone: string | null
  position: string | null
  is_active: boolean
  organization_id: number | null
  organization: OrganizationBrief | null
  roles: { name: string; label: string }[]
  last_login_at: string | null
}

export type Geometry =
  | { type: 'LineString'; coordinates: [number, number][] }
  | { type: 'MultiLineString'; coordinates: [number, number][][] }

export interface CableSegment {
  id: number
  cable_line_id: number
  organization_id: number
  sequence: number
  code: string
  name: string | null
  start_point: string | null
  end_point: string | null
  location_description: string | null
  laying_type: string
  depth_m: Decimal | null
  design_length_m: Decimal | null
  measured_length_m: Decimal | null
  geometry_length_m: Decimal | null
  geometry: Geometry | null
  geometry_source: string | null
  geometry_source_note: string | null
  geometry_updated_at: string | null
  technical_condition: string
  usage_status: string
  risk_level: string
  complexity_flags: string[]
  is_complex: boolean
  inspection_status: string
  dismantling_status: string
  notes: string | null
  /** Route metres: drawn once on the map */
  route_length_m: Decimal | null
  /** Cables laid side by side in the trench (1 = a single cable) */
  parallel_cable_count: number
  /** Cable metres = route × parallel cables (dismantling, warehouse, metal and cost use this) */
  physical_length_m: Decimal | null
  cables?: ParallelCable[]
  line?: { id: number; registry_number: string; name: string }
}

/** One of the cables laid in a segment's trench. */
export interface ParallelCable {
  id: number
  sequence: number
  name: string
  label: string | null
  /** null = the line's type */
  cable_type_id: number | null
  cable_type: { id: number; name: string } | null
  core_count: number | null
  /** Own values; null = follows the segment */
  technical_condition: string | null
  usage_status: string | null
  effective_technical_condition: string
  effective_usage_status: string
  dismantling_status: string
  notes: string | null
}

export interface CableLine {
  id: number
  registry_number: string
  cable_code: string | null
  name: string
  cable_type: string | null
  brand: string | null
  core_count: number | null
  laid_year: number | null
  laid_year_precision: string
  laid_year_label: string
  organization_id: number
  organization?: OrganizationBrief | null
  balance_holder_id: number
  balance_holder?: OrganizationBrief | null
  gas_pipeline_asset_id: number | null
  gas_pipeline?: { id: number; code: string; name: string } | null
  cable_type_id: number | null
  cable_type_ref?: { id: number; code: string; name: string; brand: string | null; is_active: boolean } | null
  object_name: string | null
  start_point: string | null
  end_point: string | null
  design_length_m: Decimal | null
  measured_length_m: Decimal | null
  /** Cable metres over all segments (route × parallel cables) */
  physical_length_m: Decimal | null
  inventory_number?: string | null
  initial_cost?: Decimal | null
  accumulated_depreciation?: Decimal | null
  residual_value?: Decimal | null
  technical_condition: string
  usage_status: string
  risk_level: string
  inspection_status: string
  dismantling_status: string
  has_geometry: boolean
  is_complex: boolean
  is_demo: boolean
  notes: string | null
  segments_count?: number
  segments?: CableSegment[]
  documents_missing?: string[]
  created_by?: string | null
  updated_by?: string | null
  created_at: string
  updated_at: string
  can?: { update: boolean; update_financial: boolean; delete: boolean; edit_geometry: boolean }
}

export interface GasPipeline {
  id: number
  organization_id: number
  organization: string | null
  code: string
  name: string
  diameter_mm: number | null
  length_m: Decimal | null
  description: string | null
  is_active: boolean
  is_demo: boolean
}

export interface DocumentItem {
  id: number
  type: string
  title: string
  number: string | null
  /** Organisation that issued the document (police, commission…) */
  issued_by: string | null
  document_date: string | null
  description: string | null
  original_name: string
  mime_type: string
  size_bytes: number
  sha256: string
  documentable_type: string
  documentable_id: number
  uploaded_by?: string | null
  created_at: string
  voided_at: string | null
  voided_by?: string | null
  void_reason: string | null
  download_url: string | null
  can_void: boolean
}

export interface InspectionItem {
  id: number
  cable_segment_id: number
  segment?: { id: number; code: string; name: string | null; location_description: string | null; line_name: string | null }
  inspected_on: string | null
  recorded_length_m: Decimal | null
  measured_length_m: Decimal | null
  length_difference_m: Decimal | null
  exceeds_tolerance: boolean
  difference_reason: string | null
  technical_condition: string | null
  usage_status: string | null
  usage_evidence: string | null
  risk_level: string | null
  complexity_flags: string[]
  laying_type: string | null
  depth_m: Decimal | null
  findings: string | null
  is_recorded: boolean
  recorded_at: string | null
  documents?: DocumentItem[]
}

export interface Inspection {
  id: number
  number: string
  organization_id: number
  organization?: string | null
  title: string
  description: string | null
  planned_start: string | null
  planned_end: string | null
  status: string
  is_demo: boolean
  items_count?: number
  recorded_items_count?: number
  members?: { id: number; user_id: number | null; full_name: string; position: string | null; role: string }[]
  items?: InspectionItem[]
  documents?: DocumentItem[]
  created_by?: string | null
  submitted_by?: string | null
  submitted_by_id: number | null
  submitted_at: string | null
  decided_by?: string | null
  decided_at: string | null
  decision_comment: string | null
  created_at: string
  can?: { manage: boolean; decide: boolean; attach: boolean }
}

export interface Approval {
  id: number
  type: string
  decision: string
  reference_number: string | null
  reference_date: string | null
  external_party: string | null
  comment: string | null
  document_id: number | null
  decided_by: string | null
  decided_at: string
  revoked_at: string | null
  revoked_by: string | null
  revoke_reason: string | null
}

export interface DismantlingEvent {
  id: number
  type: string
  from_status: string | null
  to_status: string | null
  occurred_at: string
  segment_code: string | null
  /** One of the segment's parallel cables */
  cable_id: number | null
  cable_name: string | null
  extracted_length_m: Decimal | null
  description: string | null
  user: string | null
}

export interface DismantlingOrder {
  id: number
  number: string
  organization_id: number
  organization?: string | null
  cable_line_id: number
  line?: { id: number; registry_number: string; name: string }
  work_plan_number: string | null
  order_number: string | null
  order_date: string | null
  brigade_name: string | null
  work_supervisor_id: number | null
  work_supervisor?: string | null
  work_supervisor_name: string | null
  planned_start: string | null
  planned_end: string | null
  actual_start: string | null
  actual_end: string | null
  planned_length_m: Decimal
  actual_length_m: Decimal
  difference_m: Decimal
  percent: number | null
  status: string
  allowed_transitions: string[]
  is_complex: boolean
  is_demo: boolean
  suspension_reason: string | null
  notes: string | null
  segments?: {
    id: number
    code: string
    name: string | null
    planned_length_m: Decimal | null
    route_length_m: Decimal | null
    parallel_cable_count: number
    /** Cables of this segment taken into the order */
    cables: { id: number; name: string; dismantling_status: string; extracted_length_m: Decimal }[]
    risk_level: string
    complexity_flags: string[]
    inspection_status: string
    dismantling_status: string
    has_geometry: boolean
  }[]
  approvals?: Approval[]
  events?: DismantlingEvent[]
  documents?: DocumentItem[]
  material_receipts?: { id: number; number: string; receipt_date: string; status: string }[]
  checks?: Record<string, string[]> & { required_approvals?: string[] }
  act_masses: {
    /** Per material in its own unit; a material not listed is unknown */
    items?: { material_type_id: number; code: string; name: string; unit: string; quantity: Decimal }[]
    document_id: number | null
    recorded_by?: string | null
    recorded_at: string | null
  }
  metal_balance?: OrderMetalBalance
  /** Only for users who may see expense amounts */
  expenses_summary?: ExpenseSummary
  created_by?: string | null
  created_by_id: number | null
  created_at: string
  can?: {
    update: boolean
    transition: boolean
    authorize: boolean
    record_safety: boolean
    record_specialist: boolean
    record_event: boolean
    attach: boolean
  }
}

export interface WarehouseTransaction {
  id: number
  type: string
  quantity: Decimal
  status: string
  document_number: string | null
  document_date: string | null
  counterparty: string | null
  reason: string | null
  created_by: string | null
  created_by_id: number
  decided_by: string | null
  decision_comment: string | null
  created_at: string
}

export interface MaterialItem {
  id: number
  material_type_id: number
  material_type: { id: number; code: string; name: string; unit: string } | null
  description: string | null
  unit: string
  handed_over_quantity: Decimal
  accepted_quantity: Decimal
  difference: Decimal
  balance: Decimal
  measured_on: string
  storage_location: string | null
  segment_code: string | null
  transactions: WarehouseTransaction[]
}

export interface Discrepancy {
  kind: 'item' | 'order'
  item_id?: number
  message: string
  expected: string
  actual: string
  difference: string
}

export interface MaterialReceipt {
  id: number
  number: string
  receipt_date: string
  organization_id: number
  organization?: string | null
  dismantling_order_id: number
  dismantling_order?: { id: number; number: string; status: string; actual_length_m: Decimal }
  warehouse_name: string
  handed_over_by?: string | null
  handed_over_by_id: number
  received_by?: string | null
  received_by_id: number
  status: string
  discrepancy_explanation: string | null
  discrepancy_decided_by?: string | null
  discrepancy_decided_at: string | null
  notes: string | null
  is_demo: boolean
  items?: MaterialItem[]
  discrepancies?: Discrepancy[]
  documents?: DocumentItem[]
  created_at: string
  can?: { decide: boolean; move: boolean; attach: boolean; approve_adjustment: boolean }
}

export interface AuditLogEntry {
  id: number
  user_id: number | null
  user_name: string | null
  organization_id: number | null
  event: string
  auditable_type: string | null
  auditable_id: number | null
  auditable_label: string | null
  old_values: Record<string, unknown> | null
  new_values: Record<string, unknown> | null
  reason: string | null
  ip_address: string | null
  user_agent: string | null
  method: string | null
  url: string | null
  created_at: string
}

export interface AlertItem {
  id: number
  organization_id: number | null
  organization?: string | null
  type: string
  severity: string
  status: string
  subject_type: string | null
  subject_id: number | null
  title: string
  message: string
  data: Record<string, unknown> | null
  triggered_by?: string | null
  resolved_by?: string | null
  resolved_at: string | null
  resolution_note: string | null
  created_at: string
  updated_at: string
  can_resolve: boolean
}

export interface DashboardData {
  has_demo_data: boolean
  kpis: {
    lines_count: number
    segments_count: number
    total_length_m: Decimal
    /** Route km of the registry (map length) */
    route_length_m: Decimal
    /** Cable-km: route × parallel cables */
    physical_length_m: Decimal
    inventoried_length_m: Decimal
    planned_dismantling_length_m: Decimal
    dismantled_length_m: Decimal
    dismantling_percent: number | null
    materials_received: { unit: string; quantity: Decimal }[]
    segments_requiring_inspection: number
    incomplete_documents: number
    incomplete_documents_breakdown: Record<string, number>
    hazardous_segments: number
    segments_without_geometry: number
    open_alerts: number
  }
  /** One row per composition material, in its own unit */
  metals: {
    material_type_id: number
    code: string
    name: string
    unit: string
    theoretical: Decimal
    theoretical_complete: boolean
    unknown_segments: number
    act: Decimal
    warehouse: Decimal
  }[]
  /** Remaining-cable ledger over the user's segments (cable metres) */
  balance: {
    historical_m: Decimal
    other_m: Decimal
    platform_m: Decimal
    theft_m: Decimal
    remaining_m: Decimal
    remaining_complete: boolean
    uncertain_m: Decimal
    pending_historical_count: number
  }
  /** null without permission to see estimate amounts */
  estimates: { active_count: number; approved_count: number; approved_cost_known: Decimal; approved_cost_complete: boolean; currency: string } | null
  /** Stolen / missing cable — separate from dismantled and received figures */
  incidents: Record<'confirmed' | 'suspected' | 'shortage', { count: number; length_m: Decimal }> & { without_basis: number }
  by_organization: {
    organization_id: number
    name: string
    is_demo: boolean
    lines_count: number
    total_length_m: Decimal
    physical_length_m: Decimal
    inventoried_length_m: Decimal
    planned_length_m: Decimal
    dismantled_length_m: Decimal
    inventory_percent: number | null
    dismantling_percent: number | null
  }[]
  by_cable_type: CableTypeRow[]
  status_distribution: { status: string; segments: number; length_m: Decimal }[]
  monthly_dismantling: { month: string; length_m: Decimal }[]
}

/** Registry figures for one cable type ("none" key = lines without a type). */
export interface CableTypeRow {
  key: string
  cable_type_id: number | null
  code: string | null
  name: string
  brand: string | null
  is_active: boolean | null
  is_demo: boolean
  lines_count: number
  segments_count: number
  total_length_m: Decimal
  share_percent: number | null
  inventoried_length_m: Decimal
  inventory_percent: number | null
  planned_length_m: Decimal
  dismantled_length_m: Decimal
  dismantling_percent: number | null
}

export interface ReportColumn {
  key: string
  label: string
  type: string
  unit?: string
}

export interface ReportDefinition {
  key: string
  title: string
  columns: ReportColumn[]
  status_filter: string | null
  date_label: string | null
  extra_filters?: ('dismantling_order_id' | 'cable_type_id' | 'cable_segment_id' | 'category_id')[]
}

export interface MapFeatureProperties {
  segment_id: number
  segment_code: string
  segment_name: string | null
  line_id: number
  registry_number: string
  cable_code: string | null
  line_name: string
  organization: string | null
  gas_pipeline: string | null
  laid_year: string
  location_description: string | null
  laying_type: string
  technical_condition: string
  usage_status: string
  risk_level: string
  complexity_flags: string[]
  inspection_status: string
  dismantling_status: string
  design_length_m: Decimal | null
  measured_length_m: Decimal | null
  geometry_length_m: Decimal | null
  geometry_source: string | null
  parallel_cable_count: number
  physical_length_m: Decimal | null
  is_demo: boolean
}

export interface MapFeature {
  type: 'Feature'
  id: number
  geometry: Geometry
  properties: MapFeatureProperties
}

export interface MapFeatureCollection {
  type: 'FeatureCollection'
  features: MapFeature[]
}

// ── Material content (dynamic dictionary) ────────────────────────────────────
// Quantities are decimal strings in the material's own unit (kg, m, pcs); per metre of cable in a
// composition. null always means "unknown" — never 0 (0 is a checked "none").

export type CompositionScope = 'cable_type' | 'cable_line' | 'cable_segment' | 'parallel_cable'

export interface CompositionItem {
  material_type_id: number
  code: string
  name: string
  unit: string
  quantity_per_m: Decimal | null
  note: string | null
}

export interface MetalComposition {
  id: number
  scope_type: CompositionScope
  scope_id: number
  scope_label: string | null
  /** Materials restated at this level; a material not listed is inherited from the less specific level */
  items: CompositionItem[]
  effective_from: string | null
  source_type: string
  source_reference: string
  document_id: number | null
  document_title?: string | null
  note: string | null
  status: string
  entered_by?: string | null
  entered_by_id: number
  entered_at: string
  decided_by?: string | null
  decided_at: string | null
  decision_comment: string | null
  superseded_at: string | null
  is_demo: boolean
  can_decide: boolean
}

export interface CableTypeItem {
  id: number
  code: string
  name: string
  brand: string | null
  core_count: number | null
  description: string | null
  is_active: boolean
  is_demo: boolean
  lines_count?: number
  /** Usage within the viewer's organisations (list endpoint only) */
  stats?: Pick<CableTypeRow, 'segments_count' | 'total_length_m' | 'share_percent' | 'planned_length_m' | 'dismantled_length_m' | 'dismantling_percent'>
  pending_count?: number
  current_composition?: MetalComposition | null
  compositions?: MetalComposition[]
}

export interface MaterialRef {
  material_type_id: number
  code: string
  name: string
  unit: string
}

/** One material of one cable (or a segment's sum over its cables). */
export interface MaterialQuantity extends MaterialRef {
  quantity_per_m: Decimal | null
  theoretical: Decimal | null
  known: boolean
  scope: CompositionScope | null
  composition_id: number | null
  /** Segment level: cables have different values per metre */
  mixed?: boolean
  known_part?: Decimal
}

export interface CableMetalRow {
  cable_id: number
  name: string
  length_m: Decimal | null
  complete: boolean
  materials: Record<string, MaterialQuantity>
}

export interface SegmentMetalRow {
  segment_id: number
  code: string
  /** Route metres */
  length_m: Decimal | null
  parallel_cable_count: number
  physical_length_m: Decimal | null
  complete: boolean
  materials: Record<string, MaterialQuantity>
  cables: CableMetalRow[]
}

export interface MaterialTotals extends MaterialRef {
  known: Decimal
  complete: boolean
  unknown_segments: string[]
}

export interface MetalCalculationEntry {
  id: number
  segment_code: string | null
  trigger: string
  composition_id: number | null
  length_m: Decimal | null
  materials: Record<string, { material_type_id: number; unit: string; quantity_per_m: Decimal | null; theoretical: Decimal | null }>
  is_complete: boolean
  details: Record<string, unknown> | null
  calculated_by: string | null
  created_at: string
}

export interface LineMetalContent {
  cable_type: { id: number; name: string; code: string } | null
  segments: SegmentMetalRow[]
  totals: Record<string, MaterialTotals>
  complete: boolean
  materials: { id: number; code: string; name: string; unit: string }[]
  versions: MetalComposition[]
  history: MetalCalculationEntry[]
  can: { submit: boolean }
}

export interface QuantityDifference {
  value: Decimal | null
  percent: number | null
  exceeds: boolean | null
}

export interface BalanceMaterial extends MaterialRef {
  theoretical_planned: Decimal | null
  theoretical: Decimal | null
  theoretical_known_part: Decimal
  theoretical_complete: boolean
  act: Decimal | null
  warehouse: Decimal | null
  act_vs_theoretical: QuantityDifference
  warehouse_vs_act: QuantityDifference
  warehouse_vs_theoretical: QuantityDifference
}

export interface OrderMetalBalance {
  extracted_length_m: Decimal
  unassigned_length_m: Decimal
  tolerance_percent: number
  act_recorded_at: string | null
  materials: Record<string, BalanceMaterial>
}

// ── Dismantling expenses ─────────────────────────────────────────────────────
// Money is a decimal string in the installation's currency (UZS). Kept apart from metal values.

export type ExpenseStatus = 'draft' | 'in_review' | 'approved' | 'cancelled'
export type AllocationMethod = 'direct' | 'proportional' | 'manual'

export interface ExpenseCategory {
  id: number
  code: string
  name: string
  default_unit_id: number | null
  default_unit: string | null
  /** Allowed units; empty = any active unit */
  unit_ids: number[]
  is_active: boolean
  is_system: boolean
  sort_order: number
  notes: string | null
}

export interface MeasurementUnit {
  id: number
  code: string
  name: string
  is_active: boolean
  sort_order: number
}

export interface ExpenseAllocation {
  cable_segment_id: number
  segment_code: string | null
  parallel_cable_instance_id: number | null
  share_percent: Decimal
  amount: Decimal
  basis_length_m: Decimal | null
}

export interface DismantlingExpense {
  id: number
  number: string
  organization_id: number
  dismantling_order_id: number
  order_number?: string | null
  category?: { id: number; code: string; name: string }
  category_id: number
  description: string
  unit?: { id: number; code: string; name: string }
  unit_id: number
  quantity: Decimal
  unit_price: Decimal
  currency: string
  /** quantity × unit price, computed by the server */
  amount: Decimal
  expense_date: string
  cable_segment_id: number | null
  segment_code?: string | null
  parallel_cable_instance_id: number | null
  allocation_method: AllocationMethod
  allocations?: ExpenseAllocation[]
  responsible_person: string | null
  note: string | null
  status: ExpenseStatus
  corrects_expense_id: number | null
  corrects_number?: string | null
  corrections?: { id: number; number: string; status: ExpenseStatus; amount: Decimal }[]
  documents_count?: number
  created_by?: string | null
  submitted_by?: string | null
  submitted_at: string | null
  approved_by?: string | null
  approved_at: string | null
  cancelled_by?: string | null
  cancelled_at: string | null
  cancel_reason: string | null
  created_at: string
  can?: { update: boolean; submit: boolean; approve: boolean; cancel: boolean; correct: boolean; attach_documents: boolean }
}

export interface ExpenseSummary {
  currency: string
  approved_total: Decimal
  pending_total: Decimal
  pending_count: number
  by_category: { category_id: number; code: string; name: string; amount: Decimal }[]
  allocated_total: Decimal
  unallocated_total: Decimal
  dismantled_length_m: Decimal
  /** null = "hisoblab bo'lmaydi" (no dismantled length yet) — never 0 */
  cost_per_cable_m: Decimal | null
}

export interface ExpenseList {
  data: DismantlingExpense[]
  summary: ExpenseSummary
  can: { create: boolean }
}

/** Stolen / missing cable part — never counted as dismantled or received material. */
export type IncidentStatus = 'shortage' | 'suspected' | 'confirmed' | 'dismissed'

export interface IncidentMetal {
  length_m: Decimal | null
  complete: boolean
  materials: Record<string, MaterialRef & { quantity_per_m: Decimal | null; theoretical: Decimal | null; known: boolean }>
}

export interface IncidentReview {
  id: number
  decision: 'confirm' | 'dismiss' | 'return'
  status_before: IncidentStatus
  status_after: IncidentStatus
  comment: string | null
  decided_by: string | null
  decided_at: string
}

export interface CableIncident {
  id: number
  number: string
  status: IncidentStatus
  verification_status: 'pending' | 'verified' | 'returned'
  detected_on: string
  start_point: string | null
  end_point: string | null
  length_m: Decimal
  description: string | null
  organization_id: number
  organization?: { id: number; name: string; short_name: string | null }
  cable_line_id: number
  line?: { id: number; registry_number: string; name: string }
  cable_segment_id: number
  segment?: {
    id: number
    code: string
    name: string | null
    book_length_m: Decimal | null
    has_geometry: boolean
    parallel_cable_count: number
    physical_length_m: Decimal | null
    cables: { id: number; name: string }[]
  }
  /** One of the parallel cables, or null when not known which one */
  parallel_cable_instance_id: number | null
  cable_name?: string | null
  /** Type recorded with the incident */
  cable_type?: { id: number; name: string; brand: string | null } | null
  has_geometry: boolean
  geometry?: Geometry | null
  geometry_length_m: Decimal | null
  geometry_source: string | null
  geometry_source_note: string | null
  responsible_user_id: number
  responsible?: string | null
  created_by?: string | null
  verified_by?: string | null
  verified_at: string | null
  documents_count?: number
  basis_documents_count?: number
  reviews?: IncidentReview[]
  metal?: IncidentMetal
  is_demo: boolean
  created_at: string
  can: { update: boolean; verify: boolean; attach_documents: boolean }
}

export interface IncidentSummaryRow {
  status: IncidentStatus
  count: number
  length_m: Decimal
  without_basis: number
  /** known is null when no part of this status has a known composition */
  materials: Record<string, { material_type_id: number; name: string; unit: string; known: Decimal | null; complete: boolean }>
}

export interface IncidentFeatureProperties {
  incident_id: number
  number: string
  status: IncidentStatus
  verification_status: string
  detected_on: string
  length_m: Decimal
  line_id: number
  registry_number: string
  line_name: string
  segment_code: string
  organization: string | null
  documents_count: number
  basis_documents_count: number
  is_demo: boolean
}

export interface IncidentFeature {
  type: 'Feature'
  id: number
  geometry: Geometry
  properties: IncidentFeatureProperties
}

// ── v4: remaining-cable ledger, historical dismantling, estimates ─────────────
// All lengths are cable metres unless named route_m (route metres of the map).

export interface CableBalanceRow {
  cable_id: number
  cable_name: string
  segment_id: number
  segment_code: string
  dismantling_status: string
  /** Recorded length of this cable (its route); null = not known */
  baseline_m: Decimal | null
  historical_m: Decimal
  other_m: Decimal
  platform_m: Decimal
  theft_m: Decimal
  present_m: Decimal | null
  remaining_m: Decimal | null
  uncertain_m: Decimal
  overrun_m: Decimal
  pending_historical_m: Decimal
  pending_historical_count: number
  unconfirmed_incidents_m: Decimal
  left_in_place: boolean
}

export interface SegmentBalance extends Omit<CableBalanceRow, 'cable_id' | 'cable_name' | 'dismantling_status' | 'left_in_place'> {
  route_m: Decimal | null
  parallel_cable_count: number
  unassigned_m: Decimal
  cables: CableBalanceRow[]
}

export interface LineBalance {
  segments: SegmentBalance[]
  totals: Omit<SegmentBalance, 'segment_id' | 'segment_code' | 'cables' | 'parallel_cable_count'> & {
    cable_count: number
    known_baseline_m: Decimal
    known_remaining_m: Decimal
    unknown_length_count: number
  }
}

export interface HistoricalDismantling {
  id: number
  number: string
  organization_id: number
  organization?: string | null
  cable_line_id: number
  line?: { id: number; registry_number: string; name: string }
  cable_segment_id: number
  segment?: { id: number; code: string; parallel_cable_count: number; has_geometry: boolean }
  parallel_cable_instance_id: number
  cable_name?: string | null
  kind: 'dismantled' | 'other_reduction'
  status: 'documents_incomplete' | 'pending_approval' | 'approved' | 'rejected'
  dismantled_on: string | null
  date_precision: 'exact' | 'month' | 'year' | 'unknown'
  from_m: Decimal | null
  to_m: Decimal | null
  route_length_m: Decimal | null
  /** null = not known (never reduces the balance) */
  physical_length_m: Decimal | null
  start_point: string | null
  end_point: string | null
  has_geometry: boolean
  geometry?: Geometry | null
  cable_type_id: number | null
  cable_type?: string | null
  executor: string | null
  information_source: string | null
  act_number: string | null
  act_date: string | null
  order_number: string | null
  order_date: string | null
  warehouse_document: string | null
  notes: string | null
  review_flags: { type: string; message: string; with?: string }[]
  review_resolution: string | null
  import_batch_id: number | null
  import_row: number | null
  documents_count?: number
  created_by?: string | null
  created_by_id: number | null
  approved_by?: string | null
  approved_at: string | null
  rejected_by?: string | null
  rejected_at: string | null
  reject_reason: string | null
  is_demo: boolean
  created_at: string
  can?: { update: boolean; approve: boolean; reject: boolean; revise: boolean; attach_documents: boolean }
}

export interface HistoricalImportReport {
  batch_id: number | null
  total: number
  accepted: number
  rejected: number
  review: number
  rows: { row: number; status: 'accepted' | 'rejected' | 'review'; messages: string[]; record_id: number | null; number?: string }[]
}

export interface HistoricalFeature {
  type: 'Feature'
  id: number
  geometry: Geometry
  properties: {
    historical_id: number
    number: string
    status: HistoricalDismantling['status']
    kind: HistoricalDismantling['kind']
    line_id: number
    registry_number: string | null
    segment_code: string | null
    cable_name: string | null
    physical_length_m: Decimal | null
    dismantled_on: string | null
    date_precision: HistoricalDismantling['date_precision']
    is_demo: boolean
  }
}

export type EstimateStatus = 'draft' | 'in_review' | 'approved' | 'returned' | 'superseded'

export interface EstimateBrief {
  id: number
  number: string
  title: string
  variant_label: string | null
  organization_id: number | null
  organization: string
  version_no: number | null
  status: EstimateStatus | null
  remaining_m: Decimal | null
  route_m: Decimal | null
  /** null while any line has no price ("narx kiritilmagan") */
  cost_total: Decimal | null
  cost_known_part: Decimal | null
  cost_complete: boolean
  cost_per_cable_m: Decimal | null
  warnings_count: number
  created_by: string | null
  is_demo: boolean
  updated_at: string | null
}

export interface EstimateTotals {
  segments_count: number
  cable_count: number
  route_m: Decimal | null
  /** Route that still has cable to take out (norms per route metre apply to it); absent in older snapshots */
  work_route_m?: Decimal | null
  baseline_m: Decimal | null
  historical_m: Decimal
  other_m: Decimal
  platform_m: Decimal
  theft_m: Decimal
  present_m: Decimal | null
  remaining_m: Decimal | null
  uncertain_m: Decimal
  known_remaining_m: Decimal
  pending_historical_count: number
  left_in_place_count: number
}

export interface EstimateLine {
  id: number
  category_id: number
  category: string | null
  description: string
  unit_id: number
  unit: string | null
  quantity_method: 'manual' | 'per_physical_metre' | 'per_route_metre'
  norm_value: Decimal | null
  norm_source: string | null
  quantity: Decimal | null
  /** Remaining cable-m a hand-entered quantity was entered for */
  quantity_scope_m: Decimal | null
  /** The volume changed since the quantity was entered: someone has to look at it again */
  needs_review: boolean
  /** null = "narx kiritilmagan" */
  unit_price: Decimal | null
  price_source: string | null
  price_date: string | null
  amount: Decimal | null
  basis: string | null
  formula: string
  responsible_organization_id: number | null
  responsible_organization: string | null
  note: string | null
  sort_order: number
}

export interface RecoveryRow {
  id: number
  material_type_id: number
  code: string
  name: string
  unit: string
  theoretical_quantity: Decimal | null
  theoretical_known_part: Decimal | null
  expected_recovery_percent: Decimal | null
  expected_warehouse_quantity: Decimal | null
  unit_price: Decimal | null
  price_currency: string | null
  price_source: string | null
  price_date: string | null
  value: Decimal | null
  note: string | null
}

export interface EstimateSummary {
  currency: string
  remaining_m: Decimal | null
  by_category: { category_id: number; code: string; name: string; amount: Decimal | null; known_part: Decimal; complete: boolean; unpriced_lines: number; per_cable_m: Decimal | null }[]
  cost_total: Decimal | null
  cost_known_part: Decimal
  cost_complete: boolean
  unpriced_lines: number
  cost_per_cable_m: Decimal | null
  recovery_value_total: Decimal | null
  recovery_value_known_part: Decimal
  recovery_value_complete: boolean
  /** The whole cable and the metals inside it are both valued (same material twice) */
  recovery_double_valued?: boolean
  net_result: Decimal | null
  net_result_reason: string | null
}

export interface EstimateSnapshotCable {
  cable_id: number
  cable_name: string
  segment_code: string
  line_registry_number: string | null
  cable_type: string | null
  route_m: Decimal | null
  baseline_m: Decimal | null
  historical_m: Decimal
  other_m: Decimal
  platform_m: Decimal
  theft_m: Decimal
  present_m: Decimal | null
  remaining_m: Decimal | null
  uncertain_m: Decimal
  left_in_place: boolean
  per_metre: Record<string, Decimal | null>
}

export interface EstimateDetail extends EstimateBrief {
  description: string | null
  variance_notes: Record<string, string>
  orders: { id: number; number: string; status: string }[]
  versions: { id: number; version_no: number; status: EstimateStatus; approved_at: string | null }[]
  version: {
    id: number
    version_no: number
    status: EstimateStatus
    currency: string
    notes: string | null
    selection: { organization_ids: number[]; line_ids: number[]; segment_ids: number[]; cable_ids: number[] }
    selection_labels: { organizations: string[]; lines: string[]; segments: string[]; cables: string[] }
    snapshot: {
      calculated_at: string
      totals: EstimateTotals
      cables: EstimateSnapshotCable[]
      materials: Record<string, { name: string; unit: string; theoretical: Decimal | null; known_part: Decimal; complete: boolean; unknown_cables: string[] }>
      formulas: Record<string, string>
      warnings: { level: 'warning' | 'info'; message: string }[]
    } | null
    calculated_at: string | null
    lines: EstimateLine[]
    recovery: RecoveryRow[]
    summary: EstimateSummary
    prepared_by: string | null
    created_at: string | null
    submitted_at: string | null
    technical_checked_by: string | null
    technical_checked_at: string | null
    technical_comment: string | null
    prices_checked_by: string | null
    prices_checked_at: string | null
    prices_comment: string | null
    approved_by: string | null
    approved_at: string | null
    approval_comment: string | null
    returned_by: string | null
    returned_at: string | null
    return_reason: string | null
  }
  can: {
    update: boolean
    submit: boolean
    check_technical: boolean
    check_prices: boolean
    approve: boolean
    return: boolean
    new_version: boolean
    variant: boolean
    link_orders: boolean
    export: boolean
  }
}

export interface PlanFactRow {
  key: string
  label: string
  type: 'money' | 'length'
  plan: Decimal | null
  fact: Decimal | null
  difference: Decimal | null
  percent: number | null
  note: string | null
}

export interface PlanVsFact {
  version_no: number
  version_status: EstimateStatus
  orders: { id: number; number: string; status: string }[]
  costs: PlanFactRow[]
  length: PlanFactRow
  materials: { key: string; label: string; unit: string; expected: Decimal | null; expected_warehouse: Decimal | null; act: Decimal; warehouse: Decimal; difference: Decimal | null; note: string | null }[]
}

export interface EstimateComparison {
  id: number
  number: string
  title: string
  variant_label: string | null
  version_no: number
  status: EstimateStatus
  totals: EstimateTotals
  summary: EstimateSummary
  feasibility: {
    own_verdict: FeasibilityVerdict
    own_verdict_label: string
    value_per_m: Decimal | null
    value_complete: boolean
    cost_per_m: Decimal | null
    net_per_m: Decimal | null
    variants: Pick<FeasibilityVariant, 'key' | 'label' | 'net_lo' | 'net_hi' | 'net_exact' | 'verdict' | 'verdict_label'>[]
    recommended: FeasibilityVariant['key'] | null
    exchange_answer: FeasibilityAnalysis['exchange']['answer']
    exchange_answer_label: string
  }
  materials: { code: string; name: string; unit: string; theoretical: Decimal | null }[]
}

// ── Does dismantling pay off (feasibility of an estimate version) ────────────
// Money as decimal strings; a *_lo / *_hi pair is a range when parts are unknown (hi null = no upper bound).

export type FeasibilityVerdict = 'profitable' | 'marginal' | 'unprofitable' | 'indeterminate' | 'not_entered' | 'baseline'

export interface FeasibilityInputs {
  value_basis: 'metals' | 'cable_whole'
  margin_percent: string
  contractor_price_per_m: string | null
  contractor_price_source: string | null
  contractor_supervision_cost: string | null
  exchange_commission_percent: string | null
  exchange_own_costs: string | null
  exchange_buyer_cost_per_m: string | null
  exchange_buyer_margin_percent: string | null
  leave_annual_cost: string | null
  leave_years: number | string | null
  note: string | null
}

export interface FeasibilityVariant {
  key: 'own' | 'contractor' | 'exchange' | 'leave'
  label: string
  description: string
  income_lo: Decimal | null
  income_hi: Decimal | null
  cost_lo: Decimal | null
  cost_hi: Decimal | null
  net_lo: Decimal | null
  net_hi: Decimal | null
  net_exact: boolean
  net_per_m_lo: Decimal | null
  net_per_m_hi: Decimal | null
  coverage_percent: number | null
  verdict: FeasibilityVerdict
  verdict_label: string
  notes: string[]
  start_price?: Decimal | null
  start_price_per_m?: Decimal | null
  /** false: unknown materials left out — the starting price is a safe lower figure */
  start_price_exact?: boolean
  max_price_lo?: Decimal | null
  buyer_cost_lo?: Decimal | null
}

export interface FeasibilityMaterial {
  material_type_id: number
  code: string
  name: string
  unit: string
  quantity_per_m: Decimal | null
  recovery_percent: Decimal
  recovery_assumed: boolean
  price: Decimal | null
  price_source: string | null
  price_date: string | null
  value: Decimal | null
  value_per_m: Decimal | null
  complete: boolean
  theoretical: Decimal | null
  cost_share_percent: number | null
}

export interface FeasibilityCheck {
  key: string
  label: string
  status: 'ok' | 'warning' | 'blocker' | 'info'
  detail: string
}

export interface FeasibilitySegment {
  segment_code: string
  line: string | null
  cable_count: number
  remaining_m: Decimal | null
  value: Decimal | null
  value_known_part: Decimal
  value_per_m: Decimal | null
  cost: Decimal | null
  net: Decimal | null
  /** Net with the unknown part left out: the net is at least this */
  net_lo: Decimal | null
  verdict: FeasibilityVerdict
  verdict_label: string
  is_complex: boolean
  risk_level: string | null
  left_in_place: boolean
}

export interface FeasibilityAnalysis {
  inputs: FeasibilityInputs
  currency: string
  remaining_m: Decimal | null
  route_m: Decimal | null
  cable_count: number
  value_basis: 'metals' | 'cable_whole'
  per_metre: {
    value_lo: Decimal | null
    value_complete: boolean
    cost_lo: Decimal | null
    cost_complete: boolean
    net: Decimal | null
    /** Net with the unknown materials left out: the real net is at least this */
    net_lo: Decimal | null
    coverage_percent: number | null
    alternative: { basis: 'metals' | 'cable_whole'; value_lo: Decimal; complete: boolean; per_m: Decimal | null } | null
  }
  materials: FeasibilityMaterial[]
  costs: { name: string; amount: Decimal | null; known_part: Decimal; complete: boolean; per_m: Decimal | null; share_percent: number | null }[]
  missing: string[]
  variants: FeasibilityVariant[]
  recommended: FeasibilityVariant['key'] | null
  recommendation: string
  break_even: {
    value_per_m: Decimal
    cost_per_m: Decimal
    max_cost_per_m: Decimal
    price_change_percent: number | null
    recovery_percent: number | null
    remaining_m: Decimal
    /** false: computed from the known materials only — the real break-even is better */
    value_complete: boolean
  } | null
  sensitivity: {
    cost_steps: number[]
    rows: { price_change: number; cells: { net: Decimal; verdict: FeasibilityVerdict }[] }[]
    value_complete: boolean
  } | null
  exchange: {
    answer: 'yes' | 'conditional' | 'no' | 'unknown'
    answer_label: string
    text: string
    start_price: Decimal | null
    start_price_per_m: Decimal | null
    start_price_exact: boolean
    max_price: Decimal | null
    lot_metal_kg: Decimal | null
    lot_metal_complete: boolean
    checklist: FeasibilityCheck[]
    disclaimer: string
  }
  segments: FeasibilitySegment[]
  assumptions: string[]
  own_verdict: FeasibilityVerdict
  own_verdict_label: string
  conclusions: string[]
}

export interface MaterialPriceRow {
  id: number
  material_type_id: number
  /** null — company-wide price entered centrally; otherwise the price of that MGQB */
  organization_id: number | null
  organization: string | null
  price: Decimal
  currency: string
  valid_from: string
  source: string
  note: string | null
  created_by: string | null
  created_at: string
  is_demo: boolean
  material?: string
  unit?: string
}

export interface MaterialPriceList {
  data: {
    material_type_id: number
    code: string
    name: string
    unit: string
    category: string
    /** The price that applies to the selected organization: its own, otherwise the company-wide one */
    current: MaterialPriceRow | null
    company: MaterialPriceRow | null
  }[]
  history: MaterialPriceRow[]
  currency: string
  /** null — the company-wide list (central office only) */
  selected_organization_id: number | null
  organizations: { id: number; name: string }[]
  can: { view_all: boolean; manage: boolean; manage_company: boolean }
}

// ── Commission protocol (bayonnoma) and the order (buyruq) generated from it ──
// A protocol is drafted from a version's feasibility analysis and frozen when signed; an order is drafted only from a
// signed protocol and gets its number when the signed paper is registered.

export type EstimateProtocolStatus = 'draft' | 'signed' | 'cancelled'
export type EstimateDirectiveStatus = 'draft' | 'issued' | 'cancelled'
export type CommissionRole = 'chair' | 'member' | 'secretary'

export interface CommissionMember {
  full_name: string
  position: string | null
  role: CommissionRole
  opinion: 'agree' | 'dissent' | null
  note?: string | null
}

/** What still blocks signing / registering, keyed by field (empty when ready). */
export type DecisionIssues = Partial<Record<string, string[]>>

export interface EstimateDirectiveItem {
  text: string
  responsible: string | null
  deadline: string | null
}

export interface EstimateDirective {
  id: number
  protocol_id: number
  status: EstimateDirectiveStatus
  number: string | null
  order_date: string | null
  place: string | null
  title: string
  preamble: string
  items: EstimateDirectiveItem[]
  basis: string
  signer_position: string | null
  signer_name: string | null
  issues: DecisionIssues
  issued_at: string | null
  issued_by: string | null
  cancelled_at: string | null
  cancel_reason: string | null
  updated_at: string | null
  is_demo: boolean
  can: { update: boolean }
}

export interface EstimateProtocol {
  id: number
  number: string
  status: EstimateProtocolStatus
  version: { id: number; version_no: number; status: EstimateStatus; approved_at: string | null }
  meeting_date: string
  place: string | null
  members: CommissionMember[]
  agenda: string
  heard: string
  chosen_variant: FeasibilityVariant['key'] | null
  recommended_variant: FeasibilityVariant['key'] | null
  decision_reason: string | null
  decisions: string[]
  /** The figures frozen with the protocol */
  analysis: {
    currency: string | null
    remaining_m: Decimal | null
    per_metre: Omit<FeasibilityAnalysis['per_metre'], 'alternative'> | null
    own_verdict: FeasibilityVerdict | null
    own_verdict_label: string | null
    recommendation: string | null
    exchange_answer_label: string | null
    variants: Pick<FeasibilityVariant, 'key' | 'label' | 'verdict' | 'verdict_label' | 'net_lo' | 'net_hi' | 'net_exact'>[]
  }
  issues: DecisionIssues
  signed_at: string | null
  signed_by: string | null
  cancelled_at: string | null
  cancel_reason: string | null
  created_by: string | null
  created_at: string | null
  updated_at: string | null
  is_demo: boolean
  directives: EstimateDirective[]
  can: { update: boolean; create_directive: boolean }
}

export interface EstimateDecisions {
  data: EstimateProtocol[]
  can: { create: boolean }
}
