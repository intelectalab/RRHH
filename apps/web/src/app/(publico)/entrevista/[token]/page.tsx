import { InterviewInvitation } from '@/modules/recruiting/CandidateLinks'

export default async function EntrevistaPage({ params }: { params: Promise<{ token: string }> }) {
  const { token } = await params
  return <InterviewInvitation token={token} />
}
