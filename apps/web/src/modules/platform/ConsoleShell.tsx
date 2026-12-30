'use client'

import Link from 'next/link'
import { usePathname, useRouter } from 'next/navigation'
import { createContext, useContext, useEffect, useState, type ReactNode } from 'react'
import { useT } from '@/lib/useT'
import { BrandMark } from '@/ui/components/BrandMark'
import { BrandName } from '@/ui/components/BrandName'
import { Icon } from '@/ui/components/Icon'
import { initials } from '@/ui/components/PersonPicker'
import { LoadGuard } from '@/modules/session/LoadGuard'
import { ShellTitleProvider, useShellTitle } from '@/modules/session/ShellTitle'
import { consoleApi, type ConsoleMe } from './consoleApi'
import { activeConsoleHref, consoleMenu, CONSOLE_GROUPS, type ConsoleLink } from './consoleMenu'

const Ctx = createContext<ConsoleMe | null>(null)
/** La misma clave que usa la aplicación: quien contrae la barra la ve contraída en ambas. */
const MIN_KEY = 'gestia.side_min'

/** Usuario de la consola con el segundo paso ya superado. */
export function useConsole(): ConsoleMe {
  const me = useContext(Ctx)
  if (!me) throw new Error('useConsole fuera de ConsoleShell')
  return me
}

function Frame({ me, children }: { me: ConsoleMe; children: ReactNode }) {
  const { t } = useT()
  const router = useRouter()
  const pathname = usePathname()
  const title = useShellTitle()
  const [drawer, setDrawer] = useState(false)
  const [min, setMin] = useState(false)

  useEffect(() => {
    try { setMin(window.localStorage.getItem(MIN_KEY) === '1') } catch { /* sin almacenamiento: barra completa */ }
  }, [])
  useEffect(() => setDrawer(false), [pathname])
  useEffect(() => {
    if (!drawer) return
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') setDrawer(false) }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [drawer])

  async function logout() {
    try { await consoleApi.post('/auth/logout', {}) } finally { router.replace('/plataforma/ingresar') }
  }

  function toggleMin() {
    setMin((v) => {
      try { window.localStorage.setItem(MIN_KEY, v ? '0' : '1') } catch { /* preferencia solo en memoria */ }
      return !v
    })
  }

  const items = consoleMenu(me.permissions)
  const current = activeConsoleHref(pathname, items)
  const navLink = (m: ConsoleLink) => (
    <Link key={m.href} href={m.href} className={`nav${m.href === current ? ' on' : ''}`} aria-current={m.href === current ? 'page' : undefined} title={min ? t(m.key) : undefined}>
      <Icon name={m.icon} size={20} />
      <span className="l">{t(m.key)}</span>
    </Link>
  )

  return (
    <div className={`app${min ? ' min' : ''}${drawer ? ' sopen' : ''}`}>
      <a href="#contenido" className="saltar">{t('shell.skip')}</a>
      <aside className="side" id="menu-principal" aria-label={t('console.menu')}>
        <div className="brand">
          <Link className="logo" href="/plataforma" aria-label={t('console.home_aria')}>
            <BrandMark />
            <BrandName />
          </Link>
          <button type="button" className="sbtn side-min" onClick={toggleMin} aria-label={t(min ? 'shell.expand_menu' : 'shell.collapse_menu')} aria-pressed={min}>
            <Icon name="sidebar" />
          </button>
          <button type="button" className="sbtn side-close" onClick={() => setDrawer(false)} aria-label={t('shell.close_menu')}>
            <Icon name="close" />
          </button>
        </div>
        <div className="side-user">
          <span className="av" aria-hidden="true">{initials(me.user.full_name)}</span>
          <div>
            <b>{me.user.full_name}</b>
            <span className="r">{me.user.role_label}</span>
          </div>
        </div>
        <nav className="side-nav">
          {CONSOLE_GROUPS.map((g) => {
            const inGroup = items.filter((m) => m.group === g)
            if (inGroup.length === 0) return null
            return (
              <div key={g} className="side-grupo" role="group" aria-labelledby={`side-g-${g}`}>
                <div className="side-sec" id={`side-g-${g}`}>{t(`console.group_${g}`)}</div>
                {inGroup.map(navLink)}
              </div>
            )
          })}
        </nav>
        <div className="side-foot">
          <div className="side-sec">{t('shell.account_section')}</div>
          {items.filter((m) => m.group === 'account').map(navLink)}
          <button type="button" className="nav" onClick={() => void logout()} title={min ? t('shell.logout') : undefined}>
            <Icon name="signOut" size={20} />
            <span className="l">{t('shell.logout')}</span>
          </button>
        </div>
      </aside>
      {drawer && <div className="side-velo" onClick={() => setDrawer(false)} aria-hidden="true" />}

      <div className="app-main">
        <header className="top">
          <button type="button" className="ibtn top-menu" onClick={() => setDrawer(true)} aria-label={t('shell.open_menu')} aria-expanded={drawer} aria-controls="menu-principal">
            <Icon name="menu" />
          </button>
          <div className="top-t">
            <span className="crumb">{[t('console.crumb'), me.user.role_label].join(' · ')}</span>
            {title && <h1 className="ttl">{title}</h1>}
          </div>
        </header>
        <div className="app-content"><LoadGuard>{children}</LoadGuard></div>
      </div>
    </div>
  )
}

/**
 * SAS-1 · Armazón de la consola (docs/10 §3.12): el mismo de la aplicación, con la barra lateral azul.
 * El menú sale de los permisos del rol interno; el servidor también los valida.
 */
export function ConsoleShell({ children }: { children: ReactNode }) {
  const router = useRouter()
  const [me, setMe] = useState<ConsoleMe | null>(null)

  useEffect(() => {
    consoleApi.get<{ data: ConsoleMe }>('/me')
      .then((r) => (r.data.mfa_step === 'ok' ? setMe(r.data) : router.replace('/plataforma/ingresar')))
      .catch(() => router.replace('/plataforma/ingresar'))
  }, [router])

  if (!me) return <div className="main" aria-busy="true"><span className="esq" style={{ width: 240 }} /></div>

  return (
    <Ctx.Provider value={me}>
      <ShellTitleProvider>
        <Frame me={me}>{children}</Frame>
      </ShellTitleProvider>
    </Ctx.Provider>
  )
}
