'use client'

import { useOptionalCompany } from './CompanyProvider'
import { useSession } from './SessionProvider'

/** P-14 · Moneda por defecto de un formulario: la de la empresa indicada o elegida arriba; si no hay, la de la organización. */
export function useCurrency(legalEntityId?: string | null): string {
  const { session } = useSession()
  const company = useOptionalCompany()
  const id = legalEntityId || company?.selectedId
  return company?.companies.find((c) => c.id === id)?.currency ?? session.tenant?.currency ?? ''
}

/** Monedas que ofrece un selector: la de la empresa primero, sin repetir. */
export function currencyOptions(own: string, others: readonly string[] = ['PEN', 'USD', 'EUR']): string[] {
  return [...new Set([own, ...others])].filter((c) => c !== '')
}

/** Nombre de la moneda si está en el catálogo de textos; si no, su código. */
export function currencyLabel(t: (key: string) => string, code: string): string {
  const key = `bank.cur_${code}`
  const label = t(key)
  return label === key ? code : label
}
