import { PreboardingPortal } from '@/modules/onboarding/PreboardingPortal'

export default async function PreingresoPage({ params }: { params: Promise<{ token: string }> }) {
  const { token } = await params
  return <PreboardingPortal token={token} />
}
