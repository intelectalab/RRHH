import { AuthShell } from '@/modules/identity/AuthShell'
import { PartnerEntry } from '@/modules/partners/PartnerEntry'

export default function EstudioEntrarPage() {
  return (
    <AuthShell>
      <PartnerEntry />
    </AuthShell>
  )
}
