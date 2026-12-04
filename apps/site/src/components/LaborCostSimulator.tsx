'use client'

import { useState, type FormEvent } from 'react'
import { fill, type Content, type Locale } from '@/lib/i18n'
import { LABOR_REGIMES, captchaToken, publicCall } from '@/lib/publicApi'

type Money = { amount: string; currency: string }
type Parameter = { code: string; value: string | null; valid_from: string | null; legal_source: string | null; pending_validation: boolean }
type Line = { process: string; concept_code: string; concept_name: string; kind: string; amount: Money; parameters: Parameter[] }
type Result = {
  as_of: string
  monthly: { gross: Money; employee_deductions: Money; net: Money; employer_contributions: Money; employer_cost: Money }
  annual: { gratifications: Money; cts: Money; total: Money }
  average_monthly_cost: Money
  lines: Line[]
}

/**
 * PRV-5 · Simulador de costo laboral. El navegador solo envía los datos y muestra lo que devuelve la API (regla 11):
 * el cálculo lo hace el motor de planilla con los parámetros vigentes, y cada monto trae su parámetro y su norma.
 */
export function LaborCostSimulator({ lang, t }: { lang: Locale; t: Content }) {
  const s = t.simulator
  const [result, setResult] = useState<Result | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const fmt = (m: Money) => `${m.currency} ${new Intl.NumberFormat(lang, { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(m.amount))}`

  const submit = async (e: FormEvent<HTMLFormElement>) => {
    e.preventDefault()
    const f = new FormData(e.currentTarget)
    setBusy(true)
    setError(null)
    const r = await publicCall<Result>('POST', 'labor-cost-simulations', {
      monthly_salary: String(f.get('monthly_salary') ?? '').replace(',', '.'),
      labor_regime: f.get('labor_regime'), pension_system: f.get('pension_system'), family_allowance: f.get('family_allowance') === 'on',
      captcha_token: captchaToken(),
    })
    setBusy(false)
    if (r.ok) setResult(r.data)
    else setError(r.status === 429 ? s.limit : s.error)
  }

  const rows: [string, Money][] = result === null ? [] : [
    [s.gross, result.monthly.gross], [s.deductions, result.monthly.employee_deductions], [s.net, result.monthly.net],
    [s.employer, result.monthly.employer_contributions], [s.employer_cost, result.monthly.employer_cost],
  ]

  return (
    <div className="sim">
      <form className="form" onSubmit={(e) => void submit(e)}>
        <label>{s.salary}<input name="monthly_salary" inputMode="decimal" required /></label>
        <label>{s.regime}
          <select name="labor_regime" defaultValue="pe_general">
            {LABOR_REGIMES.map((r) => <option key={r} value={r}>{s[`regime_${r}` as keyof typeof s]}</option>)}
          </select>
        </label>
        <label>{s.pension}
          <select name="pension_system" defaultValue="onp">
            <option value="onp">{s.pension_onp}</option>
            <option value="afp">{s.pension_afp}</option>
          </select>
        </label>
        <label className="check"><input type="checkbox" name="family_allowance" /> {s.family}</label>
        <button type="submit" className="btn btn-primary" disabled={busy}>{busy ? s.loading : s.submit}</button>
      </form>
      {error && <p className="form-error" role="alert">{error}</p>}
      {result && (
        <div className="sim-result" aria-live="polite">
          <p className="note">{fill(s.as_of, { month: result.as_of })}</p>
          <h2>{s.monthly}</h2>
          <table className="slip-t"><tbody>{rows.map(([label, m]) => <tr key={label}><td>{label}</td><td>{fmt(m)}</td></tr>)}</tbody></table>
          <h2>{s.annual}</h2>
          <table className="slip-t">
            <tbody>
              <tr><td>{s.gratifications}</td><td>{fmt(result.annual.gratifications)}</td></tr>
              <tr><td>{s.cts}</td><td>{fmt(result.annual.cts)}</td></tr>
              <tr><td>{s.annual_total}</td><td>{fmt(result.annual.total)}</td></tr>
              <tr><td>{s.average}</td><td>{fmt(result.average_monthly_cost)}</td></tr>
            </tbody>
          </table>
          <h2>{s.detail}</h2>
          <table className="slip-t">
            <tbody>
              {result.lines.map((l) => (
                <tr key={l.process + l.concept_code}>
                  <td>
                    {s[`process_${l.process}` as keyof typeof s]} · {l.concept_name}
                    {l.parameters.map((p) => (
                      <div key={p.code} className="note">{`${s.parameter}: ${p.code} = ${p.value ?? '—'}`}{p.legal_source ? ` · ${s.source}: ${p.legal_source}` : ''}{p.pending_validation ? ` (${s.pending})` : ''}</div>
                    ))}
                  </td>
                  <td>{fmt(l.amount)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  )
}
