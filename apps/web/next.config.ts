import type { NextConfig } from 'next'

const nextConfig: NextConfig = {
  // Strict mode para detectar efectos no deseados
  reactStrictMode: true,
  poweredByHeader: false,

  // QA-12 · Cabeceras de seguridad de la aplicación (la API pone las suyas). Cámara y ubicación solo para la propia
  // aplicación (marcación con selfie y geocerca); nunca se muestra dentro de un marco de otro sitio.
  async headers() {
    return [
      {
        source: '/((?!api/).*)',  // las respuestas de la API llevan sus propias cabeceras
        headers: [
          { key: 'X-Content-Type-Options', value: 'nosniff' },
          { key: 'Referrer-Policy', value: 'strict-origin-when-cross-origin' },
          { key: 'X-Frame-Options', value: 'SAMEORIGIN' },
          { key: 'Content-Security-Policy', value: `script-src 'self' 'unsafe-inline'${process.env.NODE_ENV === 'development' ? " 'unsafe-eval'" : ''}; frame-ancestors 'self'; base-uri 'self'; object-src 'none'` },
          { key: 'Cross-Origin-Opener-Policy', value: 'same-origin' },
          { key: 'Permissions-Policy', value: 'camera=(self), geolocation=(self), microphone=(), payment=(), usb=()' },
        ],
      },
    ]
  },

  // La API corre en el container "api"; en local se expone en 8000
  async rewrites() {
    return [
      {
        source: '/api/:path*',
        destination: `${process.env.NEXT_PUBLIC_API_URL ?? 'http://localhost:8000/api'}/:path*`,
      },
    ]
  },
}

export default nextConfig

