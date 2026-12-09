import { OfferResponse } from '@/modules/recruiting/CandidateLinks'

export default async function OfertaPage({ params }: { params: Promise<{ token: string }> }) {
  const { token } = await params
  return <OfferResponse token={token} />
}
