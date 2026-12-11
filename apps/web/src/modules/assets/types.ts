import type { StatusTone } from '@/ui/components/Status'

/** ACT · Tipos de las respuestas de la API de activos y EPP (fechas, vencimientos y kits los calcula el servidor). */
export type Money = { amount: string; currency: string }

export const ASSET_KINDS = ['equipment', 'software_license', 'uniform', 'card', 'vehicle', 'other'] as const

export type AssetCategory = { id: string; code: string; name: string; kind: (typeof ASSET_KINDS)[number]; requires_return: boolean; assets_count?: number }

export type Assignment = {
  id: string
  asset_id: string
  asset_code?: string
  asset_name?: string
  serial_number?: string | null
  employment_id: string
  person_name?: string | null
  assigned_on: string
  expected_return_on?: string | null
  returned_on?: string | null
  condition_out?: string | null
  condition_in?: string | null
  status: string
  return_outcome?: string | null
  delivery_signed_at?: string | null
  return_signed_at?: string | null
  pending_signature?: 'delivery' | 'return' | null
}

export type Asset = {
  id: string
  code: string
  label: string
  name: string
  asset_category_id: string
  category_name?: string
  serial_number?: string
  brand?: string
  model?: string
  site_name?: string
  purchase_value?: Money
  status: 'available' | 'assigned' | 'maintenance' | 'lost' | 'retired'
  status_reason?: string
  current_assignment?: Assignment
  allowed_actions: string[]
}

export const ASSET_TONE: Record<Asset['status'], StatusTone> = { available: 'ok', assigned: 'in', maintenance: 'wa', lost: 'er', retired: 'gr' }

export type PpeItem = { id: string; code: string; name: string; kind: 'ppe' | 'uniform'; size_scale: string | null; useful_life_days: number | null; standard_reference: string | null }

export type PpeRequirement = { id: string; ppe_item_id: string; item_name?: string; item_kind?: string; job_profile_id: string | null; job_profile_name?: string | null; site_id: string | null; quantity: number; effective_renewal_days: number | null }

export type PpeDelivery = {
  id: string
  employment_id: string
  person_name?: string
  delivered_on: string
  status: 'draft' | 'delivered' | 'signed'
  signed_at?: string
  signature_channel?: string
  items: Array<{ id: string; item_name: string; kind: string; quantity: number; size_value: string | null; expires_on: string | null }>
}

export type ExpiringItem = { delivery_item_id?: string; employment_id: string; person_name?: string; item_name: string; expires_on: string; size_value?: string | null }

export type Size = { size_scale: string; size_value: string }

export type UniformOrder = {
  as_of: string
  due_by: string
  lines: Array<{ employment_id: string; person_name: string; item_name: string; size_value: string | null; quantity: number; last_delivered_on: string | null; next_due_on: string | null; due: boolean; missing_size: boolean }>
  summary: Array<{ ppe_item_id: string; item_name: string; size_value: string | null; quantity: number }>
}
