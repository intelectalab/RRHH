import { CertificateCheck } from '@/modules/learning/CertificateCheck'

export default async function VerificarCertificadoPage({ params }: { params: Promise<{ code: string }> }) {
  const { code } = await params
  return <CertificateCheck code={code} />
}
