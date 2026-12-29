import { describe, expect, it } from 'vitest'
import { cleanActivationCode } from '@/modules/identity/activationCode'

describe('SEG-2 · código de activación', () => {
  it('conserva los 8 dígitos al pegarlo con espacio', () => {
    expect(cleanActivationCode('1234 5678')).toBe('12345678')
    expect(cleanActivationCode(' 1234-5678 ')).toBe('12345678')
  })

  it('no admite letras ni más de 8 dígitos', () => {
    expect(cleanActivationCode('12a34567890')).toBe('12345678')
  })
})
