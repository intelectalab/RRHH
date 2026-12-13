import { apiBase } from './catalog'

export type ReferenceOperation = { method: string; path: string; summary: string; permission: string; operation_id: string }
export type Reference = { title: string; version: string; base_path: string; operations: number; groups: { tag: string; operations: ReferenceOperation[] }[]; authentication: { scheme: string; header: string; token_prefix: string } }
export type Changelog = {
  versions: { version: string; status: string; released_on: string | null; deprecated_on: string | null; sunset_on: string | null }[]
  entries: { date: string; version: string; kind: string; title: string; description: string }[]
  policy: { deprecation_notice_days: number; text: string }
}

async function get<T>(path: string, lang: string): Promise<T | null> {
  try {
    const res = await fetch(`${apiBase()}/v1/public/developer/${path}`, { next: { revalidate: 300 }, headers: { Accept: 'application/json', 'Accept-Language': lang } })
    if (!res.ok) return null
    return ((await res.json()) as { data: T }).data
  } catch {
    return null
  }
}

/** API-2 · Índice de la referencia (generado desde el contrato OpenAPI) y registro de cambios del portal. */
export const fetchReference = (lang: string) => get<Reference>('reference', lang)
export const fetchChangelog = (lang: string) => get<Changelog>('changelog', lang)
export const openApiUrl = () => `${apiBase()}/v1/public/developer/openapi`
