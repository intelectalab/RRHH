import { describe, expect, it } from 'vitest'
import { money, numOrNull, targetField } from '@/modules/learning/learning'
import { answerValue, moveItem } from '@/modules/learning/types'
import { helpScreenFor } from '@/modules/help/screens'
import es from '../../messages/es.json'
import en from '../../messages/en.json'
import pt from '../../messages/pt.json'

describe('LMS · pantallas de aprendizaje', () => {
  it('arrastrar una lección la mueve sin perder ninguna', () => {
    expect(moveItem(['a', 'b', 'c'], 2, 0)).toEqual(['c', 'a', 'b'])
    expect(moveItem(['a', 'b', 'c'], 0, 1)).toEqual(['b', 'a', 'c'])
    expect(moveItem(['a', 'b'], 0, 5)).toEqual(['a', 'b'])
  })

  it('la respuesta viaja según el tipo de pregunta; la nota la calcula la API', () => {
    expect(answerValue('multiple', ['x', 'y'])).toEqual(['x', 'y'])
    expect(answerValue('multiple', undefined)).toEqual([])
    expect(answerValue('true_false', 'false')).toBe(false)
    expect(answerValue('single', 'casco')).toBe('casco')
    expect(answerValue('single', undefined)).toBeNull()
  })

  it('montos como {amount, currency} y destinos de asignación', () => {
    expect(money(' 1500.50 ', 'PEN')).toEqual({ amount: '1500.50', currency: 'PEN' })
    expect(money('', 'PEN')).toBeUndefined()
    expect(numOrNull('')).toBeNull()
    expect(targetField('job_profile')).toBe('job_profile_id')
    expect(targetField('all')).toBeNull()
  })

  it('cada pantalla tiene ayuda y los textos existen en los tres idiomas', () => {
    expect(helpScreenFor('/aprendizaje/cursos')).toBe('learning.courses')
    expect(helpScreenFor('/aprendizaje/plan-anual')).toBe('learning.plan')
    expect(helpScreenFor('/mi/cursos')).toBe('portal.courses')
    const keys = Object.keys(es.lms).sort()
    expect(Object.keys(en.lms).sort()).toEqual(keys)
    expect(Object.keys(pt.lms).sort()).toEqual(keys)
  })
})
