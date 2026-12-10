/** FBK-1 a FBK-3 · Tipos de las conversaciones (reuniones 1:1 y feedback continuo). */

export type Cadence = 'weekly' | 'biweekly' | 'monthly' | 'custom'
export const CADENCES: Cadence[] = ['weekly', 'biweekly', 'monthly', 'custom']

export type OneOnOneSeries = {
  id: string
  manager_employment_id: string
  manager_name: string
  report_employment_id: string
  report_name: string
  my_role: 'manager' | 'report'
  cadence: Cadence
  cadence_days: number | null
  is_active: boolean
  closed_at: string | null
  closed_reason: string | null
  next_meeting_id: string | null
  next_meeting_at: string | null
  last_held_at: string | null
  open_commitments: number
  meetings?: Array<{ id: string; scheduled_at: string; status: MeetingStatus; held_at: string | null; cancellation_reason: string | null }>
  allowed_actions: string[]
}

export type MeetingStatus = 'scheduled' | 'held' | 'cancelled'
export const MEETING_TONE: Record<MeetingStatus, string> = { scheduled: 'in', held: 'ok', cancelled: 'gr' }

export type ItemKind = 'topic' | 'note' | 'commitment'
export type OneOnOneItem = {
  id: string
  meeting_id: string
  kind: ItemKind
  content: string
  is_private: boolean
  is_mine: boolean
  author_name: string | null
  owner_employment_id: string | null
  owner_name: string | null
  due_on: string | null
  status: 'open' | 'done' | 'dropped'
  overdue: boolean
  completed_at: string | null
  allowed_actions: Array<'complete' | 'drop'>
  series_id?: string
}

export type OneOnOneMeeting = {
  id: string
  series_id: string
  scheduled_at: string
  status: MeetingStatus
  held_at: string | null
  held_by_name: string | null
  shared_notes: string | null
  cancellation_reason: string | null
  manager_name: string
  report_name: string
  manager_employment_id: string
  report_employment_id: string
  items: OneOnOneItem[]
  carried_commitments: OneOnOneItem[]
  allowed_actions: Array<'complete' | 'cancel'>
}

/** FBK-3 · Feedback continuo. */
export type FeedbackKind = 'praise' | 'constructive' | 'note'
export const FEEDBACK_KINDS: FeedbackKind[] = ['praise', 'constructive', 'note']
export type FeedbackVisibility = 'recipient' | 'recipient_and_manager' | 'manager_only' | 'private'
export const FEEDBACK_VISIBILITIES: FeedbackVisibility[] = ['recipient', 'recipient_and_manager', 'manager_only', 'private']
export type Feedback = {
  id: string
  about_employment_id: string
  about_name: string
  author_name: string | null
  is_mine: boolean
  kind: FeedbackKind
  content: string
  visibility: FeedbackVisibility
  is_anonymous: boolean
  competency_name: string | null
  goal_title: string | null
  feedback_request_id: string | null
  created_at: string
}
export type FeedbackRequest = {
  id: string
  requester_name: string
  asked_name: string
  about_employment_id: string
  about_name: string
  question: string
  due_on: string | null
  status: 'pending' | 'answered' | 'declined' | 'expired'
  decline_reason: string | null
  is_for_me: boolean
  allowed_actions: Array<'answer' | 'decline'>
}
