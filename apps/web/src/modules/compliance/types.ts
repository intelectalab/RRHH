/** CUM-1 a CUM-8 · Tipos de las pantallas de cumplimiento (la forma la define kit/api/openapi.yaml). */
export type ObligationStatus = 'compliant' | 'at_risk' | 'non_compliant' | 'not_applicable' | 'unknown'

export type Evidence = { id: string; description: string; document_id: string | null; file_id: string | null; valid_from: string | null; valid_until: string | null; expired: boolean; uploaded_by: string | null }

export type Obligation = {
  id: string
  legal_entity_id: string
  legal_entity_name: string
  obligation_key: string
  name: string
  legal_basis: string | null
  evidence_hint: string | null
  applies: boolean | null
  applicability_explanation: string | null
  status: ObligationStatus
  status_explanation: string | null
  missing_data: string[]
  responsible_user_id: string | null
  responsible_name: string | null
  due_on: string | null
  next_review_on: string | null
  evidences?: Evidence[]
}

export type BoardEntity = { legal_entity_id: string; legal_entity_name: string; status: ObligationStatus; counts: Record<ObligationStatus, number>; obligations: Obligation[] }

export type Indicator = { legal_entity_id: string; site_name: string | null; indicator_code: string; period_code: string; value: string; threshold: string | null }

export type Notice = {
  id: string
  legal_entity_id: string
  legal_entity_name: string
  notice_reference: string
  subject: string | null
  deposited_at: string | null
  effective_on: string | null
  due_on: string | null
  business_days_left: number | null
  responsible_name: string | null
  status: 'new' | 'assigned' | 'in_preparation' | 'answered' | 'overdue' | 'archived'
  allowed_actions: string[]
}

export type MailboxCheck = { legal_entity_id: string; last_checked_at: string | null; checked_by: string | null; checked_today: boolean }

export type InspectionFile = { id: string; title: string; period_from: string; period_to: string; status: 'building' | 'ready' | 'exported' | 'failed'; items_count: number; missing_count: number; withheld_sections: string[]; manifest_sha256: string | null }

export type EvidenceExport = { id: string; subject_type: string; purpose: string; manifest_sha256: string; entries: number; includes_content: boolean; created_at: string }

export const OBLIGATION_TONE: Record<ObligationStatus, 'ok' | 'wa' | 'er' | 'gr' | 'in'> = { compliant: 'ok', at_risk: 'wa', non_compliant: 'er', not_applicable: 'gr', unknown: 'in' }
