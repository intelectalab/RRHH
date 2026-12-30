'use client'

import { useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'

type Batch = { id: string; status: string; has_file?: boolean; transmission_status?: string | null }
type Integration = { id: string; name: string; status: string }

/**
 * INT-3 · Envío del lote por la conexión directa del banco: pedir (con el archivo ya generado), aprobar (otra persona;
 * el servidor lo exige) y leer el resultado para conciliar. Sin conexión, el archivo sigue siendo la alternativa.
 */
export function BankTransmissionActions({ batch, run }: { batch: Batch; run: (fn: () => Promise<unknown>, done: string) => Promise<void> }) {
  const { t } = useT()
  const { can } = useSession()
  const [banks, setBanks] = useState<Integration[]>([])
  const [bank, setBank] = useState('')
  const canRequest = can('integrations.bank.request_transmission')
  useEffect(() => {
    if (!canRequest || !can('integrations.connections.view') || batch.status !== 'generated' || batch.transmission_status) return
    void api.get<{ data: Integration[] }>('/integrations?filter[category]=bank').then((r) => setBanks(r.data.filter((i) => i.status === 'active'))).catch(loadFailed())
  }, [batch.status, batch.transmission_status, canRequest, can])

  return (
    <>
      {batch.transmission_status && <span className="tag in">{t(`intg.bank_status_${batch.transmission_status}`)}</span>}{' '}
      {canRequest && batch.status === 'generated' && !batch.transmission_status && banks.length > 0 && (
        <>
          <select aria-label={t('intg.bank_choose')} className="form-control form-control-sm" style={{ display: 'inline-block', width: 'auto' }} value={bank} onChange={(e) => setBank(e.target.value)}>
            <option value="" />{banks.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</select>{' '}
          <button type="button" className="btn btn-sec btn-sm" disabled={!bank} onClick={() => void run(() => api.post(`/payroll-payment-batches/${batch.id}/request-transmission`, { integration_id: bank }), 'intg.bank_requested')}>{t('intg.bank_send')}</button>
        </>
      )}
      {can('integrations.bank.approve_transmission') && batch.transmission_status === 'pending_approval' && (
        <button type="button" className="btn btn-sec btn-sm" onClick={() => void run(() => api.post(`/payroll-payment-batches/${batch.id}/approve-transmission`, {}), 'intg.bank_approved')}>{t('intg.bank_approve')}</button>
      )}
      {canRequest && batch.status === 'sent' && batch.transmission_status === 'sent' && (
        <button type="button" className="btn btn-sec btn-sm" onClick={() => void run(() => api.post(`/payroll-payment-batches/${batch.id}/fetch-results`, {}), 'intg.bank_fetched')}>{t('intg.bank_fetch')}</button>
      )}
    </>
  )
}
