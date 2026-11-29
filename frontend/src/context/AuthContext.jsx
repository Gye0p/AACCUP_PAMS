import { useState, useCallback, useEffect } from 'react'
import { jwtDecode } from 'jwt-decode'
import { AuthContext } from './useAuth'
import { fetchMe } from '../api'

export function AuthProvider({ children }) {
  const [token, setToken] = useState(() => localStorage.getItem('jwt_token'))
  const [user, setUser] = useState(() => {
    const stored = localStorage.getItem('jwt_user')
    return stored ? JSON.parse(stored) : null
  })

  useEffect(() => {
    if (!token) return
    let cancelled = false
    fetchMe()
      .then((profile) => {
        if (cancelled) return
        localStorage.setItem('jwt_user', JSON.stringify(profile))
        setUser(profile)
      })
      .catch(() => {})
    return () => {
      cancelled = true
    }
  }, [token])

  const loginSuccess = useCallback((jwtToken, userData) => {
    localStorage.setItem('jwt_token', jwtToken)
    localStorage.setItem('jwt_user', JSON.stringify(userData))
    setToken(jwtToken)
    setUser(userData)
  }, [])

  const logout = useCallback(() => {
    localStorage.removeItem('jwt_token')
    localStorage.removeItem('jwt_user')
    setToken(null)
    setUser(null)
  }, [])

  const getRoles = useCallback(() => {
    if (user?.roles?.length) return user.roles
    if (!token) return []
    try {
      return jwtDecode(token).roles || []
    } catch {
      return []
    }
  }, [token, user])

  const hasRole = useCallback((role) => getRoles().includes(role), [getRoles])

  const isAdmin = () => hasRole('ROLE_QUAMC_ADMIN')
  const isProgramHead = () => hasRole('ROLE_PROGRAM_HEAD')
  const isIA = () => hasRole('ROLE_INTERNAL_ACCREDITOR')
  const isDean = () => hasRole('ROLE_DEAN')
  const isAreaCoordinator = () => hasRole('ROLE_AREA_COORDINATOR')
  const isReadOnly = () =>
    hasRole('ROLE_PRESIDENT') || hasRole('ROLE_CAMPUS_DIRECTOR') || hasRole('ROLE_VPAA')

  return (
    <AuthContext.Provider
      value={{
        token,
        user,
        loginSuccess,
        logout,
        getRoles,
        hasRole,
        isAdmin,
        isProgramHead,
        isIA,
        isDean,
        isAreaCoordinator,
        isReadOnly,
      }}
    >
      {children}
    </AuthContext.Provider>
  )
}
