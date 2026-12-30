import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

/** UI-1 · Una clase de composición usada en una pantalla debe existir: sin ella la pantalla se ve apilada o sin formato. */
const SRC = join(__dirname, '..')
const files = (dir: string, ext: RegExp): string[] => readdirSync(dir).flatMap((n) => {
  const p = join(dir, n)
  return statSync(p).isDirectory() ? files(p, ext) : ext.test(n) ? [p] : []
})
const UTILITY = /^(row|g-\d|col(-(sm|md|lg))?-\d+|btn-[a-z]+|alert-[a-z]+|[mp][tbsexy]?-\d|gap-\d|d-[a-z-]+|flex-[a-z]+|align-items-[a-z]+|justify-content-[a-z]+|text-(start|end|danger|muted|secondary|nowrap)|fs-\d|fw-[a-z]+|sr-only|list-unstyled|table-[a-z]+|h[4-6]|w-100|h-100)$/

describe('UI-1 · clases de composición', () => {
  it('todas las que usan las pantallas están definidas', () => {
    const css = files(SRC, /\.css$/).map((f) => readFileSync(f, 'utf8')).join('\n')
    const defined = new Set([...css.matchAll(/\.(-?[A-Za-z_][\w-]*)/g)].map((m) => m[1]))
    const missing = new Set<string>()
    for (const f of files(SRC, /\.tsx$/)) {
      for (const m of readFileSync(f, 'utf8').matchAll(/className=(?:"([^"]*)"|\{`([^`]*)`\})/g)) {
        for (const c of (m[1] ?? m[2] ?? '').replace(/\$\{[^}]*\}/g, ' ').split(/\s+/)) {
          if (UTILITY.test(c) && !defined.has(c)) missing.add(c)
        }
      }
    }
    expect([...missing].sort()).toEqual([])
  })
})
