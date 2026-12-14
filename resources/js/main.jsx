import React, { useEffect, useMemo, useRef, useState } from 'react'
import { createRoot } from 'react-dom/client'
import {
  Activity,
  AlertCircle,
  ArrowDownToLine,
  ArrowRight,
  BarChart3,
  Bell,
  Box,
  Boxes,
  Cable,
  CalendarDays,
  Check,
  ChevronDown,
  ChevronLeft,
  ChevronRight,
  CircleHelp,
  CircleUserRound,
  Clapperboard,
  Copy,
  CreditCard,
  Database,
  Download,
  Eye,
  FileCode2,
  Film,
  Gauge,
  HelpCircle,
  Key,
  LayoutDashboard,
  ListFilter,
  LogOut,
  Menu,
  MoreHorizontal,
  Package,
  PanelLeftClose,
  PanelLeftOpen,
  Pause,
  Pencil,
  Phone,
  Play,
  Plus,
  Radio,
  RefreshCw,
  Search,
  Server,
  Settings,
  ShieldCheck,
  Signal,
  SlidersHorizontal,
  Sparkles,
  Trash2,
  Tv,
  Upload,
  UserRound,
  Users,
  UserRoundCog,
  WalletCards,
  X,
  Zap,
} from 'lucide-react'
import './styles.css'
import logoPath from './logo.png'

const accent = '#28d8f2'

async function apiRequest(path, options = {}) {
  const response = await fetch(path, {
    credentials: 'include',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', ...(options.headers || {}) },
    ...options,
  })
  const payload = await response.json().catch(() => ({}))
  if (!response.ok) throw new Error(payload.message || 'The request could not be completed.')
  return payload
}

function formatDate(value) {
  if (!value) return '—'
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return '—'
  return new Intl.DateTimeFormat('en', { month: 'short', day: 'numeric', year: 'numeric' }).format(date)
}

function formatDateTime(value) {
  if (!value) return '—'
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return '—'
  return new Intl.DateTimeFormat('en', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true }).format(date)
}

function formatRelativeOrDate(value) {
  if (!value) return '—'
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return '—'
  const now = new Date()
  const diffSec = Math.floor((now.getTime() - date.getTime()) / 1000)
  if (diffSec >= 0 && diffSec < 60) return 'Just now'
  if (diffSec >= 60 && diffSec < 3600) return `${Math.floor(diffSec / 60)}m ago`
  if (diffSec >= 3600 && diffSec < 86400) return `${Math.floor(diffSec / 3600)}h ago`
  if (diffSec >= 86400 && diffSec < 86400 * 7) return `${Math.floor(diffSec / 86400)}d ago`
  return new Intl.DateTimeFormat('en', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true }).format(date)
}

function downloadCsv(filename, rows) {
  if (!rows.length) return
  const keys = Object.keys(rows[0])
  const csv = [keys.join(','), ...rows.map((row) => keys.map((key) => `"${String(row[key] ?? '').replaceAll('"', '""')}"`).join(','))].join('\n')
  const link = document.createElement('a')
  link.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }))
  link.download = filename
  link.click()
  URL.revokeObjectURL(link.href)
}

const ALL_NAV_GROUPS = [
  { label: 'Workspace', items: [{ id: 'dashboard', label: 'Dashboard', icon: LayoutDashboard }] },
  {
    label: 'Users',
    items: [
      { id: 'users', label: 'All Users', icon: Users },
      { id: 'user-groups', label: 'User Groups', icon: UserRoundCog },
      { id: 'packages', label: 'Packages', icon: Package },
      { id: 'user-activity', label: 'User Activity', icon: Activity },
      { id: 'expiring', label: 'Expiring Users', icon: CalendarDays },
    ],
  },
  {
    label: 'Resellers',
    items: [
      { id: 'resellers', label: 'Reseller Accounts', icon: UserRound },
      { id: 'credits', label: 'Credits', icon: WalletCards },
      { id: 'transactions', label: 'Transactions', icon: ArrowDownToLine },
      { id: 'commissions', label: 'Commissions', icon: Boxes },
      { id: 'reseller-activity', label: 'Reseller Activity', icon: Activity },
    ],
  },
  {
    label: 'Content',
    items: [
      { id: 'live-tv', label: 'Live TV', icon: Tv },
      { id: 'movies', label: 'Movies / VOD', icon: Film },
      { id: 'series', label: 'TV Series', icon: Clapperboard },
      { id: 'categories', label: 'Categories', icon: Box },
      { id: 'epg', label: 'EPG', icon: CalendarDays },
    ],
  },
  {
    label: 'Infrastructure',
    items: [
      { id: 'servers', label: 'Provider Lines', icon: Server },
      { id: 'streams', label: 'Streams', icon: Radio },
      { id: 'monitoring', label: 'Stream Monitoring', icon: Activity },
      { id: 'stream-logs', label: 'Stream Logs', icon: FileCode2 },
    ],
  },
  {
    label: 'Insights',
    items: [
      { id: 'analytics', label: 'Analytics', icon: Gauge },
      { id: 'integrations', label: 'API & Integrations', icon: FileCode2 },
    ],
  },
]

const utilityItems = [
  { id: 'support', label: 'Support', icon: HelpCircle },
  { id: 'billing', label: 'Billing', icon: CreditCard },
  { id: 'settings', label: 'Settings', icon: Settings },
]

const pageMeta = {
  dashboard: { eyebrow: 'Master console', title: 'Dashboard', description: 'A live operational overview of your XTREME CABLE network.' },
  users: { eyebrow: 'User operations', title: 'All Users', description: 'Manage subscriber access, plans, and account health from one workspace.' },
  'user-groups': { eyebrow: 'User operations', title: 'User Groups', description: 'Organize subscribers into access groups and service segments.' },
  packages: { eyebrow: 'User operations', title: 'Packages', description: 'Create and maintain the plans available to your subscriber base.' },
  'user-activity': { eyebrow: 'User operations', title: 'User Activity', description: 'Review account events and recent subscriber activity.' },
  expiring: { eyebrow: 'User operations', title: 'Expiring Users', description: 'A dedicated operational workspace for this Xtreme Cable control surface.' },
  resellers: { eyebrow: 'Channel operations', title: 'Reseller accounts', description: 'Manage partner accounts, allocated credits, commissions, and user capacity.' },
  credits: { eyebrow: 'Channel operations', title: 'Credits', description: 'Track issued, used, and available reseller credit in one auditable ledger.' },
  transactions: { eyebrow: 'Channel operations', title: 'Transactions', description: 'Review all credit movements across your partner network.' },
  commissions: { eyebrow: 'Channel operations', title: 'Commissions', description: 'Monitor partner earnings and payout status.' },
  'reseller-activity': { eyebrow: 'Channel operations', title: 'Reseller activity', description: 'Follow the latest activity from your reseller channel.' },
  content: { eyebrow: 'Content library', title: 'Content Library', description: 'Organize live channels, movies, TV series, categories, and electronic program guides.' },
  'live-tv': { eyebrow: 'Content library', title: 'Live TV', description: 'Organize channels, categories, logos, countries, and EPG associations.' },
  movies: { eyebrow: 'Content library', title: 'Movies / VOD', description: 'Manage your on-demand library and playback metadata.' },
  series: { eyebrow: 'Content library', title: 'TV Series', description: 'Manage series, seasons, episodes, and artwork.' },
  categories: { eyebrow: 'Content library', title: 'Categories', description: 'Keep your content catalog organized for fast discovery.' },
  epg: { eyebrow: 'Content library', title: 'EPG', description: 'Connect program guides to channels and keep schedules current.' },
  servers: { eyebrow: 'Infrastructure', title: 'Provider Lines', description: 'Provider accounts, their connection limits, health and failover order.' },
  streams: { eyebrow: 'Infrastructure', title: 'Streams', description: 'Inspect active streams and playback capacity.' },
  'stream-sources': { eyebrow: 'Infrastructure', title: 'Stream sources', description: 'Configure and manage upstream stream sources.' },
  monitoring: { eyebrow: 'Stream monitoring', title: 'Stream Monitoring', description: 'A dedicated operational workspace for this Xtreme Cable control surface.' },
  'stream-logs': { eyebrow: 'Infrastructure', title: 'Stream logs', description: 'Investigate stream events and delivery errors.' },
  analytics: { eyebrow: 'Insights', title: 'Analytics', description: 'Understand growth, retention, and platform performance.' },
  integrations: { eyebrow: 'Insights', title: 'API & Integrations', description: 'Connect the tools that keep your cable operation moving.' },
  support: { eyebrow: 'Workspace', title: 'Support', description: 'Find answers and contact the XTREME CABLE operations team.' },
  billing: { eyebrow: 'Workspace', title: 'Billing', description: 'Manage your plan, invoices, and payment settings.' },
  settings: { eyebrow: 'Workspace', title: 'Settings', description: 'Configure your master console and account preferences.' },
}

function App() {
  const [isLoggedIn, setIsLoggedIn] = useState(false)
  const [currentUser, setCurrentUser] = useState(null)
  const [authChecked, setAuthChecked] = useState(false)
  const [data, setData] = useState(null)
  const [dataError, setDataError] = useState('')
  const [dataLoading, setDataLoading] = useState(false)
  const [activePage, setActivePage] = useState('dashboard')
  const [sidebarOpen, setSidebarOpen] = useState(false)
  const [sidebarCollapsed, setSidebarCollapsed] = useState(false)
  const [openGroups, setOpenGroups] = useState(() => ({ Users: true, Resellers: true, Content: true, Infrastructure: true, Insights: true }))
  const [search, setSearch] = useState('')
  const searchInputRef = useRef(null)
  const [notificationsOpen, setNotificationsOpen] = useState(false)
  const [profileOpen, setProfileOpen] = useState(false)
  const [modal, setModal] = useState(null)
  const [toast, setToast] = useState(null)
  useEffect(() => {
    if (!toast) return undefined
    const timeout = setTimeout(() => setToast(null), 3600)
    return () => clearTimeout(timeout)
  }, [toast])

  useEffect(() => {
    function focusSearch(event) {
      if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault()
        searchInputRef.current?.focus()
      }
    }
    window.addEventListener('keydown', focusSearch)
    return () => window.removeEventListener('keydown', focusSearch)
  }, [])

  useEffect(() => {
    fetch('/api/session', { credentials: 'include' })
      .then((response) => response.json())
      .then((data) => {
        setIsLoggedIn(Boolean(data.authenticated))
        setCurrentUser(data.user || null)
      })
      .catch(() => {
        setIsLoggedIn(false)
        setCurrentUser(null)
      })
      .finally(() => setAuthChecked(true))
  }, [])

  async function refreshData() {
    setDataLoading(true)
    setDataError('')
    try {
      const payload = await apiRequest(`/api/bootstrap?t=${Date.now()}`)
      setData({
        ...payload,
        users: payload.users || [],
        groups: payload.groups || [],
        packages: payload.packages || [],
        resellers: payload.resellers || [],
        content: payload.content || [],
        servers: payload.servers || [],
        sources: payload.sources || [],
        categories: payload.categories || [],
        epg: payload.epg || [],
        transactions: payload.transactions || [],
        activity: payload.activity || [],
        activityTrend: payload.activityTrend || [],
        integrations: payload.integrations || [],
        invoices: payload.invoices || [],
        supportRequests: payload.supportRequests || [],
      })
    } catch (error) {
      setDataError(error.message)
    } finally {
      setDataLoading(false)
    }
  }

  useEffect(() => {
    if (isLoggedIn) refreshData()
  }, [isLoggedIn])

  async function handleLogin(username, password) {
    try {
      const response = await fetch('/api/login', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        credentials: 'include',
        body: JSON.stringify({ username, password }),
      })
      const data = await response.json()
      if (!response.ok) return { ok: false, message: data.message || 'Unable to sign in.' }
      setIsLoggedIn(true)
      setCurrentUser(data.user || null)
      return { ok: true }
    } catch {
      return { ok: false, message: 'The sign-in service is unavailable. Try again.' }
    }
  }

  const isReseller = currentUser?.role === 'Reseller'

  const navGroups = useMemo(() => {
    if (!isReseller) return ALL_NAV_GROUPS;
    return ALL_NAV_GROUPS.map(g => {
       if (g.label === 'Workspace') return g;
       if (g.label === 'Users') return { ...g, items: g.items.filter(i => ['users', 'packages', 'user-groups', 'user-activity'].includes(i.id)) };
       if (g.label === 'Content') return { ...g, items: g.items.filter(i => ['live-tv', 'movies', 'series', 'categories', 'epg'].includes(i.id)) };
       return null;
    }).filter(Boolean).filter(g => g.items.length > 0);
  }, [isReseller]);

  const current = pageMeta[activePage] || pageMeta.dashboard
  const allNavItems = [...navGroups.flatMap((group) => group.items), ...utilityItems]
  const searchMatches = useMemo(() => {
    if (!search.trim()) return []
    return allNavItems.filter((item) => item.label.toLowerCase().includes(search.toLowerCase())).slice(0, 6)
  }, [search, allNavItems])

  function navigate(id) {
    setActivePage(id)
    setSidebarOpen(false)
    setSearch('')
    setNotificationsOpen(false)
    setProfileOpen(false)
  }

  async function logout() {
    await fetch('/api/logout', { method: 'POST', credentials: 'include' }).catch(() => {})
    setIsLoggedIn(false)
  }

  function showToast(message, type = 'success') {
    setToast({ message, type })
  }

  async function runMutation(path, options, successMessage) {
    try {
      const res = await apiRequest(path, options)
      if (res?.item && res.item.id) {
        setData((prev) => prev ? ({
          ...prev,
          users: (prev.users || []).map((u) => (u.id === res.item.id ? { ...u, ...res.item } : u)),
          content: (prev.content || []).map((c) => (c.id === res.item.id ? { ...c, ...res.item } : c)),
          summary: {
            ...prev.summary,
            availableCredits: res.availableCredits !== undefined ? res.availableCredits : prev.summary?.availableCredits
          }
        }) : prev)
      }
      await refreshData()
      if (res?.generated_password) {
        setModal({
          type: 'credentials_created',
          item: {
            name: res.item?.name || res.item?.username || 'Account',
            username: res.item?.username || res.item?.email || '',
            email: res.item?.email || '',
            password: res.generated_password,
          },
        })
      } else {
        setModal(null)
      }
      showToast(successMessage)
    } catch (error) {
      showToast(error.message, 'error')
    }
  }

  function jsonOptions(method, body) {
    return { method, body: JSON.stringify(body) }
  }

  function handleAction(action) {
    if (typeof action === 'string') {
      if (action === 'content') {
        const contentType = activePage === 'movies' ? 'movie' : activePage === 'series' ? 'series' : 'live_tv'
        return setModal({ type: 'content', item: { contentType } })
      }
      return setModal(action)
    }
    if (action === 'change-password' || action?.type === 'change-password') {
      return setModal('change-password')
    }
    if (action?.type === 'edit') return setModal({ type: action.entity, item: action.item })
    if (action?.type === 'renew_subscriber_30') {
      const user = action.item
      const dev = Math.max(1, Math.min(6, Number(user.maxConnections || user.max_connections || 1)))
      const confirmed = window.confirm(`Apply +30 days (${dev} credit${dev > 1 ? 's' : ''} for ${dev} device${dev > 1 ? 's' : ''}) to subscriber @${user.username} (${user.name})?`)
      if (!confirmed) return
      return runMutation(
        `/api/users/${user.id}/renew`,
        jsonOptions('POST', { days: 30 }),
        `Added 30 days to ${user.name} (+30 days applied, ${dev} credit${dev > 1 ? 's' : ''} deducted for ${dev} device${dev > 1 ? 's' : ''})`
      )
    }
    if (action?.type === 'toggle_user_status') {
      const user = action.item
      const nextStatus = user.status === 'paused' ? 'active' : 'paused'
      return runMutation(
        `/api/users/${user.id}`,
        jsonOptions('PATCH', { status: nextStatus }),
        `Subscriber ${user.name} is now ${nextStatus === 'paused' ? 'PAUSED (Access Suspended)' : 'ACTIVE'}`
      )
    }
    if (action?.type === 'toggle_content_status') {
      const item = action.item
      const nextStatus = item.status === 'disabled' ? 'active' : 'disabled'
      return runMutation(
        `/api/content/${item.id}`,
        jsonOptions('PATCH', { status: nextStatus }),
        `Content "${item.name}" is now ${nextStatus.toUpperCase()}`
      )
    }
    if (action?.type === 'xtream_info') return setModal({ type: 'xtream_info', item: action.item })
    if (action?.type === 'settings') return runMutation('/api/settings', jsonOptions('PATCH', action.form), 'Settings saved')
    if (action?.type === 'support') return runMutation('/api/support', jsonOptions('POST', action.form), 'Support request submitted')
    if (action?.type === 'integration-config') return setModal({ type: 'integration', item: action.item })
    if (action?.type === 'integration-test') {
      return apiRequest(`/api/integrations/${action.item.id}/test`, jsonOptions('POST', { config: action.form }))
        .then((result) => showToast(result.message))
        .catch((error) => showToast(error.message, 'error'))
    }
    if (action?.type === 'delete-reseller') return window.confirm('Delete this reseller account? This cannot be undone.') && runMutation(`/api/resellers/${action.id}`, { method: 'DELETE' }, 'Reseller account deleted')
    if (action?.type === 'delete-user') return window.confirm('Delete this subscriber account? This cannot be undone.') && runMutation(`/api/users/${action.id}`, { method: 'DELETE' }, 'Subscriber account deleted')
    if (action?.type === 'delete-content') return window.confirm('Delete this content item? This cannot be undone.') && runMutation(`/api/content/${action.id}`, { method: 'DELETE' }, 'Content item deleted')
    if (action?.type === 'delete-server') return window.confirm('Delete this server? This cannot be undone.') && runMutation(`/api/servers/${action.id}`, { method: 'DELETE' }, 'Server deleted')
    if (action?.type === 'delete-source') return window.confirm('Delete this stream source? This cannot be undone.') && runMutation(`/api/sources/${action.id}`, { method: 'DELETE' }, 'Stream source deleted')
    if (action?.type === 'delete-category') return window.confirm('Delete this category? This cannot be undone.') && runMutation(`/api/categories/${action.id}`, { method: 'DELETE' }, 'Category deleted')
    if (action?.type === 'delete-group') return window.confirm('Delete this user group? This cannot be undone.') && runMutation(`/api/groups/${action.id}`, { method: 'DELETE' }, 'User group deleted')
    if (action?.type === 'delete-package') return window.confirm('Delete this subscriber package? This cannot be undone.') && runMutation(`/api/packages/${action.id}`, { method: 'DELETE' }, 'Subscriber package deleted')
    if (action?.type === 'delete-epg') return window.confirm('Delete this EPG schedule? This cannot be undone.') && runMutation(`/api/epg/${action.id}`, { method: 'DELETE' }, 'EPG schedule deleted')
    if (action?.type === 'support') return navigate('support')
  }

  if (!data && isLoggedIn && (dataLoading || !dataError)) {
    return <AuthLoadingScreen />
  }

  if (!authChecked) {
    return <AuthLoadingScreen />
  }

  if (!isLoggedIn) {
    return <LoginScreen onLogin={handleLogin} onForgotPassword={() => setToast({ message: 'Please contact the operator administrator to reset access.', type: 'error' })} />
  }

  if (dataError && !data) {
    return <DataErrorScreen message={dataError} onRetry={refreshData} onLogout={logout} />
  }

  return (
    <div className="app-shell">
      <Sidebar
        navGroups={navGroups}
        activePage={activePage}
        openGroups={openGroups}
        setOpenGroups={setOpenGroups}
        navigate={navigate}
        collapsed={sidebarCollapsed}
        setCollapsed={setSidebarCollapsed}
        mobileOpen={sidebarOpen}
        closeMobile={() => setSidebarOpen(false)}
        onLogout={logout}
      />
      <main className={`main-shell ${sidebarCollapsed ? 'main-shell-collapsed' : ''}`}>
        <Topbar
          current={current}
          search={search}
          setSearch={setSearch}
          searchMatches={searchMatches}
          navigate={navigate}
          notificationsOpen={notificationsOpen}
          setNotificationsOpen={setNotificationsOpen}
          profileOpen={profileOpen}
          setProfileOpen={setProfileOpen}
           searchInputRef={searchInputRef}
          onLogout={logout}
          onSettings={() => navigate('settings')}
          onChangePassword={() => setModal('change-password')}
          onMenu={() => setSidebarOpen(true)}
          availableCredits={data?.summary?.availableCredits}
          isReseller={isReseller}
          currentUser={currentUser}
        />
        <div className="page-scroll">
          <div className="page-content">
            {searchMatches.length > 0 && (
              <div className="global-search-results">
                <span className="search-results-label">Jump to</span>
                {searchMatches.map((item) => (
                  <button key={item.id} onClick={() => navigate(item.id)}><item.icon size={15} />{item.label}<ArrowRight size={13} /></button>
                ))}
              </div>
            )}
            {activePage === 'dashboard' ? (
               <Dashboard isReseller={isReseller} summary={data.summary} activity={data.activity} onAction={handleAction} navigate={navigate} />
            ) : (
              <OperationalPage
                page={activePage}
                meta={current}
                data={data}
                isReseller={isReseller}
                 onAction={handleAction}
                navigate={navigate}
                showToast={showToast}
                refreshData={refreshData}
              />
            )}
          </div>
        </div>
      </main>
      {modal && (
        <BackendModal
          key={`${typeof modal === 'string' ? modal : modal.type}-${typeof modal === 'string' ? 'new' : modal.item?.id || 'new'}`}
          type={typeof modal === 'string' ? modal : modal.type}
          item={typeof modal === 'string' ? null : modal.item}
          resellers={data.resellers}
          packages={data.packages}
          groups={data.groups}
          categories={data.categories}
          liveCatalogCategories={data.liveCatalogCategories}
          sources={data.sources}
          isReseller={isReseller}
          onClose={() => setModal(null)}
          onSubmit={(type, form, item) => {
            if (type === 'change-password') {
              const passPayload = {
                current_password: form.current_password || form.currentPassword,
                new_password: form.new_password || form.newPassword,
                confirm_password: form.confirm_password || form.confirmPassword,
              }
              return runMutation('/api/change-password', jsonOptions('POST', passPayload), 'Master operator password updated successfully!')
            }
            const editRoutes = { reseller: '/api/resellers', content: '/api/content', user: '/api/users', group: '/api/groups', package: '/api/packages', server: '/api/servers', source: '/api/sources', category: '/api/categories', epg: '/api/epg' }
            if (item?.id && editRoutes[type]) return runMutation(`${editRoutes[type]}/${item.id}`, jsonOptions('PATCH', form), `${type} updated`)
            if (type === 'reseller') return runMutation('/api/resellers', jsonOptions('POST', form), 'Reseller account created')
            if (type === 'content') return runMutation('/api/content', jsonOptions('POST', form), 'Content added to your library')
            if (type === 'user') return runMutation('/api/users', jsonOptions('POST', form), 'Subscriber account created')
            if (type === 'group') return runMutation('/api/groups', jsonOptions('POST', form), 'User group created')
            if (type === 'package') return runMutation('/api/packages', jsonOptions('POST', form), 'Subscriber package created')
            if (type === 'server') return runMutation('/api/servers', jsonOptions('POST', form), 'Server added')
            if (type === 'source') return runMutation('/api/sources', jsonOptions('POST', form), 'Stream source added')
            if (type === 'category') return runMutation('/api/categories', jsonOptions('POST', form), 'Content category created')
            if (type === 'epg') return runMutation('/api/epg', jsonOptions('POST', form), 'EPG schedule created')
            if (type === 'issue-credits') return runMutation('/api/credits/issue', jsonOptions('POST', form), `${form.amount} credits issued`)
            return runMutation('/api/credits/transfer', jsonOptions('POST', form), `${form.amount} credits transferred successfully`)
          }}
        />
      )}
      {toast && <div className={`toast ${toast.type}`}><span className="toast-icon"><Check size={15} /></span>{toast.message}<button onClick={() => setToast(null)}><X size={14} /></button></div>}
    </div>
  )
}

function AuthLoadingScreen() {
  return <div className="auth-loading"><div className="logo-surface loading-logo-surface"><img src={logoPath} alt="XTREME CABLE" /></div><span>Securing operator session…</span></div>
}

function DataErrorScreen({ message, onRetry, onLogout }) {
  return <div className="auth-loading"><div className="logo-surface loading-logo-surface"><img src={logoPath} alt="XTREME CABLE" /></div><AlertCircle size={18} color="#ff99a8" /><strong>Console data unavailable</strong><span>{message}</span><div className="data-error-actions"><button className="primary-button" onClick={onRetry}><RefreshCw size={14} />Try again</button><button className="outline-button" onClick={onLogout}>Sign out</button></div></div>
}

function LoginScreen({ onLogin, onForgotPassword }) {
  const [username, setUsername] = useState('')
  const [password, setPassword] = useState('')
  const [showPassword, setShowPassword] = useState(false)
  const [error, setError] = useState('')

  async function submit(event) {
    event.preventDefault()
    const result = await onLogin(username, password)
    if (!result.ok) setError(result.message)
  }

  return (
    <div className="login-screen">
      <div className="login-glow login-glow-one" />
      <div className="login-glow login-glow-two" />
      <div className="login-grid" />
      <div className="login-brand">
        <div className="logo-surface login-logo-surface"><img src={logoPath} alt="XTREME CABLE" /></div>
        <small>MASTER CONSOLE</small>
      </div>
      <div className="login-card">
        <div className="login-card-top"><span className="status-dot" />SECURE OPERATOR ACCESS</div>
        <h1>Welcome back<span>.</span></h1>
        <p className="login-intro">Sign in to manage your streaming network.</p>
        <form onSubmit={submit}>
          <label>Operator ID<input autoFocus value={username} onChange={(event) => { setUsername(event.target.value); setError('') }} placeholder="Enter your operator ID" autoComplete="username" /></label>
          <label>Password<div className="password-wrap"><input value={password} onChange={(event) => { setPassword(event.target.value); setError('') }} type={showPassword ? 'text' : 'password'} placeholder="Enter your password" autoComplete="current-password" /><button type="button" aria-label={showPassword ? 'Hide password' : 'Show password'} onClick={() => setShowPassword((value) => !value)}><Eye size={16} /></button></div></label>
          {error && <div className="login-error"><AlertCircle size={15} />{error}</div>}
          <div className="login-options"><label className="check-label"><input type="checkbox" defaultChecked /> <span>Remember this device</span></label><button type="button" className="text-button" onClick={onForgotPassword}>Need help signing in?</button></div>
          <button className="primary-button login-button" type="submit">Sign in to console <ArrowRight size={16} /></button>
        </form>
      </div>
      <div className="login-footer"><span><ShieldCheck size={14} />Encrypted operator session</span><span>© 2026 XTREME CABLE</span></div>
    </div>
  )
}

function Sidebar({ activePage, openGroups, setOpenGroups, navigate, collapsed, setCollapsed, mobileOpen, closeMobile, onLogout, navGroups }) {
  function renderGroup(group) {
    const open = openGroups[group.label]
    return (
      <div className="nav-group" key={group.label}>
        <button className="nav-group-title" onClick={() => setOpenGroups((groups) => ({ ...groups, [group.label]: !open }))}>
          <span>{group.label}</span><ChevronDown size={13} className={open ? '' : 'rotate-closed'} />
        </button>
        {open && <div className="nav-items">{group.items.map((item) => <NavItem key={item.id} item={item} active={activePage === item.id} collapsed={collapsed} onClick={() => navigate(item.id)} />)}</div>}
      </div>
    )
  }
  return (
    <>
      {mobileOpen && <button className="mobile-overlay" aria-label="Close navigation" onClick={closeMobile} />}
      <aside className={`sidebar ${collapsed ? 'sidebar-collapsed' : ''} ${mobileOpen ? 'sidebar-mobile-open' : ''}`}>
        <div className="sidebar-header">
          <button className="brand-lockup" onClick={() => navigate('dashboard')} aria-label="Go to dashboard">
            <div className="logo-surface sidebar-logo-surface"><img src={logoPath} alt="XTREME CABLE" /></div>
            {!collapsed && <span className="sidebar-console-label">MASTER<br />CONSOLE</span>}
          </button>
          <button className="collapse-button" aria-label={collapsed ? 'Expand navigation' : 'Collapse navigation'} onClick={() => setCollapsed((value) => !value)}>{collapsed ? <PanelLeftOpen size={16} /> : <PanelLeftClose size={16} />}</button>
        </div>
        <div className="sidebar-nav">
          {navGroups.map(renderGroup)}
          <div className="sidebar-divider" />
          <div className="nav-group utility-group">{utilityItems.map((item) => <NavItem key={item.id} item={item} active={activePage === item.id} collapsed={collapsed} onClick={() => navigate(item.id)} />)}</div>
        </div>
        <div className="sidebar-bottom">
          {!collapsed && <div className="operator-card"><div className="avatar">OP</div><div><strong>Operator</strong><small>Master access</small></div><button onClick={onLogout} aria-label="Sign out"><LogOut size={15} /></button></div>}
          {collapsed && <button className="collapsed-avatar" onClick={onLogout}>OP</button>}
          {!collapsed && <div className="sidebar-version"><span className="online-dot" />System operational <span>v1.0.0</span></div>}
        </div>
      </aside>
    </>
  )
}

function NavItem({ item, active, collapsed, onClick }) {
  const Icon = item.icon
  return <button className={`nav-item ${active ? 'active' : ''}`} onClick={onClick} title={collapsed ? item.label : undefined}><Icon size={16} strokeWidth={1.8} /><span>{item.label}</span>{active && <i className="active-pip" />}</button>
}

function Topbar({ current, search, setSearch, searchMatches, navigate, notificationsOpen, setNotificationsOpen, profileOpen, setProfileOpen, searchInputRef, onLogout, onSettings, onChangePassword, onMenu, availableCredits, isReseller, currentUser }) {
  return (
    <header className="topbar">
      <div className="mobile-header"><button onClick={onMenu} aria-label="Open navigation"><Menu size={21} /></button><div className="logo-surface mobile-logo-surface"><img src={logoPath} alt="XTREME CABLE" /></div></div>
      <div className="breadcrumbs"><span>{isReseller ? 'RESELLER CONSOLE' : 'MASTER CONSOLE'}</span><ChevronRight size={12} /><strong>{current.eyebrow.toUpperCase()}</strong><b>{current.title}</b></div>
      <div className="topbar-actions">
        <div className={`command-search ${searchMatches.length ? 'has-results' : ''}`}><Search size={16} /><input ref={searchInputRef} aria-label="Search console pages" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Search command" /><kbd>⌘ K</kbd>{search && <button aria-label="Clear search" onClick={() => setSearch('')}><X size={13} /></button>}</div>
        {availableCredits !== undefined && availableCredits !== null && (
          <div 
            className="credit-pill" 
            style={{ display: 'inline-flex', alignItems: 'center', gap: '6px', background: '#1e1b4b', color: '#c084fc', padding: '5px 12px', borderRadius: '20px', border: '1px solid #4c1d95', fontSize: '13px', fontWeight: 'bold', cursor: 'pointer' }}
            onClick={() => navigate('credits')}
            title="Available line creation credits"
          >
            <WalletCards size={14} style={{ color: '#a855f7' }} />
            <span>{availableCredits} Credits</span>
          </div>
        )}
        <div className="topbar-divider" />
        <div className="popover-wrap"><button aria-label="Open system updates" className="icon-button notification-button" onClick={() => { setNotificationsOpen((value) => !value); setProfileOpen(false) }}><Bell size={17} /><i /></button>{notificationsOpen && <div className="popover notification-popover"><div className="popover-heading"><div><strong>Notifications</strong><small>System updates</small></div><span className="new-label">Info</span></div><div className="notification-row"><span className="notification-icon cyan"><Activity size={15} /></span><div><strong>Stream monitoring is ready</strong><small>Configure your first source to begin</small></div></div><div className="notification-row"><span className="notification-icon purple"><Sparkles size={15} /></span><div><strong>Welcome to your console</strong><small>Your workspace has been provisioned</small></div></div></div>}</div>
        <div className="popover-wrap"><button aria-label="Open operator menu" className="profile-button" onClick={() => { setProfileOpen((value) => !value); setNotificationsOpen(false) }}><span className="avatar small">{isReseller ? 'RS' : 'OP'}</span><ChevronDown size={13} /></button>{profileOpen && <div className="popover profile-popover"><div className="profile-summary"><span className="avatar">{isReseller ? 'RS' : 'OP'}</span><div><strong>{currentUser?.name || (isReseller ? 'Reseller' : 'Operator')}</strong><small>{isReseller ? 'Partner access' : 'Master access'}</small></div></div><button onClick={() => { onSettings(); setProfileOpen(false) }}><Settings size={14} /> Account settings</button><button onClick={() => { if (onChangePassword) onChangePassword(); setProfileOpen(false) }}><Key size={14} /> Change password</button><button onClick={onLogout}><LogOut size={14} /> Sign out</button></div>}</div>
      </div>
    </header>
  )
}

function Dashboard({ isReseller, summary, activity, onAction, navigate }) {
  const metrics = summary || {}
  return (
    <div className="dashboard-page">
      <div className="hero-row"><div><div className="eyebrow"><span className="eyebrow-line" />{isReseller ? 'RESELLER CONSOLE' : 'MASTER CONSOLE'}</div><h1>Good morning, Operator<span>.</span></h1><p className="page-description">Here’s what’s happening across your XTREME CABLE network today.</p></div><div className="date-chip"><CalendarDays size={15} />{new Intl.DateTimeFormat('en', { weekday: 'short', month: 'short', day: '2-digit', year: 'numeric' }).format(new Date())}</div></div>
      <div className="metric-grid">
        <MetricCard label="Active subscribers" value={metrics.activeSubscribers || 0} meta="From the subscriber ledger" icon={Users} tone="cyan" onClick={() => navigate('users')} />
        {isReseller ? (
          <MetricCard label="Available credits" value={metrics.availableCredits || 0} meta="Line creation & renewal balance" icon={WalletCards} tone="purple" onClick={() => navigate('credits')} />
        ) : (
          <>
            <MetricCard label="Live channels" value={metrics.liveChannels || 0} meta="Across all sources" icon={Tv} tone="purple" onClick={() => navigate('live-tv')} />
            <MetricCard label="Online streams" value={metrics.activeStreams || 0} meta="Tracked playback sessions" icon={Radio} tone="green" onClick={() => navigate('streams')} />
            <MetricCard label="Reseller accounts" value={metrics.resellerAccounts || 0} meta="Partner accounts" icon={UserRound} tone="orange" onClick={() => navigate('resellers')} />
          </>
        )}
      </div>
       <div className="dashboard-grid">
       <section className="panel quick-panel"><div className="panel-heading"><div><span className="section-kicker">SHORTCUTS</span><h2>Quick actions</h2></div><span className="muted-label">Get started</span></div><div className="quick-actions"><QuickAction icon={Users} title="Add a user" description="Create a subscriber account" onClick={() => onAction('user')} />{!isReseller && <QuickAction icon={UserRound} title="Add reseller" description="Extend your distribution channel" onClick={() => onAction('reseller')} />}{!isReseller && <QuickAction icon={Tv} title="Add content" description="Onboard a live channel or VOD" onClick={() => onAction('content')} />}{!isReseller && <QuickAction icon={WalletCards} title="Transfer credits" description="Fund a reseller account" onClick={() => onAction('credits')} />}</div></section>
        <section className="panel health-panel"><div className="panel-heading"><div><span className="section-kicker">SYSTEM HEALTH</span><h2>Network status</h2></div><span className={`status-badge ${metrics.healthPercent < 100 ? 'status-warning' : ''}`}><i />{metrics.totalServers ? (metrics.healthPercent === 100 ? 'Operational' : 'Attention needed') : 'Awaiting setup'}</span></div><div className="health-status"><div className="health-ring"><div><strong>{metrics.healthPercent || 0}%</strong><small>{metrics.totalServers ? 'server health' : 'no servers'}</small></div></div><div className="health-list"><HealthRow label="Core services" status={metrics.totalServers ? `${metrics.operationalServers}/${metrics.totalServers} ready` : 'No servers'} /><HealthRow label="Stream delivery" status={metrics.activeSources ? `${metrics.activeSources} sources` : 'No sources'} /><HealthRow label="API gateway" status="Online" /></div></div><button className="panel-link" onClick={() => navigate('monitoring')}>Open stream monitoring <ArrowRight size={14} /></button></section>
      </div>
       <section className="panel activity-panel"><div className="panel-heading"><div><span className="section-kicker">ACTIVITY</span><h2>Recent activity</h2></div><button className="panel-link" onClick={() => navigate('user-activity')}>View all <ArrowRight size={14} /></button></div>{activity?.length ? <ActivityList items={activity.slice(0, 3)} /> : <EmptyState compact icon={Activity} title="No activity recorded" description="Events will appear here as your platform starts working." />}</section>
    </div>
  )
}

function MetricCard({ label, value, meta, icon: Icon, tone, onClick }) {
  return (
    <div className="metric-card" onClick={onClick} style={onClick ? { cursor: 'pointer' } : undefined}>
      <div className={`metric-icon ${tone}`}><Icon size={18} /></div>
      <div className="metric-content">
        <span>{label}</span>
        <strong>{value}</strong>
        <small>{meta}</small>
      </div>
    </div>
  )
}

function QuickAction({ icon: Icon, title, description, onClick }) {
  return <button className="quick-action" onClick={onClick}><span className="quick-icon"><Icon size={17} /></span><span><strong>{title}</strong><small>{description}</small></span><ArrowRight size={15} /></button>
}

function HealthRow({ label, status }) {
  return <div className="health-row"><span><i className="online-dot" />{label}</span><strong>{status}</strong></div>
}

function OperationalPage({ page, meta, data, isReseller, onAction, navigate, showToast, refreshData }) {
  const emptyPages = ['expiring', 'user-groups', 'user-activity', 'transactions', 'commissions', 'reseller-activity', 'epg', 'streams', 'stream-sources', 'stream-logs']
  const isResellers = page === 'resellers'
  const isCredits = page === 'credits'
  const isContentHub = page === 'content'
  const isLiveTv = page === 'live-tv' || isContentHub
  const isMovies = page === 'movies'
  const isSeries = page === 'series'
  const isMonitoring = page === 'monitoring'
  const isCategory = page === 'categories'
  const isEpg = page === 'epg'
  const isContentSection = ['content', 'live-tv', 'movies', 'series', 'categories', 'epg'].includes(page)
  const resellers = data.resellers || []
  const content = data.content || []
  const getContentType = (item) => {
    const raw = (item?.contentType || item?.content_type || 'live_tv').toLowerCase()
    if (raw === 'movies' || raw === 'vod') return 'movie'
    if (raw === 'tv' || raw === 'live') return 'live_tv'
    return raw
  }
  const filteredContent = isMovies ? content.filter((item) => getContentType(item) === 'movie') : isSeries ? content.filter((item) => getContentType(item) === 'series') : content.filter((item) => getContentType(item) === 'live_tv')
  const isServer = page === 'servers'
  const isSource = page === 'stream-sources'
  const isContent = isLiveTv || isMovies || isSeries
  const hasItems = isResellers ? resellers.length > 0 : isContent ? filteredContent.length > 0 : false
  const actionType = isResellers ? 'reseller' : isCredits ? 'credits' : isContent ? 'content' : null
  const resolvedActionType = isResellers ? 'reseller' : isCredits ? 'credits' : isContent ? 'content' : page === 'users' ? 'user' : page === 'user-groups' ? 'group' : page === 'packages' ? 'package' : isCategory ? 'category' : isEpg ? 'epg' : isServer ? 'server' : isSource ? 'source' : null
  const actionLabel = (isReseller && (page === 'packages' || page === 'user-groups')) ? null : isResellers ? 'Add reseller' : (isCredits && !isReseller) ? 'Transfer credits' : isMovies ? 'Add movie' : isSeries ? 'Add series' : isLiveTv ? 'Add channel' : page === 'users' ? 'Add user' : page === 'user-groups' ? 'Add group' : page === 'packages' ? 'Add package' : isCategory ? 'Add category' : isEpg ? 'Add schedule' : isServer ? null : isSource ? 'Add source' : null

  return (
    <div className="operational-page">
      <div className="page-heading-row"><div><div className="eyebrow"><span className="eyebrow-line" />{meta.eyebrow.toUpperCase()}</div><h1>{meta.title}</h1><p className="page-description">{meta.description}</p></div>{actionLabel && <button className="primary-button" onClick={() => onAction(resolvedActionType)}><Plus size={16} />{actionLabel}</button>}</div>
      {isContentSection && (
        <div className="content-tabs-nav" style={{ display: 'flex', gap: '8px', marginBottom: '20px', borderBottom: '1px solid rgba(255,255,255,0.08)', paddingBottom: '12px', flexWrap: 'wrap' }}>
          <button
            type="button"
            className={`tab-btn ${isLiveTv ? 'active' : ''}`}
            onClick={() => navigate('live-tv')}
            style={{ display: 'inline-flex', alignItems: 'center', gap: '8px', padding: '8px 16px', borderRadius: '8px', background: isLiveTv ? 'rgba(0, 209, 178, 0.15)' : 'rgba(255, 255, 255, 0.04)', color: isLiveTv ? '#00d1b2' : '#94a3b8', border: isLiveTv ? '1px solid rgba(0, 209, 178, 0.4)' : '1px solid transparent', fontSize: '13px', fontWeight: 600, cursor: 'pointer' }}
          >
            <Tv size={15} /> Live TV Channels
            <span style={{ fontSize: '11px', background: isLiveTv ? 'rgba(0, 209, 178, 0.25)' : 'rgba(255,255,255,0.08)', padding: '1px 6px', borderRadius: '10px' }}>
              {content.filter((c) => getContentType(c) === 'live_tv').length}
            </span>
          </button>
          <button
            type="button"
            className={`tab-btn ${isMovies ? 'active' : ''}`}
            onClick={() => navigate('movies')}
            style={{ display: 'inline-flex', alignItems: 'center', gap: '8px', padding: '8px 16px', borderRadius: '8px', background: isMovies ? 'rgba(0, 209, 178, 0.15)' : 'rgba(255, 255, 255, 0.04)', color: isMovies ? '#00d1b2' : '#94a3b8', border: isMovies ? '1px solid rgba(0, 209, 178, 0.4)' : '1px solid transparent', fontSize: '13px', fontWeight: 600, cursor: 'pointer' }}
          >
            <Film size={15} /> Movies / VOD
            <span style={{ fontSize: '11px', background: isMovies ? 'rgba(0, 209, 178, 0.25)' : 'rgba(255,255,255,0.08)', padding: '1px 6px', borderRadius: '10px' }}>
              {content.filter((c) => getContentType(c) === 'movie').length}
            </span>
          </button>
          <button
            type="button"
            className={`tab-btn ${isSeries ? 'active' : ''}`}
            onClick={() => navigate('series')}
            style={{ display: 'inline-flex', alignItems: 'center', gap: '8px', padding: '8px 16px', borderRadius: '8px', background: isSeries ? 'rgba(0, 209, 178, 0.15)' : 'rgba(255, 255, 255, 0.04)', color: isSeries ? '#00d1b2' : '#94a3b8', border: isSeries ? '1px solid rgba(0, 209, 178, 0.4)' : '1px solid transparent', fontSize: '13px', fontWeight: 600, cursor: 'pointer' }}
          >
            <Clapperboard size={15} /> TV Series
            <span style={{ fontSize: '11px', background: isSeries ? 'rgba(0, 209, 178, 0.25)' : 'rgba(255,255,255,0.08)', padding: '1px 6px', borderRadius: '10px' }}>
              {content.filter((c) => getContentType(c) === 'series').length}
            </span>
          </button>
          <button
            type="button"
            className={`tab-btn ${isCategory ? 'active' : ''}`}
            onClick={() => navigate('categories')}
            style={{ display: 'inline-flex', alignItems: 'center', gap: '8px', padding: '8px 16px', borderRadius: '8px', background: isCategory ? 'rgba(0, 209, 178, 0.15)' : 'rgba(255, 255, 255, 0.04)', color: isCategory ? '#00d1b2' : '#94a3b8', border: isCategory ? '1px solid rgba(0, 209, 178, 0.4)' : '1px solid transparent', fontSize: '13px', fontWeight: 600, cursor: 'pointer' }}
          >
            <Box size={15} /> Categories & Bouquets
            <span style={{ fontSize: '11px', background: isCategory ? 'rgba(0, 209, 178, 0.25)' : 'rgba(255,255,255,0.08)', padding: '1px 6px', borderRadius: '10px' }}>
              {(data.categories || []).length + (data.liveCatalogCategories || []).length}
            </span>
          </button>
          <button
            type="button"
            className={`tab-btn ${isEpg ? 'active' : ''}`}
            onClick={() => navigate('epg')}
            style={{ display: 'inline-flex', alignItems: 'center', gap: '8px', padding: '8px 16px', borderRadius: '8px', background: isEpg ? 'rgba(0, 209, 178, 0.15)' : 'rgba(255, 255, 255, 0.04)', color: isEpg ? '#00d1b2' : '#94a3b8', border: isEpg ? '1px solid rgba(0, 209, 178, 0.4)' : '1px solid transparent', fontSize: '13px', fontWeight: 600, cursor: 'pointer' }}
          >
            <CalendarDays size={15} /> EPG Schedules
            <span style={{ fontSize: '11px', background: isEpg ? 'rgba(0, 209, 178, 0.25)' : 'rgba(255,255,255,0.08)', padding: '1px 6px', borderRadius: '10px' }}>
              {(data.epg || []).length}
            </span>
          </button>
        </div>
      )}
      {isMonitoring ? <MonitoringView activity={data.activity} trend={data.activityTrend} summary={data.summary} onExport={() => downloadCsv('stream-monitoring.csv', data.activity)} /> : isServer ? <ProviderLinesView /> : page === 'analytics' ? <AnalyticsView summary={data.summary} trend={data.activityTrend} users={data.users} content={data.content} /> : page === 'integrations' ? <IntegrationsView integrations={data.integrations} onConfigure={(item) => onAction({ type: 'integration-config', item })} /> : page === 'settings' ? <SettingsView settings={data.settings} onSave={(form) => onAction({ type: 'settings', form })} /> : page === 'support' ? <SupportView requests={data.supportRequests} onSubmit={(form) => onAction({ type: 'support', form })} /> : page === 'billing' ? <BillingView invoices={data.invoices} /> : page === 'users' ? <UsersView users={data.users} resellers={resellers} packages={data.packages} groups={data.groups} onAction={onAction} onEdit={(item) => onAction({ type: 'edit', entity: 'user', item })} onDelete={(id) => onAction({ type: 'delete-user', id })} /> : page === 'expiring' ? <ExpiringUsersView users={data.users} onDelete={(id) => onAction({ type: 'delete-user', id })} /> : isResellers && hasItems ? <ResellerTable resellers={resellers} onEdit={(item) => onAction({ type: 'edit', entity: 'reseller', item })} onDelete={(id) => onAction({ type: 'delete-reseller', id })} /> : (isLiveTv || isMovies || isSeries) ? <ContentTable content={filteredContent} activePage={isLiveTv ? 'live-tv' : page} categories={data.categories} onAdd={() => onAction('content')} onToggleStatus={(item) => onAction({ type: 'toggle_content_status', item })} onEdit={(item) => onAction({ type: 'edit', entity: 'content', item })} onDelete={(id) => onAction({ type: 'delete-content', id })} /> : isCredits ? <CreditsView credits={data.summary.availableCredits || 0} transactions={data.transactions} resellers={resellers} isReseller={isReseller} onAction={() => onAction('credits')} onIssue={() => onAction('issue-credits')} /> : page === 'transactions' ? <TransactionList transactions={data.transactions} /> : page === 'commissions' ? <CommissionView transactions={data.transactions} /> : page === 'reseller-activity' ? <ActivityPage items={data.activity} scope="reseller" title="Reseller activity" description="Review partner account events and credit operations." onRefresh={refreshData} /> : page === 'streams' ? <StreamsView summary={data.summary} servers={data.servers} sources={data.sources} /> : page === 'stream-logs' ? <ActivityPage items={data.activity} scope="stream" title="Stream logs" description="Investigate source, server, and delivery events." onRefresh={refreshData} /> : page === 'user-groups' ? <ManagedList title="User groups" items={data.groups} emptyTitle="No user groups created" emptyDescription="Create a group to organize access and simplify subscriber management." action={!isReseller ? () => onAction('group') : null} actionLabel={!isReseller ? "Add group" : null} onEdit={!isReseller ? (item) => onAction({ type: 'edit', entity: 'group', item }) : null} onDelete={!isReseller ? (id) => onAction({ type: 'delete-group', id }) : null} /> : page === 'packages' ? <ManagedList title="Subscriber packages" items={data.packages} emptyTitle="No packages created" emptyDescription="Create a package to start assigning plans to subscribers." action={!isReseller ? () => onAction('package') : null} actionLabel={!isReseller ? "Add package" : null} onEdit={!isReseller ? (item) => onAction({ type: 'edit', entity: 'package', item }) : null} onDelete={!isReseller ? (id) => onAction({ type: 'delete-package', id }) : null} /> : isCategory ? <CategoriesView customCategories={data.categories} catalogCategories={data.liveCatalogCategories} onAdd={() => onAction('category')} onEdit={(item) => onAction({ type: 'edit', entity: 'category', item })} onDelete={(id) => onAction({ type: 'delete-category', id })} /> : isSource ? <ManagedList title="Stream sources" items={data.sources} emptyTitle="No stream sources configured" emptyDescription="Connect a source to start delivering content." action={() => onAction('source')} actionLabel="Add source" valueKey="url" onEdit={(item) => onAction({ type: 'edit', entity: 'source', item })} onDelete={(id) => onAction({ type: 'delete-source', id })} /> : isEpg ? <EpgList items={data.epg} onAdd={() => onAction('epg')} onEdit={(item) => onAction({ type: 'edit', entity: 'epg', item })} onDelete={(id) => onAction({ type: 'delete-epg', id })} /> : page === 'user-activity' ? <ActivityPage items={data.activity} scope="user" title="User activity" description="Review subscriber account events and operator actions that affect access." onRefresh={refreshData} /> : emptyPages.includes(page) || (!hasItems && isResellers) ? <EmptyWorkspace page={page} actionType={actionType} onAction={onAction} /> : <GenericWorkspace page={page} navigate={navigate} />}
    </div>
  )
}

function EmptyWorkspace({ page, actionType, onAction }) {
  const config = {
    expiring: ['No expiring users yet', 'Your platform is ready to get started. Data will appear when activity begins.', CalendarDays],
    'user-groups': ['No user groups created', 'Create a group to organize access and simplify subscriber management.', UserRoundCog],
    'user-activity': ['No user activity yet', 'Account events will appear here as your platform starts working.', Activity],
    transactions: ['No transactions yet', 'Credit movements will be recorded once activity begins.', ArrowDownToLine],
    commissions: ['No commission activity', 'Partner earnings will appear once reseller sales are recorded.', WalletCards],
    'reseller-activity': ['No reseller activity yet', 'Partner account events will appear here.', Activity],
    'live-tv': ['No live channels added', 'Add your first channel when content onboarding begins.', Tv],
    movies: ['No movies added', 'Add your first VOD title to build your library.', Film],
    series: ['No TV series added', 'Your series library will appear here once content is onboarded.', Clapperboard],
    categories: ['No categories created', 'Create categories to keep your catalog organized.', Boxes],
    epg: ['No EPG schedules connected', 'Connect a program guide to populate your channel schedules.', CalendarDays],
    streams: ['No active streams', 'Active playback sessions will appear here in real time.', Radio],
    'stream-sources': ['No stream sources configured', 'Connect a source to start delivering content.', Signal],
    'stream-logs': ['No stream logs yet', 'Stream events will be recorded once delivery begins.', FileCode2],
  }[page] || ['Nothing here yet', 'Data will appear here as activity begins.', Box]
  return <div className="empty-workspace"><EmptyState icon={config[2]} title={config[0]} description={config[1]} action={actionType ? { label: page === 'credits' ? 'Transfer credits' : page === 'resellers' ? 'Add reseller' : 'Add content', onClick: () => onAction(actionType) } : undefined} /></div>
}

function EmptyState({ icon: Icon, title, description, action, compact = false }) {
  return <div className={`empty-state ${compact ? 'empty-compact' : ''}`}><div className="empty-illustration"><Icon size={25} /><span /></div><h3>{title}</h3><p>{description}</p>{action && <button className="secondary-cyan-button" onClick={action.onClick}><Plus size={15} />{action.label}</button>}</div>
}

function ResellerTable({ resellers, onEdit, onDelete }) {
  const [query, setQuery] = useState('')
  const [statusFilter, setStatusFilter] = useState('all')
  const filtered = resellers.filter((item) => `${item.name} ${item.email}`.toLowerCase().includes(query.toLowerCase()) && (statusFilter === 'all' || item.status === statusFilter))
  const nextStatus = statusFilter === 'all' ? 'active' : statusFilter === 'active' ? 'suspended' : 'all'
  return <div className="data-panel"><div className="toolbar"><div className="table-search"><Search size={15} /><input placeholder="Search reseller accounts" value={query} onChange={(event) => setQuery(event.target.value)} /></div><div className="toolbar-actions"><button className="filter-button" onClick={() => setStatusFilter(nextStatus)}>{statusFilter === 'all' ? 'All statuses' : statusFilter} <ChevronDown size={13} /></button><button className="outline-button" onClick={() => downloadCsv('resellers.csv', filtered)}><Download size={14} />Export</button></div></div><div className="table-wrap"><table><thead><tr><th>Account</th><th>Status</th><th>Users</th><th>Credits</th><th>Created</th><th /></tr></thead><tbody>{filtered.map((reseller) => <tr key={reseller.id}><td><div className="table-identity"><span className="table-avatar">{reseller.name.slice(0, 2).toUpperCase()}</span><div><strong>{reseller.name}</strong><small>{reseller.email}</small></div></div></td><td><span className={`status-badge ${reseller.status === 'suspended' ? 'status-warning' : ''}`}><i />{reseller.status}</span></td><td>{reseller.userCount || 0} / {reseller.capacity}</td><td>{reseller.credits}</td><td>{formatDate(reseller.created_at || reseller.createdAt)}</td><td><div className="row-actions"><button className="table-more" onClick={() => onEdit(reseller)} aria-label={`Edit ${reseller.name}`}><Pencil size={14} /></button><button className="table-more danger-action" onClick={() => onDelete(reseller.id)} aria-label={`Delete ${reseller.name}`}><X size={15} /></button></div></td></tr>)}</tbody></table></div></div>
}

function ContentTable({ content, onEdit, onDelete, onAdd, onToggleStatus, activePage, categories = [] }) {
  const [query, setQuery] = useState('')
  const [statusFilter, setStatusFilter] = useState('all')
  const [categoryFilter, setCategoryFilter] = useState('all')

  const availableCategories = useMemo(() => {
    return Array.from(new Set(content.map((c) => c.category).filter(Boolean)))
  }, [content])

  const filtered = content.filter((item) => {
    const textMatch = `${item.name} ${item.category} ${item.country} ${item.source || ''}`.toLowerCase().includes(query.toLowerCase())
    const statusMatch = statusFilter === 'all' || item.status === statusFilter
    const catMatch = categoryFilter === 'all' || item.category === categoryFilter
    return textMatch && statusMatch && catMatch
  })

  const nextStatus = statusFilter === 'all' ? 'active' : statusFilter === 'active' ? 'disabled' : 'all'
  const title = activePage === 'movies' ? 'Movies & VOD' : activePage === 'series' ? 'TV Series' : 'Live TV'
  const labelAdd = activePage === 'movies' ? 'Add movie' : activePage === 'series' ? 'Add series' : 'Add channel'

  return (
    <div className="data-panel">
      <div className="toolbar" style={{ flexWrap: 'wrap', gap: '10px' }}>
        <div className="table-search" style={{ flex: '1 1 200px' }}>
          <Search size={15} />
          <input placeholder={`Search ${title.toLowerCase()}...`} value={query} onChange={(event) => setQuery(event.target.value)} />
        </div>
        <div className="toolbar-actions" style={{ flexWrap: 'wrap', gap: '8px' }}>
          {availableCategories.length > 0 && (
            <select
              value={categoryFilter}
              onChange={(e) => setCategoryFilter(e.target.value)}
              style={{ background: '#0f172a', color: '#e2e8f0', border: '1px solid #334155', borderRadius: '6px', padding: '6px 10px', fontSize: '12px' }}
            >
              <option value="all">All categories ({availableCategories.length})</option>
              {availableCategories.map((cat) => (
                <option key={cat} value={cat}>{cat}</option>
              ))}
            </select>
          )}
          <button className="filter-button" onClick={() => setStatusFilter(nextStatus)}>
            {statusFilter === 'all' ? 'All statuses' : statusFilter} <ChevronDown size={13} />
          </button>
          <button className="outline-button" onClick={() => downloadCsv(`${activePage || 'content'}.csv`, filtered)}>
            <Download size={14} />Export
          </button>
          {onAdd && (
            <button className="primary-button" onClick={onAdd}>
              <Plus size={15} />{labelAdd}
            </button>
          )}
        </div>
      </div>
      <div className="table-wrap">
        <table>
          <thead>
            <tr>
              <th>{activePage === 'movies' ? 'Movie Title' : activePage === 'series' ? 'Series' : 'Channel'}</th>
              <th>Category</th>
              <th>Source / Stream</th>
              <th>Status</th>
              <th />
            </tr>
          </thead>
          <tbody>
            {filtered.length ? (
              filtered.map((item) => {
                const rawType = item.contentType || item.content_type || 'live_tv'
                const typeLabel = rawType === 'movie' ? 'Movie / VOD' : rawType === 'series' ? 'TV Series' : 'Live TV'
                return (
                  <tr key={item.id}>
                    <td>
                      <div className="table-identity">
                        <span className="channel-avatar">
                          {rawType === 'movie' ? <Film size={15} /> : rawType === 'series' ? <Clapperboard size={15} /> : <Tv size={15} />}
                        </span>
                        <div>
                          <strong>{item.name}</strong>
                          <small style={{ color: '#94a3b8' }}>{item.country || 'International'} · {typeLabel}</small>
                        </div>
                      </div>
                    </td>
                    <td>
                      <span style={{ fontSize: '11px', background: 'rgba(255,255,255,0.06)', padding: '2px 8px', borderRadius: '4px', color: '#cbd5e1' }}>
                        {item.category || 'General'}
                      </span>
                    </td>
                    <td>
                      <span style={{ fontSize: '12px', color: '#94a3b8' }}>
                        {item.stream_url || item.streamUrl ? (
                          <span style={{ color: '#00d1b2', fontWeight: 500 }}>Custom URL configured</span>
                        ) : (
                          item.source || 'Primary origin'
                        )}
                      </span>
                    </td>
                    <td>
                      <button
                        type="button"
                        className={`status-badge ${item.status === 'disabled' ? 'status-warning' : ''}`}
                        style={{ cursor: 'pointer' }}
                        onClick={() => onToggleStatus && onToggleStatus(item)}
                        title="Click to toggle status"
                      >
                        <i />{item.status || 'active'}
                      </button>
                    </td>
                    <td>
                      <div className="row-actions">
                        <button className="table-more" onClick={() => onEdit(item)} aria-label={`Edit ${item.name}`} title="Edit content"><Pencil size={14} /></button>
                        <button className="table-more danger-action" onClick={() => onDelete(item.id)} aria-label={`Delete ${item.name}`} title="Delete content"><X size={15} /></button>
                      </div>
                    </td>
                  </tr>
                )
              })
            ) : (
              <tr>
                <td colSpan={5} style={{ textAlign: 'center', padding: '36px', color: '#64748b' }}>
                  No content items match your current filter.
                </td>
              </tr>
            )}
          </tbody>
        </table>
      </div>
    </div>
  )
}

function CategoriesView({ customCategories = [], catalogCategories = [], onAdd, onEdit, onDelete }) {
  const [activeTab, setActiveTab] = useState('all')
  const [query, setQuery] = useState('')

  const allItems = useMemo(() => {
    const customList = (customCategories || []).map((c) => ({
      id: `custom_${c.id}`,
      originalId: c.id,
      name: c.name,
      description: c.description || 'Custom operator category',
      tags: ['Custom'],
      isCustom: true,
      contentCount: c.content_count ?? c.contentCount ?? 0,
    }))
    const catalogList = (catalogCategories || []).map((c) => ({
      id: String(c.id || c.category_id),
      name: c.name || c.category_name,
      description: `Catalog stream category · ${(c.tags || []).join(', ') || 'General'}`,
      tags: c.tags || getCategoryTags(c.name || c.category_name),
      isCustom: false,
      contentCount: 'Live',
    }))
    return [...customList, ...catalogList]
  }, [customCategories, catalogCategories])

  const filtered = useMemo(() => {
    return allItems.filter((item) => {
      if (activeTab === 'custom' && !item.isCustom) return false
      if (activeTab !== 'all' && activeTab !== 'custom' && !item.tags?.includes(activeTab)) return false
      if (query.trim()) {
        const q = query.toLowerCase()
        return (item.name || '').toLowerCase().includes(q) || String(item.id).toLowerCase().includes(q)
      }
      return true
    })
  }, [allItems, activeTab, query])

  return (
    <div className="data-panel managed-list-panel">
      <div className="toolbar" style={{ flexWrap: 'wrap', gap: '12px' }}>
        <div className="table-search" style={{ flex: '1 1 240px' }}>
          <Search size={15} />
          <input
            placeholder="Search categories (e.g. US, Sports, Movies, News)..."
            value={query}
            onChange={(e) => setQuery(e.target.value)}
          />
        </div>
        <div style={{ display: 'flex', gap: '8px', alignItems: 'center' }}>
          <span className="muted-label">{filtered.length} categories</span>
          <button className="primary-button" onClick={onAdd}>
            <Plus size={15} /> Add category
          </button>
        </div>
      </div>

      <div style={{ display: 'flex', gap: '6px', padding: '10px 16px', background: 'rgba(0,0,0,0.2)', borderBottom: '1px solid var(--border)', overflowX: 'auto' }}>
        {[
          { id: 'all', label: 'All Catalog' },
          { id: 'US', label: '🇺🇸 US Channels' },
          { id: 'Sports', label: '⚽ Sports' },
          { id: 'Canada', label: '🇨🇦 Canada' },
          { id: 'UK', label: '🇬🇧 UK' },
          { id: 'Latino', label: '🇲🇽 Latino' },
          { id: 'custom', label: '★ Custom Categories' },
        ].map((tab) => (
          <button
            key={tab.id}
            type="button"
            className={`filter-button ${activeTab === tab.id ? 'active' : ''}`}
            style={{
              fontSize: '12px',
              padding: '5px 12px',
              borderRadius: '16px',
              background: activeTab === tab.id ? 'rgba(0, 209, 178, 0.2)' : 'transparent',
              color: activeTab === tab.id ? '#00d1b2' : '#94a3b8',
              borderColor: activeTab === tab.id ? '#00d1b2' : 'transparent',
            }}
            onClick={() => setActiveTab(tab.id)}
          >
            {tab.label}
          </button>
        ))}
      </div>

      <div className="managed-list" style={{ maxHeight: '600px', overflowY: 'auto' }}>
        {filtered.length ? (
          filtered.slice(0, 100).map((item) => (
            <div className="managed-row" key={item.id} style={{ display: 'flex', alignItems: 'center', gap: '14px', padding: '12px 20px', borderBottom: '1px solid var(--border)' }}>
              <span className="managed-icon"><Box size={16} /></span>
              <div className="managed-content" style={{ display: 'flex', flexDirection: 'column', gap: '2px', flex: '1 1 auto', minWidth: 0 }}>
                <div style={{ display: 'flex', alignItems: 'center', gap: '8px', flexWrap: 'wrap' }}>
                  <strong style={{ color: '#ecf3f5', fontSize: '13px', fontWeight: 600 }}>{item.name}</strong>
                  {item.isCustom ? (
                    <span style={{ fontSize: '10px', padding: '1px 6px', borderRadius: '8px', background: 'rgba(0, 209, 178, 0.2)', color: '#00d1b2' }}>Custom</span>
                  ) : (
                    <span style={{ fontSize: '10px', padding: '1px 6px', borderRadius: '8px', background: 'rgba(255, 255, 255, 0.08)', color: '#94a3b8' }}>ID: {item.id}</span>
                  )}
                </div>
                <small style={{ color: '#7b8b9c', fontSize: '11px' }}>{item.description}</small>
              </div>
              <div style={{ display: 'flex', gap: '4px', flexWrap: 'wrap' }}>
                {(item.tags || []).map((tag) => (
                  <span key={tag} style={{ fontSize: '10px', padding: '1px 6px', borderRadius: '4px', background: 'rgba(255, 255, 255, 0.05)', color: '#cbd5e1' }}>{tag}</span>
                ))}
              </div>
              {item.isCustom && (
                <div className="row-actions">
                  <button className="table-more" onClick={() => onEdit(customCategories.find((c) => c.id === item.originalId))} aria-label={`Edit ${item.name}`}><Pencil size={14} /></button>
                  <button className="table-more danger-action" onClick={() => onDelete(item.originalId)} aria-label={`Delete ${item.name}`}><X size={15} /></button>
                </div>
              )}
            </div>
          ))
        ) : (
          <EmptyState compact icon={Box} title="No categories found" description="Try a different search query or select a different category tab." />
        )}
      </div>
      {filtered.length > 100 && (
        <div style={{ padding: '10px 20px', textAlign: 'center', fontSize: '12px', color: '#64748b', borderTop: '1px solid var(--border)' }}>
          Showing first 100 of {filtered.length} matching categories. Use search to narrow down.
        </div>
      )}
    </div>
  )
}

function CreditsView({ credits, transactions, isReseller, onAction, onIssue }) {
  return <>{!isReseller && <div className="credit-toolbar"><span className="muted-label">Manage the master credit ledger</span><div><button className="outline-button" onClick={onIssue}><Plus size={14} />Issue credits</button><button className="primary-button" onClick={onAction}><WalletCards size={14} />Transfer credits</button></div></div>}<div className="credit-summary-grid"><div className="credit-balance"><div><span className="section-kicker">AVAILABLE BALANCE</span><strong>{Number(credits).toLocaleString()}</strong><small>credits ready to allocate</small></div><div className="credit-symbol"><WalletCards size={23} /></div></div><div className="mini-stat"><span>Issued this month</span><strong>{transactions.filter((item) => item.direction === 'issued').reduce((sum, item) => sum + Number(item.amount), 0)}</strong><small>From the credit ledger</small></div><div className="mini-stat"><span>Transferred</span><strong>{transactions.filter((item) => item.direction === 'transferred').reduce((sum, item) => sum + Number(item.amount), 0)}</strong><small>Across reseller accounts</small></div></div>{transactions.length ? <div className="data-panel credit-ledger"><div className="toolbar"><div><span className="section-kicker">AUDITABLE LEDGER</span><h2>Credit activity</h2></div><button className="outline-button" onClick={() => downloadCsv('credit-ledger.csv', transactions)}><Download size={14} />Export</button></div><div className="table-wrap"><table><thead><tr><th>Reseller</th><th>Direction</th><th>Amount</th><th>Description</th><th>Date</th></tr></thead><tbody>{transactions.map((item) => <tr key={item.id}><td>{item.resellerName || 'Master balance'}</td><td><span className={`direction-badge ${item.direction}`}>{item.direction}</span></td><td>{item.amount}</td><td>{item.description}</td><td>{formatDateTime(item.created_at || item.createdAt)}</td></tr>)}</tbody></table></div></div> : <div className="empty-workspace credit-empty"><EmptyState icon={WalletCards} title="No credit activity" description="Credits will be recorded once they are issued or transferred." action={!isReseller ? { label: 'Issue credits', onClick: onIssue } : undefined} /></div>}</>
}

function TransactionList({ transactions }) {
  return <div className="data-panel"><div className="toolbar"><div><span className="section-kicker">RESELLER LEDGER</span><h2>Transactions</h2></div><button className="outline-button" onClick={() => downloadCsv('transactions.csv', transactions)}><Download size={14} />Export</button></div>{transactions.length ? <div className="table-wrap"><table><thead><tr><th>Reseller</th><th>Direction</th><th>Amount</th><th>Description</th><th>Created</th></tr></thead><tbody>{transactions.map((item) => <tr key={item.id}><td>{item.resellerName || 'Master balance'}</td><td><span className={`direction-badge ${item.direction}`}>{item.direction}</span></td><td>{item.amount}</td><td>{item.description}</td><td>{formatDateTime(item.created_at || item.createdAt)}</td></tr>)}</tbody></table></div> : <EmptyState icon={ArrowDownToLine} title="No transactions yet" description="Credit movements will appear here after an issue or transfer." />}</div>
}

function CommissionView({ transactions }) {
  const transferred = transactions.filter((item) => item.direction === 'transferred')
  const total = transferred.reduce((sum, item) => sum + Number(item.amount || 0), 0)
  return <div className="commission-layout"><div className="credit-summary-grid"><div className="credit-balance"><div><span className="section-kicker">TRACKED VOLUME</span><strong>{total.toLocaleString()}</strong><small>credits transferred to partners</small></div><div className="credit-symbol"><Boxes size={23} /></div></div><div className="mini-stat"><span>Partner events</span><strong>{transferred.length}</strong><small>Recorded in the ledger</small></div></div><TransactionList transactions={transferred} /></div>
}

function ExpiringUsersView({ users, onDelete }) {
  const horizon = Date.now() + 30 * 24 * 60 * 60 * 1000
  const expiring = users.filter((item) => item.expiresAt && new Date(item.expiresAt).getTime() <= horizon && new Date(item.expiresAt).getTime() >= Date.now())
  return <div className="data-panel"><div className="toolbar"><div><span className="section-kicker">ACCESS HEALTH</span><h2>Expiring within 30 days</h2></div><span className="muted-label">{expiring.length} subscribers</span></div>{expiring.length ? <div className="table-wrap"><table><thead><tr><th>Subscriber</th><th>Package</th><th>Expires</th><th>Status</th><th /></tr></thead><tbody>{expiring.map((user) => <tr key={user.id}><td><div className="table-identity"><span className="table-avatar">{user.name.slice(0, 2).toUpperCase()}</span><div><strong>{user.name}</strong><small>@{user.username}</small></div></div></td><td>{user.packageName || 'Unassigned'}</td><td>{formatDate(user.expiresAt)}</td><td><span className="status-badge status-warning"><i />Renew soon</span></td><td><button className="table-more danger-action" onClick={() => onDelete(user.id)} aria-label={`Delete ${user.name}`}><X size={15} /></button></td></tr>)}</tbody></table></div> : <EmptyState icon={CalendarDays} title="No users expiring soon" description="Subscribers entering their renewal window will appear here." />}</div>
}

function StreamsView({ summary, servers, sources }) {
  return <div className="streams-layout"><div className="credit-summary-grid"><div className="credit-balance"><div><span className="section-kicker">ACTIVE STREAMS</span><strong>{summary.activeStreams || 0}</strong><small>{summary.activeStreams ? 'tracked playback sessions' : 'Playback telemetry not connected'}</small></div><div className="credit-symbol"><Radio size={23} /></div></div><div className="mini-stat"><span>Operational servers</span><strong>{summary.operationalServers || 0}</strong><small>Ready for delivery</small></div><div className="mini-stat"><span>Configured sources</span><strong>{sources.length}</strong><small>Upstream connections</small></div></div><div className="data-panel"><div className="toolbar"><div><span className="section-kicker">DELIVERY CAPACITY</span><h2>Stream capacity</h2></div></div>{servers.length ? <div className="stream-capacity-list">{servers.map((server) => <div className="stream-capacity-row" key={server.id}><span className="server-icon"><Server size={16} /></span><div><strong>{server.name}</strong><small>{server.host}</small></div><span>{server.capacity}% capacity</span><div className="progress"><i style={{ width: `${server.capacity}%` }} /></div></div>)}</div> : <EmptyState icon={Server} title="No delivery servers configured" description="Add a server to start tracking delivery capacity." />}</div></div>
}

function MonitoringView({ activity = [], trend = [], summary = {}, onExport }) {
  const streamEvents = activity.filter((item) => {
    const entity = String(item.entityType || '')
    const event = String(item.eventType || '')
    return entity === 'source' || entity === 'server' || event.includes('stream')
  })
  return <><div className="monitor-toolbar"><div><CalendarDays size={15} />Live activity <span>— {streamEvents.length} recorded events</span></div><div><span className="muted-label">{summary.operationalServers || 0} operational servers</span><button className="primary-button small-button" onClick={onExport}><Download size={14} />Export</button></div></div><div className="monitor-grid"><div className="chart-panel panel"><span className="section-kicker">STREAM MONITORING SIGNAL</span><div className="chart-area"><div className="chart-grid-lines" />{trend.some((item) => Number(item.streamEvents) > 0) && <div className="activity-signal">{trend.map((item) => <i key={item.date} title={`${item.date}: ${item.streamEvents} stream events`} style={{ height: `${Math.max(8, Math.min(92, Number(item.streamEvents) * 12))}%` }} />)}</div>}<div className="chart-labels">{trend.map((item) => <span key={item.date}>{String(item.date).slice(5)}</span>)}</div></div></div><div className="panel summary-panel"><span className="section-kicker">SUMMARY</span><div className="summary-list"><div><span>Observed events</span><strong>{streamEvents.length}</strong></div><div><span>Operational servers</span><strong>{summary.operationalServers || 0}</strong></div><div><span>Activity coverage</span><strong>{trend.reduce((total, item) => total + Number(item.total || 0), 0)} records</strong></div><div><span>Last recorded event</span><strong>{streamEvents[0] ? formatDate(streamEvents[0].createdAt) : 'Not yet'}</strong></div></div></div></div></>
}

const EMPTY_LINE = { name: '', base_url: '', username: '', password: '', max_connections: 1, priority: 100, weight: 1, enabled: false, notes: '' }

function ProviderLinesView() {
  const [state, setState] = useState({ loading: true, error: '', items: [], failures: [], usingLines: false })
  const [editing, setEditing] = useState(null)
  const [busy, setBusy] = useState(null)
  const [notice, setNotice] = useState('')

  async function load() {
    try {
      const res = await apiRequest('/api/provider-lines')
      setState({ loading: false, error: '', items: res.items || [], failures: res.recent_failures || [], usingLines: !!res.using_lines })
    } catch (error) {
      setState((s) => ({ ...s, loading: false, error: error.message }))
    }
  }
  useEffect(() => { load(); const t = setInterval(load, 15000); return () => clearInterval(t) }, [])

  async function act(id, fn, message) {
    setBusy(id); setNotice('')
    try { await fn(); if (message) setNotice(message); await load() } catch (error) { setNotice(error.message) } finally { setBusy(null) }
  }
  const toggle = (line) => act(line.id, () => apiRequest(`/api/provider-lines/${line.id}`, { method: 'PATCH', body: JSON.stringify({ enabled: !line.enabled }) }), `${line.name} ${line.enabled ? 'disabled' : 'enabled'}.`)
  const check = (line) => act(line.id, () => apiRequest(`/api/provider-lines/${line.id}/check`, { method: 'POST' }), `Health check of ${line.name} finished.`)
  const remove = (line) => { if (window.confirm(`Remove provider line "${line.name}"? Its catalogue mapping is removed too.`)) act(line.id, () => fetch(`/api/provider-lines/${line.id}`, { method: 'DELETE', credentials: 'include', headers: { Accept: 'application/json' } }).then((r) => { if (!r.ok) throw new Error('The line could not be removed.') }), `${line.name} removed.`) }
  const names = Object.fromEntries(state.items.map((l) => [l.id, l.name]))

  return <div className="provider-lines">
    <div className="toolbar"><div><span className="section-kicker">PROVIDER ACCOUNTS</span><h2>Provider lines</h2><p className="muted-label">{state.usingLines ? 'Streams are served by the enabled lines below; each line has its own connection limit.' : 'No line is enabled: streams use the provider configured on the server (.env).'}</p></div><div className="toolbar-actions"><button className="outline-button" onClick={load}><RefreshCw size={14} />Refresh</button><button className="primary-button" onClick={() => setEditing({ ...EMPTY_LINE })}><Plus size={14} />Add provider line</button></div></div>
    {notice && <div className="form-note">{notice}</div>}
    {state.error ? <div className="activity-error"><AlertCircle size={15} /><span>{state.error}</span></div> : state.loading ? <div className="activity-loading"><RefreshCw size={17} />Loading provider lines…</div> : !state.items.length ? <EmptyState icon={Server} title="No provider lines" description="Add a provider account to serve streams through it. Credentials are stored encrypted and never shown again." action={{ label: 'Add provider line', onClick: () => setEditing({ ...EMPTY_LINE }) }} /> :
    <div className="server-cards">{state.items.map((line) => {
      const max = Math.max(1, Number(line.max_connections || 1))
      const pct = Math.round(Math.min(1, Number(line.active_connections || 0) / max) * 100)
      const health = line.enabled ? (line.health_status || 'unknown') : 'disabled'
      return <div className="server-card" key={line.id}>
        <div className="server-card-header"><span className="server-icon"><Server size={18} /></span><div>
          <span className={`status-badge ${health !== 'healthy' ? 'status-warning' : ''}`}><i />{health}{line.cooling_down ? ' · cooling down' : ''}</span>
          <button className="table-more" onClick={() => setEditing({ ...line, username: '', password: '' })} aria-label={`Edit ${line.name}`}><Pencil size={14} /></button>
          <button className="table-more danger-action" disabled={busy === line.id} onClick={() => remove(line)} aria-label={`Delete ${line.name}`}><X size={15} /></button>
        </div></div>
        <h3>{line.name}{line.is_primary ? ' · primary' : ''}</h3>
        <p>{line.base_url} · user {line.username_hint || '—'}</p>
        <div className="server-stat"><span>Connections</span><strong>{line.active_connections}/{max}</strong></div>
        <div className="progress"><i style={{ width: `${pct}%` }} /></div>
        <div className="server-stat"><span>Latency</span><strong>{line.health_latency_ms != null ? `${line.health_latency_ms} ms` : '—'}</strong></div>
        <div className="server-stat"><span>Last check</span><strong>{formatRelativeOrDate(line.last_checked_at)}</strong></div>
        <div className="server-stat"><span>Priority / weight</span><strong>{line.priority} / {line.weight}</strong></div>
        <div className="server-stat"><span>Sessions 24h (failed)</span><strong>{line.sessions_24h} ({line.failed_24h})</strong></div>
        <div className="server-stat"><span>Catalogue</span><strong>{line.catalogue?.movie || 0} movies · {line.catalogue?.live || 0} live</strong></div>
        {line.provider_max_connections != null && <div className="server-stat"><span>Provider reports</span><strong>{line.provider_active_connections ?? '?'}/{line.provider_max_connections} · expires {formatDate(line.provider_expires_at)}</strong></div>}
        {line.health_message && <p className="muted-label">Last result: {line.health_message}</p>}
        <div className="toolbar-actions"><button className="outline-button" disabled={busy === line.id} onClick={() => check(line)}><Activity size={14} />Check now</button><button className="outline-button" disabled={busy === line.id} onClick={() => toggle(line)}>{line.enabled ? 'Disable' : 'Enable'}</button></div>
      </div>
    })}</div>}
    {state.failures.length > 0 && <div className="data-panel"><div className="toolbar"><div><span className="section-kicker">LAST 20</span><h2>Recent stream failures</h2></div></div><div className="table-wrap"><table><thead><tr><th>Line</th><th>Type</th><th>Outcome</th><th>Reason</th><th>When</th></tr></thead><tbody>{state.failures.map((f) => <tr key={f.id}><td>{names[f.provider_line_id] || '—'}</td><td>{f.kind}</td><td>{f.outcome}</td><td>{f.failure_reason}{f.upstream_status ? ` (${f.upstream_status})` : ''}</td><td>{formatDateTime(f.started_at)}</td></tr>)}</tbody></table></div></div>}
    {editing && <ProviderLineModal line={editing} onClose={() => setEditing(null)} onSaved={(msg) => { setEditing(null); setNotice(msg); load() }} />}
  </div>
}

function ProviderLineModal({ line, onClose, onSaved }) {
  const isEdit = !!line.id
  const [form, setForm] = useState({ name: line.name || '', base_url: line.base_url || '', username: '', password: '', max_connections: line.max_connections ?? 1, priority: line.priority ?? 100, weight: line.weight ?? 1, enabled: !!line.enabled, notes: line.notes || '' })
  const [error, setError] = useState('')
  const [saving, setSaving] = useState(false)
  const update = (key, value) => setForm((f) => ({ ...f, [key]: value }))

  async function submit(event) {
    event.preventDefault(); setError(''); setSaving(true)
    const body = { ...form, max_connections: Number(form.max_connections), priority: Number(form.priority), weight: Number(form.weight) }
    if (isEdit) { if (!body.username) delete body.username; if (!body.password) delete body.password } // blank keeps the stored value
    try {
      await apiRequest(isEdit ? `/api/provider-lines/${line.id}` : '/api/provider-lines', { method: isEdit ? 'PUT' : 'POST', body: JSON.stringify(body) })
      setForm((f) => ({ ...f, password: '' }))
      onSaved(isEdit ? `${body.name} saved.` : `${body.name} added${body.enabled ? '' : ' (disabled: enable it when ready)'}.`)
    } catch (err) { setError(err.message) } finally { setSaving(false) }
  }

  return <div className="modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget) onClose() }}><div className="modal-card"><div className="modal-header"><div><span className="section-kicker">MASTER CONSOLE</span><h2>{isEdit ? `Edit ${line.name}` : 'Add provider line'}</h2><p>One provider account. Credentials are stored encrypted and are never displayed again.</p></div><button className="close-button" onClick={onClose}><X size={17} /></button></div>
    <form onSubmit={submit} autoComplete="off">
      <label>Name<input required value={form.name} onChange={(e) => update('name', e.target.value)} /></label>
      <label>Provider address (scheme, host, port)<input required placeholder="http://provider.example:8080" value={form.base_url} onChange={(e) => update('base_url', e.target.value)} /></label>
      <label>Username{isEdit && <small> (stored: {line.username_hint || '—'}; leave blank to keep)</small>}<input required={!isEdit} autoComplete="off" value={form.username} onChange={(e) => update('username', e.target.value)} /></label>
      <label>Password{isEdit && <small> (leave blank to keep the stored password)</small>}<input required={!isEdit} type="password" autoComplete="new-password" value={form.password} onChange={(e) => update('password', e.target.value)} /></label>
      <label>Max simultaneous connections (the provider's limit for this account)<input type="number" min="1" max="1000" required value={form.max_connections} onChange={(e) => update('max_connections', e.target.value)} /></label>
      <label>Priority (lower is preferred)<input type="number" min="0" value={form.priority} onChange={(e) => update('priority', e.target.value)} /></label>
      <label>Weight (higher is preferred on ties)<input type="number" min="1" max="1000" value={form.weight} onChange={(e) => update('weight', e.target.value)} /></label>
      <label className="checkbox-row"><input type="checkbox" checked={form.enabled} onChange={(e) => update('enabled', e.target.checked)} /> Enabled (serve streams through this line)</label>
      <label>Notes<textarea value={form.notes} onChange={(e) => update('notes', e.target.value)} /></label>
      {error && <div className="form-error"><AlertCircle size={14} />{error}</div>}
      <div className="modal-actions"><button type="button" className="outline-button" onClick={onClose}>Cancel</button><button type="submit" className="primary-button" disabled={saving}>{isEdit ? 'Save changes' : 'Add line'}<ArrowRight size={15} /></button></div>
    </form></div></div>
}

function AnalyticsView({ summary = {}, trend = [], users = [], content = [] }) {
  const activeUsers = users.filter((item) => item.status === 'active').length
  const max = Math.max(1, ...trend.map((item) => Number(item.total || 0)))
  const hasActivity = trend.some((item) => Number(item.total || 0) > 0)
  return <div className="analytics-layout"><div className="panel analytics-main"><div className="panel-heading"><div><span className="section-kicker">AUDIENCE OVERVIEW</span><h2>Recorded activity</h2></div><span className="muted-label">{activeUsers} active subscribers · {content.length} content items</span></div><div className="analytics-empty">{hasActivity ? <div className="bar-placeholder">{trend.map((item) => <i key={item.date} title={`${item.date}: ${item.total} records`} style={{ height: `${Math.max(8, (Number(item.total || 0) / max) * 100)}%` }} />)}</div> : <EmptyState compact icon={BarChart3} title="No activity data yet" description="Charts will populate from recorded console events." />}<p>{hasActivity ? `Recorded ${trend.reduce((total, item) => total + Number(item.total || 0), 0)} events over the last 7 days.` : 'Analytics will populate as your network receives activity.'}</p></div></div><div className="panel insight-card"><div className="metric-icon cyan"><Zap size={18} /></div><span className="section-kicker">INSIGHT</span><h3>{summary.resellerAccounts ? 'Partner network is ready' : 'Build your first audience'}</h3><p>{summary.resellerAccounts ? `${summary.resellerAccounts} reseller accounts are available for distribution.` : 'Add subscribers and content to unlock network insights.'}</p></div></div>
}

function IntegrationsView({ integrations, onConfigure }) {
  const icons = { stripe: CreditCard, paypal: CreditCard, jazzcash: WalletCards, easypaisa: WalletCards, 'xtream-api': Cable, webhooks: FileCode2, 'data-export': Database, smtp: Mail, telegram: Bell }
  const groups = [
    ['payment', 'Payment gateways'],
    ['platform', 'Platform services'],
    ['notifications', 'Notifications'],
  ]
  return <div className="integration-sections">{groups.map(([category, title]) => {
    const items = integrations.filter((item) => item.category === category)
    if (!items.length) return null
    return <section className="integration-section" key={category}><div className="section-heading-row"><div><span className="section-kicker">MASTER CONFIGURATION</span><h2>{title}</h2></div><span className="muted-label">{items.length} services</span></div><div className="integrations-grid">{items.map((item) => <IntegrationCard key={item.id} icon={icons[item.slug] || Cable} name={item.name} description={item.description} status={item.status} onClick={() => onConfigure(item)} />)}</div></section>
  })}</div>
}

function IntegrationCard({ icon: Icon, name, description, status, onClick }) {
  return <div className="integration-card"><div className="integration-icon"><Icon size={20} /></div><div><span className={`status-badge ${status === 'disabled' ? 'status-warning' : ''}`}><i />{status}</span><h3>{name}</h3><p>{description}</p></div><button className="outline-button" onClick={onClick}>{status === 'configured' ? 'Manage' : 'Configure'} <ArrowRight size={14} /></button></div>
}

function SettingsView({ settings, onSave }) {
  const [section, setSection] = useState('general')
  const [form, setForm] = useState({ consoleName: settings?.consoleName || 'XTREME CABLE', timezone: settings?.timezone || 'Asia/Karachi', operationalAlerts: settings?.operationalAlerts !== false, sessionTimeoutMinutes: settings?.sessionTimeoutMinutes || 720, emailNotifications: settings?.emailNotifications !== false, incidentAlerts: settings?.incidentAlerts !== false })
  const [passForm, setPassForm] = useState({ currentPassword: '', newPassword: '', confirmPassword: '' })
  const [passMsg, setPassMsg] = useState({ text: '', type: '' })
  const [passLoading, setPassLoading] = useState(false)
  const [showPass, setShowPass] = useState(false)

  useEffect(() => {
    if (settings) setForm({ consoleName: settings.consoleName, timezone: settings.timezone, operationalAlerts: settings.operationalAlerts, sessionTimeoutMinutes: settings.sessionTimeoutMinutes || 720, emailNotifications: settings.emailNotifications !== false, incidentAlerts: settings.incidentAlerts !== false })
  }, [settings])

  async function handlePasswordUpdate(e) {
    e.preventDefault()
    if (!passForm.currentPassword || !passForm.newPassword) {
      return setPassMsg({ text: 'Please fill in both current and new password.', type: 'error' })
    }
    if (passForm.newPassword.length < 6) {
      return setPassMsg({ text: 'New password must be at least 6 characters.', type: 'error' })
    }
    if (passForm.newPassword !== passForm.confirmPassword) {
      return setPassMsg({ text: 'New password and confirm password do not match.', type: 'error' })
    }
    setPassLoading(true)
    setPassMsg({ text: '', type: '' })
    try {
      const res = await apiRequest('/api/change-password', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({
          current_password: passForm.currentPassword,
          new_password: passForm.newPassword,
          confirm_password: passForm.confirmPassword,
        }),
      })
      setPassMsg({ text: res.message || 'Master operator password updated successfully!', type: 'success' })
      setPassForm({ currentPassword: '', newPassword: '', confirmPassword: '' })
    } catch (err) {
      setPassMsg({ text: err.message || 'Failed to update password.', type: 'error' })
    } finally {
      setPassLoading(false)
    }
  }

  return (
    <div className="settings-layout">
      <div className="settings-nav panel">
        <button className={section === 'general' ? 'active' : ''} onClick={() => setSection('general')}><Settings size={15} />General</button>
        <button className={section === 'security' ? 'active' : ''} onClick={() => setSection('security')}><ShieldCheck size={15} />Security</button>
        <button className={section === 'notifications' ? 'active' : ''} onClick={() => setSection('notifications')}><Bell size={15} />Notifications</button>
      </div>
      <div className="settings-form panel">
        <div className="panel-heading">
          <div>
            <span className="section-kicker">CONSOLE SETTINGS</span>
            <h2>{section === 'general' ? 'General preferences' : section === 'security' ? 'Security & Credentials' : 'Notification preferences'}</h2>
          </div>
        </div>
        {section === 'general' && (
          <>
            <label>Console name<input value={form.consoleName} onChange={(event) => setForm({ ...form, consoleName: event.target.value })} /></label>
            <label>Timezone<select value={form.timezone} onChange={(event) => setForm({ ...form, timezone: event.target.value })}><option>Asia/Karachi</option><option>UTC</option><option>Europe/London</option></select></label>
            <label className="toggle-label"><span><strong>Operational alerts</strong><small>Receive updates about your network health.</small></span><input type="checkbox" checked={form.operationalAlerts} onChange={(event) => setForm({ ...form, operationalAlerts: event.target.checked })} /><i /></label>
            <button className="primary-button" onClick={() => onSave(form)}>Save changes <Check size={15} /></button>
          </>
        )}
        {section === 'security' && (
          <>
            <div style={{ marginBottom: '20px' }}>
              <label>Session timeout
                <select value={form.sessionTimeoutMinutes} onChange={(event) => setForm({ ...form, sessionTimeoutMinutes: Number(event.target.value) })}>
                  <option value="30">30 minutes</option>
                  <option value="60">1 hour</option>
                  <option value="240">4 hours</option>
                  <option value="720">12 hours</option>
                </select>
              </label>
              <p className="settings-help">Operator sessions automatically expire after the selected period.</p>
              <button className="outline-button" style={{ marginTop: '8px' }} onClick={() => onSave(form)}>Save timeout preference</button>
            </div>

            <div style={{ borderTop: '1px solid var(--border)', paddingTop: '20px', marginTop: '20px' }}>
              <div style={{ display: 'flex', alignItems: 'center', gap: '8px', marginBottom: '8px' }}>
                <Key size={16} style={{ color: '#00d1b2' }} />
                <h3 style={{ margin: 0, fontSize: '15px', color: '#fff', fontWeight: 600 }}>Change Master Admin Password</h3>
              </div>
              <p style={{ fontSize: '12px', color: '#94a3b8', margin: '0 0 16px 0' }}>
                Secure your console by updating your master operator password anytime. Keep new credentials stored securely.
              </p>

              {passMsg.text && (
                <div style={{ padding: '10px 14px', borderRadius: '6px', fontSize: '12px', marginBottom: '14px', background: passMsg.type === 'error' ? 'rgba(239, 68, 68, 0.15)' : 'rgba(0, 209, 178, 0.15)', color: passMsg.type === 'error' ? '#f87171' : '#00d1b2', border: `1px solid ${passMsg.type === 'error' ? '#ef4444' : '#00d1b2'}` }}>
                  {passMsg.text}
                </div>
              )}

              <form onSubmit={handlePasswordUpdate} style={{ display: 'flex', flexDirection: 'column', gap: '12px' }}>
                <label>Current password
                  <div className="password-wrap">
                    <input
                      type={showPass ? 'text' : 'password'}
                      value={passForm.currentPassword}
                      onChange={(e) => setPassForm({ ...passForm, currentPassword: e.target.value })}
                      placeholder="Enter current password"
                    />
                    <button type="button" onClick={() => setShowPass((v) => !v)}><Eye size={16} /></button>
                  </div>
                </label>
                <div className="form-row">
                  <label>New password
                    <div className="password-wrap">
                      <input
                        type={showPass ? 'text' : 'password'}
                        value={passForm.newPassword}
                        onChange={(e) => setPassForm({ ...passForm, newPassword: e.target.value })}
                        placeholder="At least 6 characters"
                      />
                      <button type="button" onClick={() => setShowPass((v) => !v)}><Eye size={16} /></button>
                    </div>
                  </label>
                  <label>Confirm new password
                    <div className="password-wrap">
                      <input
                        type={showPass ? 'text' : 'password'}
                        value={passForm.confirmPassword}
                        onChange={(e) => setPassForm({ ...passForm, confirmPassword: e.target.value })}
                        placeholder="Re-type new password"
                      />
                      <button type="button" onClick={() => setShowPass((v) => !v)}><Eye size={16} /></button>
                    </div>
                  </label>
                </div>
                <div>
                  <button type="submit" className="primary-button" disabled={passLoading} style={{ display: 'inline-flex' }}>
                    <Key size={14} /> {passLoading ? 'Updating password…' : 'Update Master Password'}
                  </button>
                </div>
              </form>
            </div>
          </>
        )}
        {section === 'notifications' && (
          <>
            <label className="toggle-label"><span><strong>Email notifications</strong><small>Receive operational updates by email.</small></span><input type="checkbox" checked={form.emailNotifications} onChange={(event) => setForm({ ...form, emailNotifications: event.target.checked })} /><i /></label>
            <label className="toggle-label"><span><strong>Incident alerts</strong><small>Notify operators about delivery incidents.</small></span><input type="checkbox" checked={form.incidentAlerts} onChange={(event) => setForm({ ...form, incidentAlerts: event.target.checked })} /><i /></label>
            <button className="primary-button" onClick={() => onSave(form)}>Save changes <Check size={15} /></button>
          </>
        )}
      </div>
    </div>
  )
}

function SupportView({ requests = [], onSubmit }) {
  const [form, setForm] = useState({ subject: '', message: '' })
  return <div className="support-layout"><div className="panel support-hero"><span className="support-icon"><CircleHelp size={24} /></span><span className="section-kicker">OPERATOR SUPPORT</span><h2>How can we help?</h2><p>Submit an operational request and keep its status visible in this workspace.</p><div className="support-form"><input placeholder="Subject" value={form.subject} onChange={(event) => setForm({ ...form, subject: event.target.value })} /><textarea placeholder="Describe what you need help with" value={form.message} onChange={(event) => setForm({ ...form, message: event.target.value })} /><button className="primary-button" disabled={!form.subject.trim() || !form.message.trim()} onClick={() => onSubmit(form)}>Submit support request <ArrowRight size={15} /></button></div></div><div><div className="support-topics">{['Getting started', 'Managing subscribers', 'Content onboarding', 'Stream delivery'].map((topic) => <button key={topic} onClick={() => setForm((current) => ({ ...current, subject: topic, message: `I need help with ${topic.toLowerCase()}.` }))}><span>{topic}</span><ArrowRight size={14} /></button>)}</div><div className="panel support-history"><div className="panel-heading"><div><span className="section-kicker">REQUEST HISTORY</span><h2>Recent requests</h2></div><span className="muted-label">{requests.length}</span></div>{requests.length ? requests.map((request) => <div className="support-request-row" key={request.id}><div><strong>{request.subject}</strong><small>{formatDate(request.createdAt)} · {request.message}</small></div><span className="status-badge"><i />{request.status}</span></div>) : <EmptyState compact icon={CircleHelp} title="No requests yet" description="Submitted support requests will appear here." />}</div></div></div>
}

function BillingView({ invoices }) {
  const [stripe, setStripe] = useState({ connected: false, products: [], invoices: [], loading: true, error: '' })
  const [checkoutEmail, setCheckoutEmail] = useState('')
  useEffect(() => {
    let active = true
    Promise.all([apiRequest('/api/billing/stripe/status'), apiRequest('/api/billing/stripe/catalog'), apiRequest('/api/billing/stripe/invoices')])
      .then(([status, catalog, remoteInvoices]) => {
        if (active) setStripe({ connected: status.connected, products: catalog.products || [], invoices: remoteInvoices.items || [], loading: false, error: '' })
      })
      .catch((error) => {
        if (active) setStripe((current) => ({ ...current, loading: false, error: error.message }))
      })
    return () => { active = false }
  }, [])
  async function startCheckout(priceId) {
    try {
      const result = await apiRequest('/api/billing/stripe/checkout', { method: 'POST', body: JSON.stringify({ priceId, email: checkoutEmail }) })
      if (result.url) window.location.assign(result.url)
    } catch (error) {
      setStripe((current) => ({ ...current, error: error.message }))
    }
  }
  const formatMoney = (amount, currency = 'usd') => `${currency.toUpperCase()} ${(Number(amount || 0) / 100).toFixed(2)}`
  return <div className="billing-layout"><div className="panel plan-card"><span className="section-kicker">STRIPE BILLING</span><h2>Master Console</h2><p>{stripe.connected ? 'Stripe is connected. Choose a configured price to open hosted Checkout.' : 'Stripe billing is not connected in this environment.'}</p><div className="plan-details"><span><Check size={14} />Hosted Checkout</span><span><Check size={14} />Subscription support</span><span><Check size={14} />Invoice sync</span></div><label className="billing-email">Checkout email<input type="email" value={checkoutEmail} onChange={(event) => setCheckoutEmail(event.target.value)} placeholder="billing@example.com" /></label><button className="outline-button" onClick={() => downloadCsv('billing-invoices.csv', invoices)}><Download size={14} />Export local invoices</button></div><div className="panel invoice-card"><div className="panel-heading"><div><span className="section-kicker">STRIPE CATALOG</span><h2>Available plans</h2></div><span className={`status-badge ${stripe.connected ? '' : 'status-warning'}`}><i />{stripe.connected ? 'Connected' : 'Unavailable'}</span></div>{stripe.error ? <div className="form-error"><AlertCircle size={14} />{stripe.error}</div> : stripe.loading ? <div className="activity-loading"><RefreshCw size={17} />Loading Stripe billing…</div> : stripe.products.length ? <div className="billing-products">{stripe.products.flatMap((product) => product.prices.map((price) => <div className="invoice-row" key={price.id}><div><strong>{product.name}</strong><small>{product.description || 'XTREME CABLE service plan'} · {price.recurring ? `Every ${price.recurring.interval}` : 'One-time'}</small></div><span>{formatMoney(price.amount, price.currency)}</span><button className="outline-button" onClick={() => startCheckout(price.id)}>Checkout <ArrowRight size={14} /></button></div>))}</div> : <EmptyState compact icon={CreditCard} title={stripe.connected ? 'No Stripe prices configured' : 'Stripe billing unavailable'} description={stripe.connected ? 'Create an active product price in Stripe to enable hosted Checkout.' : 'Connect Stripe to enable hosted Checkout and invoice sync.'} />}</div><div className="panel invoice-card"><div className="panel-heading"><div><span className="section-kicker">BILLING HISTORY</span><h2>Invoices</h2></div><button className="outline-button" onClick={() => downloadCsv('stripe-invoices.csv', stripe.invoices)}>Export Stripe invoices <Download size={14} /></button></div>{stripe.invoices.length ? <div className="invoice-list">{stripe.invoices.map((invoice) => <div className="invoice-row" key={invoice.id}><div><strong>{invoice.number || invoice.id}</strong><small>{invoice.customerEmail || 'Stripe customer'} · {formatDate(new Date(invoice.createdAt * 1000).toISOString())}</small></div><span>{formatMoney(invoice.amount, invoice.currency)}</span><span className="status-badge"><i />{invoice.status || 'open'}</span>{invoice.hostedUrl && <a className="outline-button" href={invoice.hostedUrl} target="_blank" rel="noreferrer">Open <ArrowRight size={14} /></a>}</div>)}</div> : <EmptyState compact icon={CreditCard} title="No Stripe invoices yet" description="Invoices will appear after the first Stripe payment or subscription." />}</div></div>
}

function UsersView({ users, resellers, onAction, onEdit, onDelete }) {
  const [query, setQuery] = useState('')
  const [statusFilter, setStatusFilter] = useState('all')
  const filtered = users.filter((item) => `${item.name} ${item.username} ${item.phone || ''} ${item.email || ''} ${item.raw_password || item.rawPassword || item.password}`.toLowerCase().includes(query.toLowerCase()) && (statusFilter === 'all' || item.status === statusFilter))
  const nextStatus = statusFilter === 'all' ? 'active' : statusFilter === 'active' ? 'paused' : statusFilter === 'paused' ? 'expired' : 'all'

  const copyCreds = (user) => {
    const pass = user.raw_password || user.rawPassword || user.password || 'Pass#1234'
    const phoneLine = user.phone ? `Phone: ${user.phone}\n` : ''
    const text = `Subscriber: ${user.name}\n${phoneLine}Username: ${user.username}\nPassword: ${pass}\nStatus: ${user.status || 'active'}\nServer URL: https://xtremetelevisiontv.com`
    navigator.clipboard.writeText(text)
    alert(`Copied Credentials for ${user.name}!\n\nUsername: ${user.username}\nPassword: ${pass}\nStatus: ${user.status || 'active'}\nServer: https://xtremetelevisiontv.com`)
  }

  return (
    <div className="data-panel users-empty-panel">
      <div className="toolbar">
        <div className="table-search">
          <Search size={15} />
          <input placeholder="Search users, phones or passwords" value={query} onChange={(event) => setQuery(event.target.value)} />
        </div>
        <div className="toolbar-actions">
          <button className="filter-button" onClick={() => setStatusFilter(nextStatus)}>
            {statusFilter === 'all' ? 'All statuses' : statusFilter} <ChevronDown size={13} />
          </button>
          <button className="outline-button" onClick={() => downloadCsv('subscribers.csv', filtered)}>
            <Download size={14} />Export
          </button>
        </div>
      </div>
      {users.length ? (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Subscriber</th>
                <th>Password</th>
                <th>Status</th>
                <th>Devices</th>
                <th>Package</th>
                <th>Group</th>
                <th>Reseller</th>
                <th>Expires</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {filtered.map((user) => {
                const userPass = user.raw_password || user.rawPassword || user.password || 'Pass#1234'
                return (
                  <tr key={user.id}>
                    <td>
                      <div className="table-identity">
                        <span className="table-avatar">{user.name.slice(0, 2).toUpperCase()}</span>
                        <div>
                          <strong>{user.name}</strong>
                          <small style={{ display: 'flex', flexDirection: 'column', gap: '2px', marginTop: '2px' }}>
                            <span>@{user.username} {user.phone ? <span style={{ color: '#00d1b2', fontWeight: '500' }}>· 📞 {user.phone}</span> : ''}</span>
                            <span style={{ color: '#06b6d4', fontWeight: '600' }}>Pass: <code style={{ background: '#0f172a', color: '#38bdf8', padding: '1px 5px', borderRadius: '4px', fontFamily: 'monospace' }}>{userPass}</code></span>
                          </small>
                        </div>
                      </div>
                    </td>
                    <td>
                      <div style={{ display: 'inline-flex', alignItems: 'center', gap: '6px', background: '#0f172a', padding: '4px 8px', borderRadius: '6px', border: '1px solid #1e293b' }}>
                        <Key size={13} style={{ color: '#22d3ee' }} />
                        <code style={{ color: '#38bdf8', fontWeight: '700', fontSize: '13px', fontFamily: 'monospace' }}>{userPass}</code>
                        <button 
                          type="button"
                          className="table-more" 
                          style={{ padding: '2px 4px', width: 'auto', height: 'auto' }} 
                          title="Copy subscriber login credentials"
                          onClick={() => copyCreds(user)}
                        >
                          <Copy size={13} />
                        </button>
                      </div>
                    </td>
                    <td>
                      <button
                        type="button"
                        className={`status-badge ${user.status === 'paused' ? 'status-warning' : user.status === 'expired' ? 'status-danger' : ''}`}
                        style={{ cursor: 'pointer', border: user.status === 'paused' ? '1px solid #f59e0b' : undefined, background: user.status === 'paused' ? 'rgba(245, 158, 11, 0.15)' : undefined, color: user.status === 'paused' ? '#fbbf24' : undefined }}
                        onClick={() => onAction({ type: 'toggle_user_status', item: user })}
                        title={`Status: "${user.status}". Click to ${user.status === 'paused' ? 'resume / enable' : 'pause / suspend'} streaming.`}
                      >
                        <i />{user.status}
                      </button>
                    </td>
                    <td>
                      <span style={{ display: 'inline-flex', alignItems: 'center', gap: '4px', background: 'rgba(56, 189, 248, 0.12)', color: '#38bdf8', padding: '3px 8px', borderRadius: '12px', fontSize: '11px', fontWeight: 600, border: '1px solid rgba(56, 189, 248, 0.25)' }} title={`${user.maxConnections || user.max_connections || 1} allowed device connections (${user.maxConnections || user.max_connections || 1} credit/month)`}>
                        <Tv size={12} /> {(user.maxConnections || user.max_connections || 1)} {(user.maxConnections || user.max_connections || 1) === 1 ? 'Dev' : 'Devs'}
                        <small style={{ color: '#94a3b8' }}>({(user.maxConnections || user.max_connections || 1)} cr)</small>
                      </span>
                    </td>
                    <td>{user.packageName || 'Unassigned'}</td>
                    <td>{user.groupName || 'Unassigned'}</td>
                    <td>
                      {(() => {
                        const resellerName = user.resellerName ||
                          user.reseller?.name ||
                          resellers.find((reseller) => String(reseller.id) === String(user.resellerId || user.reseller_id))?.name ||
                          (user.reseller_id || user.resellerId ? `Reseller #${user.resellerId || user.reseller_id}` : null)
                        if (!resellerName) return <span style={{ color: '#94a3b8', fontSize: '12px' }}>Direct</span>
                        return (
                          <span style={{ display: 'inline-flex', alignItems: 'center', gap: '5px', background: 'rgba(6, 182, 212, 0.12)', color: '#22d3ee', border: '1px solid rgba(6, 182, 212, 0.3)', padding: '2px 8px', borderRadius: '4px', fontSize: '11px', fontWeight: '600' }}>
                            <UserRound size={12} />
                            {resellerName}
                          </span>
                        )
                      })()}
                    </td>
                    <td>
                      {(() => {
                        const exp = user.expiresAt || user.expires_at
                        if (!exp) return <span style={{ color: '#64748b', fontSize: '12px' }}>No expiry</span>
                        const expDate = new Date(exp)
                        const isPast = !Number.isNaN(expDate.getTime()) && expDate.getTime() < Date.now()
                        const isSoon = !isPast && !Number.isNaN(expDate.getTime()) && (expDate.getTime() - Date.now() < 7 * 86400000)
                        return (
                          <div style={{ display: 'flex', flexDirection: 'column', gap: '4px' }}>
                            <div style={{ display: 'flex', alignItems: 'center', gap: '6px' }}>
                              <span style={{ color: isPast ? '#ef4444' : isSoon ? '#f59e0b' : '#e2e8f0', fontWeight: '600', fontSize: '12px', display: 'inline-flex', alignItems: 'center', gap: '4px' }}>
                                <CalendarDays size={13} style={{ color: isPast ? '#ef4444' : isSoon ? '#f59e0b' : '#22d3ee' }} />
                                {formatDate(exp)}
                              </span>
                              {isPast && <span style={{ color: '#ef4444', fontSize: '10px', fontWeight: '700', textTransform: 'uppercase', letterSpacing: '0.5px' }}>Expired</span>}
                              {isSoon && <span style={{ color: '#f59e0b', fontSize: '10px', fontWeight: '700', textTransform: 'uppercase', letterSpacing: '0.5px' }}>Expiring soon</span>}
                            </div>
                            <button
                              type="button"
                              className="quick-renew-chip"
                              style={{
                                display: 'inline-flex',
                                alignItems: 'center',
                                gap: '4px',
                                background: 'rgba(0, 209, 178, 0.12)',
                                color: '#00d1b2',
                                border: '1px solid rgba(0, 209, 178, 0.35)',
                                borderRadius: '4px',
                                padding: '2px 8px',
                                fontSize: '11px',
                                fontWeight: '700',
                                cursor: 'pointer',
                                width: 'fit-content'
                              }}
                              onClick={() => onAction({ type: 'renew_subscriber_30', item: user })}
                              title={`Add 30 days to ${user.name} (deducts ${Number(user.maxConnections || user.max_connections || 1)} credit(s) for ${Number(user.maxConnections || user.max_connections || 1)} device(s))`}
                            >
                              <Plus size={11} strokeWidth={2.5} /> 30 Days
                            </button>
                          </div>
                        )
                      })()}
                    </td>
                    <td>
                      <div className="row-actions">
                        <button
                          type="button"
                          className="table-more"
                          style={{ color: '#00d1b2', background: 'rgba(0, 209, 178, 0.12)' }}
                          onClick={() => onAction({ type: 'renew_subscriber_30', item: user })}
                          title={`Add 30 days to ${user.name} (+30 days / ${Number(user.maxConnections || user.max_connections || 1)} credit(s))`}
                        >
                          <Plus size={14} strokeWidth={2.5} />
                        </button>
                        <button
                          type="button"
                          className="table-more"
                          style={{ color: user.status === 'paused' ? '#10b981' : '#f59e0b', background: user.status === 'paused' ? 'rgba(16, 185, 129, 0.12)' : 'rgba(245, 158, 11, 0.12)' }}
                          onClick={() => onAction({ type: 'toggle_user_status', item: user })}
                          title={user.status === 'paused' ? `Resume / Activate ${user.name} (Enable streaming)` : `Pause ${user.name} (Stop streaming immediately)`}
                        >
                          {user.status === 'paused' ? <Play size={14} /> : <Pause size={14} />}
                        </button>
                        <button className="table-more" onClick={() => onAction({ type: 'xtream_info', item: user })} title={`Xtream Code & M3U Links for ${user.name}`}>
                          <Tv size={14} style={{ color: '#22d3ee' }} />
                        </button>
                        <button className="table-more" onClick={() => copyCreds(user)} title={`Copy credentials for ${user.name}`}>
                          <Copy size={14} />
                        </button>
                        <button className="table-more" onClick={() => onEdit(user)} aria-label={`Edit ${user.name}`}>
                          <Pencil size={14} />
                        </button>
                        <button className="table-more danger-action" onClick={() => onDelete(user.id)} aria-label={`Delete ${user.name}`}>
                          <X size={15} />
                        </button>
                      </div>
                    </td>
                  </tr>
                )
              })}
            </tbody>
          </table>
        </div>
      ) : (
        <EmptyState icon={Users} title="No users yet" description="Create your first subscriber account to begin managing access." action={{ label: 'Add user', onClick: () => onAction('user') }} />
      )}
    </div>
  )
}

function ActivityList({ items }) {
  return (
    <div className="activity-list">
      {items.map((item) => (
        <div className="activity-row" key={item.id}>
          <span className="activity-dot" />
          <div className="activity-content">
            <strong>{item.message}</strong>
            <small>{formatRelativeOrDate(item.created_at || item.createdAt)}</small>
          </div>
        </div>
      ))}
    </div>
  )
}

function ManagedList({ title, items, emptyTitle, emptyDescription, action, actionLabel = 'Add', valueKey, onEdit, onDelete }) {
  return (
    <div className="data-panel managed-list-panel">
      <div className="toolbar">
        <div>
          <span className="section-kicker">MANAGEMENT</span>
          <h2>{title}</h2>
        </div>
        <button className="primary-button" onClick={action}>
          <Plus size={15} />{actionLabel}
        </button>
      </div>
      {items.length ? (
        <div className="managed-list">
          {items.map((item) => (
            <div className="managed-row" key={item.id} style={{ display: 'flex', alignItems: 'center', gap: '14px', padding: '14px 20px', borderBottom: '1px solid var(--border)' }}>
              <span className="managed-icon"><Box size={16} /></span>
              <div className="managed-content" style={{ display: 'flex', flexDirection: 'column', gap: '4px', flex: '1 1 auto', minWidth: 0 }}>
                <strong style={{ display: 'block', color: '#ecf3f5', fontSize: '13px', fontWeight: 600, margin: 0, lineHeight: '1.3' }}>{item.name}</strong>
                <small style={{ display: 'block', color: '#7b8b9c', fontSize: '11px', margin: 0, lineHeight: '1.4' }}>{item.description || item.url || `${item.member_count ?? item.memberCount ?? 0} members`}</small>
              </div>
              <span className="managed-value">
                {valueKey === 'url' ? (item.status || 'Ready') :
                 valueKey === 'contentCount' ? `${item.content_count ?? item.contentCount ?? 0} items` :
                 title === 'Subscriber packages' ? `$${Number(item.price || 0).toFixed(2)} · ${item.duration_days ?? item.durationDays ?? 30} days` :
                 title === 'User groups' ? (
                   <span style={{ display: 'inline-flex', alignItems: 'center', gap: '8px' }}>
                     <span style={{ fontSize: '11px', padding: '2px 8px', borderRadius: '12px', background: (item.categories && item.categories.length) ? 'rgba(0, 209, 178, 0.15)' : 'rgba(255, 255, 255, 0.08)', color: (item.categories && item.categories.length) ? '#00d1b2' : '#94a3b8', border: '1px solid currentColor' }}>
                       {(item.categories && item.categories.length) ? `${item.categories.length} categories` : 'All categories'}
                     </span>
                     <span>{item.member_count ?? item.memberCount ?? 0} members</span>
                   </span>
                 ) :
                 `${item.member_count ?? item.memberCount ?? 0} members`}
              </span>
              <div className="row-actions">
                {onEdit && (
                  <button className="table-more" onClick={() => onEdit(item)} aria-label={`Edit ${item.name}`}>
                    <Pencil size={14} />
                  </button>
                )}
                {onDelete ? (
                  <button className="table-more danger-action" onClick={() => onDelete(item.id)} aria-label={`Delete ${item.name}`} title="Delete">
                    <Trash2 size={14} />
                  </button>
                ) : !onEdit && (
                  <button className="table-more">
                    <MoreHorizontal size={16} />
                  </button>
                )}
              </div>
            </div>
          ))}
        </div>
      ) : (
        <EmptyState icon={Box} title={emptyTitle} description={emptyDescription} action={{ label: actionLabel, onClick: action }} />
      )}
    </div>
  )
}

function EpgList({ items = [], onAdd, onEdit, onDelete }) {
  return (
    <div className="data-panel managed-list-panel">
      <div className="toolbar">
        <div>
          <span className="section-kicker">CONTENT LIBRARY</span>
          <h2>EPG schedules</h2>
        </div>
        <div style={{ display: 'flex', alignItems: 'center', gap: '10px' }}>
          <span className="muted-label">{items.length} scheduled</span>
          {onAdd && (
            <button className="primary-button" onClick={onAdd}>
              <Plus size={15} />Add schedule
            </button>
          )}
        </div>
      </div>
      {items.length ? (
        <div className="managed-list">
          {items.map((item) => (
            <div className="managed-row" key={item.id} style={{ display: 'flex', alignItems: 'center', gap: '14px', padding: '14px 20px', borderBottom: '1px solid var(--border)' }}>
              <span className="managed-icon epg-icon"><CalendarDays size={16} /></span>
              <div className="managed-content" style={{ display: 'flex', flexDirection: 'column', gap: '4px', flex: '1 1 auto', minWidth: 0 }}>
                <strong style={{ display: 'block', color: '#ecf3f5', fontSize: '13px', fontWeight: 600, margin: 0, lineHeight: '1.3' }}>{item.program_name || item.programName}</strong>
                <small style={{ display: 'block', color: '#7b8b9c', fontSize: '11px', margin: 0, lineHeight: '1.4' }}>{item.channel_name || item.channelName} · {formatDate(item.starts_at || item.startsAt)}</small>
              </div>
              <span className="managed-value">{item.status || 'active'}</span>
              <div className="row-actions">
                <button className="table-more" onClick={() => onEdit(item)} aria-label={`Edit ${item.program_name || item.programName}`} title="Edit schedule">
                  <Pencil size={14} />
                </button>
                <button className="table-more danger-action" onClick={() => onDelete(item.id)} aria-label={`Delete ${item.program_name || item.programName}`} title="Delete schedule">
                  <X size={15} />
                </button>
              </div>
            </div>
          ))}
        </div>
      ) : (
        <EmptyState
          icon={CalendarDays}
          title="No EPG schedules connected"
          description="Connect a program guide or add manual schedules to populate your channel guide."
          action={onAdd ? { label: 'Add schedule', onClick: onAdd } : undefined}
        />
      )}
    </div>
  )
}

function ActivityPage({ items = [], scope = 'all', title = 'Activity', description = 'Review recent operational events.', onRefresh }) {
  const [query, setQuery] = useState('')
  const [eventFilter, setEventFilter] = useState('all')
  const [fromDate, setFromDate] = useState('')
  const [toDate, setToDate] = useState('')
  const [page, setPage] = useState(1)
  const [reloadKey, setReloadKey] = useState(0)
  const [result, setResult] = useState({ items, total: items.length, page: 1, pageSize: 10, hasMore: false })
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')
  const pageSize = 10
  const visibleItems = result.items || []
  const pageCount = Math.max(1, Math.ceil((result.total || 0) / pageSize))
  useEffect(() => {
    let cancelled = false
    setLoading(true)
    setError('')
    const params = new URLSearchParams({ scope, page: String(page), pageSize: String(pageSize) })
    if (query.trim()) params.set('q', query.trim())
    if (eventFilter !== 'all') params.set('eventType', eventFilter)
    if (fromDate) params.set('from', fromDate)
    if (toDate) params.set('to', toDate)
    apiRequest(`/api/activity?${params.toString()}`)
      .then((payload) => { if (!cancelled) setResult(payload) })
      .catch((requestError) => { if (!cancelled) setError(requestError.message) })
      .finally(() => { if (!cancelled) setLoading(false) })
    return () => { cancelled = true }
  }, [scope, page, query, eventFilter, fromDate, toDate, reloadKey])
  useEffect(() => setPage(1), [query, eventFilter, fromDate, toDate, scope])
  const eventTypes = [...new Set((items || []).filter((item) => {
    const event = String(item.eventType || '').toLowerCase()
    const entity = String(item.entityType || '').toLowerCase()
    if (scope === 'user') return entity === 'user' || event.startsWith('user.')
    if (scope === 'reseller') return entity === 'reseller' || entity === 'credits' || event.startsWith('reseller.') || event.startsWith('credits.')
    if (scope === 'stream') return ['source', 'server'].includes(entity) || event.includes('stream') || event.includes('source') || event.includes('server')
    return true
  }).map((item) => String(item.eventType || 'unknown')))].sort()
  const emptyTitle = scope === 'user' ? 'No user activity yet' : scope === 'reseller' ? 'No reseller activity yet' : scope === 'stream' ? 'No stream events yet' : 'No activity yet'
  const emptyDescription = scope === 'user' ? 'Subscriber account events and access changes will appear here.' : scope === 'reseller' ? 'Partner account and credit events will appear here.' : scope === 'stream' ? 'Server, source, and delivery events will appear here.' : 'Operational events will appear here as your platform starts working.'
  return <div className="data-panel activity-page-panel">
    <div className="activity-page-intro"><div><span className="section-kicker">AUDIT LOG</span><h2>{title}</h2><p>{description}</p></div><span className="muted-label">{result.total || 0} matching events</span></div>
    <div className="toolbar activity-toolbar"><div className="table-search"><Search size={15} /><input aria-label="Search activity" placeholder="Search activity" value={query} onChange={(event) => setQuery(event.target.value)} /></div><div className="toolbar-actions"><select className="activity-filter" aria-label="Filter activity type" value={eventFilter} onChange={(event) => setEventFilter(event.target.value)}><option value="all">All event types</option>{eventTypes.map((eventType) => <option key={eventType} value={eventType}>{eventType}</option>)}</select><input className="activity-date-filter" aria-label="Activity from date" type="date" value={fromDate} onChange={(event) => setFromDate(event.target.value)} /><input className="activity-date-filter" aria-label="Activity to date" type="date" value={toDate} onChange={(event) => setToDate(event.target.value)} /><button className="outline-button" onClick={() => downloadCsv(`${scope}-activity.csv`, visibleItems)} disabled={!visibleItems.length}><Download size={14} />Export page</button><button className="outline-button" onClick={() => { setReloadKey((value) => value + 1); onRefresh?.() }}><RefreshCw size={14} />Refresh</button></div></div>
    {error ? <div className="activity-error"><AlertCircle size={15} /><span>{error}</span><button className="outline-button" onClick={() => setReloadKey((value) => value + 1)}>Try again</button></div> : loading ? <div className="activity-loading"><RefreshCw size={17} />Loading activity…</div> : visibleItems.length ? <><div className="activity-table-wrap"><table className="activity-table"><thead><tr><th>Event</th><th>Area</th><th>Details</th><th>Recorded</th></tr></thead><tbody>{visibleItems.map((item, index) => {
      const timestamp = item.created_at || item.createdAt
      const evType = item.event_type || item.eventType || 'activity'
      const entType = item.entity_type || item.entityType || 'console'
      const entId = item.entity_id || item.entityId
      return (
        <tr key={item.id || `${evType}-${index}`}>
          <td><span className="event-badge">{String(evType).replaceAll('.', ' ')}</span></td>
          <td><span className="activity-entity">{entType}</span>{entId ? <small className="activity-entity-id">#{entId}</small> : null}</td>
          <td><strong>{item.message || 'Activity recorded'}</strong></td>
          <td>
            <div style={{ display: 'flex', flexDirection: 'column', gap: '2px' }}>
              <time style={{ color: '#ecf3f5', fontSize: '12px', fontWeight: '600' }} dateTime={timestamp || undefined} title={formatDateTime(timestamp)}>
                {formatRelativeOrDate(timestamp)}
              </time>
              {timestamp && (
                <small style={{ color: '#64748b', fontSize: '11px', whiteSpace: 'nowrap' }}>
                  {formatDateTime(timestamp)}
                </small>
              )}
            </div>
          </td>
        </tr>
      )
    })}</tbody></table></div><div className="activity-pagination"><span>Showing {((page - 1) * pageSize) + 1}–{Math.min(page * pageSize, result.total)} of {result.total}</span><div><button className="table-more" disabled={page <= 1} onClick={() => setPage((value) => Math.max(1, value - 1))}><ChevronLeft size={15} /></button><span>Page {page} of {pageCount}</span><button className="table-more" disabled={page >= pageCount} onClick={() => setPage((value) => Math.min(pageCount, value + 1))}><ChevronRight size={15} /></button></div></div></> : <EmptyState icon={Activity} title={query || eventFilter !== 'all' || fromDate || toDate ? 'No matching events' : emptyTitle} description={query || eventFilter !== 'all' || fromDate || toDate ? 'Try a different search, event type, or date range.' : emptyDescription} />}
  </div>
}

function GenericWorkspace({ page, navigate }) {
  return <div className="generic-card panel"><div className="generic-icon"><Sparkles size={21} /></div><span className="section-kicker">WORKSPACE READY</span><h2>{pageMeta[page]?.title || 'Workspace'} is ready to configure</h2><p>This section is provisioned for your operation. Add data or connect a source to begin.</p><button className="outline-button" onClick={() => navigate('dashboard')}>Return to dashboard <ArrowRight size={14} /></button></div>
}

function getCategoryTags(name) {
  const upper = String(name || '').toUpperCase()
  const tags = []
  if (upper.includes('US|') || upper.includes('USA|') || upper.includes('USA ') || upper.includes('US ') || upper.includes('UNITED STATES') || upper.includes('SPECTRUM') || upper.includes('DIRECTV') || upper.includes('ABC') || upper.includes('NBC') || upper.includes('CBS') || upper.includes('FOX') || upper.includes('PEACOCK') || upper.includes('HULU') || upper.includes('HBO') || upper.includes('CINEMANIA') || upper.includes('TUBI') || upper.includes('PLUTO TV') || upper.includes('VIX+')) tags.push('US')
  if (upper.includes('SPORT') || upper.includes('ESPN') || upper.includes('BALLY') || upper.includes('DAZN') || upper.includes('NFL') || upper.includes('NBA') || upper.includes('MLB') || upper.includes('NHL') || upper.includes('SOCCER') || upper.includes('PPV') || upper.includes('FIGHT') || upper.includes('WWE') || upper.includes('UFC') || upper.includes('TENNIS') || upper.includes('RACING') || upper.includes('MLS') || upper.includes('BEIN') || upper.includes('STAN PPV') || upper.includes('FLO')) tags.push('Sports')
  if (upper.includes('CA|') || upper.includes('CAN|') || upper.includes('CANADA') || upper.includes('TSN') || upper.includes('SPORTSNET')) tags.push('Canada')
  if (upper.includes('UK|') || upper.includes('GB|') || upper.includes('UNITED KINGDOM') || upper.includes('SKY ') || upper.includes('BBC') || upper.includes('ITV') || upper.includes('BT SPORT') || upper.includes('TNT SPORT')) tags.push('UK')
  if (upper.includes('LATIN') || upper.includes('ES|') || upper.includes('MEX') || upper.includes('SPANISH') || upper.includes('TELEMUNDO') || upper.includes('UNIVISION')) tags.push('Latino')
  if (!tags.length) tags.push('Other')
  return tags
}

function BackendModal({ type, item, resellers, packages, groups, categories, liveCatalogCategories, sources, onClose, onSubmit, isReseller }) {
  if (type === 'credentials_created' || type === 'xtream_info') {
    const userPass = item?.password || item?.raw_password || item?.rawPassword || 'Pass#1234'
    const username = item?.username || item?.email || item?.name || ''
    const baseUrl = window.location.origin
    const m3uUrl = `${baseUrl}/get.php?username=${encodeURIComponent(username)}&password=${encodeURIComponent(userPass)}&type=m3u_plus&output=ts`
    const epgUrl = `${baseUrl}/xmltv.php?username=${encodeURIComponent(username)}&password=${encodeURIComponent(userPass)}`
    const xcInfoText = `Server URL: ${baseUrl}\nUsername: ${username}\nPassword: ${userPass}`

    return (
      <div className="modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget) onClose() }}>
        <div className="modal-card" style={{ maxWidth: '580px' }}>
          <div className="modal-header">
            <div>
              <span className="section-kicker">XTREAM CODES & M3U PLAYLIST</span>
              <h2>{item?.name || username} — Line Info</h2>
              <p>Credentials & playlist links ready for IPTV apps (Smarters, TiviMate, XCIPTV, VLC).</p>
            </div>
            <button className="close-button" onClick={onClose}><X size={17} /></button>
          </div>

          <div style={{ display: 'flex', flexDirection: 'column', gap: '14px', margin: '16px 0' }}>
            {/* Xtream Codes Section */}
            <div style={{ background: '#0f172a', padding: '16px', borderRadius: '8px', border: '1px solid #1e293b' }}>
              <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '10px' }}>
                <strong style={{ color: '#38bdf8', fontSize: '14px', display: 'flex', alignItems: 'center', gap: '6px' }}>
                  <Tv size={15} /> Xtream Codes API Credentials
                </strong>
                <button 
                  type="button" 
                  className="outline-button" 
                  style={{ padding: '3px 8px', fontSize: '11px' }}
                  onClick={() => {
                    navigator.clipboard.writeText(xcInfoText)
                    alert('Xtream Codes credentials copied to clipboard!')
                  }}
                >
                  <Copy size={12} /> Copy XC Info
                </button>
              </div>
              <p style={{ margin: '0 0 6px 0', color: '#94a3b8', fontSize: '13px' }}>Server URL: <strong style={{ color: '#f8fafc', fontFamily: 'monospace' }}>{baseUrl}</strong></p>
              <p style={{ margin: '0 0 6px 0', color: '#94a3b8', fontSize: '13px' }}>Username: <strong style={{ color: '#06b6d4', fontFamily: 'monospace' }}>{username}</strong></p>
              <p style={{ margin: '0', color: '#94a3b8', fontSize: '13px' }}>Password: <code style={{ background: '#1e293b', color: '#22d3ee', padding: '3px 8px', borderRadius: '4px', fontSize: '14px', fontWeight: 'bold' }}>{userPass}</code></p>
            </div>

            {/* M3U Playlist Section */}
            <div style={{ background: '#0f172a', padding: '16px', borderRadius: '8px', border: '1px solid #1e293b' }}>
              <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '10px' }}>
                <strong style={{ color: '#a855f7', fontSize: '14px', display: 'flex', alignItems: 'center', gap: '6px' }}>
                  <Download size={15} /> M3U Plus Playlist & EPG
                </strong>
                <a 
                  href={m3uUrl} 
                  download={`playlist_${username}.m3u`}
                  className="primary-button" 
                  style={{ padding: '3px 10px', fontSize: '11px', textDecoration: 'none', display: 'inline-flex', alignItems: 'center', gap: '4px' }}
                >
                  <Download size={12} /> Download .m3u
                </a>
              </div>
              <div style={{ margin: '0 0 10px 0' }}>
                <span style={{ color: '#94a3b8', fontSize: '12px', display: 'block', marginBottom: '4px' }}>M3U Plus Playlist URL:</span>
                <div style={{ display: 'flex', gap: '6px' }}>
                  <input readOnly value={m3uUrl} style={{ background: '#020617', color: '#c084fc', fontSize: '12px', fontFamily: 'monospace', padding: '4px 8px', borderRadius: '4px', border: '1px solid #334155', flex: 1 }} />
                  <button 
                    type="button" 
                    className="outline-button" 
                    style={{ padding: '4px 8px' }}
                    onClick={() => {
                      navigator.clipboard.writeText(m3uUrl)
                      alert('M3U URL copied to clipboard!')
                    }}
                  >
                    <Copy size={13} />
                  </button>
                </div>
              </div>

              <div>
                <span style={{ color: '#94a3b8', fontSize: '12px', display: 'block', marginBottom: '4px' }}>EPG XMLTV Guide URL:</span>
                <div style={{ display: 'flex', gap: '6px' }}>
                  <input readOnly value={epgUrl} style={{ background: '#020617', color: '#38bdf8', fontSize: '12px', fontFamily: 'monospace', padding: '4px 8px', borderRadius: '4px', border: '1px solid #334155', flex: 1 }} />
                  <button 
                    type="button" 
                    className="outline-button" 
                    style={{ padding: '4px 8px' }}
                    onClick={() => {
                      navigator.clipboard.writeText(epgUrl)
                      alert('EPG XMLTV URL copied to clipboard!')
                    }}
                  >
                    <Copy size={13} />
                  </button>
                </div>
              </div>
            </div>
          </div>

          <div className="modal-actions">
            <button type="button" className="primary-button" onClick={() => {
              navigator.clipboard.writeText(`${xcInfoText}\n\nM3U Playlist: ${m3uUrl}\nEPG XMLTV: ${epgUrl}`)
              alert('Full Xtream Codes info & M3U links copied to clipboard!')
            }}>
              Copy All Links & Credentials
            </button>
            <button type="button" className="outline-button" onClick={onClose}>Close</button>
          </div>
        </div>
      </div>
    )
  }

  const isEditing = Boolean(item && item.id)
  const defaultExpiry = new Date(Date.now() + 30 * 24 * 60 * 60 * 1000).toISOString().slice(0, 10)
  const initialForm = type === 'reseller'
    ? { name: '', email: '', capacity: '100', credits: '0', password: '' }
    : type === 'content'
      ? { name: '', category: 'US | Entertainment', country: 'United States', source: 'Primary origin', streamUrl: '', logoUrl: '', status: 'active', contentType: 'live_tv' }
      : type === 'user'
        ? { name: '', username: '', phone: '', status: 'active', expiresAt: defaultExpiry, maxConnections: 1, packageId: '', groupId: '', resellerId: '', password: '' }
        : type === 'change-password'
          ? { currentPassword: '', newPassword: '', confirmPassword: '' }
          : type === 'group'
            ? { name: '', description: '' }
            : type === 'package'
              ? { name: '', description: '', durationDays: '30', price: '0' }
              : type === 'server'
                ? { name: '', host: '', capacity: '100' }
                : type === 'source'
                  ? { name: '', url: '' }
                  : type === 'category'
                    ? { name: '', description: '' }
                    : type === 'epg'
                      ? { channelName: '', programName: '', startsAt: '', endsAt: '' }
                      : type === 'issue-credits'
                        ? { amount: '' }
                        : { amount: '', resellerId: '' }
  const initialValues = { ...initialForm, ...(item || {}) }
  if (type === 'user' || type === 'reseller') initialValues.password = ''
  if (type === 'content') {
    initialValues.contentType = item?.contentType || item?.content_type || initialForm.contentType || 'live_tv'
    if (item?.category) initialValues.category = item.category
    if (item?.country) initialValues.country = item.country
    if (item?.source) initialValues.source = item.source
    initialValues.streamUrl = item?.streamUrl || item?.stream_url || ''
    initialValues.logoUrl = item?.logoUrl || item?.logo_url || ''
    initialValues.status = item?.status || 'active'
  }
  if (type === 'user') {
    initialValues.phone = item?.phone || ''
    initialValues.status = item?.status || 'active'
    initialValues.maxConnections = Number(item?.maxConnections || item?.max_connections || 1)
    initialValues.resellerId = String(item?.resellerId || item?.reseller_id || '')
    const selectedPkgId = item?.packageId || item?.package_id || (packages && packages.length > 0 ? packages[0].id : '')
    initialValues.packageId = String(selectedPkgId || '')
    initialValues.groupId = String(item?.groupId || item?.group_id || '')
    delete initialValues.group_id
    delete initialValues.package_id
    delete initialValues.reseller_id
    delete initialValues.expires_at
    const selectedPkg = packages?.find((p) => String(p.id) === String(selectedPkgId))
    const pkgDuration = selectedPkg ? Number(selectedPkg.duration_days || selectedPkg.durationDays || 30) : 30
    const expVal = item?.expiresAt || item?.expires_at
    if (expVal) {
      initialValues.expiresAt = String(expVal).slice(0, 10)
    } else {
      const d = new Date()
      d.setDate(d.getDate() + pkgDuration)
      initialValues.expiresAt = d.toISOString().slice(0, 10)
    }
  }
  if (type === 'group') {
    let cats = item?.categories
    if (typeof cats === 'string') {
      try { cats = JSON.parse(cats) } catch (e) { cats = [] }
    }
    initialValues.categories = Array.isArray(cats) ? cats.map(String) : []
  }
  if (type === 'package') {
    initialValues.durationDays = String(item?.durationDays ?? item?.duration_days ?? 30)
    initialValues.price = String(item?.price ?? 0)
    initialValues.description = item?.description ?? ''
  }
  if (type === 'epg') {
    initialValues.startsAt = item?.startsAt ? new Date(item.startsAt).toISOString().slice(0, 16) : ''
    initialValues.endsAt = item?.endsAt ? new Date(item.endsAt).toISOString().slice(0, 16) : ''
  }
  const [form, setForm] = useState(initialValues)
  const [error, setError] = useState('')
  const [showPassword, setShowPassword] = useState(false)
  const [groupTab, setGroupTab] = useState('US')
  const [catSearch, setCatSearch] = useState('')

  const catalog = useMemo(() => {
    const list = (liveCatalogCategories && liveCatalogCategories.length > 0) ? liveCatalogCategories : (categories || []).map((c) => ({
      id: String(c.id || c.category_id),
      name: c.name || c.category_name,
      tags: getCategoryTags(c.name || c.category_name),
    }))
    return list.map((c) => ({
      ...c,
      id: String(c.id || c.category_id),
      tags: c.tags || getCategoryTags(c.name || c.category_name),
    }))
  }, [liveCatalogCategories, categories])

  const displayedCategories = useMemo(() => {
    return catalog.filter((cat) => {
      if (groupTab !== 'all' && !cat.tags?.includes(groupTab)) return false
      if (catSearch.trim()) {
        const q = catSearch.toLowerCase()
        return (cat.name || '').toLowerCase().includes(q) || String(cat.id).includes(q)
      }
      return true
    })
  }, [catalog, groupTab, catSearch])

  const meta = {
    reseller: isEditing ? ['Edit reseller account', 'Update account settings and limits.'] : ['Add reseller account', 'Create a partner account with an initial allocation.'],
    content: isEditing ? ['Edit content item', 'Update stream source and catalog details.'] : (form.contentType === 'movie' ? ['Add movie / VOD', 'Add a movie or VOD asset to your on-demand library.'] : form.contentType === 'series' ? ['Add TV series', 'Add a series title to your on-demand catalog.'] : ['Add live content', 'Add a channel to your live TV library.']),
    user: isEditing ? ['Edit subscriber account', 'Update subscriber access and expiry settings.'] : ['Add subscriber account', 'Create a subscriber with access and expiry settings.'],
    group: isEditing ? ['Edit user group', 'Update user group details and assigned channel categories.'] : ['Add user group', 'Organize subscribers and assign specific regional channel categories.'],
    package: isEditing ? ['Edit subscriber package', 'Update plan details and pricing.'] : ['Add subscriber package', 'Create a plan that can be assigned to subscribers.'],
    server: isEditing ? ['Edit streaming server', 'Update streaming server details.'] : ['Add streaming server', 'Connect an origin to expand your delivery network.'],
    source: isEditing ? ['Edit stream source', 'Update stream source details.'] : ['Add stream source', 'Register an upstream source for content delivery.'],
    category: isEditing ? ['Edit content category', 'Update category details.'] : ['Add content category', 'Create a reusable catalog category.'],
    epg: isEditing ? ['Edit EPG schedule', 'Update program schedule.'] : ['Add EPG schedule', 'Add a program to a channel schedule.'],
    'change-password': ['Change Master Password', 'Update master operator login credentials.'],
    'issue-credits': ['Issue master credits', 'Add credits to the master balance before allocating them.'],
    credits: ['Transfer credits', 'Allocate credits to a reseller account.'],
  }[type] || ['Manage', 'Configure settings']
  function update(key, value) {
    setForm((current) => {
      const next = { ...current, [key]: value }
      if (key === 'groupId') next.group_id = value
      if (key === 'packageId') next.package_id = value
      if (key === 'resellerId') next.reseller_id = value
      if (key === 'expiresAt') next.expires_at = value
      return next
    })
    setError('')
  }
  function submit(event) {
    event.preventDefault()
    if (type === 'change-password') {
      if (!form.currentPassword || !form.newPassword) return setError('Current and new password are required.')
      if (form.newPassword.length < 6) return setError('New password must be at least 6 characters.')
      if (form.newPassword !== form.confirmPassword) return setError('New password and confirmation do not match.')
      onSubmit(type, {
        current_password: form.currentPassword,
        new_password: form.newPassword,
        confirm_password: form.confirmPassword,
      }, item)
      return
    }
    if (type === 'user' && (!form.name.trim() || !form.username.trim())) return setError('Name and username are required.')
    if ((type === 'group' || type === 'package') && !form.name.trim()) return setError('A name is required.')
    if (type === 'credits' && (!form.resellerId || Number(form.amount) < 1)) return setError('Choose a reseller and enter a valid amount.')
    if (type === 'issue-credits' && Number(form.amount) < 1) return setError('Enter a valid amount to issue.')
    if ((type === 'reseller' || type === 'content') && !form.name.trim()) return setError(type === 'reseller' ? 'Add a reseller name to continue.' : 'Add a channel or title name to continue.')
    if ((type === 'server' || type === 'source' || type === 'category') && !form.name.trim()) return setError('A name is required.')
    if (type === 'server' && !form.host.trim()) return setError('A host or origin URL is required.')
    if (type === 'source' && !form.url.trim()) return setError('A source URL is required.')
    if (type === 'epg' && (!form.channelName.trim() || !form.programName.trim() || !form.startsAt || !form.endsAt)) return setError('Channel, program, and both schedule times are required.')
    onSubmit(type, form, item)
  }
  return <div className="modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget) onClose() }}><div className={`modal-card ${type === 'group' ? 'modal-card-wide' : ''}`}><div className="modal-header"><div><span className="section-kicker">{isReseller ? 'RESELLER CONSOLE' : 'MASTER CONSOLE'}</span><h2>{meta[0]}</h2><p>{meta[1]}</p></div><button className="close-button" onClick={onClose}><X size={17} /></button></div><form onSubmit={submit}>
    {type === 'change-password' && (
      <>
        <label>Current password
          <div className="password-wrap">
            <input
              type={showPassword ? 'text' : 'password'}
              value={form.currentPassword || ''}
              onChange={(event) => update('currentPassword', event.target.value)}
              placeholder="Enter current password"
              autoFocus
            />
            <button type="button" onClick={() => setShowPassword((v) => !v)}><Eye size={16} /></button>
          </div>
        </label>
        <div className="form-row">
          <label>New password
            <div className="password-wrap">
              <input
                type={showPassword ? 'text' : 'password'}
                value={form.newPassword || ''}
                onChange={(event) => update('newPassword', event.target.value)}
                placeholder="At least 6 characters"
              />
              <button type="button" onClick={() => setShowPassword((v) => !v)}><Eye size={16} /></button>
            </div>
          </label>
          <label>Confirm new password
            <div className="password-wrap">
              <input
                type={showPassword ? 'text' : 'password'}
                value={form.confirmPassword || ''}
                onChange={(event) => update('confirmPassword', event.target.value)}
                placeholder="Re-type new password"
              />
              <button type="button" onClick={() => setShowPassword((v) => !v)}><Eye size={16} /></button>
            </div>
          </label>
        </div>
      </>
    )}
    {type === 'reseller' && <><label>Account name<input autoFocus value={form.name} onChange={(event) => update('name', event.target.value)} placeholder="e.g. North Star IPTV" /></label><label>Email address<input type="email" value={form.email} onChange={(event) => update('email', event.target.value)} placeholder="partner@example.com" /></label><label>Password {isEditing ? '(leave blank to keep current)' : '(optional)'}<div className="password-wrap"><input value={form.password} onChange={(event) => update('password', event.target.value)} type={showPassword ? 'text' : 'password'} placeholder={isEditing ? 'Enter new password to update' : 'Leave blank to auto-generate'} autoComplete="new-password" /><button type="button" onClick={() => setShowPassword((v) => !v)}><Eye size={16} /></button></div></label><div className="form-row"><label>User capacity<input type="number" min="1" value={form.capacity} onChange={(event) => update('capacity', event.target.value)} /></label>{!isEditing && <label>Starting credits<input type="number" min="0" value={form.credits} onChange={(event) => update('credits', event.target.value)} /></label>}</div></>}
    {type === 'content' && (
      <>
        <div className="form-row">
          <label>Content type
            <select value={form.contentType} onChange={(event) => update('contentType', event.target.value)}>
              <option value="live_tv">Live TV Channel</option>
              <option value="movie">Movie / VOD</option>
              <option value="series">TV Series</option>
            </select>
          </label>
          <label>Status
            <select value={form.status || 'active'} onChange={(event) => update('status', event.target.value)}>
              <option value="active">Active (Streaming enabled)</option>
              <option value="disabled">Disabled (Hidden)</option>
            </select>
          </label>
        </div>
        <label>Content name<input autoFocus value={form.name} onChange={(event) => update('name', event.target.value)} placeholder="e.g. ESPN HD or Inception (2010)" /></label>
        <div className="form-row">
          <label>Category
            <input list="content-categories-list" value={form.category} onChange={(event) => update('category', event.target.value)} placeholder="Select or enter category" />
            <datalist id="content-categories-list">
              {Array.from(new Set(['US | Entertainment', 'US | News & Networks', 'US | Sports & Live Events', 'Movies | 4K & HD Releases', 'Series | Top Rated TV', 'Kids & Family', 'UK & International', ...(categories || []).map((c) => c.name), ...(liveCatalogCategories || []).slice(0, 100).map((c) => c.name), ...(form.category ? [form.category] : [])])).filter(Boolean).map((catName) => <option key={catName} value={catName} />)}
            </datalist>
          </label>
          <label>Country
            <select value={form.country} onChange={(event) => update('country', event.target.value)}>
              {Array.from(new Set(['United States', 'United Kingdom', 'Canada', 'Latino', 'International', ...(form.country ? [form.country] : [])])).filter(Boolean).map((cName) => <option key={cName} value={cName}>{cName}</option>)}
            </select>
          </label>
        </div>
        <label>Stream URL / Direct Source
          <input value={form.streamUrl || ''} onChange={(event) => update('streamUrl', event.target.value)} placeholder="e.g. http://origin-stream.net/live/ch1.m3u8 (Overrides upstream if provided)" />
        </label>
        <div className="form-row">
          <label>Logo / Channel Icon URL
            <input value={form.logoUrl || ''} onChange={(event) => update('logoUrl', event.target.value)} placeholder="https://.../logo.png" />
          </label>
          <label>Upstream Source
            <input list="content-sources-datalist" value={form.source} onChange={(event) => update('source', event.target.value)} placeholder="Primary origin" />
            <datalist id="content-sources-datalist">
              <option value="Primary origin" />
              {(sources || []).map((s) => <option key={s.id || s.name} value={s.name || s.url} />)}
            </datalist>
          </label>
        </div>
      </>
    )}
     {type === 'user' && <>
       <div className="form-row">
         <label>Subscriber name<input autoFocus value={form.name} onChange={(event) => update('name', event.target.value)} placeholder="e.g. Ahmed Khan" /></label>
         <label>Username<input value={form.username} onChange={(event) => update('username', event.target.value)} placeholder="ahmed_khan" /></label>
       </div>
       <div className="form-row">
         <label>Phone number<input type="tel" value={form.phone || ''} onChange={(event) => update('phone', event.target.value)} placeholder="e.g. +1 (555) 000-0000" /></label>
         <label>Account status
           <select value={form.status || 'active'} onChange={(event) => update('status', event.target.value)}>
             <option value="active">Active (Streaming enabled)</option>
             <option value="paused">Paused (Suspended / payment pending)</option>
             {isEditing && <option value="disabled">Disabled</option>}
           </select>
         </label>
       </div>
       <label>Password {isEditing ? '(leave blank to keep current)' : '(optional)'}<div className="password-wrap"><input value={form.password} onChange={(event) => update('password', event.target.value)} type={showPassword ? 'text' : 'password'} placeholder={isEditing ? 'Enter new password to update' : 'Leave blank to auto-generate'} autoComplete="new-password" /><button type="button" onClick={() => setShowPassword((v) => !v)}><Eye size={16} /></button></div></label>
       <div className="form-row">
         <label>Package<select value={String(form.packageId || '')} onChange={(event) => { const pkgId = event.target.value; update('packageId', pkgId); if (pkgId) { const selectedPkg = packages.find((p) => String(p.id) === String(pkgId)); const days = selectedPkg ? Number(selectedPkg.duration_days || selectedPkg.durationDays || 30) : 30; const d = new Date(); d.setDate(d.getDate() + days); update('expiresAt', d.toISOString().slice(0, 10)); } }}><option value="">No package</option>{packages.map((pkg) => { const days = Number(pkg.duration_days || pkg.durationDays || 30); const credits = Math.max(1, Math.round(days / 30)); return <option key={pkg.id} value={String(pkg.id)}>{pkg.name} ({days} days{isReseller ? ` · ${credits} credit${credits > 1 ? 's' : ''}` : ''})</option> })}</select></label>
         <label>Allowed Devices (1 - 6 Credits/month)
           <select value={Number(form.maxConnections || 1)} onChange={(event) => update('maxConnections', Number(event.target.value))}>
             <option value={1}>1 Device (1 credit / 30 days)</option>
             <option value={2}>2 Devices (2 credits / 30 days)</option>
             <option value={3}>3 Devices (3 credits / 30 days)</option>
             <option value={4}>4 Devices (4 credits / 30 days)</option>
             <option value={5}>5 Devices (5 credits / 30 days)</option>
             <option value={6}>6 Devices (6 credits / 30 days)</option>
           </select>
         </label>
       </div>
       <div className="form-row">
         <label>Group<select value={String(form.groupId || '')} onChange={(event) => update('groupId', event.target.value)}><option value="">No group</option>{groups.map((grp) => <option key={grp.id} value={String(grp.id)}>{grp.name}</option>)}</select></label>
         {!isReseller ? (
           <label>Reseller<select value={String(form.resellerId || '')} onChange={(event) => update('resellerId', event.target.value)}><option value="">Direct account (Master)</option>{resellers.map((reseller) => <option key={reseller.id} value={String(reseller.id)}>{reseller.name} {reseller.status && reseller.status !== 'active' ? `(${reseller.status})` : ''}</option>)}</select></label>
         ) : (
           <div style={{ flex: 1 }} />
         )}
       </div>
       {(() => {
         const selectedPkg = packages?.find((p) => String(p.id) === String(form.packageId));
         const days = selectedPkg ? Number(selectedPkg.duration_days || selectedPkg.durationDays || 30) : 30;
         const devices = Math.max(1, Math.min(6, Number(form.maxConnections || 1)));
         const months = Math.max(1, Math.round(days / 30));
         const totalCredits = devices * months;
         return (
           <div style={{ background: 'rgba(0, 209, 178, 0.08)', border: '1px solid rgba(0, 209, 178, 0.25)', borderRadius: '8px', padding: '10px 14px', fontSize: '12px', color: '#c9e6eb', marginBottom: '14px', display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: '8px' }}>
             <span>Plan duration: <strong>{isEditing ? `+${days} days added to expiry` : `${days} days (${months} mo)`}</strong> · <strong>{devices} {devices === 1 ? 'Device' : 'Devices'}</strong></span>
             <span style={{ color: '#00d1b2', fontWeight: 600 }}>Deducts: {totalCredits} credit{totalCredits > 1 ? 's' : ''} ({devices} credit{devices > 1 ? 's' : ''}/month)</span>
           </div>
         );
       })()}
       <div className="form-row">
         <label style={{ flex: 1 }}>Expires on<div style={{ display: 'flex', gap: '6px' }}><input type="date" value={form.expiresAt} onChange={(event) => update('expiresAt', event.target.value)} /><button type="button" className="outline-button" style={{ padding: '0 10px', fontSize: '11px', whiteSpace: 'nowrap', fontWeight: 600, color: '#00d1b2', borderColor: 'rgba(0, 209, 178, 0.4)' }} onClick={() => { const curr = form.expiresAt ? new Date(form.expiresAt) : new Date(); const base = curr > new Date() ? curr : new Date(); base.setDate(base.getDate() + 30); update('expiresAt', base.toISOString().slice(0, 10)); update('renew30', true); }}>+30 Days</button></div></label>
       </div>
     </>}
    {type === 'group' && <>
      <div className="form-row">
        <label>Group name<input autoFocus value={form.name} onChange={(event) => update('name', event.target.value)} placeholder="e.g. US Market / Premium" /></label>
        <label>Description<input value={form.description} onChange={(event) => update('description', event.target.value)} placeholder="e.g. US channels, news, networks & sports" /></label>
      </div>

      <div className="cat-picker-container">
        <div className="cat-picker-header">
          <div style={{ display: 'flex', alignItems: 'center', gap: '8px', flexWrap: 'wrap' }}>
            <strong style={{ fontSize: '11px', color: '#c9e6eb', textTransform: 'uppercase', letterSpacing: '0.5px' }}>
              Channel Categories Selection
            </strong>
            <span style={{ fontSize: '10px', padding: '2px 8px', borderRadius: '10px', background: form.categories?.length ? 'rgba(0, 209, 178, 0.15)' : 'rgba(255, 255, 255, 0.08)', color: form.categories?.length ? '#00d1b2' : '#94a3b8' }}>
              {form.categories?.length ? `${form.categories.length} categories assigned` : 'All catalog categories assigned (Full Access)'}
            </span>
          </div>
          <div className="cat-presets-bar">
            <button type="button" className="cat-preset-btn highlight" onClick={() => {
              const usIds = catalog.filter((c) => c.tags?.includes('US')).map((c) => String(c.id))
              update('categories', Array.from(new Set([...(form.categories || []), ...usIds])))
            }}>🇺🇸 Select All US ({catalog.filter((c) => c.tags?.includes('US')).length})</button>
            <button type="button" className="cat-preset-btn" onClick={() => {
              const spIds = catalog.filter((c) => c.tags?.includes('Sports')).map((c) => String(c.id))
              update('categories', Array.from(new Set([...(form.categories || []), ...spIds])))
            }}>🏈 Select All Sports</button>
            <button type="button" className="cat-preset-btn" onClick={() => {
              const usSpIds = catalog.filter((c) => c.tags?.includes('US') || c.tags?.includes('Sports')).map((c) => String(c.id))
              update('categories', Array.from(new Set([...(form.categories || []), ...usSpIds])))
            }}>🇺🇸+🏈 US + Sports</button>
            <button type="button" className="cat-preset-btn" onClick={() => {
              update('categories', catalog.map((c) => String(c.id)))
            }}>🌐 Select All ({catalog.length})</button>
            <button type="button" className="cat-preset-btn" onClick={() => {
              update('categories', [])
            }}>✕ Clear All</button>
          </div>
        </div>

        <div className="cat-tabs">
          {[
            { id: 'US', label: `🇺🇸 US Market (${catalog.filter((c) => c.tags?.includes('US')).length})` },
            { id: 'Sports', label: `🏈 Sports & PPV (${catalog.filter((c) => c.tags?.includes('Sports')).length})` },
            { id: 'Canada', label: `🇨🇦 Canada (${catalog.filter((c) => c.tags?.includes('Canada')).length})` },
            { id: 'UK', label: `🇬🇧 UK (${catalog.filter((c) => c.tags?.includes('UK')).length})` },
            { id: 'Latino', label: `🇪🇸 Latino (${catalog.filter((c) => c.tags?.includes('Latino')).length})` },
            { id: 'Other', label: `🌍 International (${catalog.filter((c) => c.tags?.includes('Other')).length})` },
            { id: 'all', label: `All (${catalog.length})` },
          ].map((tab) => (
            <button key={tab.id} type="button" className={`cat-tab ${groupTab === tab.id ? 'active' : ''}`} onClick={() => setGroupTab(tab.id)}>
              {tab.label}
            </button>
          ))}
        </div>

        <div style={{ display: 'flex', gap: '8px', alignItems: 'center' }}>
          <input
            style={{ height: '34px', fontSize: '11px', flex: '1 1 auto' }}
            placeholder="Search categories (e.g. ESPN, News, ABC, HBO)..."
            value={catSearch}
            onChange={(e) => setCatSearch(e.target.value)}
          />
          <button
            type="button"
            className="cat-preset-btn"
            style={{ height: '34px', whiteSpace: 'nowrap' }}
            onClick={() => {
              const visIds = displayedCategories.map((c) => String(c.id))
              const allSelected = visIds.every((id) => (form.categories || []).includes(id))
              if (allSelected) {
                update('categories', (form.categories || []).filter((id) => !visIds.includes(id)))
              } else {
                update('categories', Array.from(new Set([...(form.categories || []), ...visIds])))
              }
            }}
          >
            Toggle visible ({displayedCategories.length})
          </button>
        </div>

        <div className="cat-grid">
          {displayedCategories.map((cat) => {
            const isChecked = (form.categories || []).includes(String(cat.id))
            return (
              <div
                key={cat.id}
                className={`cat-item-card ${isChecked ? 'selected' : ''}`}
                onClick={() => {
                  const current = form.categories || []
                  const sid = String(cat.id)
                  if (current.includes(sid)) {
                    update('categories', current.filter((x) => x !== sid))
                  } else {
                    update('categories', [...current, sid])
                  }
                }}
              >
                <input
                  type="checkbox"
                  checked={isChecked}
                  onChange={() => {}}
                  style={{ cursor: 'pointer', margin: 0 }}
                />
                <span style={{ flex: '1 1 auto', fontSize: '11px', color: isChecked ? '#fff' : '#cfdbe6', overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>
                  {cat.name}
                </span>
                {cat.tags?.includes('US') && <span className="cat-badge cat-badge-us">US</span>}
                {cat.tags?.includes('Sports') && <span className="cat-badge cat-badge-sports">Sports</span>}
                <span className="cat-badge">#{cat.id}</span>
              </div>
            )
          })}
        </div>
      </div>
    </>}
    {type === 'package' && <><label>Package name<input autoFocus value={form.name} onChange={(event) => update('name', event.target.value)} placeholder="e.g. Gold 30 days" /></label><label>Description<textarea value={form.description} onChange={(event) => update('description', event.target.value)} placeholder="Describe the subscriber plan" /></label><div className="form-row"><label>Duration (days)<input type="number" min="1" value={form.durationDays} onChange={(event) => update('durationDays', event.target.value)} /></label><label>Price<input type="number" min="0" step="0.01" value={form.price} onChange={(event) => update('price', event.target.value)} /></label></div></>}
    {type === 'server' && <><label>Server name<input autoFocus value={form.name} onChange={(event) => update('name', event.target.value)} placeholder="e.g. Primary origin" /></label><label>Host or origin URL<input value={form.host} onChange={(event) => update('host', event.target.value)} placeholder="origin.example.com" /></label><label>Capacity percentage<input type="number" min="1" max="100" value={form.capacity} onChange={(event) => update('capacity', event.target.value)} /></label></>}
    {type === 'source' && <><label>Source name<input autoFocus value={form.name} onChange={(event) => update('name', event.target.value)} placeholder="e.g. Partner feed" /></label><label>Source URL<input value={form.url} onChange={(event) => update('url', event.target.value)} placeholder="https://source.example.com/live" /></label></>}
    {type === 'category' && <><label>Category name<input autoFocus value={form.name} onChange={(event) => update('name', event.target.value)} placeholder="e.g. Sports" /></label><label>Description<textarea value={form.description} onChange={(event) => update('description', event.target.value)} placeholder="Describe this catalog category" /></label></>}
    {type === 'epg' && <><label>Channel name<input autoFocus value={form.channelName} onChange={(event) => update('channelName', event.target.value)} placeholder="e.g. XTREME Sports" /></label><label>Program name<input value={form.programName} onChange={(event) => update('programName', event.target.value)} placeholder="e.g. Live match coverage" /></label><div className="form-row"><label>Starts at<input type="datetime-local" value={form.startsAt} onChange={(event) => update('startsAt', event.target.value)} /></label><label>Ends at<input type="datetime-local" value={form.endsAt} onChange={(event) => update('endsAt', event.target.value)} /></label></div></>}
    {type === 'issue-credits' && <><div className="transfer-callout"><WalletCards size={20} /><div><strong>Master balance</strong><span>These credits can be transferred to active resellers.</span></div></div><label>Credit amount<input autoFocus type="number" min="1" value={form.amount} onChange={(event) => update('amount', event.target.value)} placeholder="Enter amount" /></label></>}
    {type === 'credits' && <><div className="transfer-callout"><WalletCards size={20} /><div><strong>Available to transfer</strong><span>Choose a reseller and amount below</span></div></div><label>Destination reseller<select autoFocus value={form.resellerId} onChange={(event) => update('resellerId', event.target.value)}><option value="" disabled>Select a reseller</option>{resellers.filter((item) => item.status === 'active').map((item) => <option key={item.id} value={item.id}>{item.name} · {item.credits} credits</option>)}</select></label><label>Credit amount<input type="number" min="1" value={form.amount} onChange={(event) => update('amount', event.target.value)} placeholder="Enter amount" /></label></>}
    {error && <div className="form-error"><AlertCircle size={14} />{error}</div>}<div className="modal-actions"><button type="button" className="outline-button" onClick={onClose}>Cancel</button><button type="submit" className="primary-button">{type === 'credits' ? 'Transfer credits' : type === 'issue-credits' ? 'Issue credits' : isEditing ? 'Save changes' : 'Create and continue'}<ArrowRight size={15} /></button></div></form></div></div>
}

createRoot(document.getElementById('root')).render(<App />)