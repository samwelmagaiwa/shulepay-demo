<script setup>
import { computed } from 'vue'
import { useSubscriptionStore } from '@/stores/subscription'

const sub = useSubscriptionStore()
const status = computed(() => sub.status)

const show = computed(() => {
  if (!status.value || !status.value.is_active) return false
  if (!sub.loaded) return false
  // Show for trial always; show for active/grace only when ≤ 7 days left
  if (status.value.status === 'trial') return true
  if (status.value.status === 'grace') return true
  if (status.value.status === 'active') return status.value.is_expiring_soon
  return false
})

const daysLeft = computed(() => status.value?.days_left ?? 0)

const urgency = computed(() => {
  if (status.value?.status === 'grace') return 'danger'
  if (daysLeft.value <= 1) return 'danger'
  if (daysLeft.value <= 3) return 'danger'
  if (daysLeft.value <= 7) return 'warning'
  return 'info'
})

const message = computed(() => {
  const s = status.value
  if (!s) return ''

  if (s.status === 'grace') {
    const d = daysLeft.value
    if (d <= 0) return 'Muda wa neema unaisha leo — lipa sasa!'
    if (d === 1) return 'Muda wa neema unaisha kesho — siku 1 imebaki!'
    return `Muda wa neema unaisha baada ya siku ${d} (${s.grace_ends_at ?? ''}). Lipa haraka!`
  }

  if (s.status === 'trial') {
    if (daysLeft.value <= 0) return 'Trial yako inaisha leo!'
    if (daysLeft.value === 1) return 'Trial inaisha kesho — siku 1 imebaki!'
    return `Trial inaisha baada ya siku ${daysLeft.value} (${s.trial_ends_at ?? ''}).`
  }

  // active, expiring soon
  if (daysLeft.value <= 0) return 'Subscription yako inaisha leo!'
  if (daysLeft.value === 1) return 'Subscription inaisha kesho — siku 1 imebaki!'
  return `Subscription inaisha baada ya siku ${daysLeft.value} (${s.expires_at ?? ''}).`
})

const icon = computed(() => {
  if (urgency.value === 'danger') return '🔴'
  if (urgency.value === 'warning') return '🟡'
  return '⏳'
})
</script>

<template>
  <div v-if="show" :class="['trial-banner', `trial-banner--${urgency}`]" role="alert">
    <span class="trial-icon">{{ icon }}</span>
    <span class="trial-message">{{ message }}</span>
    <span class="trial-cta">{{ $t('ui.trialBanner.contactUs') }} <strong>0700-000-000</strong></span>
  </div>
</template>

<style scoped>
.trial-banner {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  padding: 0.6rem 1.25rem;
  font-size: 0.875rem;
  font-weight: 500;
  flex-wrap: wrap;
}
.trial-banner--info    { background: #1e40af; color: #bfdbfe; }
.trial-banner--warning { background: #92400e; color: #fde68a; }
.trial-banner--danger  { background: #991b1b; color: #fecaca; }
.trial-icon   { font-size: 1rem; }
.trial-message { flex: 1; }
.trial-cta { white-space: nowrap; opacity: 0.9; }
</style>
