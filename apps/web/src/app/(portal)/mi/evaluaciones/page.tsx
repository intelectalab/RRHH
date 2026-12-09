import { Suspense } from 'react'
import { MyReviewsScreen } from '@/modules/performance/MyReviewsScreen'

export default function MisEvaluacionesPage() {
  return (
    <Suspense>
      <MyReviewsScreen />
    </Suspense>
  )
}
