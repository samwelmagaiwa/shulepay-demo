﻿<script setup>
import { ref, computed, onMounted, onUnmounted, nextTick } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { useColorModes } from '@coreui/vue'
import { useI18n } from 'vue-i18n'
import { setLocale } from '@/i18n'
import AppHeaderDropdownAccnt from '@/components/AppHeaderDropdownAccnt.vue'
import { useAuthStore } from '@/stores/auth'
import { useNotificationsStore } from '@/stores/notifications'
import { useBrandingStore } from '@/stores/branding'
import { useSchoolStore } from '@/stores/school'
import { useDashboardStore } from '@/stores/dashboard'
import { useSubscriptionStore } from '@/stores/subscription'
import { canEnterMarks } from '@/utils/examRoles'
import api from '@/services/api'

const auth          = useAuthStore()
const branding      = useBrandingStore()
const schoolStore   = useSchoolStore()
const dashboard     = useDashboardStore()
const sub           = useSubscriptionStore()
const router        = useRouter()
const route         = useRoute()
const notifications = useNotificationsStore()

// Active-group detection for dropdown toggles
const isStudentsActive  = computed(() => ['/wanafunzi', '/walezi', '/wanafunzi/clearance', '/admin/bulk-import'].some(p => route.path.startsWith(p)))
const isFinanceActive   = computed(() => ['/ada-madeni', '/installments', '/malipo/rekodi', '/ada'].some(p => route.path.startsWith(p)))
const isExpensesActive  = computed(() => ['/matumizi', '/payroll', '/wasambazaji', '/mali', '/bajeti', '/malipo/refunds'].some(p => route.path.startsWith(p)))
const isSchuleActive    = computed(() => ['/my-classes', '/mahudhurio', '/mitihani', '/usafiri', '/inventory', '/stationary', '/my-payslips'].some(p => route.path.startsWith(p)))
const showExams         = computed(() => sub.isPro && canEnterMarks(auth.role))
const isAdminActive     = computed(() => ['/admin/schools', '/admin/wafanyakazi', '/admin/access', '/admin/rollover', '/admin/academic-years', '/admin/terms', '/admin/branding', '/admin/session-timeout', '/audit', '/superadmin/users', '/superadmin/roles'].some(p => route.path.startsWith(p)))
const isPlatformActive  = computed(() => ['/superadmin/subscriptions', '/superadmin/agreements', '/superadmin/sms-service', '/superadmin/registration-requests', '/superadmin/company-profile', '/superadmin/schools'].some(p => route.path.startsWith(p)))

// Which menu entry is the page we are on: the longest menu path that matches, so
// /wanafunzi/duplicates lights up "Duplicates" and not also "Student list".
const NAV_PATHS = ['/superadmin/registration-requests', '/superadmin/company-profile', '/superadmin/subscriptions', '/superadmin/sms-service', '/admin/session-timeout', '/superadmin/agreements', '/admin/academic-years', '/wanafunzi/duplicates', '/matumizi/petty-cash', '/wanafunzi/clearance', '/mahudhurio/historia', '/stationary/manage', '/admin/bulk-import', '/admin/wafanyakazi', '/payroll/employees', '/superadmin/roles', '/superadmin/users', '/stationary/mine', '/admin/branding', '/admin/rollover', '/malipo/refunds', '/admin/schools', '/malipo/rekodi', '/installments', '/admin/access', '/admin/terms', '/wasambazaji', '/my-payslips', '/ada-madeni', '/mahudhurio', '/ada/muundo', '/ada/msingi', '/my-classes', '/inventory', '/wanafunzi', '/mitihani', '/matumizi', '/usafiri', '/payroll', '/walezi', '/ripoti', '/bajeti', '/audit', '/mali']
const currentNavPath = computed(() => NAV_PATHS.find(p => route.path === p || route.path.startsWith(p + '/')) || null)
const isOn = path => currentNavPath.value === path

// Opening More shows the group that holds the current page, so the open screen is visible at once.
function toggleMore() {
  moreOpen.value = !moreOpen.value
  moreOpenSub.value = moreOpen.value
    ? (isStudentsActive.value ? 'students' : isFinanceActive.value ? 'finance' : isExpensesActive.value ? 'expenses'
      : isSchuleActive.value ? 'school' : isAdminActive.value ? 'admin' : isPlatformActive.value ? 'platform' : null)
    : null
}
const { t, locale } = useI18n()
const { colorMode, setColorMode } = useColorModes('shulepay-theme')

notifications.startPolling()

const headerClass = ref('mb-0 p-0')
const mobileNavOpen = ref(false)

// ── Overflow "More" menu ─────────────────────────────────────────────────────
const desktopNavRef   = ref(null)
const navItemEls      = ref([])        // refs to each wrapper div
const visibleUpTo     = ref(99)        // items 0..visibleUpTo-1 are shown inline
const moreOpen        = ref(false)
const moreOpenSub     = ref(null)      // label of the open sub-group inside More
const moreWrapRef     = ref(null)

function setNavEl(i) {
  return (el) => { navItemEls.value[i] = el }
}

function recalcMore() {
  const nav = desktopNavRef.value
  if (!nav) return

  // Show all items first so we measure real widths
  visibleUpTo.value = 99

  nextTick(() => {
    const els = navItemEls.value.filter(Boolean)
    if (!els.length) return

    const containerW = nav.offsetWidth
    const MORE_W = 90  // width reserved for the "More ▾" button
    let sum = 0
    let fit = els.length  // assume all fit

    for (let i = 0; i < els.length; i++) {
      const w = els[i].offsetWidth || 0
      // After this item, will remaining items require a More button?
      const remainingNeedMore = i < els.length - 1
      if (sum + w + (remainingNeedMore ? MORE_W : 0) > containerW) {
        fit = i  // item i doesn't fit — overflow starts here
        break
      }
      sum += w
    }

    // If ALL items fit, keep 99 (hides More button).
    // Otherwise set to the index where overflow begins.
    visibleUpTo.value = fit === els.length ? 99 : fit
  })
}

function onDocClickCloseMore(e) {
  if (moreWrapRef.value && !moreWrapRef.value.contains(e.target)) {
    moreOpen.value = false
    moreOpenSub.value = null
  }
}

// SMS balance chip: the school's own finance staff see how many messages are left.
// Only meaningful when the school sends from its own provider account (the server says so).
const sms = ref(null)
const showSmsChip = computed(() => ['admin', 'accountant'].includes(auth.role) && sms.value?.mode === 'custom' && sms.value?.remaining != null)
async function loadSmsBalance() {
  if (!['admin', 'accountant'].includes(auth.role)) return
  try { sms.value = (await api.get('/sms/balance')).data } catch { sms.value = null }
}
let smsTimer = null

let ro = null
onMounted(() => {
  loadSmsBalance()
  smsTimer = setInterval(loadSmsBalance, 300000)
  nextTick(recalcMore)
  if (desktopNavRef.value) {
    ro = new ResizeObserver(recalcMore)
    ro.observe(desktopNavRef.value)
  }
  document.addEventListener('click', onDocClickCloseMore)
})
onUnmounted(() => {
  clearInterval(smsTimer)
  ro?.disconnect()
  document.removeEventListener('click', onDocClickCloseMore)
})

if (typeof window !== 'undefined') {
  document.addEventListener('scroll', () => {
    headerClass.value = document.documentElement.scrollTop > 0 ? 'mb-0 p-0 shadow-sm' : 'mb-0 p-0'
  })
}

// School switcher — visible whenever the user has access to more than one school
// A parent has no school context at all — their view is scoped by which children
// belong to them, not by an active school. /api/schools still returns every active
// school to any authenticated user, so without this a parent would be offered a
// switcher that does nothing for them.
const showSchoolSwitcher = computed(
  () => schoolStore.schools.length > 1 && !auth.isParent,
)

function switchSchool(id) {
  if (id === schoolStore.activeSchoolId) return
  // Update active school in store — api.js sends X-School-Id on every request,
  // and DefaultLayout keys <router-view> on activeSchoolId so all components
  // remount and re-fetch without a full page reload.
  schoolStore.setActive(id)
}

function switchLang(lang) {
  setLocale(lang)
}

function go(path) {
  router.push(path)
  mobileNavOpen.value = false
  moreOpen.value = false
  moreOpenSub.value = null
}
</script>

<template>
  <!-- Mobile Offcanvas Nav -->
  <COffcanvas placement="start" :visible="mobileNavOpen" @hide="mobileNavOpen=false">
    <COffcanvasHeader class="border-bottom">
      <COffcanvasTitle class="fw-bold" style="color:#007f3e;">{{ branding.appName }}</COffcanvasTitle>
      <CCloseButton @click="mobileNavOpen=false" />
    </COffcanvasHeader>
    <COffcanvasBody class="p-2">
      <!-- Mobile school selector -->
      <div v-if="showSchoolSwitcher" class="px-2 pb-2 mb-1 border-bottom">
        <div class="text-muted small fw-bold text-uppercase mb-1" style="font-size:.65rem; letter-spacing:.05em;">{{ t('nav.selectSchool') }}</div>
        <div class="d-flex flex-column gap-1">
          <button
            v-for="s in schoolStore.schools"
            :key="s.id"
            type="button"
            class="btn btn-sm text-start d-flex align-items-center gap-2"
            :class="schoolStore.activeSchoolId === s.id ? 'btn-success' : 'btn-ghost-secondary'"
            @click="switchSchool(s.id); mobileNavOpen=false"
          >
            <span>🏫</span>
            <span class="flex-grow-1">{{ s.name }}</span>
            <span v-if="schoolStore.activeSchoolId === s.id" class="ms-auto">✓</span>
          </button>
        </div>
      </div>
      <nav class="d-flex flex-column gap-1">
        <RouterLink class="btn btn-ghost-secondary text-start" to="/dashibodi" @click="mobileNavOpen=false">
          {{ t('nav.dashboard') }}
        </RouterLink>

        <!-- Students: accountant / owner / headmaster / head_teacher / academic_pri / academic_sec -->
        <template v-if="auth.isAccountant || auth.isOwner || auth.isHeadmaster || auth.isHeadTeacher || auth.isAcademicPri || auth.isAcademicSec || auth.isSuperAdmin">
          <div class="text-muted small fw-bold px-2 mt-2 mb-1 text-uppercase" style="font-size:.65rem; letter-spacing:.05em;">{{ t('nav.students') }}</div>
          <RouterLink class="btn btn-ghost-secondary text-start" to="/wanafunzi" @click="mobileNavOpen=false">{{ t('nav.studentList') }}</RouterLink>
          <RouterLink class="btn btn-ghost-secondary text-start" to="/wanafunzi/duplicates" @click="mobileNavOpen=false">{{ t('nav.duplicateStudents') }}</RouterLink>
          <RouterLink class="btn btn-ghost-secondary text-start" to="/walezi" @click="mobileNavOpen=false">{{ t('nav.guardians') }}</RouterLink>
          <RouterLink class="btn btn-ghost-secondary text-start" to="/wanafunzi/clearance" @click="mobileNavOpen=false">{{ t('nav.clearance') }}</RouterLink>
          <RouterLink v-if="auth.isOwner" class="btn btn-ghost-secondary text-start" to="/admin/bulk-import" @click="mobileNavOpen=false">{{ t('nav.bulkImport') }}</RouterLink>
        </template>

        <!-- Finance: accountant / owner / superadmin -->
        <template v-if="auth.isAccountant || auth.isOwner || auth.isSuperAdmin">
          <div class="text-muted small fw-bold px-2 mt-2 mb-1 text-uppercase" style="font-size:.65rem; letter-spacing:.05em;">{{ t('nav.finance') }}</div>
          <RouterLink class="btn btn-ghost-secondary text-start" to="/ada-madeni" @click="mobileNavOpen=false">{{ t('nav.invoices') }}</RouterLink>
          <RouterLink class="btn btn-ghost-secondary text-start" to="/installments" @click="mobileNavOpen=false">{{ t('nav.installments') }}</RouterLink>
          <RouterLink v-if="!(sub.isPro || auth.isSuperAdmin)" class="btn btn-ghost-secondary text-start" to="/malipo/refunds" @click="mobileNavOpen=false">{{ t('nav.refunds') }}</RouterLink>
          <RouterLink class="btn btn-ghost-secondary text-start" to="/ada/muundo" @click="mobileNavOpen=false">{{ t('nav.feeStructures') }}</RouterLink>
          <RouterLink class="btn btn-ghost-secondary text-start" to="/malipo/rekodi" @click="mobileNavOpen=false">{{ t('nav.paymentRecord') }}</RouterLink>
        </template>

        <!-- Expenses: accountant / owner / superadmin — Pro plan required (superadmin bypasses) -->
        <template v-if="(auth.isAccountant || auth.isOwner || auth.isSuperAdmin) && (sub.isPro || auth.isSuperAdmin)">
          <div class="text-muted small fw-bold px-2 mt-2 mb-1 text-uppercase" style="font-size:.65rem; letter-spacing:.05em;">{{ t('nav.expenses') }}</div>
          <RouterLink class="btn btn-ghost-secondary text-start" to="/matumizi" @click="mobileNavOpen=false">{{ t('nav.expenses') }}</RouterLink>
          <RouterLink class="btn btn-ghost-secondary text-start" to="/matumizi/petty-cash" @click="mobileNavOpen=false">{{ t('nav.pettyCash') }}</RouterLink>
          <RouterLink class="btn btn-ghost-secondary text-start" to="/malipo/refunds" @click="mobileNavOpen=false">{{ t('nav.refunds') }}</RouterLink>
          <RouterLink v-if="auth.isOwner" class="btn btn-ghost-secondary text-start" to="/bajeti" @click="mobileNavOpen=false">{{ t('nav.budgets') }}</RouterLink>
          <RouterLink class="btn btn-ghost-secondary text-start" to="/payroll" @click="mobileNavOpen=false">{{ t('nav.payroll') }}</RouterLink>
          <RouterLink class="btn btn-ghost-secondary text-start" to="/payroll/employees" @click="mobileNavOpen=false">{{ t('nav.employees') }}</RouterLink>
          <RouterLink class="btn btn-ghost-secondary text-start" to="/wasambazaji" @click="mobileNavOpen=false">{{ t('nav.suppliers') }}</RouterLink>
          <RouterLink class="btn btn-ghost-secondary text-start" to="/mali" @click="mobileNavOpen=false">{{ t('nav.assets') }}</RouterLink>
        </template>

        <!-- School Life: everyone except parent -->
        <template v-if="!auth.isParent">
          <div class="text-muted small fw-bold px-2 mt-2 mb-1 text-uppercase" style="font-size:.65rem; letter-spacing:.05em;">{{ t('nav.schoolLife') }}</div>
          <RouterLink v-if="sub.isPro && auth.teaches" class="btn btn-ghost-secondary text-start" to="/my-classes" @click="mobileNavOpen=false">🧑‍🏫 {{ t('nav.myClasses') }}</RouterLink>
          <RouterLink v-if="sub.isPro && !auth.isSubjectTeacher" class="btn btn-ghost-secondary text-start" to="/mahudhurio" @click="mobileNavOpen=false">📋 {{ t('nav.attendance') }}</RouterLink>
          <RouterLink v-if="sub.isPro && !auth.isSubjectTeacher" class="btn btn-ghost-secondary text-start" to="/mahudhurio/historia" @click="mobileNavOpen=false">📈 {{ t('nav.attendanceHistory') }}</RouterLink>
          <RouterLink v-if="showExams" class="btn btn-ghost-secondary text-start" to="/mitihani" @click="mobileNavOpen=false">📝 {{ t('nav.exams') }}</RouterLink>
          <RouterLink v-if="(auth.isAccountant || auth.isOwner || auth.isSuperAdmin) && sub.isEnterprise" class="btn btn-ghost-secondary text-start" to="/usafiri" @click="mobileNavOpen=false">🚌 {{ t('nav.transport') }}</RouterLink>
          <RouterLink v-if="(auth.isAccountant || auth.isOwner || auth.isSuperAdmin) && sub.isEnterprise" class="btn btn-ghost-secondary text-start" to="/inventory" @click="mobileNavOpen=false">📦 {{ t('nav.inventory') }}</RouterLink>
          <RouterLink v-if="auth.isStaff && sub.isEnterprise" class="btn btn-ghost-secondary text-start" to="/stationary/mine" @click="mobileNavOpen=false">{{ t('stationary.navMine') }}</RouterLink>
          <RouterLink v-if="(auth.isAccountant || auth.isOwner || auth.isSuperAdmin) && sub.isEnterprise" class="btn btn-ghost-secondary text-start" to="/stationary/manage" @click="mobileNavOpen=false">{{ t('stationary.navManage') }}</RouterLink>
          <RouterLink v-if="sub.isPro && !auth.isParent && !auth.isSuperAdmin" class="btn btn-ghost-secondary text-start" to="/my-payslips" @click="mobileNavOpen=false">{{ t('ui.appHeader.myPayslips') }}</RouterLink>
          <RouterLink v-if="auth.isAccountant || auth.isOwner" class="btn btn-ghost-secondary text-start" to="/ada/msingi" @click="mobileNavOpen=false">💵 {{ t('nav.primaryFees') }}</RouterLink>
        </template>

        <!-- ShuleAI: not for parents or plain teachers -->
        <RouterLink v-if="!auth.isParent && !auth.isSubjectTeacher" class="btn btn-ghost-secondary text-start d-flex align-items-center gap-2" to="/ai" @click="mobileNavOpen=false"
          style="color:#007f3e; font-weight:600;">
          🤖 ShuleAI
        </RouterLink>

        <!-- Notifications: all roles -->
        <RouterLink class="btn btn-ghost-secondary text-start position-relative" to="/arifa" @click="mobileNavOpen=false">
          🔔 {{ t('nav.notifications') }}
          <CBadge v-if="notifications.unreadCount > 0" color="danger" class="position-absolute top-0 end-0">{{ notifications.unreadCount }}</CBadge>
        </RouterLink>

        <!-- Reports: finance staff only (accountant / owner / superadmin) -->
        <template v-if="auth.isAccountant || auth.isOwner || auth.isSuperAdmin">
          <div class="text-muted small fw-bold px-2 mt-2 mb-1 text-uppercase" style="font-size:.65rem; letter-spacing:.05em;">{{ t('nav.other') }}</div>
          <RouterLink class="btn btn-ghost-secondary text-start" to="/ripoti" @click="mobileNavOpen=false">{{ t('nav.reports') }}</RouterLink>
        </template>

        <!-- Admin: owner / superadmin -->
        <template v-if="auth.isOwner || auth.isSuperAdmin">
          <div v-if="!(auth.isAccountant || auth.isOwner || auth.isHeadmaster || auth.isHeadTeacher)" class="text-muted small fw-bold px-2 mt-2 mb-1 text-uppercase" style="font-size:.65rem; letter-spacing:.05em;">{{ t('nav.other') }}</div>
          <RouterLink v-if="auth.isOwner" class="btn btn-ghost-secondary text-start" to="/admin/schools" @click="mobileNavOpen=false">{{ t('nav.schools') }}</RouterLink>
          <RouterLink v-if="auth.isOwner" class="btn btn-ghost-secondary text-start" to="/admin/wafanyakazi" @click="mobileNavOpen=false">👥 {{ t('nav.staff') }}</RouterLink>
          <RouterLink v-if="auth.isOwner && !auth.isSuperAdmin" class="btn btn-ghost-secondary text-start" to="/admin/access" @click="mobileNavOpen=false">🔐 {{ t('nav.rolesPermissions') }}</RouterLink>
          <RouterLink v-if="auth.isOwner" class="btn btn-ghost-secondary text-start" to="/audit" @click="mobileNavOpen=false">{{ t('nav.audit') }}</RouterLink>
          <RouterLink v-if="auth.isOwner" class="btn btn-ghost-secondary text-start" to="/admin/branding" @click="mobileNavOpen=false">🎨 {{ t('nav.branding') }}</RouterLink>
          <RouterLink v-if="auth.isSuperAdmin" class="btn btn-ghost-secondary text-start" to="/superadmin/users" @click="mobileNavOpen=false">👤 {{ t('nav.userManagement') }}</RouterLink>
          <RouterLink v-if="auth.isSuperAdmin" class="btn btn-ghost-secondary text-start" to="/superadmin/roles" @click="mobileNavOpen=false">🔐 {{ t('nav.rolesPermissions') }}</RouterLink>
          <RouterLink v-if="auth.isSuperAdmin" class="btn btn-ghost-secondary text-start" to="/superadmin/subscriptions" @click="mobileNavOpen=false">{{ t('ui.appHeader.subscriptions') }}</RouterLink>
          <RouterLink v-if="auth.isSuperAdmin" class="btn btn-ghost-secondary text-start" to="/superadmin/agreements" @click="mobileNavOpen=false">📝 {{ t('nav.agreements') }}</RouterLink>
          <RouterLink v-if="auth.isSuperAdmin" class="btn btn-ghost-secondary text-start" to="/superadmin/sms-service" @click="mobileNavOpen=false">✉️ {{ t('nav.smsService') }}</RouterLink>
          <RouterLink v-if="auth.isSuperAdmin" class="btn btn-ghost-secondary text-start" to="/superadmin/registration-requests" @click="mobileNavOpen=false">📋 {{ t('nav.registrationRequests') }}</RouterLink>
          <RouterLink v-if="auth.isSuperAdmin" class="btn btn-ghost-secondary text-start" to="/superadmin/company-profile" @click="mobileNavOpen=false">🏢 {{ t('nav.companyProfile') }}</RouterLink>
          <RouterLink v-if="auth.isOwner || auth.isAccountant || auth.isAcademicPri || auth.isAcademicSec" class="btn btn-ghost-secondary text-start" to="/admin/academic-years" @click="mobileNavOpen=false">📅 {{ t('nav.academicYears') }}</RouterLink>
          <RouterLink v-if="auth.isOwner || auth.isAccountant || auth.isAcademicPri || auth.isAcademicSec" class="btn btn-ghost-secondary text-start" to="/admin/terms" @click="mobileNavOpen=false">🗓️ {{ t('nav.terms') }}</RouterLink>
          <RouterLink v-if="auth.isOwner" class="btn btn-ghost-secondary text-start" to="/admin/rollover" @click="mobileNavOpen=false">{{ t('nav.rollover') }}</RouterLink>
        </template>
      </nav>
    </COffcanvasBody>
  </COffcanvas>

  <CHeader position="sticky" :class="headerClass" style="z-index:1040; flex-direction:column;">
    <CContainer class="header-bar border-bottom px-3" fluid
      style="flex-wrap:wrap; gap:4px; min-height:56px; align-items:center;">

      <!-- Hamburger (mobile only) -->
      <CButton class="header-burger d-md-none me-2 p-1" variant="ghost" color="secondary" @click="mobileNavOpen=true" style="min-height:44px; min-width:44px;">
        <CIcon icon="cilMenu" size="lg" />
      </CButton>

      <!-- Brand -->
      <RouterLink to="/dashibodi"
        class="header-brand navbar-brand d-flex align-items-center me-4 text-decoration-none">
        <img
          v-if="branding.logoUrl"
          :src="branding.logoUrl"
          :alt="t('schools.logo')"
          style="height:36px; width:36px; object-fit:contain; border-radius:50%; margin-right:8px; flex-shrink:0;"
          @error="branding.logoUrl = null"
        />
        <svg v-else viewBox="0 0 40 40" width="36" height="36" style="margin-right:8px; flex-shrink:0;">
          <circle cx="20" cy="20" r="19" fill="#007f3e"/>
          <rect x="8"  y="13" width="11" height="16" rx="2" fill="white" opacity=".95"/>
          <rect x="21" y="13" width="11" height="16" rx="2" fill="white" opacity=".95"/>
          <rect x="18" y="11" width="4"  height="20" rx="1" fill="#fcd116"/>
          <circle cx="29" cy="11" r="5" fill="#fcd116"/>
          <text x="29" y="14.5" text-anchor="middle" font-size="6" font-weight="bold" fill="#007f3e">$</text>
        </svg>
        <div class="header-brand-text d-flex flex-column lh-1">
          <span class="fw-bold" style="color:#007f3e; font-size:1.05rem;">{{ branding.appName }}</span>
          <span style="color:#003082; font-size:0.6rem; font-weight:700; letter-spacing:1px; text-transform:uppercase;">{{ branding.appTagline }}</span>
        </div>
      </RouterLink>

      <!-- Desktop Nav links -->
      <div ref="desktopNavRef" class="desktop-nav me-auto d-none d-md-flex align-items-center gap-1">

        <!-- 0: Dashboard -->
        <div :ref="setNavEl(0)" class="nav-item-wrap">
          <RouterLink to="/dashibodi" class="nav-link fw-semibold px-2" style="font-size:.9rem;">
            {{ t('nav.dashboard') }}
          </RouterLink>
        </div>

        <!-- 1: Students -->
        <div v-if="auth.isAccountant || auth.isOwner || auth.isHeadmaster || auth.isHeadTeacher || auth.isAcademicPri || auth.isAcademicSec || auth.isSuperAdmin"
             :ref="setNavEl(1)" class="nav-item-wrap" :style="visibleUpTo <= 1 ? 'display:none' : ''">
          <CDropdown variant="nav-item" :caret="false">
            <CDropdownToggle class="fw-semibold px-2" :class="{ 'nav-active': isStudentsActive }" style="font-size:.9rem;">{{ t('nav.students') }}</CDropdownToggle>
            <CDropdownMenu class="nav-dropdown-menu">
              <CDropdownItem @click="go('/wanafunzi')" :class="{ active: route.path === '/wanafunzi' }"><CIcon icon="cilPeople" class="me-2" />{{ t('nav.studentList') }}</CDropdownItem>
              <CDropdownItem @click="go('/wanafunzi/duplicates')" :class="{ active: isOn('/wanafunzi/duplicates') }"><CIcon icon="cilPeople" class="me-2" />{{ t('nav.duplicateStudents') }}</CDropdownItem>
              <CDropdownItem @click="go('/walezi')" :class="{ active: isOn('/walezi') }"><CIcon icon="cilUser" class="me-2" />{{ t('nav.guardians') }}</CDropdownItem>
              <CDropdownDivider />
              <CDropdownItem @click="go('/wanafunzi/clearance')" :class="{ active: isOn('/wanafunzi/clearance') }"><CIcon icon="cilCheckAlt" class="me-2" />{{ t('nav.clearance') }}</CDropdownItem>
              <CDropdownItem v-if="auth.isOwner" @click="go('/admin/bulk-import')" :class="{ active: isOn('/admin/bulk-import') }"><CIcon icon="cilCloudDownload" class="me-2" />{{ t('nav.bulkImport') }}</CDropdownItem>
            </CDropdownMenu>
          </CDropdown>
        </div>

        <!-- 2: Finance -->
        <div v-if="auth.isAccountant || auth.isOwner || auth.isSuperAdmin"
             :ref="setNavEl(2)" class="nav-item-wrap" :style="visibleUpTo <= 2 ? 'display:none' : ''">
          <CDropdown variant="nav-item" :caret="false">
            <CDropdownToggle class="fw-semibold px-2" :class="{ 'nav-active': isFinanceActive }" style="font-size:.9rem;">{{ t('nav.finance') }}</CDropdownToggle>
            <CDropdownMenu class="nav-dropdown-menu" style="min-width:240px;">
              <CDropdownItem @click="go('/ada-madeni')" :class="{ active: isOn('/ada-madeni') }"><CIcon icon="cilList" class="me-2" />{{ t('nav.invoices') }}</CDropdownItem>
              <CDropdownItem @click="go('/installments')" :class="{ active: isOn('/installments') }"><CIcon icon="cilCalendar" class="me-2" />{{ t('nav.installments') }}</CDropdownItem>
              <CDropdownItem v-if="!(sub.isPro || auth.isSuperAdmin)" @click="go('/malipo/refunds')" :class="{ active: isOn('/malipo/refunds') }"><CIcon icon="cilTransfer" class="me-2" />{{ t('nav.refunds') }}</CDropdownItem>
              <CDropdownItem @click="go('/malipo/rekodi')" :class="{ active: isOn('/malipo/rekodi') }"><CIcon icon="cilDollar" class="me-2" />{{ t('nav.paymentRecord') }}</CDropdownItem>
              <CDropdownDivider />
              <CDropdownItem @click="go('/ada/muundo')" :class="{ active: isOn('/ada/muundo') }"><CIcon icon="cilSettings" class="me-2" />{{ t('nav.feeStructures') }}</CDropdownItem>
            </CDropdownMenu>
          </CDropdown>
        </div>

        <!-- 3: Expenses -->
        <div v-if="(auth.isAccountant || auth.isOwner || auth.isSuperAdmin) && (sub.isPro || auth.isSuperAdmin)"
             :ref="setNavEl(3)" class="nav-item-wrap" :style="visibleUpTo <= 3 ? 'display:none' : ''">
          <CDropdown variant="nav-item" :caret="false">
            <CDropdownToggle class="fw-semibold px-2" :class="{ 'nav-active': isExpensesActive }" style="font-size:.9rem;">{{ t('nav.expenses') }}</CDropdownToggle>
            <CDropdownMenu class="nav-dropdown-menu">
              <CDropdownItem @click="go('/matumizi')" :class="{ active: route.path === '/matumizi' }"><CIcon icon="cilClipboard" class="me-2" />{{ t('nav.expenses') }}</CDropdownItem>
              <CDropdownItem @click="go('/matumizi/petty-cash')" :class="{ active: isOn('/matumizi/petty-cash') }"><CIcon icon="cilWallet" class="me-2" />{{ t('nav.pettyCash') }}</CDropdownItem>
              <CDropdownItem @click="go('/malipo/refunds')" :class="{ active: isOn('/malipo/refunds') }"><CIcon icon="cilTransfer" class="me-2" />{{ t('nav.refunds') }}</CDropdownItem>
              <CDropdownItem v-if="auth.isOwner" @click="go('/bajeti')" :class="{ active: isOn('/bajeti') }"><CIcon icon="cilLibrary" class="me-2" />{{ t('nav.budgets') }}</CDropdownItem>
              <CDropdownDivider />
              <CDropdownItem @click="go('/payroll')" :class="{ active: route.path === '/payroll' }"><CIcon icon="cilDollar" class="me-2" />{{ t('nav.payroll') }}</CDropdownItem>
              <CDropdownItem @click="go('/payroll/employees')" :class="{ active: isOn('/payroll/employees') }"><CIcon icon="cilPeople" class="me-2" />{{ t('nav.employees') }}</CDropdownItem>
              <CDropdownDivider />
              <CDropdownItem @click="go('/wasambazaji')" :class="{ active: isOn('/wasambazaji') }"><CIcon icon="cilBriefcase" class="me-2" />{{ t('nav.suppliers') }}</CDropdownItem>
              <CDropdownItem @click="go('/mali')" :class="{ active: isOn('/mali') }"><CIcon icon="cilBuilding" class="me-2" />{{ t('nav.assets') }}</CDropdownItem>
            </CDropdownMenu>
          </CDropdown>
        </div>

        <!-- 4: School -->
        <div v-if="!auth.isParent"
             :ref="setNavEl(4)" class="nav-item-wrap" :style="visibleUpTo <= 4 ? 'display:none' : ''">
          <CDropdown variant="nav-item" :caret="false">
            <CDropdownToggle class="fw-semibold px-2" :class="{ 'nav-active': isSchuleActive }" style="font-size:.9rem;">{{ t('nav.schoolLife') }}</CDropdownToggle>
            <CDropdownMenu class="nav-dropdown-menu">
              <CDropdownItem v-if="sub.isPro && auth.teaches" @click="go('/my-classes')" :class="{ active: isOn('/my-classes') }">🧑‍🏫 {{ t('nav.myClasses') }}</CDropdownItem>
              <CDropdownItem v-if="sub.isPro && !auth.isSubjectTeacher" @click="go('/mahudhurio')" :class="{ active: isOn('/mahudhurio') }">📋 {{ t('nav.attendance') }}</CDropdownItem>
              <CDropdownItem v-if="sub.isPro && !auth.isSubjectTeacher" @click="go('/mahudhurio/historia')" :class="{ active: isOn('/mahudhurio/historia') }">📈 {{ t('nav.attendanceHistory') }}</CDropdownItem>
              <CDropdownItem v-if="showExams" @click="go('/mitihani')" :class="{ active: isOn('/mitihani') }">📝 {{ t('nav.exams') }}</CDropdownItem>
              <CDropdownItem v-if="auth.isAcademicPri || auth.isAcademicSec" @click="go('/admin/academic-years')" :class="{ active: isOn('/admin/academic-years') }">📅 {{ t('nav.academicYears') }}</CDropdownItem>
              <CDropdownItem v-if="auth.isAcademicPri || auth.isAcademicSec" @click="go('/admin/terms')" :class="{ active: isOn('/admin/terms') }">🗓️ {{ t('nav.terms') }}</CDropdownItem>
              <CDropdownItem v-if="(auth.isAccountant || auth.isOwner || auth.isSuperAdmin) && sub.isEnterprise" @click="go('/usafiri')" :class="{ active: isOn('/usafiri') }">🚌 {{ t('nav.transport') }}</CDropdownItem>
              <CDropdownItem v-if="(auth.isAccountant || auth.isOwner || auth.isSuperAdmin) && sub.isEnterprise" @click="go('/inventory')" :class="{ active: isOn('/inventory') }">📦 {{ t('nav.inventory') }}</CDropdownItem>
              <CDropdownItem v-if="auth.isStaff && sub.isEnterprise" @click="go('/stationary/mine')" :class="{ active: isOn('/stationary/mine') }">{{ t('stationary.navMine') }}</CDropdownItem>
              <CDropdownItem v-if="(auth.isAccountant || auth.isOwner || auth.isSuperAdmin) && sub.isEnterprise" @click="go('/stationary/manage')" :class="{ active: isOn('/stationary/manage') }">{{ t('stationary.navManage') }}</CDropdownItem>
              <CDropdownItem v-if="sub.isPro && !auth.isParent && !auth.isSuperAdmin" @click="go('/my-payslips')" :class="{ active: isOn('/my-payslips') }">{{ t('ui.appHeader.myPayslips') }}</CDropdownItem>
              <CDropdownDivider v-if="auth.isAccountant || auth.isOwner" />
              <CDropdownItem v-if="auth.isAccountant || auth.isOwner" @click="go('/ada/msingi')" :class="{ active: isOn('/ada/msingi') }">💵 {{ t('nav.primaryFees') }}</CDropdownItem>
            </CDropdownMenu>
          </CDropdown>
        </div>

        <!-- Parent notifications (inline) -->
        <div v-if="auth.isParent" :ref="setNavEl(1)" class="nav-item-wrap">
          <RouterLink to="/arifa" class="nav-link fw-semibold px-2" style="font-size:.9rem;">🔔 {{ t('nav.notifications') }}</RouterLink>
        </div>

        <!-- 5: Reports -->
        <div v-if="auth.isAccountant || auth.isOwner || auth.isSuperAdmin"
             :ref="setNavEl(5)" class="nav-item-wrap" :style="visibleUpTo <= 5 ? 'display:none' : ''">
          <RouterLink to="/ripoti" class="nav-link fw-semibold px-2" style="font-size:.9rem;">{{ t('nav.reports') }}</RouterLink>
        </div>

        <!-- 6: Administration -->
        <div v-if="auth.isOwner || auth.isAccountant || auth.isSuperAdmin"
             :ref="setNavEl(6)" class="nav-item-wrap" :style="visibleUpTo <= 6 ? 'display:none' : ''">
          <CDropdown variant="nav-item" :caret="false">
            <CDropdownToggle class="fw-semibold px-2" :class="{ 'nav-active': isAdminActive }" style="font-size:.9rem;">{{ t('nav.admin') }}</CDropdownToggle>
            <CDropdownMenu class="nav-dropdown-menu">
              <CDropdownItem v-if="auth.isOwner" @click="go('/admin/schools')" :class="{ active: isOn('/admin/schools') }"><CIcon icon="cilBuilding" class="me-2" />{{ t('nav.schools') }}</CDropdownItem>
              <CDropdownItem v-if="auth.isOwner" @click="go('/admin/wafanyakazi')" :class="{ active: isOn('/admin/wafanyakazi') }">👥 {{ t('nav.staff') }}</CDropdownItem>
              <CDropdownItem v-if="auth.isOwner && !auth.isSuperAdmin" @click="go('/admin/access')" :class="{ active: isOn('/admin/access') }">🔐 {{ t('nav.rolesPermissions') }}</CDropdownItem>
              <CDropdownDivider v-if="auth.isOwner" />
              <CDropdownItem @click="go('/admin/academic-years')" :class="{ active: isOn('/admin/academic-years') }">📅 {{ t('nav.academicYears') }}</CDropdownItem>
              <CDropdownItem @click="go('/admin/terms')" :class="{ active: isOn('/admin/terms') }">🗓️ {{ t('nav.terms') }}</CDropdownItem>
              <CDropdownItem v-if="auth.isOwner" @click="go('/admin/rollover')" :class="{ active: isOn('/admin/rollover') }"><CIcon icon="cilReload" class="me-2" />{{ t('nav.rollover') }}</CDropdownItem>
              <CDropdownItem v-if="auth.isOwner" @click="go('/audit')" :class="{ active: isOn('/audit') }"><CIcon icon="cilHistory" class="me-2" />{{ t('nav.audit') }}</CDropdownItem>
              <CDropdownItem v-if="auth.isOwner" @click="go('/admin/branding')" :class="{ active: isOn('/admin/branding') }">🎨 {{ t('nav.branding') }}</CDropdownItem>
              <CDropdownItem v-if="auth.isOwner" @click="go('/admin/session-timeout')" :class="{ active: isOn('/admin/session-timeout') }">⏳ {{ t('nav.sessionTimeout') }}</CDropdownItem>
              <template v-if="auth.isSuperAdmin">
                <CDropdownDivider />
                <CDropdownItem @click="go('/superadmin/users')" :class="{ active: isOn('/superadmin/users') }">👤 {{ t('nav.userManagement') }}</CDropdownItem>
                <CDropdownItem @click="go('/superadmin/roles')" :class="{ active: isOn('/superadmin/roles') }">🔐 {{ t('nav.rolesPermissions') }}</CDropdownItem>
              </template>
            </CDropdownMenu>
          </CDropdown>
        </div>

        <!-- 7: Platform Settings (superadmin) -->
        <div v-if="auth.isSuperAdmin"
             :ref="setNavEl(7)" class="nav-item-wrap" :style="visibleUpTo <= 7 ? 'display:none' : ''">
          <CDropdown variant="nav-item" :caret="false">
            <CDropdownToggle class="fw-semibold px-2" :class="{ 'nav-active': isPlatformActive }" style="font-size:.9rem;">{{ t('nav.platformSettings') }}</CDropdownToggle>
            <CDropdownMenu class="nav-dropdown-menu">
              <CDropdownItem @click="go('/superadmin/subscriptions')" :class="{ active: isOn('/superadmin/subscriptions') }">{{ t('ui.appHeader.subscriptions') }}</CDropdownItem>
              <CDropdownItem @click="go('/superadmin/agreements')" :class="{ active: isOn('/superadmin/agreements') }">📝 {{ t('nav.agreements') }}</CDropdownItem>
              <CDropdownItem @click="go('/superadmin/sms-service')" :class="{ active: isOn('/superadmin/sms-service') }">✉️ {{ t('nav.smsService') }}</CDropdownItem>
              <CDropdownItem @click="go('/superadmin/registration-requests')" :class="{ active: isOn('/superadmin/registration-requests') }">📋 {{ t('nav.registrationRequests') }}</CDropdownItem>
              <CDropdownDivider />
              <CDropdownItem @click="go('/superadmin/company-profile')" :class="{ active: isOn('/superadmin/company-profile') }">🏢 {{ t('nav.companyProfile') }}</CDropdownItem>
            </CDropdownMenu>
          </CDropdown>
        </div>

        <!-- ── More ▾ overflow menu ────────────────────────────────────── -->
        <div v-if="visibleUpTo < 99" ref="moreWrapRef" class="nav-item-wrap nav-more-wrap">
          <div class="nav-more-btn" @click="toggleMore" tabindex="0">
            More <svg width="10" height="10" viewBox="0 0 10 10" fill="currentColor" style="margin-left:3px; opacity:.7;"><path d="M1 3l4 4 4-4" stroke="currentColor" stroke-width="1.5" fill="none" stroke-linecap="round"/></svg>
          </div>
          <div v-show="moreOpen" class="nav-more-dropdown">

            <!-- Students in More -->
            <template v-if="visibleUpTo <= 1 && (auth.isAccountant || auth.isOwner || auth.isHeadmaster || auth.isHeadTeacher || auth.isAcademicPri || auth.isAcademicSec || auth.isSuperAdmin)">
              <div class="more-group" @click.stop="moreOpenSub = moreOpenSub === 'students' ? null : 'students'">
                <div class="more-group-toggle" :class="{ 'is-active': isStudentsActive }"><CIcon icon="cilPeople" class="me-2" />{{ t('nav.students') }} <span class="more-arrow">›</span></div>
                <div v-show="moreOpenSub === 'students'" class="more-sub-menu">
                  <div class="more-sub-item" :class="{ active: isOn('/wanafunzi') }" @click="go('/wanafunzi'); moreOpen=false">{{ t('nav.studentList') }}</div>
                  <div class="more-sub-item" :class="{ active: isOn('/wanafunzi/duplicates') }" @click="go('/wanafunzi/duplicates'); moreOpen=false">{{ t('nav.duplicateStudents') }}</div>
                  <div class="more-sub-item" :class="{ active: isOn('/walezi') }" @click="go('/walezi'); moreOpen=false">{{ t('nav.guardians') }}</div>
                  <div class="more-sub-divider"></div>
                  <div class="more-sub-item" :class="{ active: isOn('/wanafunzi/clearance') }" @click="go('/wanafunzi/clearance'); moreOpen=false">{{ t('nav.clearance') }}</div>
                  <div v-if="auth.isOwner" class="more-sub-item" :class="{ active: isOn('/admin/bulk-import') }" @click="go('/admin/bulk-import'); moreOpen=false">{{ t('nav.bulkImport') }}</div>
                </div>
              </div>
            </template>

            <!-- Finance in More -->
            <template v-if="visibleUpTo <= 2 && (auth.isAccountant || auth.isOwner || auth.isSuperAdmin)">
              <div class="more-group" @click.stop="moreOpenSub = moreOpenSub === 'finance' ? null : 'finance'">
                <div class="more-group-toggle" :class="{ 'is-active': isFinanceActive }"><CIcon icon="cilDollar" class="me-2" />{{ t('nav.finance') }} <span class="more-arrow">›</span></div>
                <div v-show="moreOpenSub === 'finance'" class="more-sub-menu">
                  <div class="more-sub-item" :class="{ active: isOn('/ada-madeni') }" @click="go('/ada-madeni'); moreOpen=false">{{ t('nav.invoices') }}</div>
                  <div class="more-sub-item" :class="{ active: isOn('/installments') }" @click="go('/installments'); moreOpen=false">{{ t('nav.installments') }}</div>
                  <div v-if="!(sub.isPro || auth.isSuperAdmin)" class="more-sub-item" :class="{ active: isOn('/malipo/refunds') }" @click="go('/malipo/refunds'); moreOpen=false">{{ t('nav.refunds') }}</div>
                  <div class="more-sub-item" :class="{ active: isOn('/malipo/rekodi') }" @click="go('/malipo/rekodi'); moreOpen=false">{{ t('nav.paymentRecord') }}</div>
                  <div class="more-sub-divider"></div>
                  <div class="more-sub-item" :class="{ active: isOn('/ada/muundo') }" @click="go('/ada/muundo'); moreOpen=false">{{ t('nav.feeStructures') }}</div>
                </div>
              </div>
            </template>

            <!-- Expenses in More -->
            <template v-if="visibleUpTo <= 3 && (auth.isAccountant || auth.isOwner || auth.isSuperAdmin) && (sub.isPro || auth.isSuperAdmin)">
              <div class="more-group" @click.stop="moreOpenSub = moreOpenSub === 'expenses' ? null : 'expenses'">
                <div class="more-group-toggle" :class="{ 'is-active': isExpensesActive }"><CIcon icon="cilClipboard" class="me-2" />{{ t('nav.expenses') }} <span class="more-arrow">›</span></div>
                <div v-show="moreOpenSub === 'expenses'" class="more-sub-menu">
                  <div class="more-sub-item" :class="{ active: isOn('/matumizi') }" @click="go('/matumizi'); moreOpen=false">{{ t('nav.expenses') }}</div>
                  <div class="more-sub-item" :class="{ active: isOn('/matumizi/petty-cash') }" @click="go('/matumizi/petty-cash'); moreOpen=false">{{ t('nav.pettyCash') }}</div>
                  <div class="more-sub-item" :class="{ active: isOn('/malipo/refunds') }" @click="go('/malipo/refunds'); moreOpen=false">{{ t('nav.refunds') }}</div>
                  <div v-if="auth.isOwner" class="more-sub-item" :class="{ active: isOn('/bajeti') }" @click="go('/bajeti'); moreOpen=false">{{ t('nav.budgets') }}</div>
                  <div class="more-sub-divider"></div>
                  <div class="more-sub-item" :class="{ active: isOn('/payroll') }" @click="go('/payroll'); moreOpen=false">{{ t('nav.payroll') }}</div>
                  <div class="more-sub-item" :class="{ active: isOn('/payroll/employees') }" @click="go('/payroll/employees'); moreOpen=false">{{ t('nav.employees') }}</div>
                  <div class="more-sub-divider"></div>
                  <div class="more-sub-item" :class="{ active: isOn('/wasambazaji') }" @click="go('/wasambazaji'); moreOpen=false">{{ t('nav.suppliers') }}</div>
                  <div class="more-sub-item" :class="{ active: isOn('/mali') }" @click="go('/mali'); moreOpen=false">{{ t('nav.assets') }}</div>
                </div>
              </div>
            </template>

            <!-- School in More -->
            <template v-if="visibleUpTo <= 4 && !auth.isParent">
              <div class="more-group" @click.stop="moreOpenSub = moreOpenSub === 'school' ? null : 'school'">
                <div class="more-group-toggle" :class="{ 'is-active': isSchuleActive }"><CIcon icon="cilSchool" class="me-2" />{{ t('nav.schoolLife') }} <span class="more-arrow">›</span></div>
                <div v-show="moreOpenSub === 'school'" class="more-sub-menu">
                  <div v-if="sub.isPro && auth.teaches" class="more-sub-item" :class="{ active: isOn('/my-classes') }" @click="go('/my-classes'); moreOpen=false">🧑‍🏫 {{ t('nav.myClasses') }}</div>
                  <div v-if="sub.isPro && !auth.isSubjectTeacher" class="more-sub-item" :class="{ active: isOn('/mahudhurio') }" @click="go('/mahudhurio'); moreOpen=false">📋 {{ t('nav.attendance') }}</div>
                  <div v-if="sub.isPro && !auth.isSubjectTeacher" class="more-sub-item" :class="{ active: isOn('/mahudhurio/historia') }" @click="go('/mahudhurio/historia'); moreOpen=false">📈 {{ t('nav.attendanceHistory') }}</div>
                  <div v-if="showExams" class="more-sub-item" :class="{ active: isOn('/mitihani') }" @click="go('/mitihani'); moreOpen=false">📝 {{ t('nav.exams') }}</div>
                  <div v-if="(auth.isAccountant || auth.isOwner || auth.isSuperAdmin) && sub.isEnterprise" class="more-sub-item" :class="{ active: isOn('/usafiri') }" @click="go('/usafiri'); moreOpen=false">🚌 {{ t('nav.transport') }}</div>
                  <div v-if="(auth.isAccountant || auth.isOwner || auth.isSuperAdmin) && sub.isEnterprise" class="more-sub-item" :class="{ active: isOn('/inventory') }" @click="go('/inventory'); moreOpen=false">📦 {{ t('nav.inventory') }}</div>
                  <div v-if="sub.isPro && !auth.isParent && !auth.isSuperAdmin" class="more-sub-item" :class="{ active: isOn('/my-payslips') }" @click="go('/my-payslips'); moreOpen=false">{{ t('ui.appHeader.myPayslips') }}</div>
                  <div v-if="auth.isAccountant || auth.isOwner" class="more-sub-divider"></div>
                  <div v-if="auth.isAccountant || auth.isOwner" class="more-sub-item" :class="{ active: isOn('/ada/msingi') }" @click="go('/ada/msingi'); moreOpen=false">💵 {{ t('nav.primaryFees') }}</div>
                </div>
              </div>
            </template>

            <!-- Reports in More -->
            <template v-if="visibleUpTo <= 5 && (auth.isAccountant || auth.isOwner || auth.isSuperAdmin)">
              <div class="more-item" :class="{ active: isOn('/ripoti') }" @click="go('/ripoti'); moreOpen=false">{{ t('nav.reports') }}</div>
            </template>

            <!-- Administration in More -->
            <template v-if="visibleUpTo <= 6 && (auth.isOwner || auth.isAccountant || auth.isSuperAdmin)">
              <div class="more-group" @click.stop="moreOpenSub = moreOpenSub === 'admin' ? null : 'admin'">
                <div class="more-group-toggle" :class="{ 'is-active': isAdminActive }"><CIcon icon="cilSettings" class="me-2" />{{ t('nav.admin') }} <span class="more-arrow">›</span></div>
                <div v-show="moreOpenSub === 'admin'" class="more-sub-menu">
                  <div v-if="auth.isOwner" class="more-sub-item" :class="{ active: isOn('/admin/schools') }" @click="go('/admin/schools'); moreOpen=false">{{ t('nav.schools') }}</div>
                  <div v-if="auth.isOwner" class="more-sub-item" :class="{ active: isOn('/admin/wafanyakazi') }" @click="go('/admin/wafanyakazi'); moreOpen=false">👥 {{ t('nav.staff') }}</div>
                  <div v-if="auth.isOwner && !auth.isSuperAdmin" class="more-sub-item" :class="{ active: isOn('/admin/access') }" @click="go('/admin/access'); moreOpen=false">🔐 {{ t('nav.rolesPermissions') }}</div>
                  <div v-if="auth.isOwner" class="more-sub-divider"></div>
                  <div class="more-sub-item" :class="{ active: isOn('/admin/academic-years') }" @click="go('/admin/academic-years'); moreOpen=false">📅 {{ t('nav.academicYears') }}</div>
                  <div class="more-sub-item" :class="{ active: isOn('/admin/terms') }" @click="go('/admin/terms'); moreOpen=false">🗓️ {{ t('nav.terms') }}</div>
                  <div v-if="auth.isOwner" class="more-sub-item" :class="{ active: isOn('/admin/rollover') }" @click="go('/admin/rollover'); moreOpen=false">{{ t('nav.rollover') }}</div>
                  <div v-if="auth.isOwner" class="more-sub-item" :class="{ active: isOn('/audit') }" @click="go('/audit'); moreOpen=false">{{ t('nav.audit') }}</div>
                  <div v-if="auth.isOwner" class="more-sub-item" :class="{ active: isOn('/admin/branding') }" @click="go('/admin/branding'); moreOpen=false">🎨 {{ t('nav.branding') }}</div>
                  <div v-if="auth.isOwner" class="more-sub-item" :class="{ active: isOn('/admin/session-timeout') }" @click="go('/admin/session-timeout'); moreOpen=false">⏳ {{ t('nav.sessionTimeout') }}</div>
                  <template v-if="auth.isSuperAdmin">
                    <div class="more-sub-divider"></div>
                    <div class="more-sub-item" :class="{ active: isOn('/superadmin/users') }" @click="go('/superadmin/users'); moreOpen=false">👤 {{ t('nav.userManagement') }}</div>
                    <div class="more-sub-item" :class="{ active: isOn('/superadmin/roles') }" @click="go('/superadmin/roles'); moreOpen=false">🔐 {{ t('nav.rolesPermissions') }}</div>
                  </template>
                </div>
              </div>
            </template>

            <!-- Platform Settings in More -->
            <template v-if="visibleUpTo <= 7 && auth.isSuperAdmin">
              <div class="more-group" @click.stop="moreOpenSub = moreOpenSub === 'platform' ? null : 'platform'">
                <div class="more-group-toggle" :class="{ 'is-active': isPlatformActive }"><CIcon icon="cilSettings" class="me-2" />{{ t('nav.platformSettings') }} <span class="more-arrow">›</span></div>
                <div v-show="moreOpenSub === 'platform'" class="more-sub-menu">
                  <div class="more-sub-item" :class="{ active: isOn('/superadmin/subscriptions') }" @click="go('/superadmin/subscriptions'); moreOpen=false">{{ t('ui.appHeader.subscriptions') }}</div>
                  <div class="more-sub-item" :class="{ active: isOn('/superadmin/agreements') }" @click="go('/superadmin/agreements'); moreOpen=false">📝 {{ t('nav.agreements') }}</div>
                  <div class="more-sub-item" :class="{ active: isOn('/superadmin/sms-service') }" @click="go('/superadmin/sms-service'); moreOpen=false">✉️ {{ t('nav.smsService') }}</div>
                  <div class="more-sub-item" :class="{ active: isOn('/superadmin/registration-requests') }" @click="go('/superadmin/registration-requests'); moreOpen=false">📋 {{ t('nav.registrationRequests') }}</div>
                  <div class="more-sub-divider"></div>
                  <div class="more-sub-item" :class="{ active: isOn('/superadmin/company-profile') }" @click="go('/superadmin/company-profile'); moreOpen=false">🏢 {{ t('nav.companyProfile') }}</div>
                </div>
              </div>
            </template>

          </div>
        </div>
      </div>

      <!-- School selector (owner / accountant / superadmin, desktop) -->
      <CDropdown
        v-if="showSchoolSwitcher"
        variant="nav-item"
        placement="bottom-end"
        class="d-none d-md-flex me-1"
      >
        <CDropdownToggle
          :caret="false"
          class="school-switcher-btn d-flex align-items-center gap-2"
        >
          <span class="school-icon">🏫</span>
          <span class="school-name">
            {{ schoolStore.activeSchool?.name ?? t('nav.selectSchool') }}
          </span>
          <svg width="10" height="10" viewBox="0 0 10 10" fill="currentColor" opacity=".6">
            <path d="M1 3l4 4 4-4" stroke="currentColor" stroke-width="1.5" fill="none" stroke-linecap="round"/>
          </svg>
        </CDropdownToggle>
        <CDropdownMenu style="min-width:200px; border-radius:12px; border:none; box-shadow:0 8px 24px rgba(0,0,0,.14); padding:6px;">
          <template v-for="s in schoolStore.schools" :key="s.id">
            <CDropdownItem
              component="button"
              type="button"
              :active="schoolStore.activeSchoolId === s.id"
              class="school-option d-flex align-items-center gap-2"
              @click="switchSchool(s.id)"
            >
              <span style="font-size:.75rem; opacity:.6;">🏫</span>
              <span class="flex-grow-1">{{ s.name }}</span>
              <span v-if="schoolStore.activeSchoolId === s.id" style="color:#007f3e; font-size:.75rem;">✓</span>
            </CDropdownItem>
          </template>
        </CDropdownMenu>
      </CDropdown>

      <!-- Right controls -->
      <CHeaderNav class="header-controls ms-auto d-flex align-items-center gap-2">

        <!-- ShuleAI button (hidden from parents) -->
        <RouterLink
          v-if="!auth.isParent && !auth.isSubjectTeacher"
          to="/ai"
          class="ai-nav-btn nav-link d-flex align-items-center gap-1"
          :title="'ShuleAI — ask anything'"
        >
          <span class="ai-nav-icon">🤖</span>
          <span class="ai-nav-label">AI</span>
        </RouterLink>

        <!-- SMS left (school's own SMS account) -->
        <span v-if="showSmsChip" class="sms-chip" :class="{ low: sms.low }"
              :title="t('nav.smsLeft', { left: sms.remaining.toLocaleString(), sent: sms.sent.toLocaleString() })">
          ✉️ {{ sms.sent.toLocaleString() }}/{{ sms.total.toLocaleString() }}
        </span>

        <!-- Notification Bell -->
        <RouterLink to="/arifa" class="nav-link position-relative px-2" :title="t('nav.notifications')">
          🔔
          <CBadge
            v-if="notifications.unreadCount > 0"
            color="danger"
            class="position-absolute top-0 start-75 translate-middle"
            style="font-size:.65rem; min-width:18px;"
          >
            {{ notifications.unreadCount }}
          </CBadge>
        </RouterLink>

        <!-- Language switcher -->
        <CDropdown variant="nav-item" placement="bottom-end">
          <CDropdownToggle :caret="false" class="d-flex align-items-center gap-1" style="font-size:.85rem; font-weight:600;">
            {{ locale === 'sw' ? '🇹🇿 SW' : '🇬🇧 EN' }}
          </CDropdownToggle>
          <CDropdownMenu style="min-width:140px; border-radius:10px; border:none; box-shadow:0 8px 24px rgba(0,0,0,.12);">
            <CDropdownItem component="button" type="button" :active="locale === 'sw'" @click="switchLang('sw')" class="d-flex align-items-center gap-2">
              🇹🇿 Kiswahili
            </CDropdownItem>
            <CDropdownItem component="button" type="button" :active="locale === 'en'" @click="switchLang('en')" class="d-flex align-items-center gap-2">
              🇬🇧 English
            </CDropdownItem>
          </CDropdownMenu>
        </CDropdown>

        <!-- Dark mode -->
        <CDropdown variant="nav-item" placement="bottom-end">
          <CDropdownToggle :caret="false">
            <CIcon v-if="colorMode === 'dark'"  icon="cilMoon"     size="lg" />
            <CIcon v-else-if="colorMode === 'light'" icon="cilSun" size="lg" />
            <CIcon v-else icon="cilContrast" size="lg" />
          </CDropdownToggle>
          <CDropdownMenu style="border-radius:10px; border:none; box-shadow:0 8px 24px rgba(0,0,0,.12);">
            <CDropdownItem component="button" type="button" :active="colorMode === 'light'" @click="setColorMode('light')" class="d-flex align-items-center">
              <CIcon class="me-2" icon="cilSun" size="lg" /> {{ t('common.themeLight') }}
            </CDropdownItem>
            <CDropdownItem component="button" type="button" :active="colorMode === 'dark'" @click="setColorMode('dark')" class="d-flex align-items-center">
              <CIcon class="me-2" icon="cilMoon" size="lg" /> {{ t('common.themeDark') }}
            </CDropdownItem>
            <CDropdownItem component="button" type="button" :active="colorMode === 'auto'" @click="setColorMode('auto')" class="d-flex align-items-center">
              <CIcon class="me-2" icon="cilContrast" size="lg" /> {{ t('common.themeAuto') }}
            </CDropdownItem>
          </CDropdownMenu>
        </CDropdown>

        <div class="vr mx-1" style="height:24px; opacity:.25;"></div>
        <AppHeaderDropdownAccnt />
      </CHeaderNav>
    </CContainer>
  </CHeader>
</template>

<style scoped>
/* School switcher pill */
.school-switcher-btn {
  background: rgba(0, 127, 62, 0.08);
  border: 1.5px solid rgba(0, 127, 62, 0.2);
  border-radius: 20px;
  padding: 4px 12px;
  font-size: .82rem;
  font-weight: 600;
  color: #007f3e;
  gap: 6px;
  transition: background .15s, border-color .15s;
  cursor: pointer;
}
.school-switcher-btn:hover {
  background: rgba(0, 127, 62, 0.14);
  border-color: rgba(0, 127, 62, 0.4);
}
.school-switcher-btn .school-name {
  max-width: 160px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.school-option {
  border-radius: 8px;
  font-size: .88rem;
  padding: 7px 10px;
}

.navbar-brand:hover { opacity: .85; }

/* Direct RouterLink active (Dashboard, Reports) */
.nav-link.router-link-active {
  color: #007f3e !important;
  font-weight: 700;
}

/* Dropdown toggle active — parent menu is active */
.nav-active {
  color: #007f3e !important;
  font-weight: 700;
  position: relative;
}
.nav-active::after {
  content: '';
  position: absolute;
  bottom: 0;
  left: 50%;
  transform: translateX(-50%);
  width: 60%;
  height: 2px;
  background: #007f3e;
  border-radius: 2px;
}

/* Active item inside dropdown menu */
:deep(.dropdown-item.active),
:deep(.dropdown-item:active) {
  background-color: rgba(0, 127, 62, 0.12) !important;
  color: #007f3e !important;
  font-weight: 600;
}

/* Mobile offcanvas active link */
.btn.router-link-active {
  background-color: rgba(0, 127, 62, 0.1) !important;
  color: #007f3e !important;
  font-weight: 700;
}

@media (max-width: 767px) {
  .btn { min-height: 40px; }
}

/* Phones: keep the whole bar on ONE row. The brand shrinks (and truncates) rather
   than pushing the bell, language, theme and account controls onto a second line. */
@media (max-width: 575.98px) {
  .header-bar { flex-wrap: nowrap !important; gap: 0 !important; padding-left: .4rem !important; padding-right: .4rem !important; }
  .header-burger { margin-right: 0 !important; }
  .header-brand { margin-right: .25rem !important; min-width: 0; flex: 1 1 auto; }
  .header-brand-text { min-width: 0; }
  .header-brand-text span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .header-controls { gap: 0 !important; flex: 0 0 auto; }
  .header-controls :deep(.nav-link),
  .header-controls :deep(.dropdown-toggle) { padding-left: .3rem; padding-right: .3rem; }
  .header-controls .vr { display: none; }
}

/* ── ShuleAI nav button ────────────────────────────────────── */
.ai-nav-btn {
  display: flex;
  align-items: center;
  gap: 4px;
  padding: 5px 10px;
  border-radius: 20px;
  background: rgba(0, 127, 62, 0.1);
  border: 1.5px solid rgba(0, 127, 62, 0.25);
  color: #007f3e !important;
  font-weight: 700;
  font-size: .82rem;
  transition: background .15s, border-color .15s, box-shadow .15s;
  text-decoration: none;
}
.ai-nav-btn:hover,
.ai-nav-btn.router-link-active {
  background: rgba(0, 127, 62, 0.18);
  border-color: rgba(0, 127, 62, 0.5);
  box-shadow: 0 0 0 3px rgba(0, 127, 62, 0.12);
}
.ai-nav-icon { font-size: 1.1rem; line-height: 1; }
.ai-nav-label { font-size: .82rem; font-weight: 700; }

/* ── Desktop nav container ─────────────────────────────────── */
.desktop-nav {
  min-width: 0;
  overflow: visible;
  flex: 1 1 0;
}
.nav-item-wrap { flex-shrink: 0; }

/* Dropdown menu shared style */
:deep(.nav-dropdown-menu) {
  min-width: 220px;
  border-radius: 12px !important;
  border: none !important;
  box-shadow: 0 8px 24px rgba(0,0,0,.12) !important;
  max-height: calc(100vh - 80px);
  overflow-y: auto;
}

/* ── More ▾ button & dropdown ─────────────────────────────── */
.nav-more-wrap { position: relative; }

.nav-more-btn {
  display: flex;
  align-items: center;
  cursor: pointer;
  font-size: .9rem;
  font-weight: 600;
  padding: 6px 10px;
  border-radius: 6px;
  color: var(--cui-body-color);
  user-select: none;
  white-space: nowrap;
  transition: background .15s;
}
.nav-more-btn:hover { background: rgba(0,127,62,.08); color: #007f3e; }

.nav-more-dropdown {
  position: absolute;
  top: calc(100% + 6px);
  left: 0;
  min-width: 210px;
  background: var(--cui-body-bg, #fff);
  border-radius: 12px;
  box-shadow: 0 8px 28px rgba(0,0,0,.14);
  padding: 6px 0;
  z-index: 1060;
}

/* Plain item (no children) */
.more-item {
  padding: 8px 16px;
  font-size: .88rem;
  cursor: pointer;
  border-radius: 0;
  transition: background .12s;
}
.more-item:hover { background: rgba(0,127,62,.08); color: #007f3e; }

/* Group item (has sub-menu) */
.more-group { position: relative; }

.more-group-toggle {
  display: flex;
  align-items: center;
  padding: 8px 16px;
  font-size: .88rem;
  cursor: pointer;
  transition: background .12s;
}
.more-group-toggle:hover { background: rgba(0,127,62,.08); color: #007f3e; }
.more-arrow { margin-left: auto; font-size: 1rem; opacity: .6; }

/* Sub-menu flies out to the right */
.more-sub-menu {
  position: absolute;
  top: 0;
  left: 100%;
  min-width: 210px;
  background: var(--cui-body-bg, #fff);
  border-radius: 12px;
  box-shadow: 0 8px 28px rgba(0,0,0,.14);
  padding: 6px 0;
  z-index: 1070;
  max-height: calc(100vh - 80px);
  overflow-y: auto;
}

.more-sub-item {
  padding: 8px 16px;
  font-size: .87rem;
  cursor: pointer;
  transition: background .12s;
}
.more-sub-item:hover { background: rgba(0,127,62,.08); color: #007f3e; }
.more-sub-item.active, .more-item.active { background: rgba(0,127,62,.12); color: #007f3e; font-weight: 700; box-shadow: inset 3px 0 0 #007f3e; }
.more-group-toggle.is-active { color: #007f3e; font-weight: 700; }

.more-sub-divider {
  height: 1px;
  background: rgba(0,0,0,.08);
  margin: 4px 10px;
}

/* Very small phones (320px): make room so the brand name is not cut off. */
@media (max-width: 359.98px) {
  .header-brand img,
  .header-brand svg { height: 30px !important; width: 30px !important; margin-right: 6px !important; }
  .header-brand-text span:first-child { font-size: .95rem !important; }
  .header-brand-text span:nth-child(2) { display: none; }
  .header-controls :deep(.dropdown-toggle) { font-size: .75rem !important; }
}
.sms-chip { display: inline-flex; align-items: center; gap: .2rem; padding: .15rem .55rem; border-radius: 999px; background: #f0fdf4; color: #15803d; font-size: .75rem; font-weight: 700; white-space: nowrap; font-variant-numeric: tabular-nums; cursor: default; }
.sms-chip.low { background: #fee2e2; color: #b91c1c; }
</style>
