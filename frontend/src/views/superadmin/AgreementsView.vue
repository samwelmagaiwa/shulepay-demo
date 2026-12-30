<script setup>
import { ref, computed, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import api from '@/services/api'

const { t } = useI18n()

const rows = ref([])
const loading = ref(false)
const error = ref('')
const filter = ref('submitted')
const open = ref(null) // detail of the agreement being reviewed
const loadingOne = ref(false)
const note = ref('')
const password = ref('')
const busy = ref(false)
const modalMsg = ref('')

const STATUSES = ['all', 'submitted', 'accepted', 'active', 'rejected']
const money = (cents, cur = 'TZS') => `${cur} ${Math.round((cents || 0) / 100).toLocaleString('en-US')}`
const counts = computed(() => Object.fromEntries(STATUSES.map(s => [s, s === 'all' ? rows.value.length : rows.value.filter(r => r.status === s).length])))
const shown = computed(() => (filter.value === 'all' ? rows.value : rows.value.filter(r => r.status === filter.value)))

async function load() {
  loading.value = true
  error.value = ''
  try {
    const { data } = await api.get('/superadmin/agreements')
    rows.value = data.data
  } catch (e) {
    error.value = e.response?.data?.message || t('agreements.loadFailed')
  } finally {
    loading.value = false
  }
}

async function review(row) {
  loadingOne.value = true
  note.value = ''
  password.value = ''
  modalMsg.value = ''
  open.value = { ...row, document: null }
  try {
    const { data } = await api.get(`/superadmin/agreements/${row.id}`)
    open.value = data.data
  } catch (e) {
    modalMsg.value = e.response?.data?.message || t('agreements.loadFailed')
  } finally {
    loadingOne.value = false
  }
}

async function decide(kind) {
  modalMsg.value = ''
  if (kind === 'reject' && !note.value.trim()) { modalMsg.value = t('agreements.needsNote'); return }
  if (kind === 'accept' && !password.value) { modalMsg.value = t('agreements.needsPassword'); return }
  busy.value = true
  try {
    await api.post(`/superadmin/agreements/${open.value.id}/${kind}`, { note: note.value.trim() || undefined, password: kind === 'accept' ? password.value : undefined })
    open.value = null
    await load()
  } catch (e) {
    const errs = e.response?.data?.errors
    modalMsg.value = (errs && Object.values(errs).flat()[0]) || e.response?.data?.message || t('agreements.loadFailed')
  } finally {
    password.value = ''
    busy.value = false
  }
}

onMounted(load)
</script>

<template>
  <div class="agm">
    <div class="agm-tabs" role="tablist" :aria-label="t('agreements.title')">
      <button v-for="s in STATUSES" :key="s" role="tab" :class="{ on: filter === s }" :aria-selected="filter === s" @click="filter = s">
        {{ t('agreements.filters.' + s) }} <span class="n">{{ counts[s] }}</span>
      </button>
      <span class="grow"></span>
      <button class="btn-s" :disabled="loading" @click="load">↻ {{ t('agreements.refresh') }}</button>
    </div>

    <p v-if="error" class="agm-err">{{ error }}</p>
    <div class="agm-card">
      <table>
        <thead>
          <tr>
            <th>{{ t('agreements.cols.ref') }}</th><th>{{ t('agreements.cols.school') }}</th><th>{{ t('agreements.cols.package') }}</th>
            <th class="r">{{ t('agreements.cols.amount') }}</th><th>{{ t('agreements.cols.signed') }}</th><th>{{ t('agreements.cols.status') }}</th><th></th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="loading"><td colspan="7" class="c">…</td></tr>
          <tr v-else-if="!shown.length"><td colspan="7" class="c">{{ t('agreements.none') }}</td></tr>
          <tr v-for="r in shown" :key="r.id">
            <td><code>{{ r.reference }}</code></td>
            <td><b>{{ r.school }}</b><small>{{ t('agreements.students', { n: r.student_count }) }}</small></td>
            <td>{{ r.plan.toUpperCase() }} · {{ r.months }}m</td>
            <td class="r">{{ money(r.amount_cents, r.currency) }}</td>
            <td>{{ r.signed_at }}</td>
            <td><span class="pill" :class="r.status">{{ t('agreements.status.' + r.status) }}</span></td>
            <td class="r"><button class="btn-s primary" @click="review(r)">{{ t('agreements.view') }}</button></td>
          </tr>
        </tbody>
      </table>
    </div>

    <div v-if="open" class="agm-overlay" @click.self="!busy && (open = null)">
      <div class="agm-modal" role="dialog" aria-modal="true">
        <div class="agm-mhead">
          <div><b>{{ open.reference }}</b> · {{ open.school }}</div>
          <button class="x" @click="open = null" :aria-label="t('agreements.close')">✕</button>
        </div>

        <div class="agm-body">
          <p v-if="loadingOne" class="c">…</p>
          <template v-else-if="open.document">
            <p v-if="open.integrity?.content && open.integrity?.signature" class="agm-ok">✔ {{ t('agreements.integrityOk') }}</p>
            <p v-else class="agm-err">⚠ {{ t('agreements.integrityBad') }}</p>

            <dl class="meta">
              <div><dt>{{ t('agreements.signedBy') }}</dt><dd>{{ open.signature.signer_name }} ({{ open.signature.signer_email }})</dd></div>
              <div><dt>{{ t('agreements.at') }}</dt><dd>{{ open.signature.signed_at }}</dd></div>
              <div><dt>{{ t('agreements.ip') }}</dt><dd>{{ open.signature.ip }}</dd></div>
              <div><dt>{{ t('agreements.device') }}</dt><dd class="wrap">{{ open.signature.user_agent }}</dd></div>
              <div><dt>{{ t('agreements.hash') }}</dt><dd class="mono">{{ open.signature.content_hash }}</dd></div>
            </dl>

            <article class="doc">
              <h3>{{ open.document.title }}</h3>
              <div class="sum">
                <div v-for="row in open.document.summary" :key="row.label"><span>{{ row.label }}</span><b>{{ row.value }}</b></div>
              </div>
              <section v-for="part in open.document.parts" :key="part.key">
                <h4>{{ part.letter }}. {{ part.title }}</h4>
                <p v-for="c in part.clauses" :key="c.no"><b>{{ c.no }} {{ c.title }}.</b> {{ c.text }}</p>
              </section>
            </article>

            <div v-if="open.status === 'submitted'" class="decide">
              <label>{{ t('agreements.note') }}</label>
              <textarea v-model="note" rows="2" maxlength="500" :placeholder="t('agreements.notePlaceholder')"></textarea>
              <label>{{ t('agreements.signPassword') }}</label>
              <input v-model="password" type="password" autocomplete="current-password" :placeholder="t('agreements.signPasswordHint')" @keyup.enter="decide('accept')" />
            </div>
            <template v-else>
              <p v-if="open.review_note" class="agm-note">{{ open.review_note }}</p>
              <p v-if="open.countersignature" :class="open.countersignature.valid ? 'agm-ok' : 'agm-err'">
                {{ open.countersignature.valid ? '✔' : '⚠' }}
                {{ t('agreements.countersigned', { name: open.countersignature.name, at: open.countersignature.signed_at }) }}
              </p>
            </template>
          </template>
          <p v-if="modalMsg" class="agm-err">{{ modalMsg }}</p>
        </div>

        <div class="agm-mfoot">
          <button class="btn-s" @click="open = null">{{ t('agreements.close') }}</button>
          <template v-if="open.document && open.status === 'submitted'">
            <button class="btn-s danger" :disabled="busy" @click="decide('reject')">{{ t('agreements.reject') }}</button>
            <button class="btn-s primary" :disabled="busy || !(open.integrity?.content && open.integrity?.signature)" @click="decide('accept')">{{ t('agreements.accept') }}</button>
          </template>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.agm { padding: .9rem 1.5rem 2rem; max-width: 1760px; margin: 0 auto; }
.agm-tabs { display: flex; align-items: center; gap: .4rem; flex-wrap: wrap; margin-bottom: 1rem; } .grow { flex: 1; }
.agm-tabs button { border: 1px solid #d1d5db; background: #fff; border-radius: 999px; padding: .35rem .9rem; cursor: pointer; font-size: .84rem; color: #374151; }
.agm-tabs button.on { background: #007f3e; border-color: #007f3e; color: #fff; }
.agm-tabs .n { margin-left: .3rem; background: rgba(0,0,0,.12); border-radius: 999px; padding: 0 .45rem; font-size: .72rem; }
.agm-card { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; overflow-x: auto; }
table { width: 100%; border-collapse: collapse; font-size: .88rem; } th { text-align: left; padding: .7rem .9rem; color: #6b7280; font-size: .72rem; text-transform: uppercase; letter-spacing: .06em; border-bottom: 1px solid #e5e7eb; }
td { padding: .7rem .9rem; border-bottom: 1px solid #f3f4f6; vertical-align: middle; } td small { display: block; color: #9ca3af; font-size: .74rem; }
.r { text-align: right; } .c { text-align: center; color: #9ca3af; padding: 1.5rem; }
.pill { padding: .2rem .6rem; border-radius: 999px; font-size: .74rem; font-weight: 700; background: #f3f4f6; color: #6b7280; }
.pill.submitted { background: #fef3c7; color: #92400e; } .pill.accepted { background: #dbeafe; color: #1e40af; } .pill.active { background: #dcfce7; color: #166534; } .pill.rejected { background: #fee2e2; color: #991b1b; }
.btn-s { border: 1px solid #d1d5db; background: #fff; border-radius: 8px; padding: .4rem .9rem; cursor: pointer; font-size: .84rem; }
.btn-s.primary { background: #007f3e; border-color: #007f3e; color: #fff; } .btn-s.danger { background: #fff; border-color: #dc2626; color: #dc2626; } .btn-s:disabled { opacity: .5; cursor: not-allowed; }
.agm-err { background: #fee2e2; color: #b91c1c; border-radius: 8px; padding: .6rem .8rem; font-size: .85rem; } .agm-ok { background: #dcfce7; color: #166534; border-radius: 8px; padding: .6rem .8rem; font-size: .85rem; }
.agm-note { background: #f3f4f6; border-radius: 8px; padding: .6rem .8rem; }
.agm-overlay { position: fixed; inset: 0; z-index: 1050; background: rgba(17,24,39,.55); display: grid; place-items: center; padding: 1rem; }
.agm-modal { background: #fff; width: 100%; max-width: 820px; max-height: 92vh; border-radius: 14px; display: flex; flex-direction: column; overflow: hidden; }
.agm-mhead { display: flex; justify-content: space-between; align-items: center; padding: .9rem 1.2rem; border-bottom: 1px solid #e5e7eb; } .x { border: 0; background: none; font-size: 1.1rem; cursor: pointer; }
.agm-body { padding: 1rem 1.2rem; overflow-y: auto; display: grid; gap: .9rem; }
.agm-mfoot { display: flex; justify-content: flex-end; gap: .5rem; padding: .8rem 1.2rem; border-top: 1px solid #e5e7eb; }
.meta { display: grid; gap: .3rem; margin: 0; font-size: .84rem; } .meta div { display: grid; grid-template-columns: 150px 1fr; gap: .5rem; } .meta dt { color: #6b7280; } .meta dd { margin: 0; } .wrap { word-break: break-word; } .mono { font-family: ui-monospace, monospace; font-size: .74rem; word-break: break-all; }
.doc { border: 1px solid #e5e7eb; border-radius: 10px; padding: 1rem 1.2rem; max-height: 340px; overflow-y: auto; font-size: .85rem; line-height: 1.6; background: #fafafa; }
.doc h3 { margin: 0 0 .6rem; font-size: 1.05rem; } .doc h4 { margin: 1rem 0 .3rem; font-size: .9rem; text-transform: uppercase; } .doc p { margin: 0 0 .4rem; }
.sum { display: grid; gap: .2rem; background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px; padding: .6rem .8rem; } .sum div { display: flex; justify-content: space-between; }
.decide input { width: 100%; border: 1px solid #d1d5db; border-radius: 8px; padding: .5rem .7rem; font: inherit; }
.decide label { display: block; font-size: .76rem; font-weight: 700; text-transform: uppercase; color: #374151; margin-bottom: .3rem; } .decide textarea { width: 100%; border: 1px solid #d1d5db; border-radius: 8px; padding: .5rem .7rem; font: inherit; }
</style>
