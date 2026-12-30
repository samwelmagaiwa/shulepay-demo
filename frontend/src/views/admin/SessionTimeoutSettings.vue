<script setup>
import { ref, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import api from '@/services/api'

const { t } = useI18n()

const idleMinutes    = ref(30)
const warningSeconds = ref(60)
const bounds         = ref(null)
const loading        = ref(false)
const saving         = ref(false)
const success        = ref('')
const error           = ref('')
const fieldErrors     = ref({})

async function load() {
  loading.value = true
  error.value = ''
  try {
    const { data } = await api.get('/session-settings')
    idleMinutes.value    = data.idle_minutes
    warningSeconds.value = data.warning_seconds
    bounds.value          = data.bounds
  } catch {
    error.value = t('sessionSettings.loadFailed')
  } finally {
    loading.value = false
  }
}

async function save() {
  saving.value = true
  success.value = ''
  error.value = ''
  fieldErrors.value = {}
  try {
    const { data } = await api.put('/session-settings', {
      idle_minutes: idleMinutes.value,
      warning_seconds: warningSeconds.value,
    })
    idleMinutes.value    = data.idle_minutes
    warningSeconds.value = data.warning_seconds
    bounds.value           = data.bounds
    success.value = t('sessionSettings.saved')
    setTimeout(() => { success.value = '' }, 3000)
  } catch (e) {
    fieldErrors.value = e.response?.data?.errors || {}
    const first = Object.values(fieldErrors.value)[0]
    error.value = (Array.isArray(first) ? first[0] : first)
               || e.response?.data?.message
               || t('sessionSettings.saveFailed')
  } finally {
    saving.value = false
  }
}

onMounted(load)
</script>

<template>
  <div class="st">
    <form class="st-card" @submit.prevent="save" novalidate>
      <div class="grid3">
        <label class="f">
          <span>{{ t('sessionSettings.idleMinutes') }} ({{ t('sessionSettings.minutes') }})</span>
          <input
            v-model.number="idleMinutes"
            type="number"
            :placeholder="bounds ? `${bounds.idle_minutes.min}–${bounds.idle_minutes.max}` : ''"
            :min="bounds?.idle_minutes?.min"
            :max="bounds?.idle_minutes?.max"
            :disabled="loading"
          />
          <em v-if="fieldErrors.idle_minutes">{{ fieldErrors.idle_minutes[0] }}</em>
        </label>
        <label class="f">
          <span>{{ t('sessionSettings.warningSeconds') }} ({{ t('sessionSettings.seconds') }})</span>
          <input
            v-model.number="warningSeconds"
            type="number"
            :placeholder="bounds ? `${bounds.warning_seconds.min}–${bounds.warning_seconds.max}` : ''"
            :min="bounds?.warning_seconds?.min"
            :max="bounds?.warning_seconds?.max"
            :disabled="loading"
          />
          <em v-if="fieldErrors.warning_seconds">{{ fieldErrors.warning_seconds[0] }}</em>
        </label>
      </div>

      <p v-if="success" class="msg ok">{{ success }}</p>
      <p v-if="error" class="msg err">{{ error }}</p>

      <div class="actions">
        <button class="btn-save" type="submit" :disabled="saving || loading">{{ t('common.save') }}</button>
      </div>
    </form>
  </div>
</template>

<style scoped>
.st { padding: .9rem 1.5rem 3rem; max-width: 1400px; margin: 0 auto; }
.st-card { background: #fff; border: 1px solid #e5e7eb; border-radius: 14px; padding: 1.4rem 1.5rem; box-shadow: 0 1px 2px rgba(0,0,0,.04); }
.grid3 { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .2rem 1rem; }
.f { display: grid; gap: .25rem; margin-bottom: .6rem; align-content: start; }
.f span { font-size: .78rem; font-weight: 700; color: #374151; }
.f input { padding: .6rem .75rem; border: 1px solid #d1d5db; border-radius: 9px; font: inherit; outline: none; }
.f input:focus { border-color: #007f3e; box-shadow: 0 0 0 3px rgba(0,127,62,.14); }
.f em { color: #b91c1c; font-size: .78rem; font-style: normal; }
.msg { padding: .6rem .8rem; border-radius: 9px; font-size: .86rem; margin: .4rem 0; } .msg.ok { background: #dcfce7; color: #166534; } .msg.err { background: #fee2e2; color: #b91c1c; }
.actions { display: flex; justify-content: flex-end; }
.btn-save { background: #007f3e; color: #fff; border: 0; border-radius: 10px; padding: .65rem 1.4rem; font-weight: 700; cursor: pointer; } .btn-save:disabled { opacity: .6; cursor: not-allowed; }
@media (max-width: 1100px) { .grid3 { grid-template-columns: 1fr 1fr; } }
@media (max-width: 560px) { .grid3 { grid-template-columns: 1fr; } }
</style>
