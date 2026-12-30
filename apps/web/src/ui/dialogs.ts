/**
 * P-13 · Preguntas breves de la aplicación en lugar de las ventanas del navegador (window.prompt y window.confirm).
 * Se piden desde cualquier acción y devuelven la respuesta; el diálogo lo dibuja `DialogHost`, montado una sola vez.
 */
export type AskField<N extends string = string> = {
  name: N
  label: string
  /** money: monto con hasta dos decimales; period: mes, se entrega como AAAAMM. */
  type?: 'text' | 'textarea' | 'date' | 'money' | 'number' | 'period' | 'select'
  value?: string
  optional?: boolean
  options?: ReadonlyArray<{ value: string; label: string }>
  min?: number
  max?: number
  /** Solo números enteros. */
  integer?: boolean
  /** Se pide únicamente con estos valores de otro campo del mismo diálogo. */
  when?: { field: string; is: string }
}

export type AskRequest = { title: string; text?: string; fields: ReadonlyArray<AskField>; confirm?: string; cancel?: string; danger?: boolean }
export type Pending = AskRequest & { id: number; resolve: (values: Record<string, string> | null) => void }

let queue: ReadonlyArray<Pending> = []
let sequence = 0
const listeners = new Set<() => void>()
const emit = () => listeners.forEach((l) => l())

export function subscribeDialogs(listener: () => void): () => void {
  listeners.add(listener)
  return () => listeners.delete(listener)
}

export const currentDialog = (): Pending | null => queue[0] ?? null

/** Responde el diálogo abierto (null = cancelado) y pasa al siguiente. */
export function answerDialog(id: number, values: Record<string, string> | null): void {
  const item = queue.find((d) => d.id === id)
  if (!item) return
  queue = queue.filter((d) => d.id !== id)
  emit()
  item.resolve(values)
}

/** Al cambiar de pantalla, lo que estaba preguntado se cancela. */
export function cancelDialogs(): void {
  const open = queue
  queue = []
  if (open.length > 0) emit()
  open.forEach((d) => d.resolve(null))
}

/** Pide uno o varios datos. Devuelve los valores ya validados, o null si se cancela. */
export function ask<N extends string>(request: Omit<AskRequest, 'fields'> & { fields: ReadonlyArray<AskField<N>> }): Promise<Record<N, string> | null> {
  return new Promise((resolve) => {
    queue = [...queue, { ...request, id: ++sequence, resolve: resolve as Pending['resolve'] }]
    emit()
  })
}

/** Pide un solo dato. Devuelve el texto (vacío si es opcional y se dejó así) o null si se cancela. */
export async function askText(label: string, options: Omit<AskField, 'name' | 'label'> & { text?: string } = {}): Promise<string | null> {
  const { text, ...field } = options
  const values = await ask({ title: label, text, fields: [{ type: 'textarea', ...field, name: 'value', label }] })
  return values === null ? null : values.value
}

/** Pide confirmar una acción. `danger` para lo que no se puede deshacer. */
export async function askConfirm(text: string, options: { title?: string; confirm?: string; cancel?: string; danger?: boolean } = {}): Promise<boolean> {
  return (await ask({ title: options.title ?? '', text, fields: [], ...options })) !== null
}

export type FieldProblem = 'required' | 'date' | 'money' | 'number' | 'range' | 'period'

/** Normaliza y valida un valor antes de enviarlo; la regla de negocio la decide la API. */
export function checkField(field: AskField, raw: string): { value: string; problem: FieldProblem | null } {
  const value = raw.trim()
  if (value === '') return { value, problem: field.optional ? null : 'required' }
  if (field.type === 'date') return { value, problem: /^\d{4}-\d{2}-\d{2}$/.test(value) ? null : 'date' }
  if (field.type === 'period') return /^\d{4}-(0[1-9]|1[0-2])$/.test(value) ? { value: value.replace('-', ''), problem: null } : { value, problem: 'period' }
  if (field.type === 'money') {
    const plain = /^\d{1,3}(,\d{3})+(\.\d+)?$/.test(value) ? value.replace(/,/g, '') : value
    return { value: plain, problem: /^\d+(\.\d{1,2})?$/.test(plain) ? null : 'money' }
  }
  if (field.type === 'number') {
    if (!(field.integer ? /^-?\d+$/ : /^-?\d+(\.\d+)?$/).test(value)) return { value, problem: 'number' }
    const n = Number(value)
    return { value, problem: (field.min !== undefined && n < field.min) || (field.max !== undefined && n > field.max) ? 'range' : null }
  }
  return { value, problem: null }
}
