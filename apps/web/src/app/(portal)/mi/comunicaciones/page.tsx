import { Suspense } from 'react'
import { CommunicationsScreen } from '@/modules/communications/CommunicationsScreen'

export default function MisComunicacionesPage() {
  return (
    <Suspense>
      <CommunicationsScreen portal />
    </Suspense>
  )
}
