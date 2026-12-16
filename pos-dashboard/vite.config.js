import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'

export default defineConfig({
  plugins: [react(), tailwindcss()],
  server: {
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
})
