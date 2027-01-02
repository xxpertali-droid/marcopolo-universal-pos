import axios from 'axios'

// Production builds MUST carry VITE_API_URL (vite.config.js refuses to build
// without it). The localhost fallback is dev-only so a production bundle can
// never silently call the developer's machine.
const baseURL =
  import.meta.env.VITE_API_URL ||
  (import.meta.env.DEV ? 'http://127.0.0.1:8000/api/v1' : '')
const TOKEN_KEY = 'marcopolo_token'

export const getToken = () => {
  try { return localStorage.getItem(TOKEN_KEY) } catch { return null }
}

export const setToken = (t) => {
  try {
    if (t) localStorage.setItem(TOKEN_KEY, t)
    else localStorage.removeItem(TOKEN_KEY)
  } catch { /* storage unavailable */ }
}

export const api = axios.create({
  baseURL,
  headers: { Accept: 'application/json' },
})

api.interceptors.request.use((config) => {
  const token = getToken()
  if (token) config.headers.Authorization = `Bearer ${token}`
  return config
})

api.interceptors.response.use(
  (res) => res,
  (err) => {
    if (err.response?.status === 401) {
      setToken(null)
      window.dispatchEvent(new Event('marcopolo:unauthorized'))
    }
    return Promise.reject(err)
  }
)

export default api
