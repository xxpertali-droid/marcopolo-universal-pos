import React from 'react'
import { createRoot } from 'react-dom/client'
import App from './App.jsx'
import { installSelectEnhancer } from './components/installSelectEnhancer.jsx'
import './index.css'

createRoot(document.getElementById('root')).render(
  <React.StrictMode>
    <App />
  </React.StrictMode>
)

// Give every native <select> the app's styled, accessible dropdown popup.
installSelectEnhancer()

// Register the service worker for offline app-shell + image caching (production only).
if ('serviceWorker' in navigator && import.meta.env.PROD) {
  window.addEventListener('load', () => {
    navigator.serviceWorker.register('/sw.js').catch(() => {})
  })
}
