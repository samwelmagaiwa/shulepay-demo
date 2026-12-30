<script setup>
import { ref, computed, watch, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import api from '@/services/api'

const { t } = useI18n()
const router = useRouter()

// ── Schools list ─────────────────────────────────────────────────────────────
const schools = ref([])
const loading = ref(false)
const error = ref('')
const search = ref('')
const filterStatus = ref('')

// ── Pricing tiers ─────────────────────────────────────────────────────────────
const showPricing = ref(false)
const planPrices = ref({})     // { basic: { id, price_per_student, currency }, ... }
const loadingTiers = ref(false)
const activePricingPlan = ref('basic')
const editingPlan = ref(null)
const savingPlan = ref(null)
const editPrices = ref({ basic: '', pro: '', enterprise: '' })
const tierError = ref('')

// ── Activate modal ────────────────────────────────────────────────────────────
const showActivate = ref(false)
const activateTarget = ref(null)
const activating = ref(false)
const activateError = ref('')
const activateForm = ref({ months: 3, amount: '', reference: '', plan: 'basic', skipAgreement: false })
const activateStudentCount = ref(null)
const loadingStudentCount = ref(false)
const calculatedPrice = ref(null)   // result from /calculate endpoint
const calculatingPrice = ref(false)

// ── Other modals ──────────────────────────────────────────────────────────────
const showSuspend = ref(false)
const suspendTarget = ref(null)
const suspending = ref(false)

const showUnsuspend = ref(false)
const unsuspendTarget = ref(null)
const unsuspending = ref(false)

// ── Floating menu ─────────────────────────────────────────────────────────────
const openMenu = ref(null)
const menuPos = ref({ top: 0, left: 0 })

// ─────────────────────────────────────────────────────────────────────────────

function toggleMenu(id, event) {
  if (openMenu.value === id) { openMenu.value = null; return }
  const rect = event.currentTarget.getBoundingClientRect()
  menuPos.value = { top: rect.bottom + 4, left: rect.right - 180 }
  openMenu.value = id
}
function closeMenu() { openMenu.value = null }

async function load() {
  loading.value = true
  error.value = ''
  try {
    const res = await api.get('/superadmin/subscriptions')
    schools.value = res.data.data
  } catch (e) {
    error.value = e.response?.data?.message || t('subscriptions.loadErr')
  } finally {
    loading.value = false
  }
}

onMounted(() => { load() })

const filtered = computed(() =>
  schools.value.filter(s => {
    const matchSearch = !search.value || s.name.toLowerCase().includes(search.value.toLowerCase())
    const subStatus = resolveStatus(s)
    const matchFilter = !filterStatus.value || subStatus === filterStatus.value
    return matchSearch && matchFilter
  })
)

// ── Status helpers ─────────────────────────────────────────────────────────────
function resolveStatus(school) {
  const sub = school.subscription
  if (!sub) return 'none'
  if (!sub.is_active) {
    if (sub.status === 'suspended') return 'suspended'
    if (sub.status === 'trial') return 'trial_expired'
    return 'expired'
  }
  return sub.status
}

function statusLabel(school) {
  const map = {
    none: t('subscriptions.statuses.none'),
    trial: t('subscriptions.statuses.trial'),
    trial_expired: t('subscriptions.statuses.trial_expired'),
    active: t('subscriptions.statuses.active'),
    grace: t('subscriptions.statuses.grace'),
    expired: t('subscriptions.statuses.expired'),
    suspended: t('subscriptions.statuses.suspended'),
  }
  return map[resolveStatus(school)] || resolveStatus(school)
}

function statusClass(school) {
  const map = {
    active: 'badge-active', trial: 'badge-trial', grace: 'badge-grace',
    expired: 'badge-expired', trial_expired: 'badge-expired',
    suspended: 'badge-suspended', none: 'badge-none',
  }
  return map[resolveStatus(school)] || 'badge-none'
}

function expiryDate(school) {
  const sub = school.subscription
  if (!sub) return '—'
  if (sub.status === 'trial') return sub.trial_ends_at ? fmtDate(sub.trial_ends_at) : '—'
  return sub.expires_at ? fmtDate(sub.expires_at) : '—'
}

function fmtDate(d) {
  if (!d) return '—'
  return new Date(d).toLocaleDateString('sw-TZ', { day: '2-digit', month: 'short', year: 'numeric' })
}

function fmtAmount(cents) {
  if (!cents) return '—'
  return 'TZS ' + (cents / 100).toLocaleString('en-TZ')
}

// ── Pricing tiers ──────────────────────────────────────────────────────────────
async function openPricingModal() {
  showPricing.value = true
  loadingTiers.value = true
  tierError.value = ''
  try {
    const res = await api.get('/superadmin/pricing-tiers')
    const raw = res.data.data
    // Normalize: backend may return { plan: tier } or { plan: [tier] } (old format)
    const normalize = (v) => Array.isArray(v) ? (v[0] ?? null) : (v ?? null)
    planPrices.value = {
      basic: normalize(raw.basic),
      pro: normalize(raw.pro),
      enterprise: normalize(raw.enterprise),
    }
    editPrices.value = {
      basic: planPrices.value.basic?.price_per_student ?? '',
      pro: planPrices.value.pro?.price_per_student ?? '',
      enterprise: planPrices.value.enterprise?.price_per_student ?? '',
    }
  } catch {
    tierError.value = t('subscriptions.pricing.loadErr')
  } finally {
    loadingTiers.value = false
  }
}

function closePricingModal() {
  showPricing.value = false
  editingPlan.value = null
  tierError.value = ''
}

async function savePlanPrice(plan) {
  const price = parseFloat(editPrices.value[plan])
  if (!price || price <= 0) { tierError.value = t('ui.schoolSubscriptionsView.enterAValidPrice'); return }
  savingPlan.value = plan
  tierError.value = ''
  try {
    const res = await api.put(`/superadmin/pricing-plans/${plan}`, {
      price_per_student_cents: Math.round(price * 100),
    })
    planPrices.value[plan] = res.data.data
  } catch (e) {
    tierError.value = e.response?.data?.message || t('subscriptions.pricing.saveErr')
  } finally {
    savingPlan.value = null
  }
}

// ── Activate modal ─────────────────────────────────────────────────────────────
async function openActivate(school) {
  activateTarget.value = school
  activateForm.value = { months: 3, amount: '', reference: '', plan: 'basic', skipAgreement: false }
  activateError.value = ''
  activateStudentCount.value = null
  calculatedPrice.value = null
  loadingStudentCount.value = true
  showActivate.value = true

  try {
    const r = await api.get(`/superadmin/schools/${school.id}/student-count`)
    activateStudentCount.value = r.data.count
  } catch {
    activateStudentCount.value = null
  } finally {
    loadingStudentCount.value = false
  }

  // Auto-calculate on open
  await recalculate()
}

function closeActivate() {
  showActivate.value = false
  activateTarget.value = null
  calculatedPrice.value = null
}

// Watch plan and months changes to re-calculate
watch(() => [activateForm.value.plan, activateForm.value.months], () => {
  if (showActivate.value) recalculate()
})

let calcDebounce = null
async function recalculate() {
  if (!activateTarget.value) return
  clearTimeout(calcDebounce)
  calcDebounce = setTimeout(async () => {
    calculatingPrice.value = true
    calculatedPrice.value = null
    try {
      const res = await api.post(`/superadmin/schools/${activateTarget.value.id}/subscription/calculate`, {
        plan: activateForm.value.plan,
        months: activateForm.value.months,
      })
      calculatedPrice.value = res.data.data
      // Auto-fill amount if empty or previously auto-filled
      if (calculatedPrice.value?.amount_cents) {
        activateForm.value.amount = (calculatedPrice.value.amount_cents / 100).toFixed(0)
      }
    } catch {
      // no tier configured — amount stays manual
    } finally {
      calculatingPrice.value = false
    }
  }, 300)
}

const pricingBreakdown = computed(() => {
  const p = calculatedPrice.value
  if (!p?.amount_cents) return ''
  const rate = (p.price_per_student / 100).toLocaleString('en-TZ')
  const total = (p.amount_cents / 100).toLocaleString('en-TZ')
  const students = p.student_count.toLocaleString('en-TZ')
  return t('subscriptions.pricing.breakdownFormula', {
    students,
    currency: p.currency,
    rate,
    months: p.months,
    total,
  })
})

const activateSummary = computed(() => {
  const amt = parseFloat(activateForm.value.amount) || 0
  return amt > 0 ? `TZS ${amt.toLocaleString('en-TZ')}` : '—'
})

async function confirmActivate() {
  activateError.value = ''
  if (!activateForm.value.reference.trim()) { activateError.value = t('subscriptions.activate.referenceRequired'); return }
  if (!activateForm.value.amount || parseFloat(activateForm.value.amount) <= 0) { activateError.value = t('subscriptions.activate.amountRequired'); return }
  activating.value = true
  try {
    await api.post(`/superadmin/schools/${activateTarget.value.id}/subscription/activate`, {
      months: activateForm.value.months,
      amount_cents: Math.round(parseFloat(activateForm.value.amount) * 100),
      reference: activateForm.value.reference,
      plan: activateForm.value.plan,
      skip_agreement: activateForm.value.skipAgreement,
    })
    closeActivate()
    await load()
  } catch (e) {
    activateError.value = e.response?.data?.message || t('subscriptions.loadErr')
  } finally {
    activating.value = false
  }
}

// ── Suspend / Unsuspend ────────────────────────────────────────────────────────
function openSuspend(school) { suspendTarget.value = school; showSuspend.value = true }
function closeSuspend() { showSuspend.value = false; suspendTarget.value = null }

async function confirmSuspend() {
  suspending.value = true
  try {
    await api.post(`/superadmin/schools/${suspendTarget.value.id}/subscription/suspend`)
    closeSuspend(); await load()
  } catch { closeSuspend() } finally { suspending.value = false }
}

function openUnsuspend(school) { unsuspendTarget.value = school; showUnsuspend.value = true }
function closeUnsuspend() { showUnsuspend.value = false; unsuspendTarget.value = null }

async function confirmUnsuspend() {
  unsuspending.value = true
  try {
    await api.post(`/superadmin/schools/${unsuspendTarget.value.id}/subscription/unsuspend`)
    closeUnsuspend(); await load()
  } catch { closeUnsuspend() } finally { unsuspending.value = false }
}

// ── Helpers ────────────────────────────────────────────────────────────────────
function planColor(plan) {
  return { basic: '#2563eb', pro: '#7c3aed', enterprise: '#b45309' }[plan] ?? '#6b7280'
}
function tierRange(tier) {
  if (!tier.max_students) return `${tier.min_students.toLocaleString()}+`
  return `${tier.min_students.toLocaleString()} – ${tier.max_students.toLocaleString()}`
}
</script>

<template>
  <div class="sp-page">
    <!-- Toolbar -->
    <div class="toolbar">
      <div class="toolbar-left">
        <div class="search-wrap">
          <svg class="search-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8">
            <circle cx="8.5" cy="8.5" r="5.5"/><path d="M15 15l-3-3"/>
          </svg>
          <input v-model="search" :placeholder="t('subscriptions.searchPlaceholder')" class="search-input" />
        </div>
        <select v-model="filterStatus" class="filter-select">
          <option value="">{{ t('subscriptions.allStatuses') }}</option>
          <option value="active">{{ t('subscriptions.statuses.active') }}</option>
          <option value="trial">{{ t('subscriptions.statuses.trial') }}</option>
          <option value="expired">{{ t('subscriptions.statuses.expired') }}</option>
          <option value="trial_expired">{{ t('subscriptions.statuses.trial_expired') }}</option>
          <option value="suspended">{{ t('subscriptions.statuses.suspended') }}</option>
          <option value="none">{{ t('subscriptions.statuses.none') }}</option>
        </select>
      </div>
      <button class="btn-pricing" @click="openPricingModal">
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14"><path d="M10 2a8 8 0 1 0 0 16A8 8 0 0 0 10 2zm0 4v4l3 2"/></svg>
        {{ t('subscriptions.pricing.btnLabel') }}
      </button>
      <button class="btn-refresh" @click="load" :disabled="loading">
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14">
          <path d="M4 4a8 8 0 1 1 0 12M4 4v4h4"/>
        </svg>
        {{ loading ? '…' : t('subscriptions.refresh') }}
      </button>
    </div>

    <p v-if="error" class="error-msg">{{ error }}</p>

    <!-- Stats row -->
    <div class="stat-row">
      <div class="stat-card">
        <span class="stat-num">{{ schools.length }}</span>
        <span class="stat-label">{{ t('subscriptions.stats.total') }}</span>
      </div>
      <div class="stat-card stat-card--green">
        <span class="stat-num">{{ schools.filter(s => resolveStatus(s) === 'active').length }}</span>
        <span class="stat-label">{{ t('subscriptions.stats.active') }}</span>
      </div>
      <div class="stat-card stat-card--blue">
        <span class="stat-num">{{ schools.filter(s => resolveStatus(s) === 'trial').length }}</span>
        <span class="stat-label">{{ t('subscriptions.stats.trial') }}</span>
      </div>
      <div class="stat-card stat-card--red">
        <span class="stat-num">{{ schools.filter(s => ['expired','trial_expired','suspended','none'].includes(resolveStatus(s))).length }}</span>
        <span class="stat-label">{{ t('subscriptions.stats.expired') }}</span>
      </div>
    </div>

    <!-- Table -->
    <div class="table-card">
      <table>
        <thead>
          <tr>
            <th>{{ t('subscriptions.columns.school').toUpperCase() }}</th>
            <th>{{ t('subscriptions.columns.status').toUpperCase() }}</th>
            <th>{{ t('subscriptions.columns.plan').toUpperCase() }}</th>
            <th>{{ t('subscriptions.columns.expires').toUpperCase() }}</th>
            <th>{{ t('subscriptions.columns.lastPay').toUpperCase() }}</th>
            <th>{{ t('subscriptions.columns.reference').toUpperCase() }}</th>
            <th>{{ t('subscriptions.columns.actions').toUpperCase() }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="loading">
            <td colspan="7" class="empty-row"><span class="spinner"/>{{ t('exams.loading') }}</td>
          </tr>
          <tr v-else-if="filtered.length === 0">
            <td colspan="7" class="empty-row">{{ t('subscriptions.empty') }}</td>
          </tr>
          <tr v-for="school in filtered" :key="school.id" class="data-row">
            <td>
              <div class="school-name">{{ school.name }}</div>
              <div class="school-slug">{{ school.slug }}.shulepay.nexoryatech.com</div>
            </td>
            <td><span :class="['badge', statusClass(school)]">{{ statusLabel(school) }}</span></td>
            <td class="plan-cell">{{ school.subscription?.plan ?? '—' }}</td>
            <td>{{ expiryDate(school) }}</td>
            <td>{{ fmtAmount(school.subscription?.amount_cents) }}</td>
            <td class="ref-cell">{{ school.subscription?.payment_reference ?? '—' }}</td>
            <td>
              <button class="dots-btn" @click.stop="toggleMenu(school.id, $event)">
                <svg viewBox="0 0 20 20" fill="currentColor" width="18" height="18">
                  <circle cx="10" cy="4" r="1.5"/><circle cx="10" cy="10" r="1.5"/><circle cx="10" cy="16" r="1.5"/>
                </svg>
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- Floating dropdown -->
    <Teleport to="body">
      <div v-if="openMenu !== null" class="menu-backdrop" @click="closeMenu" />
      <div v-if="openMenu !== null" class="floating-menu" :style="{ top: menuPos.top + 'px', left: menuPos.left + 'px' }">
        <template v-for="school in filtered" :key="school.id">
          <template v-if="openMenu === school.id">
            <button class="menu-item menu-item--activate" @click.stop="openActivate(school); closeMenu()">
              <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14"><path d="M10 3v14M3 10h14"/></svg>
              {{ resolveStatus(school) === 'active' ? t('subscriptions.actions.extend') : t('subscriptions.actions.activate') }}
            </button>
            <button v-if="resolveStatus(school) !== 'suspended' && school.subscription" class="menu-item menu-item--suspend" @click.stop="openSuspend(school); closeMenu()">
              <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14"><rect x="5" y="3" width="3" height="14" rx="1"/><rect x="12" y="3" width="3" height="14" rx="1"/></svg>
              {{ t('subscriptions.actions.suspend') }}
            </button>
            <button v-if="resolveStatus(school) === 'suspended'" class="menu-item menu-item--unsuspend" @click.stop="openUnsuspend(school); closeMenu()">
              <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14"><polygon points="5,3 15,10 5,17"/></svg>
              {{ t('subscriptions.actions.unsuspend') }}
            </button>
            <button class="menu-item" @click.stop="router.push({ name: 'SchoolHistory', params: { id: school.id } }); closeMenu()">
              <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14"><circle cx="10" cy="10" r="7"/><path d="M10 6v4l3 2"/></svg>
              {{ t('ui.schoolSubscriptionsView.viewHistory') }}
            </button>
          </template>
        </template>
      </div>
    </Teleport>

    <!-- ── Activate / Extend Modal ── -->
    <Teleport to="body">
      <div v-if="showActivate" class="sp-modal-overlay" @click.self="closeActivate">
        <div class="sp-modal">
          <div class="sp-modal-header">
            <h3>{{ resolveStatus(activateTarget) === 'active' ? t('subscriptions.actions.extend') : t('subscriptions.actions.activate') }}</h3>
            <button class="sp-modal-close" @click="closeActivate">✕</button>
          </div>
          <div class="sp-modal-school-row">
            <span class="sp-modal-school">{{ activateTarget?.name?.toUpperCase() }}</span>
            <span class="student-count-badge">
              <svg viewBox="0 0 20 20" fill="currentColor" width="13" height="13"><path d="M13 6a3 3 0 1 1-6 0 3 3 0 0 1 6 0zm5 8c0 1-1 1-1 1H3s-1 0-1-1 1-4 8-4 8 3 8 4z"/></svg>
              <span v-if="loadingStudentCount">…</span>
              <span v-else-if="activateStudentCount !== null">{{ activateStudentCount.toLocaleString() }} {{ t('nav.students') }}</span>
            </span>
          </div>

          <div class="form-row">
            <div class="form-group">
              <label>{{ t('subscriptions.activate.months') }}</label>
              <select v-model="activateForm.months">
                <option v-for="m in [1,2,3,6,12]" :key="m" :value="m">{{ m }}</option>
              </select>
            </div>
            <div class="form-group">
              <label>{{ t('subscriptions.activate.plan') }}</label>
              <select v-model="activateForm.plan">
                <option value="basic">{{ t('subscriptions.pricing.plans.basic') }}</option>
                <option value="pro">{{ t('subscriptions.pricing.plans.pro') }}</option>
                <option value="enterprise">{{ t('subscriptions.pricing.plans.enterprise') }}</option>
              </select>
            </div>
          </div>

          <!-- Pricing breakdown card -->
          <div v-if="calculatingPrice" class="price-calc-box price-calc-box--loading">
            <span class="spinner spinner--sm"/> {{ t('subscriptions.pricing.calcLoading') }}
          </div>
          <div v-else-if="calculatedPrice?.amount_cents" class="price-calc-box">
            <div class="price-calc-tier">
              <span class="tier-badge" :style="{ '--tc': planColor(activateForm.plan) }">{{ calculatedPrice.tier_label }}</span>
              <span class="tier-rate">{{ calculatedPrice.currency }} {{ (calculatedPrice.price_per_student / 100).toLocaleString() }}/{{ t('subscriptions.pricing.perStudentMonth') }}</span>
            </div>
            <div class="price-calc-formula">{{ pricingBreakdown }}</div>
          </div>
          <div v-else-if="!calculatingPrice && activateStudentCount !== null" class="price-calc-box price-calc-box--warn">
            <svg viewBox="0 0 20 20" fill="currentColor" width="14" height="14" class="warn-icon"><path d="M10 2a8 8 0 1 0 0 16A8 8 0 0 0 10 2zm0 4v5m0 2v1"/></svg>
            {{ t('subscriptions.pricing.noTier') }}
          </div>

          <div class="form-group">
            <label>{{ t('subscriptions.activate.amount') }}</label>
            <input v-model="activateForm.amount" type="number" min="0" placeholder="e.g. 196000" />
            <span v-if="activateForm.amount" class="amount-preview">{{ activateSummary }}</span>
          </div>

          <div class="form-group">
            <label>{{ t('subscriptions.activate.reference') }}</label>
            <input v-model="activateForm.reference" :placeholder="t('ui.schoolSubscriptionsView.eGMPesaQwe1234abc')" />
          </div>

          <div class="agr-row" :class="activateTarget?.agreement_status">
            <span>📝 {{ t('agreements.badge.' + (activateTarget?.agreement_status || 'none')) }}</span>
            <label v-if="!['accepted', 'active'].includes(activateTarget?.agreement_status)">
              <input v-model="activateForm.skipAgreement" type="checkbox" /> {{ t('agreements.skip') }}
            </label>
          </div>

          <p v-if="activateError" class="error-msg">{{ activateError }}</p>

          <div class="sp-modal-actions">
            <button class="btn-cancel" @click="closeActivate">{{ t('subscriptions.suspend.cancel') }}</button>
            <button class="btn-confirm" @click="confirmActivate" :disabled="activating">
              {{ activating ? t('subscriptions.activate.confirming') : t('subscriptions.activate.confirm') }}
            </button>
          </div>
        </div>
      </div>
    </Teleport>

    <!-- ── Pricing Tiers Management Modal ── -->
    <Teleport to="body">
      <div v-if="showPricing" class="sp-modal-overlay" @click.self="closePricingModal">
        <div class="sp-modal sp-modal--lg">
          <div class="sp-modal-header">
            <h3>{{ t('subscriptions.pricing.modalTitle') }}</h3>
            <button class="sp-modal-close" @click="closePricingModal">✕</button>
          </div>

          <!-- Plan tabs -->
          <div class="plan-tabs">
            <button
              v-for="plan in ['basic','pro','enterprise']" :key="plan"
              :class="['plan-tab', { 'plan-tab--active': activePricingPlan === plan }]"
              :style="activePricingPlan === plan ? { '--tc': planColor(plan) } : {}"
              @click="activePricingPlan = plan; editingPlan = null"
            >
              {{ t(`subscriptions.pricing.plans.${plan}`) }}
            </button>
          </div>

          <div v-if="loadingTiers" class="pricing-loading"><span class="spinner"/> {{ t('subscriptions.pricing.calcLoading') }}</div>
          <div v-else>
            <table class="tier-table">
              <thead>
                <tr>
                  <th style="width:34%">{{ t('subscriptions.pricing.columns.price') }}</th>
                  <th style="width:16%">{{ t('subscriptions.pricing.columns.currency') }}</th>
                  <th style="width:26%">{{ t('subscriptions.pricing.columns.label') }}</th>
                  <th style="width:24%">ACTION</th>
                </tr>
              </thead>
              <tbody>
                <!-- No price yet: show inline create row -->
                <tr v-if="!planPrices[activePricingPlan]?.price_per_student" class="tier-edit-row">
                  <td><input v-model="editPrices[activePricingPlan]" type="number" min="1" step="1" class="tier-input" placeholder="e.g. 150" /></td>
                  <td><span class="currency-badge">TZS</span></td>
                  <td><span class="tier-label-cell">{{ activePricingPlan.charAt(0).toUpperCase() + activePricingPlan.slice(1) }}</span></td>
                  <td class="tier-actions tier-actions--edit">
                    <button class="btn-tier-save" @click="savePlanPrice(activePricingPlan)" :disabled="savingPlan === activePricingPlan">
                      <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
                      {{ savingPlan === activePricingPlan ? t('subscriptions.pricing.saving') : t('subscriptions.pricing.save') }}
                    </button>
                  </td>
                </tr>
                <template v-else>
                  <!-- Edit row -->
                  <tr v-if="editingPlan === activePricingPlan" class="tier-edit-row">
                    <td><input v-model="editPrices[activePricingPlan]" type="number" min="1" step="1" class="tier-input" /></td>
                    <td><span class="currency-badge">{{ planPrices[activePricingPlan].currency }}</span></td>
                    <td><span class="tier-label-cell">{{ planPrices[activePricingPlan].label }}</span></td>
                    <td class="tier-actions tier-actions--edit">
                      <button class="btn-tier-save" @click="savePlanPrice(activePricingPlan); editingPlan = null" :disabled="savingPlan === activePricingPlan">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
                        {{ savingPlan === activePricingPlan ? t('subscriptions.pricing.saving') : t('subscriptions.pricing.save') }}
                      </button>
                      <button class="btn-tier-cancel" @click="editingPlan = null">{{ t('ui.schoolSubscriptionsView.cancel') }}</button>
                    </td>
                  </tr>
                  <!-- Display row -->
                  <tr v-else class="tier-row">
                    <td class="tier-price">{{ planPrices[activePricingPlan].currency }} {{ planPrices[activePricingPlan].price_per_student.toLocaleString('en-TZ', { minimumFractionDigits: 2 }) }}</td>
                    <td><span class="currency-badge">{{ planPrices[activePricingPlan].currency }}</span></td>
                    <td class="tier-label-cell">{{ planPrices[activePricingPlan].label ?? '—' }}</td>
                    <td class="tier-actions">
                      <button class="btn-tier-edit" @click="editingPlan = activePricingPlan; editPrices[activePricingPlan] = planPrices[activePricingPlan].price_per_student">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                        {{ t('common.edit') }}
                      </button>
                    </td>
                  </tr>
                </template>
              </tbody>
            </table>
          </div>

          <p v-if="tierError" class="error-msg">{{ tierError }}</p>

          <div class="sp-modal-actions">
            <button class="btn-confirm" @click="closePricingModal">{{ t('subscriptions.pricing.done') }}</button>
          </div>
        </div>
      </div>
    </Teleport>

    <!-- Suspend Confirm -->
    <Teleport to="body">
      <div v-if="showSuspend" class="sp-modal-overlay" @click.self="closeSuspend">
        <div class="sp-modal sp-modal--sm">
          <div class="sp-modal-header">
            <h3>{{ t('subscriptions.suspend.title') }}</h3>
            <button class="sp-modal-close" @click="closeSuspend">✕</button>
          </div>
          <p class="suspend-warning">{{ t('subscriptions.suspend.warning', { school: suspendTarget?.name }) }}</p>
          <div class="sp-modal-actions">
            <button class="btn-cancel" @click="closeSuspend">{{ t('subscriptions.suspend.cancel') }}</button>
            <button class="btn-danger" @click="confirmSuspend" :disabled="suspending">
              {{ suspending ? t('subscriptions.suspend.confirming') : t('subscriptions.suspend.confirm') }}
            </button>
          </div>
        </div>
      </div>
    </Teleport>

    <!-- Unsuspend Confirm -->
    <Teleport to="body">
      <div v-if="showUnsuspend" class="sp-modal-overlay" @click.self="closeUnsuspend">
        <div class="sp-modal sp-modal--sm">
          <div class="sp-modal-header">
            <h3>{{ t('subscriptions.unsuspend.title') }}</h3>
            <button class="sp-modal-close" @click="closeUnsuspend">✕</button>
          </div>
          <p class="sp-modal-school">{{ t('subscriptions.unsuspend.warning', { school: unsuspendTarget?.name }) }}</p>
          <div class="sp-modal-actions">
            <button class="btn-cancel" @click="closeUnsuspend">{{ t('subscriptions.unsuspend.cancel') }}</button>
            <button class="btn-confirm" @click="confirmUnsuspend" :disabled="unsuspending">
              {{ unsuspending ? t('subscriptions.unsuspend.confirming') : t('subscriptions.unsuspend.confirm') }}
            </button>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>

<style scoped>
/* ── Page ── */
.sp-page { padding: 1.25rem 1.5rem; background: var(--cui-body-bg, #f8f9fa); min-height: 100%; }

/* ── Toolbar ── */
.toolbar { display: flex; align-items: center; gap: 0.75rem; margin-bottom: 1.25rem; flex-wrap: wrap; }
.toolbar-left { display: flex; align-items: center; gap: 0.75rem; flex: 1; flex-wrap: wrap; }
.search-wrap { position: relative; flex: 1; min-width: 200px; }
.search-icon { position: absolute; left: 0.65rem; top: 50%; transform: translateY(-50%); width: 16px; height: 16px; color: #9ca3af; pointer-events: none; }
.search-input { width: 100%; padding: 0.5rem 0.75rem 0.5rem 2.1rem; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.875rem; background: #fff; color: #111827; outline: none; box-sizing: border-box; }
.search-input:focus { border-color: #007f3e; box-shadow: 0 0 0 3px rgba(0,127,62,.1); }
.filter-select { padding: 0.5rem 0.75rem; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.875rem; background: #fff; color: #111827; outline: none; cursor: pointer; }
.filter-select:focus { border-color: #007f3e; }
.btn-refresh { display: inline-flex; align-items: center; gap: 0.4rem; padding: 0.5rem 1rem; border: 1px solid #d1d5db; border-radius: 8px; background: #fff; color: #374151; font-size: 0.875rem; cursor: pointer; white-space: nowrap; transition: border-color 0.15s; }
.btn-refresh:hover { border-color: #007f3e; color: #007f3e; }
.btn-refresh:disabled { opacity: 0.5; cursor: not-allowed; }
.btn-pricing { display: inline-flex; align-items: center; gap: 0.4rem; padding: 0.5rem 1rem; border: 1px solid #7c3aed; border-radius: 8px; background: #f5f3ff; color: #7c3aed; font-size: 0.875rem; font-weight: 600; cursor: pointer; white-space: nowrap; transition: background 0.15s; }
.btn-pricing:hover { background: #ede9fe; }

/* ── Stats ── */
.stat-row { display: flex; gap: 1rem; margin-bottom: 1.25rem; flex-wrap: wrap; }
.stat-card { flex: 1; min-width: 120px; background: #fff; border: 1px solid #e5e7eb; border-radius: 10px; padding: 1rem 1.25rem; display: flex; flex-direction: column; gap: 0.25rem; border-left: 4px solid #d1d5db; }
.stat-card--green { border-left-color: #007f3e; }
.stat-card--blue  { border-left-color: #2563eb; }
.stat-card--red   { border-left-color: #dc2626; }
.stat-num { font-size: 1.5rem; font-weight: 700; color: #111827; line-height: 1; }
.stat-label { font-size: 0.72rem; color: #6b7280; text-transform: uppercase; letter-spacing: 0.05em; font-weight: 600; }

/* ── Table card ── */
.table-card { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden; overflow-x: auto; }
table { width: 100%; border-collapse: collapse; font-size: 0.875rem; }
thead th { text-align: left; padding: 0.7rem 1rem; background: #f9fafb; color: #6b7280; font-weight: 700; font-size: 0.72rem; text-transform: uppercase; letter-spacing: 0.06em; border-bottom: 1px solid #e5e7eb; white-space: nowrap; }
.data-row { border-bottom: 1px solid #f3f4f6; transition: background 0.1s; }
.data-row:last-child { border-bottom: none; }
.data-row:hover { background: #f9fafb; }
tbody td { padding: 0.75rem 1rem; color: #374151; vertical-align: middle; }
.school-name { font-weight: 600; color: #111827; }
.school-slug { font-size: 0.72rem; color: #9ca3af; margin-top: 0.15rem; }
.plan-cell { text-transform: capitalize; }
.ref-cell { font-family: monospace; font-size: 0.8rem; color: #6b7280; }
.empty-row { text-align: center; padding: 3rem 1rem; color: #9ca3af; }

/* ── Badges ── */
.badge { display: inline-block; padding: 0.2rem 0.6rem; border-radius: 999px; font-size: 0.72rem; font-weight: 700; white-space: nowrap; letter-spacing: 0.02em; }
.badge-active    { background: #dcfce7; color: #15803d; }
.badge-trial     { background: #dbeafe; color: #1d4ed8; }
.badge-grace     { background: #fef9c3; color: #a16207; }
.badge-expired   { background: #fee2e2; color: #dc2626; }
.badge-suspended { background: #ede9fe; color: #7c3aed; }
.badge-none      { background: #f3f4f6; color: #6b7280; }
.agr-row { display: grid; gap: .4rem; margin: .8rem 0; padding: .6rem .8rem; border-radius: 10px; background: #f3f4f6; font-size: .85rem; }
.agr-row.accepted, .agr-row.active { background: #dcfce7; color: #166534; }
.agr-row.submitted { background: #fef9c3; color: #854d0e; }
.agr-row.rejected { background: #fee2e2; color: #991b1b; }
.agr-row label { display: flex; gap: .5rem; align-items: flex-start; cursor: pointer; font-size: .8rem; }

/* ── Spinner ── */
.spinner { display: inline-block; width: 16px; height: 16px; border: 2px solid #e5e7eb; border-top-color: #007f3e; border-radius: 50%; animation: spin 0.8s linear infinite; }
.spinner--sm { width: 12px; height: 12px; }
@keyframes spin { to { transform: rotate(360deg); } }

/* ── Dots button ── */
.dots-btn { background: none; border: 1px solid #e5e7eb; border-radius: 6px; padding: 0.3rem 0.45rem; cursor: pointer; color: #6b7280; display: flex; align-items: center; transition: background 0.1s, border-color 0.1s; }
.dots-btn:hover { background: #f3f4f6; border-color: #d1d5db; color: #374151; }

/* ── Floating menu ── */
.menu-backdrop { position: fixed; inset: 0; z-index: 99998; }
.floating-menu { position: fixed; background: #fff; border: 1px solid #e5e7eb; border-radius: 10px; box-shadow: 0 8px 32px rgba(0,0,0,0.14); min-width: 190px; z-index: 99999; overflow: hidden; }
.menu-item { display: flex; align-items: center; gap: 0.6rem; width: 100%; padding: 0.7rem 1rem; background: none; border: none; font-size: 0.875rem; font-weight: 500; cursor: pointer; text-align: left; transition: background 0.1s; white-space: nowrap; }
.menu-item + .menu-item { border-top: 1px solid #f3f4f6; }
.menu-item--activate { color: #1d4ed8; }
.menu-item--activate:hover { background: #eff6ff; }
.menu-item--suspend { color: #7c3aed; }
.menu-item--suspend:hover { background: #f5f3ff; }
.menu-item--unsuspend { color: #15803d; }
.menu-item--unsuspend:hover { background: #f0fdf4; }

/* ── Modal base ── */
.sp-modal-overlay { position: fixed; inset: 0; background: rgba(0,0,0,0.45); display: flex; align-items: center; justify-content: center; z-index: 9999; padding: 1rem; }
.sp-modal { background: #fff; border-radius: 14px; padding: 1.5rem; width: 100%; max-width: 460px; box-shadow: 0 20px 40px rgba(0,0,0,0.15); max-height: 90vh; overflow-y: auto; overflow-x: hidden; }
.sp-modal--sm { max-width: 380px; }
.sp-modal--lg { max-width: 860px; }
.sp-modal-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 0.25rem; }
.sp-modal-header h3 { margin: 0; font-size: 1.05rem; font-weight: 700; color: #111827; }
.sp-modal-close { background: none; border: none; font-size: 1rem; color: #9ca3af; cursor: pointer; padding: 0.2rem 0.4rem; border-radius: 4px; line-height: 1; }
.sp-modal-close:hover { background: #f3f4f6; color: #374151; }
.sp-modal-school-row { display: flex; align-items: center; justify-content: space-between; margin: 0 0 1.25rem; }
.sp-modal-school { color: #6b7280; font-size: 0.88rem; font-weight: 600; }
.student-count-badge { display: inline-flex; align-items: center; gap: 4px; background: #f0fdf4; color: #16a34a; font-size: 0.8rem; font-weight: 600; padding: 3px 10px; border-radius: 20px; border: 1px solid #bbf7d0; }
.suspend-warning { color: #374151; line-height: 1.6; margin: 0.5rem 0 1.25rem; }

.form-row { display: flex; gap: 0.75rem; }
.form-row .form-group { flex: 1; }
.form-group { margin-bottom: 1rem; }
.form-group label { display: block; font-size: 0.75rem; color: #6b7280; margin-bottom: 0.3rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; }
.form-group input, .form-group select { width: 100%; padding: 0.5rem 0.75rem; border-radius: 8px; border: 1px solid #d1d5db; background: #fff; color: #111827; font-size: 0.9rem; outline: none; box-sizing: border-box; }
.form-group input:focus, .form-group select:focus { border-color: #007f3e; box-shadow: 0 0 0 3px rgba(0,127,62,.1); }
.amount-preview { font-size: 0.8rem; color: #007f3e; margin-top: 0.3rem; display: block; font-weight: 600; }

.sp-modal-actions { display: flex; gap: 0.75rem; margin-top: 1.25rem; justify-content: flex-end; }
.btn-cancel { background: #fff; border: 1px solid #d1d5db; color: #374151; padding: 0.5rem 1rem; border-radius: 8px; cursor: pointer; font-size: 0.875rem; font-weight: 500; }
.btn-cancel:hover { background: #f9fafb; }
.btn-confirm { background: #007f3e; color: #fff; border: none; padding: 0.5rem 1.25rem; border-radius: 8px; cursor: pointer; font-weight: 600; font-size: 0.875rem; transition: background 0.15s; }
.btn-confirm:hover:not(:disabled) { background: #006032; }
.btn-confirm:disabled { opacity: 0.6; cursor: not-allowed; }
.btn-danger { background: #dc2626; color: #fff; border: none; padding: 0.5rem 1.25rem; border-radius: 8px; cursor: pointer; font-weight: 600; font-size: 0.875rem; }
.btn-danger:hover:not(:disabled) { background: #b91c1c; }
.btn-danger:disabled { opacity: 0.6; cursor: not-allowed; }
.error-msg { color: #dc2626; font-size: 0.85rem; margin: 0.25rem 0; }

/* ── Price calculation card ── */
.price-calc-box { background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 10px; padding: 0.75rem 1rem; margin-bottom: 1rem; font-size: 0.85rem; }
.price-calc-box--loading { background: #f9fafb; border-color: #e5e7eb; display: flex; align-items: center; gap: 0.5rem; color: #6b7280; }
.price-calc-box--warn { background: #fffbeb; border-color: #fde68a; color: #92400e; display: flex; align-items: center; gap: 0.5rem; }
.warn-icon { flex-shrink: 0; }
.price-calc-tier { display: flex; align-items: center; gap: 0.6rem; margin-bottom: 0.4rem; }
.tier-badge { background: var(--tc, #2563eb); color: #fff; font-size: 0.7rem; font-weight: 700; padding: 2px 8px; border-radius: 20px; text-transform: uppercase; letter-spacing: 0.04em; }
.tier-rate { font-size: 0.8rem; color: #374151; font-weight: 600; }
.price-calc-formula { color: #15803d; font-weight: 700; font-size: 0.9rem; }

/* ── Pricing tiers modal ── */
.pricing-subtitle { color: #6b7280; font-size: 0.85rem; margin: 0.2rem 0 1rem; }
.plan-tabs { display: flex; gap: 0.5rem; margin-bottom: 1.25rem; border-bottom: 2px solid #f3f4f6; padding-bottom: 0.75rem; }
.plan-tab { padding: 0.45rem 1.1rem; border-radius: 8px; border: 1.5px solid #e5e7eb; background: #fff; color: #6b7280; font-size: 0.875rem; font-weight: 600; cursor: pointer; transition: all 0.15s; }
.plan-tab--active { background: var(--tc, #2563eb); border-color: var(--tc, #2563eb); color: #fff; }
.pricing-loading { display: flex; align-items: center; gap: 0.5rem; color: #6b7280; padding: 1.5rem 0; }

.tier-table { width: 100%; border-collapse: collapse; font-size: 0.85rem; margin-bottom: 1.25rem; table-layout: fixed; }
.tier-table thead th { text-align: left; padding: 0.5rem 0.75rem; background: #f9fafb; color: #6b7280; font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; border-bottom: 1px solid #e5e7eb; }
.tier-row { border-bottom: 1px solid #f3f4f6; }
.tier-row:hover { background: #f9fafb; }
.tier-edit-row { background: #fffbeb; border-bottom: 1px solid #fde68a; }
.tier-table td { padding: 0.6rem 0.75rem; vertical-align: middle; }
.tier-price { color: #15803d; font-weight: 700; }
.tier-label-cell { color: #6b7280; font-size: 0.8rem; }
.currency-badge { background: #f3f4f6; color: #374151; font-size: 0.72rem; font-weight: 700; padding: 2px 6px; border-radius: 4px; }
.tier-actions { display: flex; gap: 0.4rem; align-items: center; }
.tier-actions--edit { flex-direction: column; align-items: stretch; gap: 0.3rem; }
.btn-tier-edit { display:inline-flex; align-items:center; gap:0.3rem; padding: 0.35rem 0.75rem; border: 1px solid #d1d5db; background: #fff; border-radius: 6px; font-size: 0.78rem; cursor: pointer; color: #374151; }
.btn-tier-edit:hover { background: #f3f4f6; }
.btn-tier-save { display:inline-flex; align-items:center; gap:0.3rem; padding: 0.25rem 0.75rem; border: none; background: #007f3e; color: #fff; border-radius: 5px; font-size: 0.78rem; cursor: pointer; font-weight: 600; }
.btn-tier-save:disabled { opacity: 0.6; cursor: not-allowed; }
.btn-tier-cancel { padding: 0.25rem 0.6rem; border: 1px solid #d1d5db; background: #fff; border-radius: 5px; font-size: 0.78rem; cursor: pointer; color: #374151; }
.tier-input { padding: 0.35rem 0.5rem; border: 1px solid #d1d5db; border-radius: 6px; font-size: 0.82rem; width: 100%; outline: none; box-sizing: border-box; min-width: 0; }
.tier-input:focus { border-color: #007f3e; }
</style>
