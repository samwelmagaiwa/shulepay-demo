import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import api from '@/services/api'
import { saveSession, readSession, clearSession } from '@/utils/sharedSession'

export const useAuthStore = defineStore('auth', () => {
  const { user: _initUser } = readSession()

  const user  = ref(_initUser)

  // Authentication is determined by the httpOnly shulepay_session cookie (server-side).
  // We track it on the frontend via the user object: if we have user data we consider
  // the session active; a 401 from the server clears it and redirects to login.
  const isAuthenticated       = computed(() => !!user.value)
  const role                  = computed(() => user.value?.role ?? null)
  const permissions           = computed(() => user.value?.permissions ?? [])
  const isSuperAdmin          = computed(() => role.value === 'superadmin')
  const hasPermission         = (perm) => isSuperAdmin.value || permissions.value.includes(perm)

  // A restriction is the inverse of a grant: holding it takes something away.
  //
  // Two ways to get this wrong, both hit:
  //  - hasPermission() returns true for anything a superadmin could hold, so it
  //    would report every restriction as active.
  //  - the literal list is no safer, because effectivePermissions() returns ALL
  //    permissions for a superadmin, restrictions included. That is what greyed
  //    out the superadmin's own edit buttons.
  //
  // So superadmin is exempted explicitly here, matching the controllers, which
  // already skip the restriction check for that role. Written generically so any
  // future *_restricted permission is covered without revisiting this.
  const isRestricted          = (perm) => !isSuperAdmin.value && permissions.value.includes(perm)
  const hasMultiSchool        = computed(() => isSuperAdmin.value || hasPermission('multi_school'))
  const accessibleSchoolIds   = computed(() => user.value?.accessible_school_ids ?? null)
  const isAccountant       = computed(() => role.value === 'accountant' || role.value === 'superadmin')
  const isOwner            = computed(() => role.value === 'admin' || role.value === 'superadmin')
  const isParent           = computed(() => role.value === 'parent')
  const isTeacher          = computed(() => ['teacher_pri', 'teacher_sec'].includes(role.value))
  const isSubjectTeacher   = computed(() => role.value === 'teacher')
  const teaches            = computed(() => ['teacher', 'teacher_pri', 'teacher_sec'].includes(role.value))
  const isHeadTeacher      = computed(() => role.value === 'head_teacher')
  const isHeadmaster       = computed(() => role.value === 'headmaster')
  const isAcademicPri      = computed(() => role.value === 'academic_pri')
  const isAcademicSec      = computed(() => role.value === 'academic_sec')
  const isAcademicStaff    = computed(() => ['academic_pri', 'academic_sec', 'headmaster'].includes(role.value))
  const isStaff            = computed(() => ['teacher_pri', 'teacher_sec', 'head_teacher', 'headmaster', 'academic_pri', 'academic_sec'].includes(role.value))
  const mustChangePassword = computed(() => !!user.value?.must_change_password)

  async function login(email, password, schoolId = null) {
    const payload = { email, password }
    if (schoolId) payload.school_id = schoolId
    const res = await api.post('/auth/login', payload)

    // Backend returns { requires_2fa: true, user_id } when 2FA is enabled.
    // Relay this shape to the caller so the login component can redirect to the
    // OTP verification screen — do NOT throw; it is not an error.
    if (res.data.requires_2fa) {
      return { requires_2fa: true, user_id: res.data.user_id }
    }

    const { user: u } = res.data

    if (!u) throw new Error('Seva haikutoa data ya mtumiaji.')

    // Token is now in the httpOnly shulepay_session cookie set by the backend.
    // We only persist user metadata for fast UI reads; the token never touches JS.
    saveSession(u)

    // Then update reactive state
    user.value = u

    // Force the login-selected school as active (override any stale localStorage value)
    // Use lazy imports to avoid circular dependencies
    const { useSchoolStore: getSchoolStore } = await import('@/stores/school')
    const schoolStore = getSchoolStore()
    if (u.school_id) schoolStore.setActive(u.school_id)

    // Set active school first, then start watcher (immediate:true fires for it)
    const { useBrandingStore: getBrandingStore } = await import('@/stores/branding')
    const brandingStore = getBrandingStore()
    brandingStore.watchSchool()   // installs once; immediate watcher fires for activeSchoolId
    schoolStore.fetchSchools()

    return { user: u }
  }

  function logout() {
    api.post('/auth/logout').catch(() => { })
    user.value = null
    clearSession()
  }

  async function fetchMe() {
    const res = await api.get('/auth/me')
    user.value = res.data
    saveSession(res.data)
    return res.data
  }

  return {
    user,
    isAuthenticated, role, permissions, hasPermission, isRestricted,
    hasMultiSchool, accessibleSchoolIds,
    isAccountant, isOwner, isParent, isSuperAdmin,
    isTeacher, isSubjectTeacher, teaches, isHeadTeacher, isHeadmaster,
    isAcademicPri, isAcademicSec, isAcademicStaff, isStaff,
    mustChangePassword,
    login, logout, fetchMe,
  }
})
