import axios from 'axios'

const baseURL = import.meta.env.VITE_API_URL || 'http://127.0.0.1:8000/api/v1'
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
  // Tell the backend which locale to return validation / framework messages in.
  // The locale is the same one LocaleContext persists, so a localized API error
  // matches the language the user is currently seeing. Read from storage so the
  // interceptor stays stateless (no React dependency); falls back to 'en'.
  try {
    const locale = localStorage.getItem('marcopolo:locale') || 'en'
    config.headers['X-Locale'] = locale
  } catch { /* storage unavailable */ }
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
