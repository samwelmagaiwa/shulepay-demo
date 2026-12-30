<template>
  <CContainer fluid class="xg-page">
    <CCard class="border-0 shadow-sm">
      <CCardBody class="p-0">
        <div v-if="loading" class="text-center py-5"><CSpinner color="primary" /></div>
        <CTable v-else responsive align="middle" class="sup-grid mb-0">
          <CTableHead class="table-light">
            <CTableRow>
              <CTableHeaderCell>{{ t('primaryFees.category') }}</CTableHeaderCell>
              <CTableHeaderCell v-for="tier in TIERS" :key="tier">{{ t(TIER_LABEL_KEYS[tier]) }}</CTableHeaderCell>
            </CTableRow>
          </CTableHead>
          <CTableBody>
            <CTableRow v-for="cat in categories" :key="cat">
              <CTableDataCell class="fw-semibold text-nowrap" :title="categoryHint(cat)">
                <span class="pf-dot" :style="{ background: categoryColor(cat) }"></span>{{ categoryLabel(cat) }}
              </CTableDataCell>
              <CTableDataCell v-for="tier in TIERS" :key="tier" class="pf-amount">
                <CInputGroup v-if="cell(tier, cat)" size="sm">
                  <CInputGroupText>TZS</CInputGroupText>
                  <CFormInput
                    type="text"
                    inputmode="numeric"
                    :readonly="!unlocked"
                    :value="formatAmount(cell(tier, cat).amount)"
                    @input="cell(tier, cat).amount = parseAmount($event.target.value); saved = false"
                  />
                  <CButton type="button" color="secondary" variant="outline" class="pf-lock" :title="unlocked ? t('primaryFees.lockTitle') : t('primaryFees.unlockTitle')" @click="onPadlock">
                    {{ unlocked ? '🔓' : '🔒' }}
                  </CButton>
                </CInputGroup>
                <span v-else class="text-body-secondary">—</span>
              </CTableDataCell>
            </CTableRow>
          </CTableBody>
        </CTable>
      </CCardBody>
    </CCard>

    <!-- Save sits under the table on the right; the status note sits beside it so nothing above moves -->
    <div class="d-flex justify-content-end align-items-center gap-3 mt-2">
      <span v-if="saved" class="text-success small">{{ t('primaryFees.saved') }}</span>
      <span v-else class="text-body-secondary small">{{ unlocked ? '🔓 ' + t('primaryFees.unlockedNote') : '🔒 ' + t('primaryFees.lockedNote') }}</span>
      <CButton color="success" size="sm" class="text-nowrap" :disabled="!unlocked || !dirty || saving || loading" @click="askConfirm">
        <CSpinner v-if="saving" size="sm" class="me-1" />
        {{ t('common.save') }}
      </CButton>
    </div>

    <!-- The account password, checked by the server, opens the fields for one save -->
    <CModal :visible="pwOpen" alignment="center" backdrop="static" @close="closePassword">
      <CModalHeader><CModalTitle>{{ t('primaryFees.passwordTitle') }}</CModalTitle></CModalHeader>
      <CModalBody>
        <CFormInput
          data-pf-password
          v-model="password"
          type="password"
          autocomplete="current-password"
          :placeholder="t('primaryFees.password')"
          :invalid="!!pwError"
          @keyup.enter="submitPassword"
        />
        <div v-if="pwError" class="invalid-feedback d-block">{{ pwError }}</div>
      </CModalBody>
      <CModalFooter>
        <CButton color="secondary" variant="outline" @click="closePassword">{{ t('common.cancel') }}</CButton>
        <CButton color="primary" :disabled="!password || unlocking" @click="submitPassword">
          <CSpinner v-if="unlocking" size="sm" class="me-1" />{{ t('primaryFees.unlock') }}
        </CButton>
      </CModalFooter>
    </CModal>

    <!-- Last chance: exactly what will change -->
    <CModal :visible="confirmOpen" alignment="center" backdrop="static" @close="confirmOpen = false">
      <CModalHeader><CModalTitle>{{ t('primaryFees.confirmTitle') }}</CModalTitle></CModalHeader>
      <CModalBody>
        <div class="mb-2">{{ t('primaryFees.confirmAsk') }}</div>
        <ul class="list-unstyled mb-0 small">
          <li v-for="c in changes" :key="c.key" class="py-1 border-bottom">
            <span class="fw-semibold">{{ c.label }}</span>
            <span class="text-body-secondary"> · {{ c.tier }}</span><br>
            {{ formatAmount(c.from) }} → <span class="fw-semibold">{{ formatAmount(c.to) }}</span> TZS
          </li>
        </ul>
      </CModalBody>
      <CModalFooter>
        <CButton color="secondary" variant="outline" @click="confirmOpen = false">{{ t('common.cancel') }}</CButton>
        <CButton color="warning" :disabled="saving" @click="save">
          <CSpinner v-if="saving" size="sm" class="me-1" />{{ t('primaryFees.confirmYes') }}
        </CButton>
      </CModalFooter>
    </CModal>
  </CContainer>
</template>

<script setup>
import { ref, computed, nextTick, watch, onMounted, onBeforeUnmount } from 'vue'
import { useI18n } from 'vue-i18n'
import api from '@/services/api'
import { useNotify } from '@/composables/useNotify'

const { t } = useI18n()
const notify = useNotify()

const loading = ref(true)
const saving = ref(false)
const saved = ref(false)
// Columns run from the lower classes to the upper ones.
const TIERS = ['std_1_3', 'std_4_6']
const tiers = ref({ std_4_6: [], std_1_3: [] })

const TIER_LABEL_KEYS = {
  std_4_6: 'primaryFees.tierStd46',
  std_1_3: 'primaryFees.tierStd13',
}

const CATEGORY_META = {
  day_transport_food: { label: 'primaryFees.dayTransportFood', hint: 'primaryFees.dayTransportFoodHint', color: '#0ea5e9' },
  hostel: { label: 'primaryFees.hostel', hint: 'primaryFees.hostelHint', color: '#8b5cf6' },
  day_food_only: { label: 'primaryFees.dayFoodOnly', hint: 'primaryFees.dayFoodOnlyHint', color: '#10b981' },
  day_none: { label: 'primaryFees.dayNone', hint: 'primaryFees.dayNoneHint', color: '#f59e0b' },
}

// One row per service category, in the order of CATEGORY_META; a category the server did not send is skipped.
const categories = computed(() => Object.keys(CATEGORY_META).filter(cat => TIERS.some(tier => cell(tier, cat))))
const cell = (tier, cat) => (tiers.value[tier] || []).find(c => c.category === cat) || null

const categoryLabel = (category) => t(CATEGORY_META[category]?.label || category)
const categoryHint = (category) => t(CATEGORY_META[category]?.hint || '')
const categoryColor = (category) => CATEGORY_META[category]?.color || '#6b7280'

function formatAmount(value) {
  return (value || 0).toLocaleString('sw-TZ')
}
function parseAmount(str) {
  return parseInt(String(str).replace(/[^0-9]/g, ''), 10) || 0
}

function mapTiers(rawTiers) {
  const mapped = {}
  for (const tier of TIERS) {
    mapped[tier] = (rawTiers[tier] || []).map(c => ({
      category: c.category,
      amount: Math.round((c.amount_cents || 0) / 100),
    }))
  }
  return mapped
}

// ── Lock: the fields are read-only until the account password has been checked by the server.
// The server holds a short single-use pass; this page only mirrors it, so it can never grant itself one.
const unlocked = ref(false)
const original = ref('{}')
let relockTimer = null

const amounts = () => JSON.stringify(Object.fromEntries(TIERS.map(tier => [tier, Object.fromEntries((tiers.value[tier] || []).map(c => [c.category, c.amount]))])))
const dirty = computed(() => unlocked.value && amounts() !== original.value)

const changes = computed(() => {
  const was = JSON.parse(original.value)
  return TIERS.flatMap(tier => (tiers.value[tier] || [])
    .filter(c => was[tier]?.[c.category] !== c.amount)
    .map(c => ({ key: `${tier}.${c.category}`, tier: t(TIER_LABEL_KEYS[tier]), label: categoryLabel(c.category), from: was[tier]?.[c.category] ?? 0, to: c.amount })))
})

function setTiers(raw) {
  tiers.value = mapTiers(raw || {})
  original.value = amounts()
}

function relock({ reload = true } = {}) {
  clearTimeout(relockTimer)
  relockTimer = null
  unlocked.value = false
  confirmOpen.value = false
  if (reload) load()   // whatever was typed but not saved is discarded
}

const pwOpen = ref(false)
const password = ref('')
const pwError = ref('')
const unlocking = ref(false)
const confirmOpen = ref(false)

function onPadlock() {
  if (unlocked.value) { relock(); return }
  openPassword()
}
function openPassword(message = '') {
  password.value = ''
  pwError.value = message
  pwOpen.value = true
}
function closePassword() {
  pwOpen.value = false
  password.value = ''
  pwError.value = ''
}
watch(pwOpen, async (open) => {
  if (!open) return
  await nextTick()
  // After the modal's own focus handling at the end of its fade-in.
  setTimeout(() => document.querySelector('[data-pf-password]')?.focus(), 450)
})

async function submitPassword() {
  if (!password.value || unlocking.value) return
  unlocking.value = true
  pwError.value = ''
  try {
    const { data } = await api.post('/primary-fee-categories/unlock', { password: password.value })
    closePassword()
    saved.value = false
    unlocked.value = true
    // The server's pass runs out on its own; the page locks again at the same moment.
    const ms = Math.max(1000, new Date(data.unlocked_until).getTime() - Date.now())
    clearTimeout(relockTimer)
    relockTimer = setTimeout(() => relock(), ms)
  } catch (e) {
    pwError.value = e.response?.status === 429
      ? t('primaryFees.tooMany')
      : (e.response?.data?.errors?.password?.[0] || e.response?.data?.message || t('common.loadFailed'))
    password.value = ''
  } finally {
    unlocking.value = false
  }
}

async function load() {
  loading.value = true
  try {
    const { data } = await api.get('/primary-fee-categories')
    setTiers(data.tiers)
  } catch {} finally { loading.value = false }
}

function askConfirm() {
  if (!dirty.value) return
  confirmOpen.value = true
}

async function save() {
  saving.value = true
  saved.value = false
  try {
    const payload = {
      confirm: true,
      tiers: Object.fromEntries(TIERS.map(tier => [
        tier,
        (tiers.value[tier] || []).map(c => ({
          category: c.category,
          amount_cents: Math.round((c.amount || 0) * 100),
        })),
      ])),
    }
    const { data } = await api.put('/primary-fee-categories', payload)
    setTiers(data.tiers)
    relock({ reload: false })   // the pass is spent: the next change asks for the password again
    saved.value = true
  } catch (e) {
    confirmOpen.value = false
    if (e.response?.status === 403 && e.response?.data?.code === 'PASSWORD_REQUIRED') {
      // The pass ran out (or was spent): ask again, keep what was typed.
      unlocked.value = false
      openPassword(e.response.data.message)
    } else {
      await notify.fromError(e)
    }
  } finally { saving.value = false }
}

onBeforeUnmount(() => clearTimeout(relockTimer))
onMounted(load)
</script>

<style scoped>
.pf-dot { display: inline-block; width: 10px; height: 10px; border-radius: 50%; margin-right: 8px; }
.pf-amount { min-width: 240px; }
.pf-lock { padding-left: .6rem; padding-right: .6rem; line-height: 1; }
</style>
