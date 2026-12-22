/** IAR-9 · IAR-10 · Disponibilidad del asistente de ayuda para el usuario actual (la decide la API). */
export type AssistantAvailability = {
  available: boolean
  notice: string | null
  question_limit: number | null
  limit_period: 'day' | 'week' | 'month' | null
  remaining: number | null
}

/** IAR-9 · Respuesta del asistente: solo con artículos visibles, citados, y con explicación. */
export type AssistantAnswer = {
  id: string
  question: string
  answered: boolean
  answer: string | null
  explanation: string
  citations: Array<{ id: string; slug: string | null; title: string; source: 'product' | 'organization' }>
  escalation: { offered: boolean; available: boolean }
  provider_is_fake: boolean
  remaining: number | null
}

/** IAR-10 · Activación de un caso de uso de IA en la organización. */
export type AiUseCaseSetting = {
  id: string
  use_case: string
  enabled: boolean
  role_ids: string[]
  question_limit: number | null
  limit_period: 'day' | 'week' | 'month'
  notice: string | null
  plan_allows: boolean
}

/** IAR-11 · Calidad del asistente de ayuda. */
export type AssistantQuality = {
  days: number
  questions: number
  answered: number
  unanswered: number
  rated_up: number
  rated_down: number
  unanswered_questions: Array<{ query_text: string; times: number; last_at: string }>
  badly_rated: Array<{ interaction_id: string; cited_articles: Array<{ id: string; title: string | null }>; comment: string | null; rated_at: string }>
}

/** IAR-2 · Fila de la bitácora de IA (metadatos, sin contenido). */
export type AiUsageLog = {
  id: string
  user_id: string | null
  user_name: string | null
  use_case: string
  provider: string | null
  model: string | null
  data_scopes: string[]
  input_tokens: number | null
  output_tokens: number | null
  was_blocked: boolean
  block_reason: string | null
  citations: string[]
  content_purged: boolean
  occurred_at: string
}

/** IAR-10 · Disponibilidad de cada caso de uso de IA para el usuario actual (la decide la API). */
export type AiUseCaseAvailability = AssistantAvailability & { use_case: 'help_assistant' | 'help_assistant_personal' | 'drafting' | 'summaries' | 'data_query' }

/** IAR-6 · IAR-7 · Indicador que la IA usó: cifra, definición, filtros y enlace al detalle (o el permiso que falta). */
export type AiMetric = {
  tool: string
  indicator: string
  definition?: string
  value?: string | null
  unit?: string
  current?: string | null
  previous?: string | null
  variation_pct?: number | null
  filters?: Record<string, string | number | boolean>
  previous_filters?: { from: string; to: string }
  detail_path?: string | null
  missing_permission?: string | null
}

/** IAR-6 · Respuesta de la consulta en lenguaje natural. */
export type AiDataAnswer = {
  id: string
  question?: string
  answered: boolean
  answer?: string | null
  explanation: string
  metric: AiMetric | null
  provider_is_fake: boolean
  remaining: number | null
}

/** IAR-4 · Borrador de IA: es borrador hasta que una persona lo acepta (tal cual o editado). */
export type AiDraft = {
  id: string
  kind: 'job_description' | 'announcement' | 'interview_questions' | 'feedback'
  status: 'proposed' | 'accepted' | 'edited' | 'rejected'
  is_ai_draft: boolean
  text: string
  final_text: string | null
  instructions: string
  explanation: string
  previous_suggestion_id: string | null
  provider_is_fake: boolean
  created_at: string
  allowed_actions: string[]
}

/** IAR-5 · Resumen de IA citando la parte del documento en que se basa. */
export type AiSummary = {
  id: string | null
  summary: string
  explanation: string
  citations: Array<{ id: string; label: string; excerpt: string }>
  provider_is_fake: boolean
}

/** IAR-12 · Respuesta con los datos propios. */
export type AiPersonalAnswer = {
  id: string
  answered: boolean
  answer: string | null
  explanation: string
  data: { tool: string; indicator: string; value: string; unit: string; detail_path: string | null } | null
  screens: string[]
  provider_is_fake: boolean
  remaining: number | null
}
