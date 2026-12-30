<script setup>
import { ref, computed, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import api from '@/services/api'

const route = useRoute()
const router = useRouter()

const loading = ref(true)
const error = ref('')
const school = ref(null)
const subscription = ref(null)
const payments = ref([])

onMounted(async () => {
  try {
    const { data } = await api.get(`/superadmin/schools/${route.params.id}/history`)
    school.value = data.data.school
    subscription.value = data.data.subscription
    payments.value = data.data.payments
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to load client history.'
  } finally {
    loading.value = false
  }
})

const planLabel = (plan) => ({ basic: 'Basic', pro: 'Pro', enterprise: 'Enterprise', trial: 'Trial' }[plan] ?? plan ?? '–')

const planBadge = (plan) => ({
  basic: 'secondary', pro: 'primary', enterprise: 'warning', trial: 'info',
}[plan] ?? 'secondary')

const statusBadge = (status) => ({
  trial: 'info', active: 'success', grace: 'warning',
  expired: 'danger', suspended: 'danger', cancelled: 'dark',
}[status] ?? 'secondary')

const formatDate = (dt) => dt ? new Date(dt).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '–'
const formatMoney = (cents, currency = 'TZS') => cents ? `${currency} ${(cents / 100).toLocaleString()}` : '–'

const daysLeftColor = computed(() => {
  const d = subscription.value?.days_left
  if (d == null) return 'secondary'
  if (d <= 7) return 'danger'
  if (d <= 30) return 'warning'
  return 'success'
})

const currentPeriodLabel = computed(() => {
  const sub = subscription.value
  if (!sub) return null
  if (sub.status === 'trial') return `Trial ends ${formatDate(sub.trial_ends_at)}`
  if (sub.status === 'active') return `Active until ${formatDate(sub.expires_at)}`
  if (sub.status === 'grace') return `Grace period until ${formatDate(sub.grace_ends_at)}`
  return null
})
</script>

<template>
  <div class="container-lg py-4">
    <!-- Back -->
    <div class="mb-3">
      <button class="btn btn-sm btn-outline-secondary" @click="router.back()">
        {{ $t('ui.schoolHistoryView.back') }}
      </button>
    </div>

    <div v-if="loading" class="text-center py-5 text-secondary">{{ $t('exams.loading') }}</div>
    <div v-else-if="error" class="alert alert-danger">{{ error }}</div>

    <template v-else>
      <!-- Header card -->
      <div class="card shadow-sm mb-4">
        <div class="card-body">
          <div class="d-flex align-items-start justify-content-between flex-wrap gap-3">
            <div>
              <h4 class="mb-1 fw-bold">{{ school.name }}</h4>
              <div class="text-secondary small">
                <span class="me-3">{{ school.level?.label ?? school.level ?? '–' }}</span>
                <span class="me-3">Code: <strong>{{ school.code ?? '–' }}</strong></span>
                <span v-if="school.registration_number">{{ $t('ui.schoolHistoryView.regNo') }} <strong>{{ school.registration_number }}</strong></span>
              </div>
              <div class="text-secondary small mt-1">
                <span v-if="school.region">{{ school.region }}<span v-if="school.district">, {{ school.district }}</span></span>
              </div>
            </div>
            <div class="text-end">
              <CBadge :color="school.is_active ? 'success' : 'danger'" class="me-1">
                {{ school.is_active ? 'Active' : 'Inactive' }}
              </CBadge>
              <CBadge :color="school.is_provisioned ? 'success' : 'secondary'">
                {{ school.is_provisioned ? 'Provisioned' : $t('ui.schoolHistoryView.notProvisioned') }}
              </CBadge>
              <div class="text-secondary small mt-1">{{ $t('ui.billingHistoryView.clientSince') }} {{ formatDate(school.provisioned_at) }}</div>
            </div>
          </div>
        </div>
      </div>

      <CRow class="g-4 mb-4">
        <!-- Current subscription -->
        <CCol :md="6">
          <div class="card shadow-sm h-100">
            <div class="card-header fw-semibold">{{ $t('ui.schoolHistoryView.currentSubscription') }}</div>
            <div class="card-body">
              <div v-if="!subscription" class="text-secondary small">{{ $t('ui.schoolHistoryView.noSubscriptionRecordFound') }}</div>
              <template v-else>
                <div class="d-flex align-items-center gap-2 mb-3">
                  <CBadge :color="planBadge(subscription.plan)" style="font-size:1rem;padding:.4em .8em">
                    {{ planLabel(subscription.plan) }}
                  </CBadge>
                  <CBadge :color="statusBadge(subscription.status)" class="text-capitalize">
                    {{ subscription.status }}
                  </CBadge>
                </div>

                <!-- Trial banner -->
                <div v-if="subscription.status === 'trial'" class="alert alert-info py-2 small mb-3">
                  <strong>{{ $t('ui.billingHistoryView.onTrial') }}</strong> — {{ planLabel(subscription.plan) }} plan access<br>
                  {{ $t('ui.registrationRequestsView.trialEnds') }} <strong>{{ formatDate(subscription.trial_ends_at) }}</strong>
                  <span v-if="subscription.days_left != null">
                    (<CBadge :color="daysLeftColor">{{ subscription.days_left }}d left</CBadge>)
                  </span>
                </div>

                <table class="table table-sm table-borderless mb-0">
                  <tbody>
                    <tr v-if="subscription.status !== 'trial' && subscription.starts_at">
                      <td class="text-secondary ps-0">{{ $t('ui.schoolHistoryView.activated') }}</td>
                      <td class="fw-medium">{{ formatDate(subscription.starts_at) }}</td>
                    </tr>
                    <tr v-if="subscription.status === 'active' || subscription.status === 'grace'">
                      <td class="text-secondary ps-0">{{ $t('transport.docs.expiry') }}</td>
                      <td class="fw-medium">{{ formatDate(subscription.expires_at) }}</td>
                    </tr>
                    <tr v-if="subscription.grace_ends_at">
                      <td class="text-secondary ps-0">{{ $t('ui.schoolHistoryView.graceEnds') }}</td>
                      <td class="fw-medium text-warning">{{ formatDate(subscription.grace_ends_at) }}</td>
                    </tr>
                    <tr v-if="subscription.days_left != null && subscription.status !== 'trial'">
                      <td class="text-secondary ps-0">{{ $t('ui.billingHistoryView.daysLeft') }}</td>
                      <td><CBadge :color="daysLeftColor">{{ subscription.days_left }} days</CBadge></td>
                    </tr>
                    <tr v-if="subscription.amount_cents">
                      <td class="text-secondary ps-0">{{ $t('ui.schoolHistoryView.lastAmount') }}</td>
                      <td class="fw-medium">{{ formatMoney(subscription.amount_cents, subscription.currency) }}</td>
                    </tr>
                  </tbody>
                </table>
              </template>
            </div>
          </div>
        </CCol>

        <!-- Contact info -->
        <CCol :md="6">
          <div class="card shadow-sm h-100">
            <div class="card-header fw-semibold">{{ $t('ui.schoolHistoryView.contactIdentity') }}</div>
            <div class="card-body">
              <table class="table table-sm table-borderless mb-0">
                <tbody>
                  <tr>
                    <td class="text-secondary ps-0" style="width:40%">{{ $t('common.phone') }}</td>
                    <td>{{ school.phone ?? '–' }}</td>
                  </tr>
                  <tr>
                    <td class="text-secondary ps-0">{{ $t('common.email') }}</td>
                    <td>{{ school.email ?? '–' }}</td>
                  </tr>
                  <tr>
                    <td class="text-secondary ps-0">{{ $t('students.region') }}</td>
                    <td>{{ school.region ?? '–' }}<span v-if="school.district">, {{ school.district }}</span></td>
                  </tr>
                  <tr>
                    <td class="text-secondary ps-0">{{ $t('regRequests.fieldCode') }}</td>
                    <td><code>{{ school.code ?? '–' }}</code></td>
                  </tr>
                  <tr>
                    <td class="text-secondary ps-0">{{ $t('ui.schoolHistoryView.regNumber') }}</td>
                    <td>{{ school.registration_number ?? '–' }}</td>
                  </tr>
                  <tr>
                    <td class="text-secondary ps-0">{{ $t('ui.billingHistoryView.clientSince') }}</td>
                    <td class="fw-medium">{{ formatDate(school.provisioned_at) }}</td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </CCol>
      </CRow>

      <!-- Payment / billing history -->
      <div class="card shadow-sm">
        <div class="card-header d-flex align-items-center justify-content-between">
          <span class="fw-semibold">{{ $t('ui.billingHistoryView.billingHistory') }}</span>
          <CBadge color="secondary">{{ payments.length }} {{ $t('duplicates.recordNo') }}{{ payments.length !== 1 ? 's' : '' }}</CBadge>
        </div>
        <div class="card-body p-0">
          <div v-if="!payments.length" class="text-center text-secondary py-4 small">
            {{ $t('ui.billingHistoryView.noBillingRecordsYet') }}
            <span v-if="subscription?.status === 'trial'">{{ $t('ui.schoolHistoryView.schoolIsOnAFree') }}</span>
          </div>
          <div v-else class="table-responsive">
            <table class="table table-hover mb-0 align-middle small">
              <thead class="table-light">
                <tr>
                  <th>{{ $t('common.date') }}</th>
                  <th>{{ $t('subscriptions.columns.plan') }}</th>
                  <th>{{ $t('ui.billingHistoryView.period') }}</th>
                  <th>{{ $t('ui.billingHistoryView.duration') }}</th>
                  <th>{{ $t('common.amount') }}</th>
                  <th>{{ $t('common.reference') }}</th>
                  <th>{{ $t('ui.schoolHistoryView.activatedBy') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="p in payments" :key="p.id">
                  <td class="text-nowrap">{{ formatDate(p.created_at) }}</td>
                  <td>
                    <CBadge :color="planBadge(p.plan)">{{ planLabel(p.plan) }}</CBadge>
                  </td>
                  <td class="text-nowrap">
                    {{ formatDate(p.period_starts_at) }}
                    <span class="text-secondary mx-1">→</span>
                    {{ formatDate(p.period_ends_at) }}
                  </td>
                  <td>{{ p.months ? `${p.months}mo` : '–' }}</td>
                  <td class="fw-medium text-nowrap">{{ formatMoney(p.amount_cents, p.currency) }}</td>
                  <td><code class="small">{{ p.payment_reference ?? '–' }}</code></td>
                  <td>{{ p.activated_by ?? '–' }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </template>
  </div>
</template>
