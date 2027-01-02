import { defineConfig, loadEnv } from 'vite'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'

const LOCAL_API_URL = /^https?:\/\/(localhost|127\.0\.0\.1|\[::1\])(:|\/|$)/

export default defineConfig(({ command, mode }) => {
  // Production builds must carry the deployed API URL. Without this guard a
  // missing .env.production silently falls back to the local dev URL baked into
  // the bundle (the Dec-31 package shipped http://127.0.0.1:8001/api/v1).
  if (command === 'build' && mode === 'production') {
    const env = loadEnv(mode, process.cwd(), '')
    if (!env.VITE_API_URL) {
      throw new Error(
        'VITE_API_URL is not set. Create pos-dashboard/.env.production with the deployed API URL ' +
          '(e.g. VITE_API_URL=https://api.example.com/api/v1) before running a production build.'
      )
    }
    if (LOCAL_API_URL.test(env.VITE_API_URL)) {
      throw new Error(
        `VITE_API_URL="${env.VITE_API_URL}" points at localhost. Production builds must use the public HTTPS API URL.`
      )
    }
  }

  return {
    plugins: [react(), tailwindcss()],
    build: {
      // Split the single 649 KB vendor chunk into stable, cacheable vendor
      // groups. The initial shell stays small; heavy libs (react-router, axios)
      // load on demand and are long-cached by filename hash.
      rollupOptions: {
        output: {
          manualChunks(id) {
            if (id.includes('node_modules')) {
              // jsPDF / autotable are only ever reached through the dynamic
              // import in utils/export.js. Returning undefined here keeps them in
              // that lazy chunk instead of the statically-preloaded `vendor`
              // chunk (otherwise every page load pays ~350 KB for PDF code).
              if (id.includes('jspdf')) return undefined
              // Same reasoning for the Urdu text reshaper (~5 KB): it is only
              // needed by the PDF export path.
              if (id.includes('arabic-persian-reshaper')) return undefined
              // jsPDF's own (required + optional) dependencies: fflate/fast-png
              // are required; html2canvas/canvg/dompurify/core-js are optional
              // and pulled in via jsPDF's dynamic imports. Left unassigned they
              // follow jsPDF into the lazy PDF chunk instead of bloating the
              // eagerly-preloaded `vendor` chunk (which would otherwise carry
              // html2canvas, canvg, dompurify, core-js and regenerator on every
              // page load even though PDF export is the only consumer).
              if (
                /node_modules\/(html2canvas|canvg|dompurify|core-js|regenerator-runtime|fflate|fast-png|iobuffer|pako|rgbcolor|stackblur-canvas|svg-pathdata|@babel\/runtime)\//.test(id)
              ) {
                return undefined
              }
              if (id.includes('react-router')) return 'vendor-router'
              if (id.includes('axios')) return 'vendor-axios'
              // `scheduler` is react-dom's dependency — keep it with react.
              if (id.includes('react') || id.includes('scheduler')) return 'vendor-react'
              return 'vendor'
            }
            return undefined
          },
        },
      },
      chunkSizeWarningLimit: 900,
    },
    server: {
      // Never watch local scratch/artifacts. Chrome debug profiles kept inside the
      // project hold OS-locked files (e.g. `Network/Cookies`); the watcher hits
      // EBUSY on them and Vite exits with ERR_CONNECTION_REFUSED in the browser.
      watch: {
        ignored: [
          '**/.chrome-debug*/**',
          '**/tmpframes/**',
          '**/dist/**',
          '**/*.log',
        ],
      },
      // Proxy the API to the Laravel backend so browser requests are same-origin.
      // This avoids CORS preflights and the connection-reuse hang that a cross-origin
      // setup hits against the single-threaded `php artisan serve` dev server
      // (React StrictMode's dev double-mount fires a second round of requests that
      // reused stale connections and hung). Production serves the real API URL.
      proxy: {
        '/api': {
          target: 'http://127.0.0.1:8000',
          changeOrigin: true,
        },
      },
    },
    test: {
      environment: 'jsdom',
      globals: true,
      setupFiles: ['./src/test/setup.js'],
      // Windows + Node 26: the default `threads`/`forks` pools intermittently fail
      // to spawn the runner ("Vitest failed to find the runner"). `vmThreads` is
      // stable and the full suite passes reliably with it.
      pool: 'vmThreads',
    },
  }
})
