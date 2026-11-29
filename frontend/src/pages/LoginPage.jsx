import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { useAuth } from '../context/useAuth'
import { login } from '../api'
import { jwtDecode } from 'jwt-decode'

export default function LoginPage() {
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [showPassword, setShowPassword] = useState(false)
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(false)
  const { loginSuccess } = useAuth()
  const navigate = useNavigate()

  const handleSubmit = async (e) => {
    e.preventDefault()
    setError('')
    setLoading(true)
    try {
      const res = await login(email, password)
      const token = res.data.token
      const decoded = jwtDecode(token)
      loginSuccess(token, { email: decoded.username, roles: decoded.roles })
      navigate('/dashboard')
    } catch (err) {
      setError(err.response?.data?.message || 'Invalid credentials. Please try again.')
    } finally {
      setLoading(false)
    }
  }

  return (
    <main className="min-h-screen bg-page text-ink flex">
      {/* Left panel — solid accent, no gradient */}
      <section className="hidden lg:flex flex-col justify-between w-[42%] bg-accent px-12 py-10 text-panel">
        <div className="flex items-center gap-4">
          <img src="/quamc-logo.png" alt="NORSU QUAMC" className="h-14 w-14 object-contain" />
          <div>
            <p className="text-xs font-semibold uppercase tracking-widest text-panel/70">
              Negros Oriental State University
            </p>
            <p className="mt-0.5 text-sm font-semibold text-panel">QUAMC</p>
          </div>
        </div>

        <div className="max-w-sm">
          <h1 className="text-3xl font-bold leading-snug text-panel">
            AACCUP Program Accreditation Monitoring System
          </h1>
          <p className="mt-5 text-sm leading-relaxed text-panel/70">
            A single workspace for managing accreditation cycles, compliance activities,
            evidence files, and internal quality reviews.
          </p>
        </div>

        <p className="text-xs text-panel/50">
          Authorized users only &middot; {new Date().getFullYear()}
        </p>
      </section>

      {/* Right panel — login form */}
      <section className="flex flex-1 items-center justify-center px-6 py-10">
        <div className="w-full max-w-[400px]">
          {/* Mobile logo */}
          <div className="flex items-center gap-3 mb-8 lg:hidden">
            <img src="/quamc-logo.png" alt="NORSU QUAMC" className="h-12 w-12 object-contain" />
            <div>
              <p className="text-sm font-semibold text-ink">AACCUP PAMS</p>
              <p className="text-xs text-muted-text">NORSU QUAMC</p>
            </div>
          </div>

          <div className="mb-8">
            <h2 className="text-lg font-semibold text-ink">Sign in to PAMS</h2>
            <p className="mt-1 text-sm text-muted-text">Enter your institutional account details.</p>
          </div>

          {error && (
            <div role="alert" className="mb-5 flex items-start gap-3 rounded-md border border-danger/30 bg-danger-soft px-4 py-3 text-sm text-danger-text">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="mt-0.5 shrink-0">
                <circle cx="12" cy="12" r="9" />
                <path d="M12 7v6M12 17h.01" />
              </svg>
              <span>{error}</span>
            </div>
          )}

          <form onSubmit={handleSubmit} className="space-y-5">
            <div>
              <label htmlFor="email" className="mb-1.5 block text-sm font-medium text-ink">
                Email address
              </label>
              <input
                id="email"
                type="email"
                value={email}
                onChange={e => setEmail(e.target.value)}
                required
                autoComplete="email"
                autoFocus
                className="h-10 w-full rounded-md border border-border bg-surface px-3 text-sm text-ink outline-none placeholder:text-muted-text focus:border-accent focus:ring-2 focus:ring-accent/15 transition"
                placeholder="you@norsu.edu.ph"
              />
            </div>

            <div>
              <label htmlFor="password" className="mb-1.5 block text-sm font-medium text-ink">
                Password
              </label>
              <div className="relative">
                <input
                  id="password"
                  type={showPassword ? 'text' : 'password'}
                  value={password}
                  onChange={e => setPassword(e.target.value)}
                  required
                  autoComplete="current-password"
                  className="h-10 w-full rounded-md border border-border bg-surface px-3 pr-10 text-sm text-ink outline-none placeholder:text-muted-text focus:border-accent focus:ring-2 focus:ring-accent/15 transition"
                  placeholder="Enter your password"
                />
                <button
                  type="button"
                  onClick={() => setShowPassword(value => !value)}
                  className="absolute right-2 top-1/2 flex h-7 w-7 -translate-y-1/2 items-center justify-center rounded text-muted transition hover:text-ink"
                  aria-label={showPassword ? 'Hide password' : 'Show password'}
                >
                  {showPassword ? (
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8">
                      <path d="M3 3l18 18M10.6 10.6a2 2 0 002.8 2.8M9.9 4.2A10.7 10.7 0 0112 4c5.5 0 9 4.9 9 8a9.2 9.2 0 01-2.1 3.9M6.6 6.6A10.3 10.3 0 003 12c0 3.1 3.5 8 9 8a9.7 9.7 0 004.1-.9" />
                    </svg>
                  ) : (
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8">
                      <path d="M3 12c0-3.1 3.5-8 9-8s9 4.9 9 8-3.5 8-9 8-9-4.9-9-8z" />
                      <circle cx="12" cy="12" r="3" />
                    </svg>
                  )}
                </button>
              </div>
            </div>

            <button
              type="submit"
              disabled={loading}
              className="flex h-10 w-full items-center justify-center rounded-md bg-accent px-4 text-sm font-semibold text-panel transition hover:opacity-90 active:opacity-80 disabled:cursor-not-allowed disabled:opacity-60"
            >
              {loading ? (
                <>
                  <svg className="mr-2 animate-spin" width="15" height="15" viewBox="0 0 24 24" fill="none">
                    <circle cx="12" cy="12" r="9" stroke="currentColor" strokeWidth="3" opacity=".25" />
                    <path d="M21 12a9 9 0 00-9-9" stroke="currentColor" strokeWidth="3" strokeLinecap="round" />
                  </svg>
                  Signing in…
                </>
              ) : 'Sign in'}
            </button>
          </form>

          <div className="mt-8 border-t border-border pt-5 text-center">
            <p className="text-xs text-muted-text">
              Authorized users only &middot; {new Date().getFullYear()}
            </p>
          </div>
        </div>
      </section>
    </main>
  )
}
