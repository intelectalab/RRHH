import { PublicSurveyScreen } from '@/modules/surveys/PublicSurveyScreen'

export default async function EncuestaPublicaPage({ params }: { params: Promise<{ code: string }> }) {
  const { code } = await params
  return <PublicSurveyScreen code={code} />
}
