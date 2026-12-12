import { ReportRunScreen } from '@/modules/reports/ReportRunScreen'

export default async function EjecucionReportePage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params
  return <ReportRunScreen id={id} />
}
