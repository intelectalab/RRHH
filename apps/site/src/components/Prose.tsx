import Link from 'next/link'
import type { ReactNode } from 'react'
import { href, type Locale } from '@/lib/i18n'
import { markValidation, type Block } from '@/lib/pages'

/** Resalta lo que aún está «por definir» en un documento en revisión. */
function inline(text: string): ReactNode {
  const parts = markValidation(text).split(/(\[[^\]]*por definir[^\]]*\])/)
  return parts.map((part, i) => (part.startsWith('[') && part.includes('por definir') ? <mark key={i}>{part}</mark> : part))
}

/** Cuerpo de un artículo, una página de solución o un documento legal. */
export function Prose({ blocks }: { blocks: Block[] }) {
  return (
    <div className="prose">
      {blocks.map((b, i) => {
        if (b.type === 'ul') return <ul key={i}>{b.items.map((it) => <li key={it}>{inline(it)}</li>)}</ul>
        if (b.type === 'h2') return <h2 key={i}>{inline(b.text)}</h2>
        if (b.type === 'h3') return <h3 key={i}>{inline(b.text)}</h3>
        return <p key={i}>{inline(b.text)}</p>
      })}
    </div>
  )
}

/** Datos estructurados para buscadores (schema.org). */
export function JsonLd({ data }: { data: Record<string, unknown> | Record<string, unknown>[] }) {
  return <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: JSON.stringify(data).replace(/</g, '\\u003c') }} />
}

/** Migas de pan visibles (las mismas del BreadcrumbList). */
export function Crumbs({ lang, items }: { lang: Locale; items: { name: string; path: string }[] }) {
  return (
    <nav className="crumbs" aria-label="breadcrumb">
      {items.map((it, i) => (
        <span key={it.path}>{i > 0 && ' / '}{i < items.length - 1 ? <Link href={href(lang, it.path)}>{it.name}</Link> : <span aria-current="page">{it.name}</span>}</span>
      ))}
    </nav>
  )
}
