import { Suspense } from 'react'
import { CommunicationsScreen } from '@/modules/communications/CommunicationsScreen'

export default function ComunicacionesPage() {
  return (
    <Suspense>
      <CommunicationsScreen />
    </Suspense>
  )
}
