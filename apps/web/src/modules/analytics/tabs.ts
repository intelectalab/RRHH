import type { Tab } from '@/ui/components/PageHeader'

/** ANA · RPT · Pestañas de la sección de analítica (solo las que el usuario puede abrir). */
export function analyticsTabs(t: (k: string) => string, active: string, can: (p: string) => boolean): Tab[] {
  const tabs: Array<Tab & { show: boolean }> = [
    { href: '/analitica', label: t('analytics.tab_executive'), active: active === '/analitica', show: can('analytics.metrics.view') },
    { href: '/analitica/tableros', label: t('analytics.tab_dashboards'), active: active === '/analitica/tableros', show: can('analytics.dashboards.view') },
    { href: '/analitica/reportes', label: t('analytics.tab_reports'), active: active === '/analitica/reportes', show: can('reports.reports.view') },
  ]
  return tabs.filter((x) => x.show).map(({ show: _show, ...tab }) => tab)
}
