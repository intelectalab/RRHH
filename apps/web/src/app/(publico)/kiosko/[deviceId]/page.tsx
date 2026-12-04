import { KioskScreen } from '@/modules/attendance/KioskScreen'

export default async function KioskoPage({ params }: { params: Promise<{ deviceId: string }> }) {
  const { deviceId } = await params
  return <KioskScreen deviceId={deviceId} />
}
