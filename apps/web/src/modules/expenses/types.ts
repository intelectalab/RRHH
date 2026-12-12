import { formatNumber } from '@/lib/format'
import type { StatusTone } from '@/ui/components/Status'

/** GAS · Tipos de las respuestas de la API de gastos (conversión, topes, excesos y saldos los calcula el servidor). */
export type Money = { amount: string; currency: string }

export type ExpenseCategory = { id: string; code: string; name: string; requires_receipt: boolean; is_per_diem: boolean; accounting_account_code?: string | null; status: 'active' | 'archived' }

export type PolicyLimit = { id?: string; expense_category_id: string; category_name?: string; limit_amount: Money; limit_period: 'per_item' | 'per_day' | 'per_trip' | 'per_month'; destination_zone?: string | null }

export type ExpensePolicy = { id: string; name: string; currency: string; valid_from: string; valid_to?: string; excess_handling: 'justify' | 'cap'; submission_deadline_days?: number; settlement_deadline_days?: number; status: 'active' | 'archived'; limits: PolicyLimit[] }

export type ExpenseItem = {
  id: string
  category_name: string
  expense_date: string
  merchant?: string
  amount: Money
  converted?: Money
  policy_limit?: Money
  excess?: Money
  reimbursable?: Money
  has_receipt: boolean
  receipt_required: boolean
  late: boolean
  policy_violation?: 'over_limit' | 'over_limit_capped'
  justification?: string
  late_exception?: string
  possible_duplicate: boolean
}

export type ExpenseReport = {
  id: string
  number: string
  title: string
  employment_id: string
  employee_name: string
  status: 'draft' | 'submitted' | 'manager_approved' | 'finance_approved' | 'observed' | 'rejected' | 'paid' | 'cancelled'
  currency: string
  total?: Money
  reimbursable?: Money
  advance?: Money
  observation?: string
  decision_reason?: string
  payment_channel?: 'treasury' | 'payroll'
  paid_on?: string
  alerts: { over_limit: number; possible_duplicates: number; late: number; missing_receipts: number }
  items_count: number
  items?: ExpenseItem[]
  allowed_actions: string[]
}

export const REPORT_TONE: Record<ExpenseReport['status'], StatusTone> = {
  draft: 'gr', submitted: 'in', manager_approved: 'in', finance_approved: 'ok', observed: 'wa', rejected: 'er', paid: 'ok', cancelled: 'gr',
}

export type TravelAdvance = {
  id: string
  employee_name: string
  status: 'requested' | 'approved' | 'rejected' | 'paid' | 'pending_settlement' | 'overdue' | 'settled' | 'closed'
  amount: Money
  purpose: string
  destination: string
  starts_on: string
  ends_on: string
  days?: number
  suggested?: Money
  due_on?: string
  balance?: Money
  settlement_outcome?: 'return_to_company' | 'reimburse_employee' | 'none'
  expense_report_id?: string
  allowed_actions: string[]
}

export const ADVANCE_TONE: Record<TravelAdvance['status'], StatusTone> = {
  requested: 'in', approved: 'in', rejected: 'er', paid: 'ok', pending_settlement: 'wa', overdue: 'er', settled: 'ok', closed: 'gr',
}

export type Suggestion = { days: number; currency: string; suggested: Money; lines: Array<{ category_name: string; limit_period: string; amount: Money }>; legal_daily_reference: Money | null }

export function money(locale: string, m: Money | null | undefined): string {
  if (!m) return '—'
  return `${m.currency} ${formatNumber(locale, m.amount)}`
}
