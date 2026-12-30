<script setup>
import { ref, computed, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import api from '@/services/api'

const { t } = useI18n()

const schools = ref([])
const platform = ref(null)
const balances = ref({})        // school_id -> { remaining, error, low } from the provider
const platformBal = ref(null)
const balLoading = ref(false)
const loading = ref(false)
const error = ref('')
const search = ref('')

const target = ref(null)        // the school whose settings are open
const form = ref({})
const testPhone = ref('')
const saving = ref(false)
const testing = ref(false)
const modalMsg = ref({ type: '', text: '' })

const filtered = computed(() => {
  const q = search.value.trim().toLowerCase()
  return q ? schools.value.filter(s => s.name.toLowerCase().includes(q) || s.slug.toLowerCase().includes(q)) : schools.value
})
const count = mode => schools.value.filter(s => s.mode === mode).length

async function load(fresh = false) {
  loading.value = true
  error.value = ''
  try {
    const { data } = await api.get('/superadmin/sms-service')
    schools.value = data.data
    platform.value = data.platform
  } catch (e) {
    error.value = e.response?.data?.message || t('smsService.loadFailed')
  } finally {
    loading.value = false
  }
  loadBalances(fresh === true)
}

// The provider answers more slowly than our own database, so the table shows first and the balances fill in.
async function loadBalances(fresh = false) {
  balLoading.value = true
  try {
    const { data } = await api.get('/superadmin/sms-service/balances', { params: fresh ? { fresh: 1 } : {} })
    balances.value = data.data || {}
    platformBal.value = data.platform || null
  } catch {
    balances.value = {}
  } finally {
    balLoading.value = false
  }
}

const num = n => Number(n).toLocaleString()
// "20 / 2,000": messages sent so far out of everything the account has held since counting began.
function usage(s) {
  const b = balances.value[s.school_id]
  if (s.mode === 'disabled' && !b) return null
  if (b && b.remaining != null) {
    const total = s.sent_count + b.remaining
    return { text: `${num(s.sent_count)} / ${num(total)}`, left: b.remaining, pct: total ? Math.min(100, Math.round(s.sent_count / total * 100)) : 0, low: b.low }
  }
  if (b?.error) return { text: num(s.sent_count), error: b.error }
  if (s.mode === 'platform') return { text: num(s.sent_count), shared: true }
  return balLoading.value ? { pending: true } : (s.has_keys ? { text: num(s.sent_count), error: t('smsService.unknown') } : null)
}

function open(s) {
  target.value = s
  form.value = { mode: s.mode, provider: s.provider || 'kilakona', sender_id: s.sender_id || '', api_key: '', secret_key: '' }
  testPhone.value = ''
  modalMsg.value = { type: '', text: '' }
}
function close() { target.value = null }

function merge(updated) {
  const i = schools.value.findIndex(s => s.school_id === updated.school_id)
  if (i >= 0) schools.value[i] = updated
  target.value = updated
}

function errorText(e) {
  const errs = e.response?.data?.errors
  return (errs && Object.values(errs).flat()[0]) || e.response?.data?.message || t('smsService.saveFailed')
}

async function save() {
  saving.value = true
  modalMsg.value = { type: '', text: '' }
  try {
    const { data } = await api.put(`/superadmin/schools/${target.value.school_id}/sms-service`, form.value)
    merge(data.data)
    form.value.api_key = ''
    form.value.secret_key = ''
    form.value.mode = data.data.mode
    modalMsg.value = data.reverted_to_platform
      ? { type: 'warn', text: t('smsService.revertedToPlatform') }
      : { type: 'ok', text: t('smsService.saved') }
    loadBalances(true)
  } catch (e) {
    modalMsg.value = { type: 'err', text: errorText(e) }
  } finally {
    saving.value = false
  }
}

async function sendTest() {
  testing.value = true
  modalMsg.value = { type: '', text: '' }
  try {
    // Keys typed but not saved yet are saved first, so the test uses exactly what is on screen.
    if (form.value.api_key || form.value.secret_key || form.value.sender_id !== (target.value.sender_id || '') || form.value.provider !== target.value.provider) {
      const keepMode = target.value.mode
      const { data } = await api.put(`/superadmin/schools/${target.value.school_id}/sms-service`, { ...form.value, mode: keepMode })
      merge(data.data)
      form.value.api_key = ''
      form.value.secret_key = ''
      form.value.mode = data.data.mode
    }
    const { data } = await api.post(`/superadmin/schools/${target.value.school_id}/sms-service/test`, { phone: testPhone.value })
    merge(data.data)
    modalMsg.value = { type: 'ok', text: t('smsService.testOk') }
    loadBalances(true)
  } catch (e) {
    if (e.response?.data?.data) merge(e.response.data.data)
    modalMsg.value = { type: 'err', text: e.response?.data?.error || errorText(e) }
  } finally {
    testing.value = false
  }
}

const toggling = ref(null)
async function toggle(s) {
  // On: the school's own account if it has been tested, otherwise the shared ShulePay account.
  const on = s.mode === 'disabled'
  const mode = !on ? 'disabled' : (s.verified_at && s.has_keys ? 'custom' : 'platform')
  toggling.value = s.school_id
  error.value = ''
  try {
    const { data } = await api.put(`/superadmin/schools/${s.school_id}/sms-service`, { mode })
    const i = schools.value.findIndex(x => x.school_id === s.school_id)
    if (i >= 0) schools.value[i] = data.data
  } catch (e) {
    error.value = errorText(e)
  } finally {
    toggling.value = null
  }
}

const canUseOwn = computed(() => !!target.value?.verified_at && !!target.value?.has_keys)

onMounted(load)
</script>

<template>
  <div class="sms-page">
    <div class="toolbar">
      <input v-model="search" class="search-input" :placeholder="t('smsService.search')" />
      <button class="btn-refresh" :disabled="loading || balLoading" @click="load(true)">{{ loading ? '…' : t('smsService.refresh') }}</button>
    </div>

    <p v-if="error" class="msg err">{{ error }}</p>

    <div v-if="platform" class="platform-card">
      <div>
        <strong>{{ t('smsService.platformAccount') }}</strong>
      </div>
      <div class="platform-facts">
        <span>{{ t('smsService.provider') }}: <b>{{ platform.driver }}</b></span>
        <span>{{ t('smsService.sender') }}: <b>{{ platform.sender_id }}</b></span>
        <span v-if="platformBal?.remaining != null" :class="{ bad: platformBal.low }"><b>{{ num(platformBal.remaining) }}</b> {{ t('smsService.left', { n: '' }).trim() }}</span>
        <span class="badge" :class="platform.enabled ? 'b-green' : 'b-red'">{{ platform.enabled ? t('smsService.globalOn') : t('smsService.globalOff') }}</span>
      </div>
    </div>

    <div class="stat-row">
      <div class="stat"><span class="num">{{ schools.length }}</span><span class="lbl">{{ t('smsService.total') }}</span></div>
      <div class="stat"><span class="num">{{ count('platform') }}</span><span class="lbl">{{ t('smsService.modes.platform') }}</span></div>
      <div class="stat"><span class="num">{{ count('custom') }}</span><span class="lbl">{{ t('smsService.modes.custom') }}</span></div>
      <div class="stat"><span class="num">{{ count('disabled') }}</span><span class="lbl">{{ t('smsService.modes.disabled') }}</span></div>
    </div>

    <div class="table-card">
      <table>
        <thead>
          <tr>
            <th>{{ t('smsService.school') }}</th>
            <th>{{ t('smsService.allowed') }}</th>
            <th>{{ t('smsService.mode') }}</th>
            <th>{{ t('smsService.usage') }}</th>
            <th>{{ t('smsService.provider') }}</th>
            <th>{{ t('smsService.sender') }}</th>
            <th>{{ t('smsService.verified') }}</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="loading && !schools.length"><td colspan="8" class="empty">…</td></tr>
          <tr v-else-if="!filtered.length"><td colspan="8" class="empty">{{ t('smsService.none') }}</td></tr>
          <tr v-for="s in filtered" :key="s.school_id">
            <td><div class="name">{{ s.name }}</div><div class="muted small">{{ s.slug }}</div></td>
            <td>
              <label class="switch" :title="s.mode === 'disabled' ? t('smsService.turnOn') : t('smsService.turnOff')">
                <input type="checkbox" :checked="s.mode !== 'disabled'" :disabled="toggling === s.school_id" @change="toggle(s)" />
                <span class="slider"></span>
              </label>
            </td>
            <td><span class="badge" :class="{ 'b-green': s.mode === 'custom', 'b-gray': s.mode === 'platform', 'b-red': s.mode === 'disabled' }">{{ t('smsService.modes.' + s.mode) }}</span></td>
            <td class="usage">
              <template v-if="usage(s)">
                <span v-if="usage(s).pending" class="muted">…</span>
                <template v-else>
                  <span class="use-text" :class="{ bad: usage(s).low }" :title="usage(s).error">{{ usage(s).text }}<small v-if="usage(s).shared" class="muted shared"> {{ t('smsService.sharedShort') }}</small></span>
                  <span v-if="usage(s).pct != null" class="bar"><i :class="{ low: usage(s).low }" :style="{ width: usage(s).pct + '%' }"></i></span>
                  <small v-if="usage(s).left != null" :class="usage(s).low ? 'bad' : 'muted'">{{ t('smsService.left', { n: num(usage(s).left) }) }}</small>
                </template>
              </template>
              <span v-else class="muted">—</span>
            </td>
            <td>{{ s.provider || '—' }}</td>
            <td>{{ s.mode === 'custom' ? s.sender_id : (s.mode === 'platform' ? platform?.sender_id : '—') }}</td>
            <td>
              <span v-if="s.verified_at" class="ok">✓ {{ s.verified_at.slice(0, 10) }}</span>
              <span v-else-if="s.last_error" class="bad" :title="s.last_error">✕ {{ t('smsService.failed') }}</span>
              <span v-else class="muted">—</span>
            </td>
            <td class="right"><button class="btn-manage" @click="open(s)">{{ t('smsService.manage') }}</button></td>
          </tr>
        </tbody>
      </table>
    </div>

    <div v-if="target" class="overlay" @click.self="close">
      <div class="sm-card" role="dialog" aria-modal="true">
        <div class="sm-head">
          <strong>{{ target.name }}</strong>
          <button class="x" :aria-label="t('common.close')" @click="close">×</button>
        </div>

        <div class="sm-body">
          <div class="seg" role="radiogroup" :aria-label="t('smsService.mode')">
            <label :class="{ on: form.mode === 'platform' }"><input v-model="form.mode" type="radio" value="platform" />{{ t('smsService.modes.platform') }}</label>
            <label :class="{ on: form.mode === 'custom', off: !canUseOwn }"><input v-model="form.mode" type="radio" value="custom" :disabled="!canUseOwn" />{{ t('smsService.modes.custom') }}</label>
            <label :class="{ on: form.mode === 'disabled' }"><input v-model="form.mode" type="radio" value="disabled" />{{ t('smsService.modes.disabled') }}</label>
          </div>

          <div class="grid">
            <div>
              <label class="lbl-block">{{ t('smsService.provider') }}</label>
              <select v-model="form.provider" class="input"><option value="kilakona">Kilakona</option><option value="beem">Beem</option></select>
            </div>
            <div>
              <label class="lbl-block">{{ t('smsService.sender') }}</label>
              <input v-model="form.sender_id" class="input" maxlength="11" autocomplete="off" placeholder="MAGRETH SCH" />
            </div>
            <div>
              <label class="lbl-block">API key</label>
              <input v-model="form.api_key" class="input" type="password" autocomplete="new-password" :placeholder="target.api_key_hint || ''" />
            </div>
            <div>
              <label class="lbl-block">Secret key</label>
              <input v-model="form.secret_key" class="input" type="password" autocomplete="new-password" :placeholder="target.has_keys ? '••••••••' : ''" />
            </div>
          </div>

          <div class="test-row">
            <input v-model="testPhone" class="input" inputmode="tel" placeholder="07XXXXXXXX" />
            <button class="btn-test" :disabled="testing || !testPhone" @click="sendTest">{{ testing ? '…' : t('smsService.sendTest') }}</button>
          </div>
          <p v-if="target.verified_at" class="ok small">✓ {{ t('smsService.verifiedOn', { date: target.verified_at }) }}</p>
          <p v-else-if="target.last_error" class="bad small">✕ {{ target.last_error }}</p>

          <p v-if="modalMsg.text" class="msg" :class="modalMsg.type">{{ modalMsg.text }}</p>
        </div>

        <div class="sm-foot">
          <button class="btn-cancel" @click="close">{{ t('common.close') }}</button>
          <button class="btn-save" :disabled="saving" @click="save">{{ saving ? '…' : t('smsService.save') }}</button>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.sms-page { padding: 1.25rem 1.5rem; min-height: 100%; }
.toolbar { display: flex; gap: .75rem; margin-bottom: 1rem; flex-wrap: wrap; }
.search-input { flex: 1; min-width: 200px; padding: .5rem .75rem; border: 1px solid #d1d5db; border-radius: 8px; font-size: .875rem; background: #fff; color: #111827; outline: none; }
.search-input:focus, .input:focus { border-color: #007f3e; box-shadow: 0 0 0 3px rgba(0,127,62,.1); }
.btn-refresh { padding: .5rem 1rem; border: 1px solid #d1d5db; border-radius: 8px; background: #fff; color: #374151; font-size: .875rem; cursor: pointer; }
.btn-refresh:hover { border-color: #007f3e; color: #007f3e; }
.platform-card { display: flex; justify-content: space-between; gap: 1rem; flex-wrap: wrap; align-items: center; background: #fff; border: 1px solid #e5e7eb; border-left: 4px solid #2563eb; border-radius: 10px; padding: .9rem 1.25rem; margin-bottom: 1rem; }
.platform-facts { display: flex; gap: 1rem; align-items: center; flex-wrap: wrap; font-size: .875rem; color: #374151; }
.stat-row { display: flex; gap: 1rem; margin-bottom: 1rem; flex-wrap: wrap; }
.stat { flex: 1; min-width: 110px; background: #fff; border: 1px solid #e5e7eb; border-radius: 10px; padding: .9rem 1.1rem; display: flex; flex-direction: column; gap: .2rem; }
.num { font-size: 1.5rem; font-weight: 700; color: #111827; line-height: 1; }
.lbl { font-size: .72rem; color: #6b7280; text-transform: uppercase; letter-spacing: .05em; font-weight: 600; }
.table-card { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; overflow-x: auto; }
table { width: 100%; border-collapse: collapse; font-size: .875rem; }
thead th { text-align: left; padding: .7rem 1rem; background: #f9fafb; color: #6b7280; font-weight: 700; font-size: .72rem; text-transform: uppercase; letter-spacing: .06em; border-bottom: 1px solid #e5e7eb; white-space: nowrap; }
tbody tr { border-bottom: 1px solid #f3f4f6; }
tbody tr:last-child { border-bottom: none; }
tbody td { padding: .7rem 1rem; color: #374151; vertical-align: middle; }
.name { font-weight: 600; color: #111827; }
.muted { color: #6b7280; }
.small { font-size: .75rem; }
.empty { text-align: center; padding: 2.5rem 1rem; color: #9ca3af; }
.right { text-align: right; }
.badge { display: inline-block; padding: .2rem .6rem; border-radius: 999px; font-size: .72rem; font-weight: 700; white-space: nowrap; }
.b-green { background: #dcfce7; color: #15803d; }
.b-gray { background: #f3f4f6; color: #4b5563; }
.b-red { background: #fee2e2; color: #dc2626; }
.ok { color: #15803d; }
.bad { color: #dc2626; }
.switch { position: relative; display: inline-block; width: 40px; height: 22px; }
.switch input { opacity: 0; width: 0; height: 0; }
.slider { position: absolute; inset: 0; background: #d1d5db; border-radius: 999px; cursor: pointer; transition: background .15s; }
.slider::before { content: ''; position: absolute; width: 16px; height: 16px; left: 3px; top: 3px; background: #fff; border-radius: 50%; transition: transform .15s; box-shadow: 0 1px 2px rgba(0,0,0,.3); }
.switch input:checked + .slider { background: #007f3e; }
.switch input:checked + .slider::before { transform: translateX(18px); }
.switch input:focus-visible + .slider { box-shadow: 0 0 0 3px rgba(0,127,62,.25); }
.switch input:disabled + .slider { opacity: .5; cursor: wait; }
.btn-manage { padding: .35rem .8rem; border: 1px solid #007f3e; border-radius: 8px; background: #f0fdf4; color: #007f3e; font-size: .8rem; font-weight: 600; cursor: pointer; }
.btn-manage:hover { background: #dcfce7; }
.msg { padding: .6rem .8rem; border-radius: 8px; font-size: .85rem; margin: .75rem 0 0; }
.msg.ok { background: #dcfce7; color: #15803d; }
.msg.err { background: #fee2e2; color: #b91c1c; }
.msg.warn { background: #fef9c3; color: #854d0e; }
.overlay { position: fixed; inset: 0; background: rgba(17,24,39,.5); display: flex; align-items: center; justify-content: center; padding: 1rem; z-index: 2000; }
.sm-card { position: relative; background: #fff; border-radius: 14px; width: 100%; max-width: 440px; max-height: 92vh; height: auto; display: flex; flex-direction: column; box-shadow: 0 20px 50px rgba(0,0,0,.25); }
.sm-head { display: flex; justify-content: space-between; align-items: center; padding: .8rem 1.1rem; border-bottom: 1px solid #e5e7eb; }
.x { border: none; background: none; font-size: 1.5rem; line-height: 1; cursor: pointer; color: #6b7280; }
.sm-body { padding: .9rem 1.1rem; overflow-y: auto; }
.sm-foot { display: flex; justify-content: flex-end; gap: .6rem; padding: .7rem 1.1rem; border-top: 1px solid #e5e7eb; }
.lbl-block { display: block; font-size: .75rem; font-weight: 700; color: #374151; margin-bottom: .3rem; text-transform: uppercase; letter-spacing: .03em; }
.seg { display: grid; grid-template-columns: repeat(3, 1fr); gap: .35rem; background: #f3f4f6; padding: .25rem; border-radius: 10px; margin-bottom: .9rem; }
.seg label { display: flex; align-items: center; justify-content: center; text-align: center; padding: .45rem .4rem; border-radius: 8px; font-size: .78rem; font-weight: 600; color: #4b5563; cursor: pointer; line-height: 1.15; }
.seg label.on { background: #fff; color: #007f3e; box-shadow: 0 1px 3px rgba(0,0,0,.12); }
.seg label.off { opacity: .45; cursor: not-allowed; }
.seg input { position: absolute; opacity: 0; width: 0; height: 0; }
.usage { white-space: nowrap; min-width: 130px; }
.use-text { font-weight: 700; color: #111827; font-variant-numeric: tabular-nums; }
.shared { margin-left: .3rem; font-weight: 500; }
.use-text.bad { color: #dc2626; }
.bar { display: block; width: 100%; max-width: 120px; height: 5px; background: #e5e7eb; border-radius: 999px; margin: .25rem 0 .15rem; overflow: hidden; }
.bar i { display: block; height: 100%; background: #007f3e; border-radius: 999px; }
.bar i.low { background: #dc2626; }
.grid { display: grid; grid-template-columns: 1fr 1fr; gap: .6rem .75rem; }
.input { width: 100%; padding: .5rem .7rem; border: 1px solid #d1d5db; border-radius: 8px; font-size: .875rem; background: #fff; color: #111827; outline: none; box-sizing: border-box; }
.test-row { display: flex; gap: .6rem; margin-top: .75rem; }
.btn-test { padding: .5rem .9rem; border: 1px solid #2563eb; border-radius: 8px; background: #eff6ff; color: #1d4ed8; font-weight: 600; font-size: .85rem; cursor: pointer; white-space: nowrap; }
.btn-test:disabled, .btn-save:disabled { opacity: .5; cursor: not-allowed; }
.btn-cancel { padding: .5rem 1rem; border: 1px solid #d1d5db; border-radius: 8px; background: #fff; color: #374151; cursor: pointer; }
.btn-save { padding: .5rem 1.2rem; border: none; border-radius: 8px; background: #007f3e; color: #fff; font-weight: 600; cursor: pointer; }
@media (max-width: 560px) { .grid { grid-template-columns: 1fr; } }
</style>
