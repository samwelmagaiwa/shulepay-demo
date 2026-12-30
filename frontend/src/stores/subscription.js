import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import api from '@/services/api'
import { useAuthStore } from '@/stores/auth'

const PLAN_RANK = { basic: 1, pro: 2, enterprise: 3 }

export const useSubscriptionStore = defineStore('subscription', () => {
  const status = ref(null)
  const loaded = ref(false)

  async function fetch() {
    try {
      const res = await api.get('/subscription/status')
      status.value = res.data
      try { localStorage.setItem('shulepay_sub', JSON.stringify(res.data)) } catch {}
    } catch {
      // non-tenant context or network error — leave null
    } finally {
      loaded.value = true
    }
  }

  const plan        = computed(() => status.value?.plan ?? 'basic')
  const subStatus   = computed(() => status.value?.status ?? 'none')
  const daysLeft    = computed(() => status.value?.days_left ?? null)
  const trialEndsAt = computed(() => status.value?.trial_ends_at ?? null)
  const isActive    = computed(() => status.value?.is_active ?? false)
  const isTrial     = computed(() => subStatus.value === 'trial')
  const isGrace     = computed(() => subStatus.value === 'grace')
  const isExpiring  = computed(() => status.value?.is_expiring_soon ?? false)
  const inIntroOffer = computed(() => status.value?.in_intro_offer ?? false)

  // Plan access helpers — intro offer unlocks all features for first 30 days
  // The platform superadmin operates every school, so no plan gate applies to them.
  const canAccess  = (required) => useAuthStore().isSuperAdmin || inIntroOffer.value || (PLAN_RANK[plan.value] ?? 1) >= (PLAN_RANK[required] ?? 1)
  const isPro      = computed(() => canAccess('pro'))
  const isEnterprise = computed(() => canAccess('enterprise'))

  return {
    status, loaded,
    plan, subStatus, daysLeft, trialEndsAt, isActive, isTrial, isGrace, isExpiring,
    isPro, isEnterprise, canAccess, inIntroOffer,
    fetch,
  }
})
