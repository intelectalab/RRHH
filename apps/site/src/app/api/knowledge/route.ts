import { NextResponse, type NextRequest } from 'next/server'
import { content, href, isLocale } from '@/lib/i18n'
import { ARTICLES, SOLUTIONS, type Block } from '@/lib/pages'

/**
 * WEB-10 · Contenido publicado del sitio para el chatbot de la plataforma (adaptador HTTP del puerto SiteKnowledge):
 * preguntas frecuentes, páginas de producto, soluciones y artículos del blog. Solo lo que ya es público; la API lo
 * pide por la red interna (SITE_INTERNAL_URL). Búsqueda simple por palabras en común.
 */
type Entry = { id: string; title: string; body: string; url: string }

function plain(blocks: Block[]): string {
  return blocks.map((b) => (b.type === 'ul' ? b.items.join('. ') : b.text)).join('\n').replace(/\s*\[validar[^\]]*\]/g, '')
}

function entries(lang: string): Entry[] {
  const t = content(lang)
  const out: Entry[] = t.home.faq.map((f, i) => ({ id: `faq:home:${i}`, title: f.q, body: f.a, url: href(lang, '/') }))
  for (const [slug, p] of Object.entries(t.products)) {
    out.push({ id: `page:${slug}`, title: p.headline, body: `${p.description}\n${p.features.join('. ')}`, url: href(lang, `/${slug}`) })
    p.faq.forEach((f, i) => out.push({ id: `faq:${slug}:${i}`, title: f.q, body: f.a, url: href(lang, `/${slug}`) }))
  }
  if (lang === 'es') {
    for (const s of SOLUTIONS) out.push({ id: `solution:${s.slug}`, title: s.name, body: `${s.lead}\n${plain(s.blocks)}`, url: href('es', `/soluciones/${s.slug}`) })
    for (const a of ARTICLES) out.push({ id: `article:${a.slug}`, title: a.title, body: `${a.description}\n${plain(a.blocks)}`, url: href('es', `/blog/${a.slug}`) })
  }
  return out
}

function words(text: string): string[] {
  return Array.from(new Set(text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().split(/[^a-z0-9]+/).filter((w) => w.length > 3)))
}

export function GET(request: NextRequest): NextResponse {
  const q = (request.nextUrl.searchParams.get('q') ?? '').slice(0, 500)
  const rawLang = request.nextUrl.searchParams.get('locale') ?? 'es'
  const lang = isLocale(rawLang) ? rawLang : 'es'
  const limit = Math.min(10, Math.max(1, Number(request.nextUrl.searchParams.get('limit') ?? 5) || 5))
  const asked = words(q)
  const scored = entries(lang)
    .map((e) => ({ e, score: words(`${e.title} ${e.title} ${e.body}`).filter((w) => asked.includes(w)).length }))
    .filter((x) => x.score > 0)
    .sort((a, b) => b.score - a.score)
    .slice(0, limit)
  return NextResponse.json({ data: scored.map((x) => ({ ...x.e, body: x.e.body.slice(0, 4000) })) })
}
