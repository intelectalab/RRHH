import { ApiRequestError } from './api'

const EVENT = 'gestia:load-error'

/** Sin permiso (403), sin sesión (401) o sin dato (404) no son fallos de carga: la pantalla ya los contempla. */
export function isLoadFailure(error: unknown): boolean {
  return !(error instanceof ApiRequestError && [401, 403, 404].includes(error.status))
}

/** Avisa al armazón que una parte de la pantalla no cargó. */
export function notifyLoadError(error: unknown): void {
  if (typeof window !== 'undefined' && isLoadFailure(error)) window.dispatchEvent(new Event(EVENT))
}

/**
 * P-11 · Para una carga secundaria (listas de opciones, historiales): deja la pantalla usable con `fallback` y avisa.
 * Un `catch` que solo vacía la lista hace creer que no hay datos.
 */
export function loadFailed(fallback?: () => void): (error: unknown) => void {
  return (error) => {
    fallback?.()
    notifyLoadError(error)
  }
}

export function onLoadError(listener: () => void): () => void {
  window.addEventListener(EVENT, listener)
  return () => window.removeEventListener(EVENT, listener)
}
