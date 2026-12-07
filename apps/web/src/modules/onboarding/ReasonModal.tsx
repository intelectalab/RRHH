'use client'

import { useState } from 'react'
import { useT } from '@/lib/useT'
import { Modal } from '@/ui/components/Modal'

/** Pide un motivo obligatorio (pausar, cancelar, omitir, observar, quitar cumplimiento). */
export function ReasonModal({ title, onClose, onSubmit }: { title: string; onClose: () => void; onSubmit: (reason: string) => Promise<void> }) {
  const { t } = useT()
  const [reason, setReason] = useState('')
  return (
    <Modal title={title} size="s" onClose={onClose} footer={<>
      <button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button>
      <button type="button" className="btn btn-primary" disabled={reason.trim().length < 3} onClick={() => void onSubmit(reason.trim())}>{t('common.save')}</button>
    </>}>
      <label className="form-label" htmlFor="onb-reason">{t('onb.reason')} *</label>
      <textarea id="onb-reason" className="form-control" rows={3} value={reason} onChange={(e) => setReason(e.target.value)} />
    </Modal>
  )
}
