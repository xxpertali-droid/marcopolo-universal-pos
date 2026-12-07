import '@testing-library/jest-dom/vitest'
import { vi } from 'vitest'

// jsdom provides localStorage in the test environment; ensure a clean slate and
// stub any browser APIs the app touches that jsdom lacks.
if (typeof globalThis.matchMedia !== 'function') {
  globalThis.matchMedia = vi.fn().mockImplementation((q) => ({
    matches: false,
    media: q,
    addListener: () => {},
    removeListener: () => {},
    addEventListener: () => {},
    removeEventListener: () => {},
    dispatchEvent: () => false,
  }))
}
