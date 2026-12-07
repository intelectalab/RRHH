/**
 * ASI-6 · Cola de marcas hechas sin conexión en el teléfono (PWA del portal, ADR 0031).
 *
 * - Cada marca se guarda cifrada (AES-GCM de 256 bits) en IndexedDB con una clave que el navegador genera y no deja
 *   exportar: quien copie la base del navegador no lee la ubicación ni la selfie.
 * - Al recuperar señal se envía en bloque a POST /time-punches/batch con la hora del dispositivo (device_now): el
 *   servidor conserva la hora original, deduplica por client_id y observa el desfase de reloj (regla 11: aquí no se
 *   decide nada, solo se guarda y se reintenta).
 * - Una marca sale de la cola solo cuando el servidor la confirma («recorded» o «already_synced»); si falla la red, se
 *   reintenta con espera creciente.
 */

import type { PunchKind, TimePunch } from './attendance'

export type QueuedPunch = {
  client_id: string
  kind: PunchKind
  recorded_at: string
  latitude?: number | null
  longitude?: number | null
  accuracy_m?: number | null
  selfie?: string | null
  selfie_mime?: string | null
}

export type SyncResult = { client_id: string; status: 'recorded' | 'already_synced'; punch: TimePunch }

/** Almacenamiento de registros cifrados (IndexedDB en el navegador; en memoria en las pruebas). */
export interface CipherStore {
  getKey(): Promise<CryptoKey | null>
  putKey(key: CryptoKey): Promise<void>
  put(id: string, iv: Uint8Array<ArrayBuffer>, data: ArrayBuffer): Promise<void>
  all(): Promise<Array<{ id: string; iv: Uint8Array<ArrayBuffer>; data: ArrayBuffer }>>
  delete(ids: string[]): Promise<void>
}

export class OfflinePunchQueue {
  constructor(private readonly store: CipherStore, private readonly subtle: SubtleCrypto = globalThis.crypto.subtle) {}

  private async key(): Promise<CryptoKey> {
    const existing = await this.store.getKey()
    if (existing) return existing
    const key = await this.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt'])
    await this.store.putKey(key)
    return key
  }

  async enqueue(punch: QueuedPunch): Promise<void> {
    const iv = globalThis.crypto.getRandomValues(new Uint8Array(12))
    const data = await this.subtle.encrypt({ name: 'AES-GCM', iv }, await this.key(), new TextEncoder().encode(JSON.stringify(punch)))
    await this.store.put(punch.client_id, iv, data)
  }

  async pending(): Promise<QueuedPunch[]> {
    const rows = await this.store.all()
    if (rows.length === 0) return []
    const key = await this.key()
    const out: QueuedPunch[] = []
    for (const row of rows) {
      const plain = await this.subtle.decrypt({ name: 'AES-GCM', iv: row.iv }, key, row.data)
      out.push(JSON.parse(new TextDecoder().decode(plain)) as QueuedPunch)
    }
    return out.sort((a, b) => a.recorded_at.localeCompare(b.recorded_at))
  }

  async count(): Promise<number> {
    return (await this.store.all()).length
  }

  /**
   * Envía lo pendiente en lotes. `send` recibe el cuerpo de /time-punches/batch y devuelve sus resultados; si lanza
   * (sin red, error del servidor), la cola queda igual para el próximo intento.
   */
  async sync(send: (body: { device_now: string; punches: QueuedPunch[] }) => Promise<SyncResult[]>, now: () => Date = () => new Date(), batchSize = 50): Promise<SyncResult[]> {
    const all = await this.pending()
    const done: SyncResult[] = []
    for (let i = 0; i < all.length; i += batchSize) {
      const chunk = all.slice(i, i + batchSize)
      const results = await send({ device_now: now().toISOString(), punches: chunk })
      const confirmed = results.filter((r) => r.status === 'recorded' || r.status === 'already_synced').map((r) => r.client_id)
      await this.store.delete(confirmed)
      done.push(...results)
    }
    return done
  }
}

/** Espera antes del siguiente reintento: 5 s, 10 s, 20 s… hasta 5 minutos. */
export function retryDelayMs(attempt: number): number {
  return Math.min(5_000 * 2 ** Math.max(0, attempt), 300_000)
}

/** Almacenamiento en IndexedDB: una base por navegador con la clave y los registros cifrados. */
export class IndexedDbCipherStore implements CipherStore {
  private db: Promise<IDBDatabase> | null = null

  constructor(private readonly name = 'gestia-offline-punches') {}

  private open(): Promise<IDBDatabase> {
    this.db ??= new Promise((resolve, reject) => {
      const req = indexedDB.open(this.name, 1)
      req.onupgradeneeded = () => {
        req.result.createObjectStore('keys')
        req.result.createObjectStore('punches', { keyPath: 'id' })
      }
      req.onsuccess = () => resolve(req.result)
      req.onerror = () => reject(req.error)
    })
    return this.db
  }

  private async tx<T>(storeName: string, mode: IDBTransactionMode, run: (s: IDBObjectStore) => IDBRequest<T> | void): Promise<T | undefined> {
    const db = await this.open()
    return new Promise((resolve, reject) => {
      const t = db.transaction(storeName, mode)
      const req = run(t.objectStore(storeName))
      t.oncomplete = () => resolve(req ? req.result : undefined)
      t.onerror = () => reject(t.error)
    })
  }

  async getKey(): Promise<CryptoKey | null> {
    return ((await this.tx<CryptoKey>('keys', 'readonly', (s) => s.get('main'))) ?? null)
  }

  async putKey(key: CryptoKey): Promise<void> {
    await this.tx('keys', 'readwrite', (s) => { s.put(key, 'main') })
  }

  async put(id: string, iv: Uint8Array<ArrayBuffer>, data: ArrayBuffer): Promise<void> {
    await this.tx('punches', 'readwrite', (s) => { s.put({ id, iv, data }) })
  }

  async all(): Promise<Array<{ id: string; iv: Uint8Array<ArrayBuffer>; data: ArrayBuffer }>> {
    return (await this.tx<Array<{ id: string; iv: Uint8Array<ArrayBuffer>; data: ArrayBuffer }>>('punches', 'readonly', (s) => s.getAll())) ?? []
  }

  async delete(ids: string[]): Promise<void> {
    if (ids.length === 0) return
    await this.tx('punches', 'readwrite', (s) => { ids.forEach((id) => s.delete(id)) })
  }
}

/** Almacenamiento en memoria (pruebas y navegadores sin IndexedDB, donde la cola dura lo que la pestaña). */
export class MemoryCipherStore implements CipherStore {
  private keyValue: CryptoKey | null = null
  readonly rows = new Map<string, { id: string; iv: Uint8Array<ArrayBuffer>; data: ArrayBuffer }>()

  async getKey(): Promise<CryptoKey | null> { return this.keyValue }
  async putKey(key: CryptoKey): Promise<void> { this.keyValue = key }
  async put(id: string, iv: Uint8Array<ArrayBuffer>, data: ArrayBuffer): Promise<void> { this.rows.set(id, { id, iv, data }) }
  async all(): Promise<Array<{ id: string; iv: Uint8Array<ArrayBuffer>; data: ArrayBuffer }>> { return [...this.rows.values()] }
  async delete(ids: string[]): Promise<void> { ids.forEach((id) => this.rows.delete(id)) }
}

/** Cola del dispositivo: IndexedDB si está disponible; si no, en memoria. */
export function deviceQueue(): OfflinePunchQueue {
  const store = typeof indexedDB !== 'undefined' ? new IndexedDbCipherStore() : new MemoryCipherStore()
  return new OfflinePunchQueue(store)
}

/** Lee una imagen del teléfono (cámara) como base64 sin el prefijo data:, con su tipo. */
export function readImage(file: File): Promise<{ base64: string; mime: string }> {
  return new Promise((resolve, reject) => {
    const reader = new FileReader()
    reader.onload = () => {
      const url = String(reader.result)
      const comma = url.indexOf(',')
      resolve({ base64: url.slice(comma + 1), mime: file.type || 'image/jpeg' })
    }
    reader.onerror = () => reject(reader.error)
    reader.readAsDataURL(file)
  })
}

/** Ubicación actual del teléfono; null si el permiso se niega o no hay señal (el servidor decide qué hacer). */
export function currentPosition(timeoutMs = 10_000): Promise<{ latitude: number; longitude: number; accuracy_m: number } | null> {
  if (typeof navigator === 'undefined' || !('geolocation' in navigator)) return Promise.resolve(null)
  return new Promise((resolve) => {
    navigator.geolocation.getCurrentPosition(
      (p) => resolve({ latitude: p.coords.latitude, longitude: p.coords.longitude, accuracy_m: Math.round(p.coords.accuracy) }),
      () => resolve(null),
      { enableHighAccuracy: true, timeout: timeoutMs, maximumAge: 30_000 },
    )
  })
}
