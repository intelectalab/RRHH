import { PublicGrievanceScreen } from '@/modules/grievances/PublicGrievanceScreen'

export default async function DenunciaPublicaPage({ params }: { params: Promise<{ slug: string }> }) {
  const { slug } = await params
  return <PublicGrievanceScreen slug={slug} />
}
