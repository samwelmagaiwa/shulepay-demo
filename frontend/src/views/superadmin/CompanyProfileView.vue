<script setup>
import { ref, computed, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import api from '@/services/api'

const { t } = useI18n()

const FIELDS = ['company_name', 'address', 'phone', 'email', 'tin', 'payment_due_days']
const form = ref(Object.fromEntries(FIELDS.map(f => [f, ''])))
const defaults = ref({})
const effective = ref({})
const loading = ref(true)
const saving = ref(false)
const msg = ref({ type: '', text: '' })
const errors = ref({})

const preview = computed(() => ({
  name: form.value.company_name || defaults.value.company_name,
  address: form.value.address || defaults.value.address,
  phone: form.value.phone || defaults.value.phone,
  email: form.value.email || defaults.value.email,
  tin: form.value.tin || defaults.value.tin,
}))

function apply(data) {
  defaults.value = data.defaults || {}
  effective.value = data.effective || {}
  form.value = Object.fromEntries(FIELDS.map(f => [f, data.data?.[f] ?? '']))
}

async function load() {
  loading.value = true
  try {
    const { data } = await api.get('/superadmin/platform-settings')
    apply(data)
  } catch (e) {
    msg.value = { type: 'err', text: e.response?.data?.message || t('companyProfile.loadFailed') }
  } finally {
    loading.value = false
  }
}

async function save() {
  saving.value = true
  errors.value = {}
  msg.value = { type: '', text: '' }
  try {
    const body = { ...form.value, payment_due_days: form.value.payment_due_days === '' ? null : Number(form.value.payment_due_days) }
    const { data } = await api.put('/superadmin/platform-settings', body)
    apply(data)
    msg.value = { type: 'ok', text: t('companyProfile.saved') }
  } catch (e) {
    errors.value = e.response?.data?.errors || {}
    msg.value = { type: 'err', text: (Object.values(errors.value).flat()[0]) || e.response?.data?.message || t('companyProfile.saveFailed') }
  } finally {
    saving.value = false
  }
}

const fieldErr = f => errors.value[f]?.[0]

onMounted(load)
</script>

<template>
  <div class="cp">
    <div v-if="loading" class="cp-center"><span class="spin"></span></div>
    <div v-else class="cp-grid">
      <form class="cp-card" @submit.prevent="save" novalidate>
        <div class="grid3">
          <label class="f">
            <span>{{ t('companyProfile.name') }}</span>
            <input v-model="form.company_name" maxlength="120" :placeholder="defaults.company_name" />
            <em v-if="fieldErr('company_name')">{{ fieldErr('company_name') }}</em>
          </label>
          <label class="f">
            <span>{{ t('companyProfile.tin') }}</span>
            <input v-model="form.tin" maxlength="20" placeholder="123-456-789" autocomplete="off" />
            <em v-if="fieldErr('tin')">{{ fieldErr('tin') }}</em>
          </label>
          <label class="f">
            <span>{{ t('companyProfile.due') }}</span>
            <input v-model="form.payment_due_days" type="number" min="1" max="60" :placeholder="String(defaults.payment_due_days)" />
            <em v-if="fieldErr('payment_due_days')">{{ fieldErr('payment_due_days') }}</em>
          </label>
          <label class="f">
            <span>{{ t('companyProfile.address') }}</span>
            <input v-model="form.address" maxlength="255" :placeholder="defaults.address" />
            <em v-if="fieldErr('address')">{{ fieldErr('address') }}</em>
          </label>
          <label class="f">
            <span>{{ t('companyProfile.phone') }}</span>
            <input v-model="form.phone" maxlength="20" inputmode="tel" placeholder="+255 7XX XXX XXX" />
            <em v-if="fieldErr('phone')">{{ fieldErr('phone') }}</em>
          </label>
          <label class="f">
            <span>{{ t('companyProfile.email') }}</span>
            <input v-model="form.email" type="email" maxlength="120" :placeholder="defaults.email || 'info@example.com'" />
            <em v-if="fieldErr('email')">{{ fieldErr('email') }}</em>
          </label>
        </div>

        <p v-if="msg.text" class="msg" :class="msg.type">{{ msg.text }}</p>

        <div class="actions">
          <button class="btn-save" type="submit" :disabled="saving">{{ saving ? t('companyProfile.saving') : t('companyProfile.save') }}</button>
        </div>
      </form>

      <aside class="cp-card sheet">
        <h3>{{ t('companyProfile.preview') }}</h3>
        <div class="ph">
          <div class="seal">S</div>
          <div class="lines">
            <b>{{ preview.name }}</b>
            <span v-if="preview.address"><i>{{ t('agreement.doc.address') }}:</i> {{ preview.address }}</span>
            <span v-if="preview.tin"><i>{{ t('agreement.doc.tin') }}:</i> {{ preview.tin }}</span>
            <span v-if="preview.phone"><i>{{ t('agreement.doc.phone') }}:</i> {{ preview.phone }}</span>
            <span v-if="preview.email"><i>{{ t('agreement.doc.email') }}:</i> {{ preview.email }}</span>
          </div>
        </div>
      </aside>
    </div>
  </div>
</template>

<style scoped>
.cp { padding: .9rem 1.5rem 3rem; max-width: 1400px; margin: 0 auto; }
.cp-center { display: grid; place-items: center; padding: 4rem 0; }
.spin { width: 30px; height: 30px; border: 3px solid #d1fae5; border-top-color: #007f3e; border-radius: 50%; animation: sp .8s linear infinite; } @keyframes sp { to { transform: rotate(360deg); } }
.cp-grid { display: grid; grid-template-columns: minmax(0, 2fr) minmax(280px, 1fr); gap: 1.2rem; align-items: start; }
.cp-card { background: #fff; border: 1px solid #e5e7eb; border-radius: 14px; padding: 1.4rem 1.5rem; box-shadow: 0 1px 2px rgba(0,0,0,.04); }
.cp-card h3 { margin: 1.2rem 0 .7rem; padding-bottom: .4rem; border-bottom: 1px solid #f1f5f9; font-size: .72rem; letter-spacing: .12em; text-transform: uppercase; color: #6b7280; }
.cp-card h3:first-child { margin-top: 0; }
.grid3 { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .2rem 1rem; }
.f { display: grid; gap: .25rem; margin-bottom: .6rem; align-content: start; }
.f span { font-size: .78rem; font-weight: 700; color: #374151; }
.f input { padding: .6rem .75rem; border: 1px solid #d1d5db; border-radius: 9px; font: inherit; outline: none; }
.f input:focus { border-color: #007f3e; box-shadow: 0 0 0 3px rgba(0,127,62,.14); }
.f em { color: #b91c1c; font-size: .78rem; font-style: normal; }
.msg { padding: .6rem .8rem; border-radius: 9px; font-size: .86rem; margin: .4rem 0; } .msg.ok { background: #dcfce7; color: #166534; } .msg.err { background: #fee2e2; color: #b91c1c; }
.note { color: #6b7280; font-size: .8rem; margin: .5rem 0 1rem; }
.actions { display: flex; justify-content: flex-end; }
.btn-save { background: #007f3e; color: #fff; border: 0; border-radius: 10px; padding: .65rem 1.4rem; font-weight: 700; cursor: pointer; } .btn-save:disabled { opacity: .6; cursor: not-allowed; }
.sheet { background: #fafafa; }
.ph { display: flex; gap: .9rem; font-family: Georgia, serif; }
.ph .lines { display: grid; gap: .15rem; font-size: .9rem; color: #374151; } .ph b { font-size: 1rem; color: #111827; } .ph i { font-style: normal; color: #6b7280; }
.seal { flex: none; display: grid; place-items: center; width: 44px; height: 44px; border-radius: 50%; background: linear-gradient(135deg, #007f3e, #00b35a); color: #fff; font: 800 1.2rem system-ui, sans-serif; }
@media (max-width: 1100px) { .grid3 { grid-template-columns: 1fr 1fr; } }
@media (max-width: 900px) { .cp-grid { grid-template-columns: 1fr; } }
@media (max-width: 560px) { .grid3 { grid-template-columns: 1fr; } }
</style>
