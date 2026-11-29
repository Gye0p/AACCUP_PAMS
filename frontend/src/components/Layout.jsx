import { useState } from 'react'
import { Link, useNavigate, useLocation } from 'react-router-dom'
import { useAuth } from '../context/useAuth'
import { ROLE_LABELS } from '../utils'
import NotificationBell from './NotificationBell'

export default function Layout({ children }) {
  const { user, getRoles, logout, isAdmin } = useAuth()
  const navigate = useNavigate()
  const location = useLocation()
  const [sidebarOpen, setSidebarOpen] = useState(false)

  const handleLogout = () => {
    logout()
    navigate('/login')
  }

  const primaryRole = getRoles()[0]
  const roleLabel = ROLE_LABELS[primaryRole] || 'User'

  const isActive = (path) => location.pathname === path

  const pageTitle = isActive('/admin')
    ? 'Administration'
    : isActive('/dashboard')
      ? 'Dashboard'
      : location.pathname.startsWith('/cycles/')
        ? 'Cycle details'
        : location.pathname.startsWith('/ia-review/')
          ? 'IA review'
          : location.pathname.startsWith('/activities/')
            ? 'Compliance activity'
            : location.pathname.startsWith('/evidence/')
              ? 'Evidence'
              : 'AACCUP PAMS'

  const initials = user?.firstName
    ? `${user.firstName[0]}${user.lastName?.[0] || ''}`.toUpperCase()
    : (user?.email || 'U').slice(0, 1).toUpperCase()

  const displayName = user?.fullName || user?.email || 'User'

  return (
    <div className="flex h-screen overflow-hidden bg-page">
      {/* Mobile overlay */}
      {sidebarOpen && (
        <div
          className="fixed inset-0 z-20 bg-ink/30 lg:hidden"
          onClick={() => setSidebarOpen(false)}
        />
      )}

      {/* SIDEBAR */}
      <aside
        className={`
          fixed top-0 left-0 z-30 h-screen w-60 flex flex-col
          bg-panel border-r border-border
          transform transition-transform duration-200 ease-in-out
          lg:sticky lg:top-0 lg:translate-x-0 lg:z-auto
          ${sidebarOpen ? 'translate-x-0' : '-translate-x-full'}
        `}
      >
        {/* Logo */}
        <div className="flex items-center gap-3 px-5 py-4 border-b border-border">
          <img src="/quamc-logo.png" alt="NORSU QUAMC" className="h-9 w-9 object-contain" />
          <div>
            <div className="text-sm font-semibold text-ink leading-tight">
              AACCUP PAMS
            </div>
            <div className="text-xs text-muted-text uppercase tracking-wider">
              Quality Assurance
            </div>
          </div>
        </div>

        {/* Navigation */}
        <nav className="flex-1 px-3 py-4 space-y-0.5 overflow-y-auto">
          <NavItem
            to="/dashboard"
            label="Dashboard"
            active={isActive('/dashboard')}
            icon={
              <svg width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="1.75">
                <rect x="3" y="3" width="7" height="7" rx="1"/>
                <rect x="14" y="3" width="7" height="7" rx="1"/>
                <rect x="3" y="14" width="7" height="7" rx="1"/>
                <rect x="14" y="14" width="7" height="7" rx="1"/>
              </svg>
            }
          />
          {isAdmin() && (
            <NavItem
              to="/admin"
              label="Administration"
              active={isActive('/admin')}
              icon={
                <svg width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="1.75">
                  <path strokeLinecap="round" strokeLinejoin="round" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/>
                  <path strokeLinecap="round" strokeLinejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                </svg>
              }
            />
          )}
        </nav>

        {/* Account section */}
        <div className="mt-auto border-t border-border p-3">
          <div className="rounded-md border border-border bg-surface p-3">
            <div className="flex items-center gap-2.5">
              <div className="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-full bg-accent/10 text-xs font-semibold text-accent">
                {initials}
              </div>
              <div className="min-w-0">
                <div className="text-xs font-medium text-ink truncate">{displayName}</div>
                <div className="text-xs text-muted-text uppercase tracking-wider">{roleLabel}</div>
              </div>
            </div>
            <button
              onClick={handleLogout}
              className="mt-3 w-full border-t border-border px-2 pt-3 text-left text-xs text-muted-text hover:text-accent transition-colors duration-150 flex items-center gap-2"
            >
              <svg width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="1.75" className="flex-shrink-0">
                <path strokeLinecap="round" strokeLinejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/>
              </svg>
              Sign out
            </button>
          </div>
        </div>
      </aside>

      {/* MAIN */}
      <div className="flex-1 flex flex-col min-w-0">
        {/* Header */}
        <header className="sticky top-0 z-10 h-[52px] min-h-[52px] w-full flex flex-shrink-0 items-center justify-between px-4 lg:px-8 border-b border-border bg-panel">
          <div className="flex items-center gap-3 min-w-0">
            <button
              onClick={() => setSidebarOpen(true)}
              className="lg:hidden p-1.5 rounded-md text-muted hover:text-ink hover:bg-surface transition-colors"
              aria-label="Open navigation"
            >
              <svg width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="1.75">
                <path strokeLinecap="round" strokeLinejoin="round" d="M4 6h16M4 12h16M4 18h16"/>
              </svg>
            </button>
            <h1 className="truncate text-sm font-semibold text-ink">{pageTitle}</h1>
          </div>

          <div className="flex items-center gap-2">
            <NotificationBell />
            <div className="hidden sm:flex h-7 items-center border-l border-border pl-3">
              <div className="max-w-44 truncate text-xs text-muted-text">{user?.email}</div>
            </div>
          </div>
        </header>

        <main className="flex-1 overflow-y-auto">
          <div className="max-w-5xl mx-auto px-6 py-8 lg:px-8">
            {children}
          </div>
        </main>
      </div>
    </div>
  )
}

function NavItem({ to, label, active, icon }) {
  return (
    <Link
      to={to}
      className={`
        flex items-center gap-2.5 px-2.5 py-2 rounded-md text-sm font-medium
        transition-colors duration-150
        ${active
          ? 'bg-surface text-accent'
          : 'text-muted-text hover:text-ink hover:bg-surface'
        }
      `}
    >
      <span className={`flex-shrink-0 ${active ? 'text-accent' : ''}`}>{icon}</span>
      {label}
    </Link>
  )
}
