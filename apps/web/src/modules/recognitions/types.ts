/** REC · Tipos de las respuestas de la API de reconocimientos. */
export type CompanyValue = {
  id: string
  name: string
  description: string | null
  icon: string | null
  sort_order: number
  status: 'active' | 'inactive'
  badges: Array<{ id: string; name: string; icon: string | null; status: string }>
  recognitions_count: number
  allowed_actions: string[]
}

export type Badge = { id: string; name: string; description: string | null; icon: string | null; company_value_id: string; company_value_name: string | null; status: 'active' | 'inactive'; allowed_actions: string[] }

export type RecognitionComment = { id: string; user_id: string; user_name: string | null; body: string; hidden: boolean; hidden_reason: string | null; allowed_actions: string[]; created_at: string }

export type Recognition = {
  id: string
  giver_user_id: string
  giver_name: string | null
  company_value: { id: string; name: string; icon: string | null } | null
  badge: { id: string; name: string; icon: string | null } | null
  message: string
  visibility: 'public' | 'team' | 'private'
  recipients: Array<{ employment_id: string; name: string | null; org_unit_id: string | null; org_unit_name: string | null }>
  reactions: Record<string, number>
  my_reactions: string[]
  comments: RecognitionComment[]
  status: 'visible' | 'hidden'
  hidden_reason: string | null
  allowed_actions: string[]
  created_at: string
}

export const REACTIONS = ['like', 'applause', 'heart'] as const

export type RecognitionReport = {
  from: string
  to: string
  totals: { recognitions: number; recipients: number; givers: number; units_without_recognitions: number }
  by_value: Array<{ company_value_id: string; name: string; recognitions: number }>
  by_unit: Array<{ org_unit_id: string; code: string; name: string; recognitions_received: number; without_recognitions: boolean }>
  top_receivers: Array<{ employment_id: string; name: string | null; recognitions: number }>
  top_givers: Array<{ user_id: string; name: string | null; recognitions: number }>
}
