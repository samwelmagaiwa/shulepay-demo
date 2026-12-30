import axios from 'axios'
import { clearSession } from '@/utils/sharedSession'

const api = axios.create({
  baseURL: '/api',
  // withCredentials sends the httpOnly shulepay_session cookie on every request.
  // The backend's AuthenticateFromCookie middleware reads it and injects the Bearer token.
  withCredentials: true,
  headers: {
    'Accept': 'application/json',
    'Content-Type': 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
  },
  transformResponse: [
    (data) => {
      if (typeof data === 'string') {
        // Strip UTF-8 BOM that XAMPP PHP outputs before parsing
        data = data.replace(/^﻿/, '')
        try { return JSON.parse(data) } catch { return data }
      }
      return data
    },
  ],
})

api.interceptors.request.use(config => {
  const schoolId = localStorage.getItem('active_school_id')
  if (schoolId && Number(schoolId) > 0) {
    config.headers['X-School-Id'] = schoolId
  }

  // The language the user is looking at — the API renders receipts, statements and
  // other PDFs (and enum labels) in it. Same key and default as i18n/index.js.
  config.headers['X-Locale'] = localStorage.getItem('shulepay_lang') || 'en'

  return config
})

api.interceptors.response.use(
  res => res,
  err => {
    const status = err.response?.status

    // Force-logout on 401 if this was an authenticated request.
    // clearSession() cleans up user data from localStorage and shared cookie.
    // The httpOnly shulepay_session cookie is cleared by the backend on /auth/logout;
    // an expired/revoked cookie simply stops being accepted — no JS action needed.
    if (status === 401) {
      const wasLoggedIn = !!localStorage.getItem('shulepay_user')
      clearSession()
      localStorage.removeItem('active_school_id')
      if (wasLoggedIn && !window.location.pathname.includes('/login')) {
        window.location.href = '/login'
      }
    }

    // Subscription gate — redirect to expired wall for any 402 from the tenant
    if (status === 402) {
      const code = err.response?.data?.code
      const subCodes = ['NO_SUBSCRIPTION', 'SUSPENDED', 'GRACE_EXPIRED', 'EXPIRED', 'TRIAL_EXPIRED']
      if (subCodes.includes(code) && !window.location.pathname.includes('/subscription-expired')) {
        // Pass the code so the wall page knows what message to show
        window.location.href = `/subscription-expired?code=${code}`
      }
    }

    return Promise.reject(err)
  }
)

export default api
