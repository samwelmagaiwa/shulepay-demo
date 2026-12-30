/**
 * Shared-session helpers
 *
 * Authentication is now handled via an httpOnly `shulepay_session` cookie set by
 * the backend. JavaScript never sees the token — the browser sends the cookie
 * automatically on every same-origin (or credentialed cross-origin) request.
 *
 * This module only persists the **user metadata** (name, role, permissions, etc.)
 * so the UI can render without a round-trip on every page load. The source of
 * truth for authentication is always the server-side cookie validation.
 *
 * For multi-subdomain deployments (shule-a.shulepay.nexoryatech.com …), the
 * backend should set SESSION_DOMAIN=.shulepay.nexoryatech.com so the httpOnly
 * cookie is shared across all subdomains automatically by the browser.
 */

function sharedDomain() {
  const host = window.location.hostname
  const parts = host.split('.')
  if (parts.length < 3) return null
  return '.' + parts.slice(1).join('.')
}

function setCookie(name, value, maxAgeDays = 1) {
  const domain = sharedDomain()
  const domainAttr = domain ? `;domain=${domain}` : ''
  const secure = window.location.protocol === 'https:' ? ';Secure' : ''
  document.cookie = `${name}=${encodeURIComponent(value)};path=/${domainAttr};max-age=${maxAgeDays * 86400};SameSite=Lax${secure}`
}

function getCookie(name) {
  const match = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'))
  return match ? decodeURIComponent(match[1]) : null
}

function deleteCookie(name) {
  const domain = sharedDomain()
  const domainAttr = domain ? `;domain=${domain}` : ''
  document.cookie = `${name}=;path=/${domainAttr};max-age=0`
}

// ── Public API ────────────────────────────────────────────────────────────────

export function saveSession(user) {
  // localStorage: fast reactive reads within the same origin
  localStorage.setItem('shulepay_user', JSON.stringify(user))
  // Shared cookie: readable by all subdomains for cross-origin school switching
  setCookie('sp_user', JSON.stringify(user))
}

export function readSession() {
  let userStr = localStorage.getItem('shulepay_user')

  // Fall back to shared cookie (set by another subdomain via school switch)
  if (!userStr || userStr === 'undefined' || userStr === 'null') {
    userStr = getCookie('sp_user')
    if (userStr) localStorage.setItem('shulepay_user', userStr)
  }

  let user = null
  try { user = JSON.parse(userStr) } catch { /* ignore */ }

  return { user }
}

export function clearSession() {
  localStorage.removeItem('shulepay_user')
  // Also clear any legacy token keys from before the httpOnly cookie migration
  localStorage.removeItem('shulepay_token')
  deleteCookie('sp_user')
  deleteCookie('sp_token')
}
