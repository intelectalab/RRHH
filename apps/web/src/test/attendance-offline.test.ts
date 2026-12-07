import { describe, expect, it } from 'vitest'
import { MemoryCipherStore, OfflinePunchQueue, retryDelayMs, type SyncResult } from '@/modules/attendance/offlineQueue'

/** ASI-6 · Cola de marcas sin conexión del teléfono: cifrada, ordenada por hora y vaciada solo con confirmación. */
describe('cola de marcas sin conexión', () => {
  it('guarda las marcas cifradas: el almacenamiento no contiene la ubicación ni la foto en claro', async () => {
    const store = new MemoryCipherStore()
    const queue = new OfflinePunchQueue(store)
    await queue.enqueue({ client_id: 'a', kind: 'in', recorded_at: '2026-03-02T12:10:00Z', latitude: -12.046374, longitude: -77.042793, selfie: 'QUJD', selfie_mime: 'image/png' })
    const raw = new TextDecoder().decode((await store.all())[0].data)
    expect(raw).not.toContain('-12.046374')
    expect(raw).not.toContain('QUJD')
    expect(await queue.pending()).toEqual([{ client_id: 'a', kind: 'in', recorded_at: '2026-03-02T12:10:00Z', latitude: -12.046374, longitude: -77.042793, selfie: 'QUJD', selfie_mime: 'image/png' }])
  })

  it('envía con la hora original y la del dispositivo, y solo quita lo que el servidor confirmó', async () => {
    const queue = new OfflinePunchQueue(new MemoryCipherStore())
    await queue.enqueue({ client_id: 'b', kind: 'out', recorded_at: '2026-03-02T22:00:00Z' })
    await queue.enqueue({ client_id: 'a', kind: 'in', recorded_at: '2026-03-02T13:00:00Z' })
    const sent: Array<{ device_now: string; punches: Array<{ client_id: string }> }> = []
    const results = await queue.sync(async (body) => {
      sent.push(body)
      return [{ client_id: 'a', status: 'recorded' } as SyncResult]
    }, () => new Date('2026-03-03T08:00:00Z'))
    expect(sent[0].device_now).toBe('2026-03-03T08:00:00.000Z')
    expect(sent[0].punches.map((p) => p.client_id)).toEqual(['a', 'b'])
    expect(results).toHaveLength(1)
    expect((await queue.pending()).map((p) => p.client_id)).toEqual(['b'])
  })

  it('si la red falla, la cola queda igual para el siguiente intento; ya sincronizada también sale', async () => {
    const queue = new OfflinePunchQueue(new MemoryCipherStore())
    await queue.enqueue({ client_id: 'c', kind: 'in', recorded_at: '2026-03-02T13:00:00Z' })
    await expect(queue.sync(async () => { throw new Error('network_error') })).rejects.toThrow('network_error')
    expect(await queue.count()).toBe(1)
    await queue.sync(async () => [{ client_id: 'c', status: 'already_synced' } as SyncResult])
    expect(await queue.count()).toBe(0)
  })

  it('espera de reintento creciente con tope', () => {
    expect(retryDelayMs(0)).toBe(5_000)
    expect(retryDelayMs(1)).toBe(10_000)
    expect(retryDelayMs(3)).toBe(40_000)
    expect(retryDelayMs(20)).toBe(300_000)
  })
})
