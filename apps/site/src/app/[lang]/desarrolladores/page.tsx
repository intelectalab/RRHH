import type { Metadata } from 'next'
import { SiteShell } from '@/components/Shell'
import { fetchCatalog } from '@/lib/catalog'
import { fetchChangelog, fetchReference, openApiUrl } from '@/lib/developer'
import { content, fill, isLocale, type Locale } from '@/lib/i18n'
import { pageMetadata } from '@/lib/seo'

/** API-2 · Portal de desarrolladores: guía de inicio, referencia generada desde el contrato, webhooks, MCP y cambios. */
export const revalidate = 300

export async function generateMetadata({ params }: { params: Promise<{ lang: string }> }): Promise<Metadata> {
  const { lang } = await params
  const t = content(lang)
  return pageMetadata(lang, '/desarrolladores', t.meta.developers.title, t.meta.developers.description)
}

export default async function Page({ params }: { params: Promise<{ lang: string }> }) {
  const { lang: raw } = await params
  const lang: Locale = isLocale(raw) ? raw : 'es'
  const t = content(lang)
  const [catalog, reference, changelog] = await Promise.all([fetchCatalog(), fetchReference(lang), fetchChangelog(lang)])
  const d = t.developers

  return (
    <SiteShell lang={lang} catalog={catalog} path="/desarrolladores">
      <div className="phero">
        <div className="wrap">
          <h1>{d.title}</h1>
          <p className="lead">{d.text}</p>
          <p><a className="btn btn-sec" href={openApiUrl()}>{d.openapi}</a></p>
        </div>
      </div>
      <section className="sec-sm">
        <div className="wrap narrow">
          <h2>{d.start_title}</h2>
          <ol>
            {d.start_steps.map((s) => <li key={s}>{s}</li>)}
          </ol>
          <pre><code>{'curl https://<host>/api/v1/employments \\\n  -H "Authorization: Bearer ghr_…"'}</code></pre>
          <h2>{d.webhooks_title}</h2>
          <p>{d.webhooks_text}</p>
          <pre><code>{'X-Gestia-Signature: t=<unix>,v1=HMAC_SHA256(secret, "<t>.<body>")'}</code></pre>
          <h2>{d.mcp_title}</h2>
          <p>{d.mcp_text}</p>
          <h2>{d.sandbox_title}</h2>
          <p>{d.sandbox_text}</p>
        </div>
      </section>
      <section className="sec-sm">
        <div className="wrap">
          <h2>{d.reference_title}</h2>
          {reference === null && <p>{d.unavailable}</p>}
          {reference && <p>{fill(d.reference_count, { n: reference.operations, groups: reference.groups.length })}</p>}
          {reference?.groups.map((g) => (
            <details key={g.tag}>
              <summary><b>{g.tag}</b> · {g.operations.length}</summary>
              <ul>
                {g.operations.map((o) => <li key={`${o.method} ${o.path}`}><code>{o.method} {o.path}</code> — {o.summary}</li>)}
              </ul>
            </details>
          ))}
        </div>
      </section>
      <section className="sec-sm">
        <div className="wrap narrow">
          <h2>{d.changelog_title}</h2>
          {changelog && <p>{changelog.policy.text}</p>}
          <ul>
            {changelog?.entries.map((e) => <li key={`${e.date}-${e.title}`}><b>{e.date} · {e.version}</b> — {e.title}: {e.description}</li>)}
          </ul>
        </div>
      </section>
    </SiteShell>
  )
}
