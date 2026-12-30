<template>
  <div class="billing-page">

    <!-- Loading -->
    <div v-if="loading" class="text-center py-5">
      <CSpinner color="primary" />
      <p class="mt-3 text-medium-emphasis">{{ $t('ui.billingHistoryView.loadingBillingInformation') }}</p>
    </div>

    <!-- Error -->
    <CAlert v-else-if="error" color="danger" class="m-3">{{ error }}</CAlert>

    <template v-else>
      <!-- School header -->
      <div class="billing-header">
        <div class="school-avatar">{{ schoolInitial }}</div>
        <div class="school-info">
          <h2 class="school-name">{{ data.school.name }}</h2>
          <div class="school-meta">
            <span class="meta-chip">{{ levelLabel }}</span>
            <span class="meta-chip">{{ data.school.region }}</span>
            <span v-if="data.school.code" class="meta-chip code">{{ data.school.code }}</span>
          </div>
          <p class="client-since">{{ $t('ui.billingHistoryView.clientSince') }} {{ formatDate(data.school.created_at) }}</p>
        </div>
      </div>

      <!-- Subscription status card -->
      <div class="status-grid">
        <div class="status-card" :class="statusCardClass">
          <div class="status-card-label">{{ $t('ui.billingHistoryView.subscriptionStatus') }}</div>
          <div class="status-card-value">{{ statusLabel }}</div>
          <div v-if="data.subscription?.status === 'trial'" class="trial-badge">
            <span class="trial-icon">⏳</span> {{ $t('ui.billingHistoryView.onTrial') }}
          </div>
        </div>

        <div class="status-card plan-card">
          <div class="status-card-label">{{ $t('ui.billingHistoryView.currentPlan') }}</div>
          <div class="status-card-value plan-name">{{ planLabel(data.subscription?.plan) }}</div>
          <div class="plan-features">{{ planFeatures }}</div>
        </div>

        <div class="status-card days-card" :class="daysCardClass">
          <div class="status-card-label">{{ daysLabel }}</div>
          <div class="status-card-value days-number">{{ data.subscription?.days_left ?? '—' }}</div>
          <div class="days-sub">{{ daysSubText }}</div>
        </div>
      </div>

      <!-- Trial banner -->
      <div v-if="data.subscription?.status === 'trial'" class="trial-banner">
        <div class="trial-banner-icon">🎓</div>
        <div class="trial-banner-content">
          <strong>{{ $t('ui.billingHistoryView.youAreOnAFree') }}</strong>
          <p>{{ $t('ui.billingHistoryView.yourTrialEndsOn') }} <strong>{{ formatDate(data.subscription.trial_ends_at) }}</strong>{{ $t('ui.billingHistoryView.contactYourShulepayRepresentativeTo') }}</p>
        </div>
        <div class="trial-days-left" :class="daysCardClass">
          {{ data.subscription.days_left }} {{ $t('ui.billingHistoryView.daysLeft') }}
        </div>
      </div>

      <!-- Grace period warning -->
      <div v-if="data.subscription?.status === 'grace'" class="grace-banner">
        <div class="grace-icon">⚠️</div>
        <div>
          <strong>{{ $t('ui.billingHistoryView.gracePeriodActive') }}</strong>
          <p>{{ $t('ui.billingHistoryView.yourSubscriptionHasExpiredYou') }} <strong>{{ formatDate(data.subscription.grace_ends_at) }}</strong>{{ $t('ui.billingHistoryView.pleaseRenewToAvoidService') }}</p>
        </div>
      </div>

      <!-- Billing history -->
      <div class="billing-section">
        <div class="section-header">
          <div class="section-title">
            <span class="section-icon">💳</span>
            {{ $t('ui.billingHistoryView.billingHistory') }}
          </div>
          <div class="section-count">{{ data.payments.length }} {{ $t('duplicates.recordNo') }}{{ data.payments.length !== 1 ? 's' : '' }}</div>
        </div>

        <div v-if="data.payments.length === 0" class="empty-billing">
          <div class="empty-icon">📋</div>
          <p>{{ $t('ui.billingHistoryView.noBillingRecordsYet') }}</p>
          <span>{{ $t('ui.billingHistoryView.paymentRecordsWillAppearHere') }}</span>
        </div>

        <div v-else class="billing-table-wrap">
          <table class="billing-table">
            <thead>
              <tr>
                <th>{{ $t('common.date') }}</th>
                <th>{{ $t('subscriptions.columns.plan') }}</th>
                <th>{{ $t('ui.billingHistoryView.period') }}</th>
                <th>{{ $t('ui.billingHistoryView.duration') }}</th>
                <th>{{ $t('common.amount') }}</th>
                <th>{{ $t('common.reference') }}</th>
                <th>{{ $t('ui.billingHistoryView.processedBy') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="p in data.payments" :key="p.id" class="billing-row">
                <td class="date-cell">{{ formatDate(p.created_at) }}</td>
                <td>
                  <span class="plan-pill" :class="planPill(p.plan)">{{ planLabel(p.plan) }}</span>
                </td>
                <td class="period-cell">
                  <span>{{ formatDate(p.period_starts_at) }}</span>
                  <span class="period-arrow">→</span>
                  <span>{{ formatDate(p.period_ends_at) }}</span>
                </td>
                <td class="months-cell">{{ p.months ? p.months + ' mo' : '—' }}</td>
                <td class="amount-cell">{{ formatMoney(p.amount_cents, p.currency) }}</td>
                <td class="ref-cell">
                  <span v-if="p.payment_reference" class="ref-badge">{{ p.payment_reference }}</span>
                  <span v-else class="no-ref">—</span>
                </td>
                <td class="activated-cell">{{ p.activated_by ?? '—' }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Summary footer -->
      <div v-if="data.payments.length > 0" class="billing-summary">
        <div class="summary-item">
          <span class="summary-label">{{ $t('students.totalPaid') }}</span>
          <span class="summary-value">{{ totalPaid }}</span>
        </div>
        <div class="summary-item">
          <span class="summary-label">{{ $t('ui.billingHistoryView.totalMonths') }}</span>
          <span class="summary-value">{{ totalMonths }}</span>
        </div>
        <div class="summary-item">
          <span class="summary-label">{{ $t('nav.payments') }}</span>
          <span class="summary-value">{{ data.payments.length }}</span>
        </div>
      </div>

    </template>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import { CSpinner, CAlert } from '@coreui/vue'
import api from '@/services/api'

const loading = ref(true)
const error = ref(null)
const data = ref({ school: {}, subscription: null, payments: [] })

onMounted(async () => {
  try {
    const res = await api.get('/subscription/billing')
    data.value = res.data
  } catch (e) {
    error.value = e.response?.data?.message ?? 'Failed to load billing history.'
  } finally {
    loading.value = false
  }
})

const schoolInitial = computed(() => (data.value.school?.name ?? 'S').charAt(0).toUpperCase())

const levelLabel = computed(() => {
  const map = { primary: 'Primary School', secondary: 'Secondary School' }
  return map[data.value.school?.level] ?? data.value.school?.level ?? ''
})

const statusLabel = computed(() => {
  const map = { trial: 'Free Trial', active: 'Active', grace: 'Grace Period', expired: 'Expired', cancelled: 'Cancelled', none: 'No Subscription' }
  return map[data.value.subscription?.status] ?? 'Unknown'
})

const statusCardClass = computed(() => {
  const map = { trial: 'status-trial', active: 'status-active', grace: 'status-grace', expired: 'status-expired', cancelled: 'status-cancelled' }
  return map[data.value.subscription?.status] ?? ''
})

const planFeatures = computed(() => {
  const map = { basic: 'Core features', pro: 'Advanced features', enterprise: 'All features + support' }
  return map[data.value.subscription?.plan] ?? ''
})

const daysLabel = computed(() => {
  const s = data.value.subscription?.status
  if (s === 'trial') return 'Trial Days Left'
  if (s === 'grace') return 'Grace Days Left'
  if (s === 'active') return 'Days Until Renewal'
  return 'Days'
})

const daysSubText = computed(() => {
  const s = data.value.subscription
  if (!s) return ''
  if (s.status === 'trial') return `Ends ${formatDate(s.trial_ends_at)}`
  if (s.status === 'active') return `Expires ${formatDate(s.expires_at)}`
  if (s.status === 'grace') return `Grace ends ${formatDate(s.grace_ends_at)}`
  return ''
})

const daysCardClass = computed(() => {
  const d = data.value.subscription?.days_left
  if (d == null) return ''
  if (d <= 7) return 'days-critical'
  if (d <= 14) return 'days-warning'
  return 'days-ok'
})

const totalPaid = computed(() => {
  const cents = data.value.payments.reduce((s, p) => s + (p.amount_cents ?? 0), 0)
  const currency = data.value.payments[0]?.currency ?? 'TZS'
  return formatMoney(cents, currency)
})

const totalMonths = computed(() => {
  const m = data.value.payments.reduce((s, p) => s + (p.months ?? 0), 0)
  return m ? `${m} months` : '—'
})

function planLabel(plan) {
  const map = { basic: 'Basic', pro: 'Pro', enterprise: 'Enterprise' }
  return map[plan] ?? plan ?? '—'
}

function planPill(plan) {
  const map = { basic: 'pill-basic', pro: 'pill-pro', enterprise: 'pill-enterprise' }
  return map[plan] ?? ''
}

function formatDate(d) {
  if (!d) return '—'
  return new Date(d).toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' })
}

function formatMoney(cents, currency = 'TZS') {
  if (!cents) return '—'
  const amount = cents / 100
  return new Intl.NumberFormat('sw-TZ', { style: 'currency', currency: currency, maximumFractionDigits: 0 }).format(amount)
}
</script>

<style scoped>
.billing-page {
  padding: 24px;
  max-width: 1100px;
  margin: 0 auto;
}

/* Header */
.billing-header {
  display: flex;
  align-items: center;
  gap: 20px;
  background: linear-gradient(120deg, #0f2d6b 0%, #1565c0 60%, #0288d1 100%);
  border-radius: 16px;
  padding: 28px 32px;
  margin-bottom: 24px;
  color: white;
}
.school-avatar {
  width: 64px;
  height: 64px;
  background: rgba(255,255,255,0.2);
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 28px;
  font-weight: 900;
  flex-shrink: 0;
}
.school-name {
  font-size: 22px;
  font-weight: 800;
  margin: 0 0 8px;
}
.school-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 6px;
}
.meta-chip {
  background: rgba(255,255,255,0.18);
  border-radius: 20px;
  padding: 2px 12px;
  font-size: 12px;
  font-weight: 600;
  letter-spacing: 0.3px;
}
.meta-chip.code {
  background: rgba(255,255,255,0.3);
  font-family: monospace;
  font-size: 13px;
}
.client-since {
  font-size: 12px;
  opacity: 0.75;
  margin: 0;
}

/* Status grid */
.status-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
  gap: 16px;
  margin-bottom: 20px;
}
.status-card {
  background: #fff;
  border-radius: 12px;
  padding: 20px 24px;
  box-shadow: 0 2px 8px rgba(0,0,0,0.07);
  border-left: 4px solid #e5e7eb;
}
.status-card.status-trial  { border-left-color: #8b5cf6; }
.status-card.status-active { border-left-color: #10b981; }
.status-card.status-grace  { border-left-color: #f59e0b; }
.status-card.status-expired, .status-card.status-cancelled { border-left-color: #ef4444; }
.status-card.plan-card     { border-left-color: #1565c0; }
.status-card.days-ok       { border-left-color: #10b981; }
.status-card.days-warning  { border-left-color: #f59e0b; }
.status-card.days-critical { border-left-color: #ef4444; }

.status-card-label {
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 1px;
  color: #6b7280;
  margin-bottom: 6px;
}
.status-card-value {
  font-size: 20px;
  font-weight: 800;
  color: #1e293b;
}
.plan-name { color: #1565c0; }
.days-number { font-size: 36px; line-height: 1; }
.plan-features, .days-sub, .trial-badge {
  font-size: 12px;
  color: #6b7280;
  margin-top: 4px;
}
.trial-badge { color: #8b5cf6; font-weight: 600; }

/* Trial banner */
.trial-banner {
  display: flex;
  align-items: center;
  gap: 16px;
  background: #f5f0ff;
  border: 1.5px solid #c4b5fd;
  border-radius: 12px;
  padding: 18px 24px;
  margin-bottom: 20px;
}
.trial-banner-icon { font-size: 28px; flex-shrink: 0; }
.trial-banner-content { flex: 1; }
.trial-banner-content strong { color: #7c3aed; font-size: 14px; }
.trial-banner-content p { margin: 4px 0 0; font-size: 13px; color: #4b5563; }
.trial-days-left {
  font-size: 13px;
  font-weight: 700;
  padding: 6px 14px;
  border-radius: 20px;
  white-space: nowrap;
}
.trial-days-left.days-ok       { background: #d1fae5; color: #065f46; }
.trial-days-left.days-warning  { background: #fef3c7; color: #92400e; }
.trial-days-left.days-critical { background: #fee2e2; color: #991b1b; }

/* Grace banner */
.grace-banner {
  display: flex;
  align-items: flex-start;
  gap: 14px;
  background: #fffbeb;
  border: 1.5px solid #fcd34d;
  border-radius: 12px;
  padding: 16px 22px;
  margin-bottom: 20px;
  font-size: 13px;
  color: #78350f;
}
.grace-icon { font-size: 22px; flex-shrink: 0; margin-top: 2px; }
.grace-banner p { margin: 4px 0 0; }

/* Billing section */
.billing-section {
  background: #fff;
  border-radius: 14px;
  box-shadow: 0 2px 10px rgba(0,0,0,0.07);
  overflow: hidden;
  margin-bottom: 20px;
}
.section-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 18px 24px;
  border-bottom: 1px solid #f1f5f9;
  background: #f8fafc;
}
.section-title {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 15px;
  font-weight: 700;
  color: #1e293b;
}
.section-icon { font-size: 18px; }
.section-count {
  font-size: 12px;
  color: #6b7280;
  background: #e5e7eb;
  padding: 3px 10px;
  border-radius: 10px;
}
.empty-billing {
  text-align: center;
  padding: 48px 24px;
  color: #6b7280;
}
.empty-icon { font-size: 40px; margin-bottom: 12px; }
.empty-billing p { font-size: 15px; font-weight: 600; margin: 0 0 4px; color: #374151; }
.empty-billing span { font-size: 13px; }

/* Table */
.billing-table-wrap { overflow-x: auto; }
.billing-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
}
.billing-table thead tr {
  background: #f8fafc;
}
.billing-table th {
  padding: 10px 16px;
  text-align: left;
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.8px;
  color: #6b7280;
  border-bottom: 1px solid #e5e7eb;
  white-space: nowrap;
}
.billing-row:hover { background: #f8fafc; }
.billing-row td {
  padding: 12px 16px;
  border-bottom: 1px solid #f1f5f9;
  vertical-align: middle;
}
.billing-row:last-child td { border-bottom: none; }

.date-cell { color: #374151; font-weight: 500; white-space: nowrap; }
.period-cell { white-space: nowrap; color: #6b7280; }
.period-arrow { margin: 0 6px; color: #9ca3af; }
.months-cell { color: #374151; font-weight: 600; text-align: center; }
.amount-cell { font-weight: 700; color: #1565c0; white-space: nowrap; }
.ref-badge {
  background: #eff6ff;
  color: #1d4ed8;
  border-radius: 6px;
  padding: 3px 8px;
  font-family: monospace;
  font-size: 12px;
  font-weight: 600;
}
.no-ref { color: #d1d5db; }
.activated-cell { color: #6b7280; }

/* Plan pills */
.plan-pill {
  display: inline-block;
  padding: 3px 10px;
  border-radius: 12px;
  font-size: 12px;
  font-weight: 700;
}
.pill-basic      { background: #f0f9ff; color: #0369a1; }
.pill-pro        { background: #f0fdf4; color: #15803d; }
.pill-enterprise { background: #faf5ff; color: #6d28d9; }

/* Summary */
.billing-summary {
  display: flex;
  gap: 16px;
  flex-wrap: wrap;
}
.summary-item {
  flex: 1;
  min-width: 140px;
  background: #fff;
  border-radius: 12px;
  padding: 16px 20px;
  box-shadow: 0 2px 8px rgba(0,0,0,0.06);
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.summary-label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 1px; color: #9ca3af; }
.summary-value { font-size: 18px; font-weight: 800; color: #1e293b; }

@media (max-width: 600px) {
  .billing-page { padding: 12px; }
  .billing-header { flex-direction: column; align-items: flex-start; padding: 20px; }
  .status-grid { grid-template-columns: 1fr; }
  .trial-banner { flex-direction: column; }
}
</style>
