/** first: la pantalla necesita siempre una empresa; single: solo si hay una; none: es un filtro y «todas» es válido. */
export type EntityFallback = 'first' | 'single' | 'none'

/** Empresa que corresponde mostrar: la de la barra superior; si no hay, la ya elegida; si tampoco, según `fallback`. */
export function defaultEntity(entities: ReadonlyArray<{ id: string }>, selectedId: string | null, current: string, fallback: EntityFallback): string {
  if (selectedId !== null && entities.some((e) => e.id === selectedId)) return selectedId
  if (fallback === 'none') return ''
  if (current !== '' && entities.some((e) => e.id === current)) return current
  if (fallback === 'first' || entities.length === 1) return entities[0]?.id ?? ''
  return ''
}
