import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'

export default defineConfig({
  plugins: [react(), tailwindcss()],
  // Dev proxy: the frontend uses VITE_API_URL=/api/v1 (relative), so API calls
  // must be forwarded to the Laravel backend on 8000. Without this, /api/*
  // requests hit the Vite dev server and 404, and login shows a misleading
  // "Invalid credentials" (the frontend's own i18n fallback string).
  server: {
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
