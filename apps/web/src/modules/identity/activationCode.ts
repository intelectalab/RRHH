export const ACTIVATION_CODE_LENGTH = 8

/** SEG-2 · El código se muestra como «1234 5678»: al pegarlo se quitan los espacios sin perder dígitos. */
export function cleanActivationCode(value: string): string {
  return value.replace(/\D/g, '').slice(0, ACTIVATION_CODE_LENGTH)
}
