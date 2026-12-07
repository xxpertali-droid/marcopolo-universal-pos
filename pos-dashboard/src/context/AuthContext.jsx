import { createContext, useContext, useEffect, useState } from 'react'
import api, { getToken, setToken } from '../api/client.js'

const AuthContext = createContext(null)

export function AuthProvider({ children }) {
  const [user, setUser] = useState(null)
  const [loading, setLoading] = useState(true)

  // Restore session on load if a token is present.
  useEffect(() => {
    if (!getToken()) { setLoading(false); return }
    api.get('/auth/me')
      .then((r) => setUser(r.data.data.user))
      .catch(() => setToken(null))
      .finally(() => setLoading(false))
  }, [])

  // When any request returns 401, clear the session.
  useEffect(() => {
    const onUnauthorized = () => { setUser(null); setLoading(false) }
    window.addEventListener('marcopolo:unauthorized', onUnauthorized)
    return () => window.removeEventListener('marcopolo:unauthorized', onUnauthorized)
  }, [])

  const login = async (credentials) => {
    const r = await api.post('/auth/login', credentials)
    setToken(r.data.data.token)
    setUser(r.data.data.user)
    return r.data.data.user
  }

  const logout = async () => {
    try { await api.post('/auth/logout') } catch { /* already logged out */ }
    setToken(null)
    setUser(null)
  }

  // Re-fetch the current user (after profile / avatar / locale changes).
  const refreshUser = async () => {
    try {
      const r = await api.get('/auth/me')
      setUser(r.data.data.user)
      return r.data.data.user
    } catch { return null }
  }

  return (
    <AuthContext.Provider value={{ user, loading, login, logout, refreshUser, setUser }}>
      {children}
    </AuthContext.Provider>
  )
}

export const useAuth = () => useContext(AuthContext)
