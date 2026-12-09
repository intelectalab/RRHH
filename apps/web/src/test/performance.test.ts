import { describe, expect, it } from 'vitest'
import { answerFor, answersPayload, upsertAnswer, type Answer } from '@/modules/performance/performance'

describe('DES-4 · respuestas del formulario', () => {
  it('reemplaza la respuesta de la misma pregunta o competencia y agrega las nuevas', () => {
    let answers: Answer[] = []
    answers = upsertAnswer(answers, { question_id: 'q1', rating: '3' })
    answers = upsertAnswer(answers, { section_id: 's1', competency_id: 'c1', rating: '4' })
    answers = upsertAnswer(answers, { question_id: 'q1', rating: '5' })
    expect(answers).toHaveLength(2)
    expect(answerFor(answers, { question_id: 'q1' })?.rating).toBe('5')
    expect(answerFor(answers, { section_id: 's1', competency_id: 'c1' })?.rating).toBe('4')
  })

  it('solo envía respuestas con calificación o comentario', () => {
    const payload = answersPayload([{ question_id: 'q1', rating: '' }, { question_id: 'q2', comment: '  ' }, { question_id: 'q3', comment: 'Bien' }])
    expect(payload).toEqual([{ question_id: 'q3', section_id: null, competency_id: null, rating: null, comment: 'Bien' }])
  })
})
