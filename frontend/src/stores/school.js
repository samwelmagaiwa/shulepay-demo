import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import api from '@/services/api'

export const useSchoolStore = defineStore('school', () => {
  const schools = ref([])
  const loading = ref(false)

  const activeSchoolId = ref(
    parseInt(localStorage.getItem('active_school_id')) || null,
  )

  const activeSchool = computed(() =>
    schools.value.find((s) => s.id === activeSchoolId.value) ?? null,
  )

  // The central (base) domain — school subdomains sit on top of this.
  // e.g. shulepay.nexoryatech.com  →  stmarys.shulepay.nexoryatech.com
  const CENTRAL_DOMAIN = import.meta.env.VITE_CENTRAL_DOMAIN || 'shulepay.nexoryatech.com'

  /**
   * Detect the school slug from the current subdomain.
   * stmarys.shulepay.nexoryatech.com → "stmarys"
   * shulepay.nexoryatech.com         → null  (base domain)
   * stmarys.localhost                → "stmarys"
   * localhost                        → null
   */
  function slugFromHostname() {
    const hostname = window.location.hostname
    // Exact base domain — no school context
    if (hostname === CENTRAL_DOMAIN) return null
    // School subdomain on top of base domain
    if (hostname.endsWith('.' + CENTRAL_DOMAIN)) {
      const slug = hostname.slice(0, -(CENTRAL_DOMAIN.length + 1))
      return slug && slug !== 'www' ? slug : null
    }
    // Local dev: stmarys.localhost → "stmarys"; bare localhost → null
    const parts = hostname.split('.')
    if (parts.length === 2 && parts[1] === 'localhost') return parts[0]
    return null
  }

  /** The base origin (no school subdomain). */
  function baseOrigin() {
    return `${window.location.protocol}//${CENTRAL_DOMAIN}`
  }

  /** Redirect to the base domain at the given path. */
  function redirectToBase(path = '/admin/schools') {
    // Local dev: strip one subdomain level from the host
    if (window.location.hostname.endsWith('.localhost')) {
      const baseHost = window.location.host.split('.').slice(1).join('.')
      window.location.replace(`${window.location.protocol}//${baseHost}${path}`)
      return
    }
    window.location.replace(`${baseOrigin()}${path}`)
  }

  async function fetchSchools() {
    loading.value = true
    try {
      const res = await api.get('/schools')
      const list = res.data.data ?? res.data
      schools.value = list

      const slug = slugFromHostname()

      // Subdomain present but no matching school in the list → school was deleted
      // or never existed. Get off this subdomain immediately.
      if (slug && !list.find((s) => s.slug === slug)) {
        localStorage.removeItem('active_school_id')
        redirectToBase()
        return
      }

      // Detect school from subdomain — takes priority over stored active_school_id
      // so that switching subdomains always shows the correct school in the header.
      const subdomainSchool = slug ? list.find((s) => s.slug === slug) : null
      if (subdomainSchool) {
        setActive(subdomainSchool.id)
        return
      }

      // If no active school yet, default to first in the accessible list
      if (!activeSchoolId.value && list.length > 0) {
        setActive(list[0].id)
        return
      }

      // Stored active_school_id points to a school that no longer exists — clear it
      if (activeSchoolId.value && !list.find((s) => s.id === activeSchoolId.value)) {
        setActive(list.length > 0 ? list[0].id : null)
        return
      }

      // Active school is in the list — apply its branding now that we have the data.
      if (activeSchoolId.value) {
        const active = list.find((s) => s.id === activeSchoolId.value)
        if (active?.branding) {
          import('@/stores/branding').then(({ useBrandingStore }) => {
            const brandingStore = useBrandingStore()
            if (!brandingStore.apiLoaded) {
              brandingStore.applyFromSchool(active.branding)
            }
          })
        }
      }
    } catch {
      // silently skip — user might not have access yet
    } finally {
      loading.value = false
    }
  }

  function setActive(id) {
    activeSchoolId.value = id ? Number(id) : null
    if (id) {
      localStorage.setItem('active_school_id', id)
    } else {
      localStorage.removeItem('active_school_id')
    }

    if (id) {
      import('@/stores/branding').then(({ useBrandingStore }) => {
        const brandingStore = useBrandingStore()
        // Apply branding instantly from the already-loaded school object (no API round-trip).
        // Always call — even when the school has no branding — so stale branding from the
        // previous school is cleared immediately instead of persisting until fetchBranding returns.
        const school = schools.value.find((s) => s.id === Number(id))
        brandingStore.applyFromSchool(school?.branding ?? {})
        // Then refresh from the API in the background to pick up any recent changes
        brandingStore.fetchBranding(Number(id))
      })
    }
  }

  return { schools, loading, activeSchoolId, activeSchool, fetchSchools, setActive, redirectToBase }
})
