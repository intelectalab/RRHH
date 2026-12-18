import type { NextConfig } from 'next'

/**
 * WEB-1 · Sitio comercial gestiahr.com: aplicación aparte de la del cliente y de la consola. Solo habla con la
 * API pública de la plataforma (/api/v1/public/*) desde el servidor; nunca con la base de las organizaciones.
 */
const nextConfig: NextConfig = {
  reactStrictMode: true,
  poweredByHeader: false,
  // WEB-9 · Redirecciones permanentes desde las rutas del diseño de referencia (y sus versiones .html) a las publicadas.
  async redirects() {
    const solutions = ['legajo-digital', 'vacaciones-y-record-vacacional', 'control-de-asistencia', 'boletas-de-pago-electronicas', 'calculo-de-cts',
      'calculo-de-gratificaciones', 'liquidacion-de-beneficios-sociales', 'plame-y-t-registro', 'software-de-planillas', 'retail', 'agroindustria',
      'empresas-de-servicios', 'estudios-contables']
    const legal = ['terminos', 'privacidad', 'cookies', 'tratamiento-de-datos']
    const map: [string, string][] = [
      ...solutions.map((s): [string, string] => [s, `/soluciones/${s}`]),
      ...legal.map((s): [string, string] => [s, `/legal/${s}`]),
      ['libro-reclamaciones', '/libro-de-reclamaciones'],
      ['reclamo-confirmado', '/libro-de-reclamaciones'],
      ['calculadora', '/simulador'],
    ]
    return map.flatMap(([from, to]) => [
      { source: `/${from}`, destination: to, permanent: true },
      { source: `/${from}.html`, destination: to, permanent: true },
      { source: '/:lang(en|pt)/' + from, destination: `/:lang${to}`, permanent: true },
    ])
  },
  async headers() {
    return [
      {
        source: '/:path*',
        headers: [
          { key: 'X-Content-Type-Options', value: 'nosniff' },
          { key: 'Referrer-Policy', value: 'strict-origin-when-cross-origin' },
          { key: 'X-Frame-Options', value: 'DENY' },
        ],
      },
    ]
  },
}

export default nextConfig
