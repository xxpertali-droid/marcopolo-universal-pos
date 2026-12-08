import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'

export default defineConfig({
  plugins: [react(), tailwindcss()],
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
