import { AuthShell } from '@/modules/identity/AuthShell'
import { SsoCallback } from '@/modules/integrations/SsoCallback'

export default function IngresarSsoPage() {
  return (
    <AuthShell>
      <SsoCallback />
    </AuthShell>
  )
}
