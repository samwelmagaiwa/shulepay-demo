<script setup>
import { ref, computed, onMounted, onBeforeUnmount, nextTick } from 'vue'
import { useI18n } from 'vue-i18n'
import api from '@/services/api'

const { t } = useI18n()

// ── State ────────────────────────────────────────────────────────────────────
const loading = ref(true)
const loadError = ref('')
const step = ref(1) // 1 package · 2 agreement · 3 done
const options = ref(null)
const months = ref(12)
const plan = ref('')
const doc = ref(null)
const loadingDoc = ref(false)
const current = ref(null) // the school's latest agreement, if any

const agreeTerms = ref(false)
const agreePrivacy = ref(false)
const showSign = ref(false)
const password = ref('')
const confirmPassword = ref('')
const showPw = ref(false)
const signing = ref(false)
const signError = ref('')
const progress = ref(0)

const user = (() => { try { return JSON.parse(localStorage.getItem('shulepay_user') || 'null') } catch { return null } })()

const PLAN_ICON = { basic: '🏫', pro: '🚀', enterprise: '🏆' }

const money = (cents, cur = 'TZS') => `${cur} ${Math.round((cents || 0) / 100).toLocaleString('en-US')}`
const fmtDate = s => (s ? new Date(s.replace(' ', 'T')).toLocaleDateString(undefined, { day: 'numeric', month: 'long', year: 'numeric' }) : '')
const selected = computed(() => options.value?.plans.find(p => p.plan === plan.value))
const canContinue = computed(() => !!selected.value?.available && options.value?.student_count > 0)
const canSign = computed(() => agreeTerms.value && agreePrivacy.value)

const rejectedDismissed = ref(false)
const signedView = ref(false)   // the final, countersigned copy (the only printable one)
const signed = ref(null)
const loadingSigned = ref(false)
const view = computed(() => {
  const c = current.value
  if (signedView.value && signed.value) return 'signed'
  if (c && ['submitted', 'accepted', 'active'].includes(c.status)) return 'status'
  if (c?.status === 'rejected' && !rejectedDismissed.value) return 'status'
  return step.value === 1 ? 'package' : step.value === 2 ? 'document' : 'status'
})
const stepNumber = computed(() => (view.value === 'package' ? 1 : view.value === 'document' ? 2 : 3))
const canPrint = computed(() => view.value === 'signed' || current.value?.can_print === true)

// ── Loading ──────────────────────────────────────────────────────────────────
async function loadOptions() {
  loading.value = true
  loadError.value = ''
  try {
    const { data } = await api.get('/agreement/options', { params: { months: months.value } })
    options.value = data
    current.value = data.current
    if (!plan.value) plan.value = data.plans.find(p => p.available && p.plan === 'pro')?.plan || data.plans.find(p => p.available)?.plan || 'basic'
  } catch (e) {
    loadError.value = e.response?.data?.message || t('agreement.err.load')
  } finally {
    loading.value = false
  }
}

// The total always follows the chosen period: rate × students × months, worked out here so a
// slow or failed reload can never leave an old amount next to a new period. The server prices
// the preview and the signature again from the same rate, so this is only what is displayed.
const totalFor = p => (p.price_per_student || 0) * (options.value?.student_count || 0) * months.value
function setMonths(m) { months.value = m }

async function openDocument() {
  loadingDoc.value = true
  loadError.value = ''
  try {
    const { data } = await api.get('/agreement/preview', { params: { plan: plan.value, months: months.value } })
    doc.value = data.document
    agreeTerms.value = false
    agreePrivacy.value = false
    step.value = 2
    await nextTick()
    window.scrollTo({ top: 0 })
    onScroll()
  } catch (e) {
    loadError.value = e.response?.data?.message || t('agreement.err.load')
  } finally {
    loadingDoc.value = false
  }
}

function onScroll() {
  if (view.value !== 'document') return
  const el = document.documentElement
  const max = el.scrollHeight - el.clientHeight
  progress.value = max > 0 ? Math.min(100, Math.round((window.scrollY / max) * 100)) : 100
}

// ── Signing ──────────────────────────────────────────────────────────────────
function openSign() {
  password.value = ''
  confirmPassword.value = ''
  signError.value = ''
  showPw.value = false
  showSign.value = true
}

async function sign() {
  signError.value = ''
  if (password.value !== confirmPassword.value) {
    signError.value = t('agreement.modal.mismatch')
    return
  }
  signing.value = true
  try {
    const { data } = await api.post('/agreement/sign', {
      plan: plan.value, months: months.value,
      password: password.value, password_confirmation: confirmPassword.value,
      accept_terms: agreeTerms.value, accept_privacy: agreePrivacy.value,
    })
    current.value = data.current
    showSign.value = false
    step.value = 3
    window.scrollTo({ top: 0 })
  } catch (e) {
    if (e.response?.status === 409) {
      current.value = e.response.data.current
      showSign.value = false
    } else {
      const errs = e.response?.data?.errors
      signError.value = (errs && Object.values(errs).flat()[0]) || e.response?.data?.message || t('agreement.err.sign')
    }
  } finally {
    password.value = ''
    confirmPassword.value = ''
    signing.value = false
  }
}

function startAgain() {
  rejectedDismissed.value = true
  step.value = 1
  doc.value = null
}

function logout() {
  localStorage.removeItem('shulepay_user')
  window.location.href = '/login'
}
function toApp() { window.location.href = '/dashibodi' }
// Printing is possible only for the copy signed by both parties, and the server refuses to send it earlier.
async function openSigned() {
  if (!current.value?.can_print) return
  loadingSigned.value = true
  loadError.value = ''
  try {
    const { data } = await api.get('/agreement/signed-document')
    signed.value = data
    doc.value = data.document
    signedView.value = true
    await nextTick()
    window.scrollTo({ top: 0 })
  } catch (e) {
    loadError.value = e.response?.data?.message || t('agreement.err.load')
    if (e.response?.status === 409) await loadOptions()
  } finally {
    loadingSigned.value = false
  }
}
function closeSigned() { signedView.value = false }
const printSigned = () => window.print()

onMounted(() => { loadOptions(); window.addEventListener('scroll', onScroll, { passive: true }) })
onBeforeUnmount(() => window.removeEventListener('scroll', onScroll))
</script>

<template>
  <div class="ag-root" :class="{ printable: view === 'signed' }">
    <div class="print-notice">{{ t('agreement.print.notice') }}</div>
    <!-- Top bar -->
    <header class="ag-top no-print">
      <div class="ag-brand">
        <span class="ag-logo">S</span>
        <div><b>ShulePay</b><small>nexoryaTECH</small></div>
      </div>
      <ol class="ag-steps" :aria-label="t('agreement.steps.label')">
        <li v-for="(label, i) in [t('agreement.steps.package'), t('agreement.steps.agreement'), t('agreement.steps.done')]" :key="i"
            :class="{ on: stepNumber === i + 1, done: stepNumber > i + 1 }">
          <span class="dot">{{ stepNumber > i + 1 ? '✓' : i + 1 }}</span><span class="lbl">{{ label }}</span>
        </li>
      </ol>
      <button class="ag-link" @click="logout">{{ t('agreement.logout') }}</button>
    </header>

    <div v-if="view === 'document'" class="ag-progress no-print" aria-hidden="true"><div :style="{ width: progress + '%' }"></div></div>

    <main class="ag-main">
      <div v-if="loading" class="ag-center"><span class="ag-spin"></span></div>
      <p v-else-if="loadError && !options" class="ag-alert err">{{ loadError }}</p>

      <!-- ① Package -->
      <section v-else-if="view === 'package'" class="ag-wrap">
        <div class="ag-hero">
          <h1>{{ t('agreement.pkg.title') }}</h1>
          <p>{{ t('agreement.pkg.subtitle', { school: options.school.name }) }}</p>
        </div>

        <div class="ag-how">
          <div class="ag-how-head">💡 {{ t('agreement.pkg.howTitle') }}</div>
          <ol>
            <li><b>1</b><span>{{ t('agreement.pkg.how1') }}</span></li>
            <li><b>2</b><span>{{ t('agreement.pkg.how2') }}</span></li>
            <li><b>3</b><span>{{ t('agreement.pkg.how3', { days: options.payment_due_days }) }}</span></li>
            <li><b>4</b><span>{{ t('agreement.pkg.how4') }}</span></li>
          </ol>
        </div>

        <div class="ag-period">
          <span>{{ t('agreement.pkg.period') }}</span>
          <div class="ag-seg" role="group">
            <button v-for="m in options.months_options" :key="m" :class="{ on: months === m }" @click="setMonths(m)">{{ m === 12 ? t('agreement.pkg.year') : t('agreement.pkg.monthsN', { n: m }) }}</button>
          </div>
        </div>

        <p v-if="options.student_count === 0" class="ag-alert warn">{{ t('agreement.pkg.noStudents') }}</p>
        <p v-else class="ag-students">👨‍🎓 {{ t('agreement.pkg.students', { n: options.student_count }) }}</p>

        <div class="ag-plans">
          <button v-for="p in options.plans" :key="p.plan" class="ag-plan" :class="[p.plan, { on: plan === p.plan, off: !p.available }]"
                  :disabled="!p.available" :aria-pressed="plan === p.plan" @click="plan = p.plan">
            <div class="ag-plan-head">
              <span class="ico">{{ PLAN_ICON[p.plan] }}</span>
              <span class="nm">{{ p.plan.toUpperCase() }}</span>
              <span v-if="plan === p.plan" class="chk">✓</span>
            </div>
            <template v-if="p.available">
              <div class="rate"><b>{{ money(p.price_per_student, p.currency) }}</b><small>{{ t('agreement.pkg.perStudent') }}</small></div>
              <div class="total">
                <small>{{ t('agreement.pkg.totalFor', { n: options.student_count, m: months }) }}</small>
                <b>{{ money(totalFor(p), p.currency) }}</b>
              </div>
            </template>
            <p v-else class="na">{{ t('agreement.pkg.unavailable') }}</p>
          </button>
        </div>

        <p v-if="loadError" class="ag-alert err">{{ loadError }}</p>
        <div class="ag-actions">
          <button class="ag-btn primary" :disabled="!canContinue || loadingDoc" @click="openDocument">
            {{ loadingDoc ? '…' : t('agreement.pkg.continue') }} <span aria-hidden="true">→</span>
          </button>
        </div>
      </section>

      <!-- ② The agreement -->
      <section v-else-if="(view === 'document' || view === 'signed') && doc" class="ag-wrap wide">
        <div class="ag-bar no-print">
          <button v-if="view === 'document'" class="ag-btn ghost" @click="step = 1">← {{ t('agreement.back') }}</button>
          <button v-else class="ag-btn ghost" @click="closeSigned">← {{ t('agreement.back') }}</button>
          <span class="grow"></span>
          <!-- Muted until nexoryaTECH has signed as well -->
          <button v-if="view === 'document'" class="ag-btn ghost" disabled :title="t('agreement.print.locked')">🔒 {{ t('agreement.doc.print') }}</button>
          <button v-else class="ag-btn primary" @click="printSigned">🖨 {{ t('agreement.doc.print') }}</button>
        </div>
        <p v-if="view === 'document'" class="ag-alert warn no-print">{{ t('agreement.print.locked') }}</p>
        <p v-else-if="signed?.verified" class="ag-alert ok no-print">✔ {{ t('agreement.doc.verified') }}</p>
        <p v-else class="ag-alert err no-print">⚠ {{ t('agreement.doc.notVerified') }}</p>

        <article class="paper">
          <header class="paper-head">
            <div class="ph-left">
              <div class="seal">S</div>
              <div class="ph-text">
                <div class="kicker">ShulePay · nexoryaTECH</div>
                <h1>{{ doc.title }}</h1>
                <p>{{ doc.subtitle }}</p>
              </div>
            </div>
            <aside class="ph-right">
              <dl class="ph-meta">
                <div><dt>{{ t('agreement.doc.ref') }}</dt><dd>{{ doc.reference || t('agreement.doc.draft') }}</dd></div>
                <div><dt>{{ t('agreement.doc.date') }}</dt><dd>{{ fmtDate(doc.date) }}</dd></div>
                <div><dt>{{ t('agreement.doc.version') }}</dt><dd>{{ doc.version }}</dd></div>
              </dl>
              <h3 class="ph-pkg-title">{{ t('agreement.doc.summary') }}</h3>
              <dl class="ph-pkg">
                <div v-for="row in doc.summary" :key="row.label" :class="{ grand: row.emphasis }"><dt>{{ row.label }}</dt><dd>{{ row.value }}</dd></div>
              </dl>
            </aside>
          </header>

          <div class="parties">
            <div class="party">
              <h3>{{ t('agreement.doc.provider') }}</h3>
              <b>{{ doc.parties.provider.name }}</b>
              <span v-if="doc.parties.provider.address"><i>{{ t('agreement.doc.address') }}:</i> {{ doc.parties.provider.address }}</span>
              <span v-if="doc.parties.provider.tin"><i>{{ t('agreement.doc.tin') }}:</i> {{ doc.parties.provider.tin }}</span>
              <span v-if="doc.parties.provider.phone"><i>{{ t('agreement.doc.phone') }}:</i> {{ doc.parties.provider.phone }}</span>
              <span v-if="doc.parties.provider.email"><i>{{ t('agreement.doc.email') }}:</i> {{ doc.parties.provider.email }}</span>
            </div>
            <div class="party">
              <h3>{{ t('agreement.doc.client') }}</h3>
              <b>{{ doc.parties.client.name }}</b>
              <span v-if="doc.parties.client.registration_number"><i>{{ t('agreement.doc.regNo') }}:</i> {{ doc.parties.client.registration_number }}</span>
              <span v-if="doc.parties.client.address"><i>{{ t('agreement.doc.address') }}:</i> {{ doc.parties.client.address }}</span>
              <span v-if="doc.parties.client.phone"><i>{{ t('agreement.doc.phone') }}:</i> {{ doc.parties.client.phone }}</span>
              <span v-if="doc.parties.client.email"><i>{{ t('agreement.doc.email') }}:</i> {{ doc.parties.client.email }}</span>
            </div>
          </div>

          <p class="postpaid">{{ t('agreement.doc.postpaid', { days: options.payment_due_days }) }}</p>

          <section v-for="part in doc.parts" :key="part.key" class="part">
            <h2><span class="letter">{{ part.letter }}</span>{{ part.title }}</h2>
            <div v-for="c in part.clauses" :key="c.no" class="clause">
              <span class="no">{{ c.no }}</span>
              <div><h4>{{ c.title }}</h4><p>{{ c.text }}</p></div>
            </div>
          </section>

          <footer v-if="view === 'signed' && signed" class="sigblock signed">
            <div class="sig">
              <div class="sigline done"><span class="sigtext">{{ signed.signatures.client.name }}</span></div>
              <b>{{ signed.signatures.client.name }}</b>
              <small>{{ signed.signatures.client.role }} · {{ signed.signatures.client.company }}</small>
              <small class="muted">{{ t('agreement.doc.signedOn', { date: signed.signatures.client.signed_at }) }}</small>
              <small class="muted mono">{{ t('agreement.doc.sigId') }}: {{ signed.signatures.client.fingerprint }}</small>
            </div>
            <div class="sig">
              <div class="sigline done"><span class="sigtext">{{ signed.signatures.provider.name }}</span></div>
              <b>{{ signed.signatures.provider.name }}</b>
              <small>{{ signed.signatures.provider.company }}</small>
              <small class="muted">{{ t('agreement.doc.signedOn', { date: signed.signatures.provider.signed_at }) }}</small>
              <small class="muted mono">{{ t('agreement.doc.sigId') }}: {{ signed.signatures.provider.fingerprint }}</small>
            </div>
          </footer>
          <footer v-else class="sigblock">
            <div class="sig">
              <div class="sigline"><span>{{ t('agreement.doc.pendingSig') }}</span></div>
              <b>{{ doc.signatory?.name }}</b>
              <small>{{ doc.signatory?.role }} · {{ doc.parties.client.name }}</small>
              <small class="muted">{{ t('agreement.doc.signedFor') }}</small>
            </div>
            <div class="sig">
              <div class="sigline"><span>nexoryaTECH</span></div>
              <b>{{ doc.parties.provider.name }}</b>
              <small class="muted">{{ t('agreement.doc.acceptedBy') }}</small>
            </div>
          </footer>
        </article>

        <div v-if="view === 'document'" class="confirm no-print">
          <label><input v-model="agreeTerms" type="checkbox" /><span>{{ t('agreement.confirm.terms') }}</span></label>
          <label><input v-model="agreePrivacy" type="checkbox" /><span>{{ t('agreement.confirm.privacy') }}</span></label>
          <div class="confirm-row">
            <span class="hint">{{ canSign ? '✔ ' + t('agreement.confirm.ready') : t('agreement.confirm.tick') }}</span>
            <button class="ag-btn primary" :disabled="!canSign" @click="openSign">✍ {{ t('agreement.confirm.sign') }}</button>
          </div>
        </div>
      </section>

      <!-- ③ Status / done -->
      <section v-else-if="view === 'status' && current" class="ag-wrap narrow">
        <div class="status-card" :class="current.status">
          <div class="big-ico">{{ current.status === 'rejected' ? '✍' : current.status === 'active' ? '🎉' : current.status === 'accepted' ? '✅' : '📨' }}</div>
          <h1>{{ t('agreement.done.title.' + current.status) }}</h1>
          <p class="lead">
            {{ current.status === 'accepted' ? t('agreement.done.lead.accepted', { amount: money(current.amount_cents, current.currency), days: options?.payment_due_days }) : t('agreement.done.lead.' + current.status) }}
          </p>

          <div class="ref-box">
            <div><small>{{ t('agreement.doc.ref') }}</small><b>{{ current.reference }}</b></div>
            <div><small>{{ t('agreement.doc.summary') }}</small><b>{{ current.plan.toUpperCase() }} · {{ t('agreement.pkg.monthsN', { n: current.months }) }}</b></div>
            <div><small>{{ t('agreement.done.amount') }}</small><b>{{ money(current.amount_cents, current.currency) }}</b></div>
          </div>

          <ol class="timeline">
            <li class="done"><i>✓</i><div><b>{{ t('agreement.done.tl.signed') }}</b><small>{{ fmtDate(current.signed_at) }}</small></div></li>
            <li :class="current.status === 'submitted' ? 'now' : 'done'"><i>{{ current.status === 'submitted' ? '…' : '✓' }}</i><div><b>{{ t('agreement.done.tl.review') }}</b></div></li>
            <li :class="current.status === 'accepted' ? 'now' : current.status === 'active' ? 'done' : ''"><i>{{ current.status === 'active' ? '✓' : current.status === 'accepted' ? '…' : '3' }}</i><div><b>{{ t('agreement.done.tl.pay') }}</b></div></li>
            <li :class="current.status === 'active' ? 'done' : ''"><i>{{ current.status === 'active' ? '✓' : '4' }}</i><div><b>{{ t('agreement.done.tl.active') }}</b></div></li>
          </ol>

          <div v-if="current.status === 'rejected'" class="reason"><b>{{ t('agreement.done.reason') }}</b><p>{{ current.review_note }}</p></div>

          <div v-if="current.status !== 'rejected'" class="print-box" :class="{ ready: current.can_print }">
            <button class="ag-btn" :class="current.can_print ? 'primary' : 'ghost'" :disabled="!current.can_print || loadingSigned" @click="openSigned">
              {{ current.can_print ? '🖨' : '🔒' }} {{ loadingSigned ? '…' : t('agreement.print.btn') }}
            </button>
            <small>{{ current.can_print ? t('agreement.print.ready') : t('agreement.print.locked') }}</small>
          </div>
          <p v-if="loadError" class="ag-alert err">{{ loadError }}</p>

          <div class="ag-actions center">
            <button v-if="current.status === 'rejected'" class="ag-btn primary" @click="startAgain">{{ t('agreement.done.again') }}</button>
            <button v-if="current.status === 'active'" class="ag-btn primary" @click="toApp">{{ t('agreement.done.toApp') }}</button>
            <button v-else class="ag-btn ghost" @click="logout">{{ t('agreement.logout') }}</button>
          </div>
          <p class="foot">{{ t('agreement.done.contact') }}</p>
        </div>
      </section>
    </main>

    <!-- Sign dialog -->
    <div v-if="showSign" class="ag-overlay no-print" @click.self="!signing && (showSign = false)">
      <div class="ag-modal" role="dialog" aria-modal="true" :aria-label="t('agreement.modal.title')">
        <div class="m-ico">🔏</div>
        <h2>{{ t('agreement.modal.title') }}</h2>
        <p class="m-lead">{{ t('agreement.modal.lead', { name: user?.name || '' }) }}</p>

        <label>{{ t('agreement.modal.password') }}</label>
        <div class="pw">
          <input v-model="password" :type="showPw ? 'text' : 'password'" autocomplete="current-password" autofocus @keyup.enter="sign" />
          <button type="button" @click="showPw = !showPw">{{ showPw ? t('agreement.modal.hide') : t('agreement.modal.show') }}</button>
        </div>
        <label>{{ t('agreement.modal.confirm') }}</label>
        <div class="pw">
          <input v-model="confirmPassword" :type="showPw ? 'text' : 'password'" autocomplete="current-password" @keyup.enter="sign" />
        </div>

        <p v-if="signError" class="ag-alert err">{{ signError }}</p>
        <p class="m-note">{{ t('agreement.modal.note') }}</p>

        <div class="m-actions">
          <button class="ag-btn ghost" :disabled="signing" @click="showSign = false">{{ t('agreement.modal.cancel') }}</button>
          <button class="ag-btn primary" :disabled="signing || !password || !confirmPassword" @click="sign">{{ signing ? '…' : t('agreement.modal.submit') }}</button>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.ag-root { min-height: 100vh; background: radial-gradient(1200px 500px at 50% -10%, #e7f6ee 0%, #f5f7fa 55%, #f5f7fa 100%); color: #1f2937; font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; }
.ag-top { position: sticky; top: 0; z-index: 20; display: flex; align-items: center; gap: 1rem; padding: .7rem 1.25rem; background: rgba(255,255,255,.92); backdrop-filter: blur(8px); border-bottom: 1px solid #e5e7eb; }
.ag-brand { display: flex; align-items: center; gap: .6rem; }
.ag-brand b { display: block; line-height: 1.1; }
.ag-brand small { color: #6b7280; font-size: .72rem; letter-spacing: .08em; text-transform: uppercase; }
.ag-logo, .seal { display: grid; place-items: center; width: 36px; height: 36px; border-radius: 10px; background: linear-gradient(135deg, #007f3e, #00b35a); color: #fff; font-weight: 800; }
.ag-steps { display: flex; gap: .25rem; list-style: none; margin: 0 auto; padding: 0; }
.ag-steps li { display: flex; align-items: center; gap: .45rem; padding: .3rem .7rem; border-radius: 999px; color: #9ca3af; font-size: .82rem; font-weight: 600; }
.ag-steps li + li::before { content: ''; width: 18px; height: 2px; background: #e5e7eb; margin-right: .5rem; }
.ag-steps .dot { display: grid; place-items: center; width: 22px; height: 22px; border-radius: 50%; background: #e5e7eb; color: #6b7280; font-size: .72rem; }
.ag-steps li.on { color: #007f3e; background: #e8f7ee; }
.ag-steps li.on .dot, .ag-steps li.done .dot { background: #007f3e; color: #fff; }
.ag-steps li.done { color: #374151; }
.ag-link { border: 0; background: none; color: #6b7280; cursor: pointer; font-size: .85rem; }
.ag-link:hover { color: #111827; text-decoration: underline; }
.ag-progress { position: sticky; top: 57px; z-index: 19; height: 3px; background: #e5e7eb; }
.ag-progress div { height: 100%; background: linear-gradient(90deg, #007f3e, #00c26a); transition: width .1s; }
.ag-main { padding: 1.75rem 1rem 4rem; }
.ag-wrap { max-width: 1040px; margin: 0 auto; }
.ag-wrap.wide { max-width: 860px; }
.ag-wrap.narrow { max-width: 620px; }
.ag-center { display: grid; place-items: center; padding: 5rem 0; }
.ag-spin { width: 34px; height: 34px; border: 3px solid #d1fae5; border-top-color: #007f3e; border-radius: 50%; animation: sp .8s linear infinite; }
@keyframes sp { to { transform: rotate(360deg); } }
.ag-alert { padding: .7rem .9rem; border-radius: 10px; font-size: .88rem; margin: .8rem 0; }
.ag-alert.err { background: #fee2e2; color: #b91c1c; }
.ag-alert.warn { background: #fef3c7; color: #92400e; }
.ag-alert.ok { background: #dcfce7; color: #166534; }

.ag-hero { text-align: center; margin-bottom: 1.4rem; }
.ag-hero h1 { font-size: 1.9rem; font-weight: 800; margin: 0 0 .35rem; letter-spacing: -.01em; }
.ag-hero p { color: #6b7280; margin: 0; }
.ag-how { background: #fff; border: 1px solid #e5e7eb; border-radius: 14px; padding: 1rem 1.2rem; margin-bottom: 1.4rem; box-shadow: 0 1px 2px rgba(0,0,0,.04); }
.ag-how-head { font-weight: 700; margin-bottom: .6rem; }
.ag-how ol { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(4, 1fr); gap: .8rem; }
.ag-how li { display: flex; gap: .6rem; font-size: .84rem; color: #4b5563; }
.ag-how li b { flex: none; display: grid; place-items: center; width: 24px; height: 24px; border-radius: 50%; background: #e8f7ee; color: #007f3e; font-size: .78rem; }
.ag-period { display: flex; align-items: center; justify-content: center; gap: .8rem; margin-bottom: .6rem; font-weight: 600; flex-wrap: wrap; }
.ag-seg { display: inline-flex; background: #e5e7eb; border-radius: 999px; padding: 3px; }
.ag-seg button { border: 0; background: transparent; padding: .38rem 1rem; border-radius: 999px; font-weight: 600; font-size: .85rem; color: #4b5563; cursor: pointer; }
.ag-seg button.on { background: #fff; color: #007f3e; box-shadow: 0 1px 3px rgba(0,0,0,.15); }
.ag-students { text-align: center; color: #6b7280; margin: 0 0 1.1rem; font-size: .9rem; }
.ag-plans { display: grid; grid-template-columns: repeat(3, 1fr); gap: 1rem; }
.ag-plan { display: flex; min-height: 0; flex-direction: column; justify-content: flex-start; align-items: stretch; text-align: left; background: #fff; border: 2px solid #e5e7eb; border-radius: 16px; padding: 1.1rem 1.1rem 1.2rem; cursor: pointer; transition: transform .15s, box-shadow .15s, border-color .15s; font: inherit; color: inherit; --accent: #00aadd; }
.ag-plan.pro { --accent: #7c3aed; } .ag-plan.enterprise { --accent: #c0188e; }
.ag-plan:hover:not(.off) { transform: translateY(-3px); box-shadow: 0 10px 24px rgba(0,0,0,.09); }
.ag-plan.on { border-color: var(--accent); box-shadow: 0 0 0 4px color-mix(in srgb, var(--accent) 16%, transparent), 0 10px 24px rgba(0,0,0,.08); }
.ag-plan.off { opacity: .55; cursor: not-allowed; }
.ag-plan-head { display: flex; align-items: center; gap: .5rem; margin-bottom: .7rem; }
.ag-plan-head .ico { font-size: 1.4rem; } .ag-plan-head .nm { font-weight: 800; letter-spacing: .06em; color: var(--accent); }
.ag-plan-head .chk { margin-left: auto; display: grid; place-items: center; width: 22px; height: 22px; border-radius: 50%; background: var(--accent); color: #fff; font-size: .78rem; }
.rate b { font-size: 1.35rem; } .rate small { display: block; color: #6b7280; font-size: .75rem; }
.total { margin: .9rem 0 0; padding: .6rem .7rem; border-radius: 10px; background: color-mix(in srgb, var(--accent) 9%, #fff); }
.total small { display: block; color: #6b7280; font-size: .72rem; } .total b { font-size: 1.1rem; color: var(--accent); }
.na { color: #9ca3af; font-size: .85rem; margin: 1rem 0; }
.ag-actions { display: flex; margin-top: 1.4rem; justify-content: flex-end; gap: .7rem; }
.ag-actions.center { justify-content: center; }
.ag-btn { border: 0; border-radius: 12px; padding: .75rem 1.4rem; font-weight: 700; font-size: .95rem; cursor: pointer; transition: transform .1s, box-shadow .15s, opacity .15s; }
.ag-btn.primary { background: linear-gradient(135deg, #007f3e, #00a651); color: #fff; box-shadow: 0 6px 16px rgba(0,127,62,.28); }
.ag-btn.primary:hover:not(:disabled) { transform: translateY(-1px); box-shadow: 0 8px 20px rgba(0,127,62,.35); }
.ag-btn.ghost { background: #fff; color: #374151; border: 1px solid #d1d5db; }
.ag-btn:disabled { opacity: .5; cursor: not-allowed; box-shadow: none; }

/* The document */
.ag-bar { display: flex; align-items: center; margin-bottom: 1rem; } .grow { flex: 1; }
.paper { background: #fff; border-radius: 6px; box-shadow: 0 1px 2px rgba(0,0,0,.06), 0 12px 40px rgba(17,24,39,.1); padding: 3rem 3.2rem; border-top: 6px solid #007f3e; font-family: Georgia, 'Times New Roman', serif; line-height: 1.65; }
.paper-head { display: grid; grid-template-columns: 1fr minmax(240px, 300px); gap: 2rem; align-items: start; padding-bottom: 1.4rem; border-bottom: 2px solid #111827; margin-bottom: 1.5rem; }
.ph-left { display: flex; gap: 1rem; align-items: flex-start; }
.seal { flex: none; width: 56px; height: 56px; border-radius: 50%; font-size: 1.6rem; font-family: system-ui, sans-serif; }
.kicker { font: 700 .7rem system-ui, sans-serif; letter-spacing: .18em; text-transform: uppercase; color: #007f3e; }
.paper-head h1 { margin: .2rem 0; font-size: 1.85rem; letter-spacing: -.01em; line-height: 1.2; }
.paper-head p { margin: 0; color: #4b5563; font-size: .95rem; }
.ph-right { border-left: 1px solid #e5e7eb; padding-left: 1.4rem; font-size: .92rem; }
.ph-right dl { margin: 0; display: grid; gap: .25rem; }
.ph-right dl div { display: flex; justify-content: space-between; gap: 1rem; }
.ph-right dt { color: #6b7280; } .ph-right dd { margin: 0; text-align: right; color: #111827; }
.ph-pkg-title { margin: 1rem 0 .35rem; padding-top: .8rem; border-top: 1px solid #e5e7eb; font: 700 .72rem system-ui, sans-serif; letter-spacing: .14em; text-transform: uppercase; color: #6b7280; }
.ph-pkg dd { color: #007f3e; font-weight: 700; }
.ph-pkg .grand { margin-top: .2rem; padding-top: .35rem; border-top: 1px dotted #d1d5db; } .ph-pkg .grand dd { font-size: 1.05rem; }
.parties { display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; margin-bottom: 1.4rem; font-family: system-ui, sans-serif; }
.party { border: 1px solid #e5e7eb; border-radius: 10px; padding: .9rem 1rem; display: grid; gap: .1rem; font-size: .86rem; background: #fafafa; }
.party h3 { margin: 0 0 .3rem; font-size: .68rem; letter-spacing: .14em; text-transform: uppercase; color: #6b7280; }
.party b { font-size: 1rem; } .party span { color: #4b5563; } .party i { font-style: normal; color: #9ca3af; margin-right: .15rem; }
.postpaid { margin: 0 0 2rem; font-size: .92rem; color: #374151; font-style: italic; }
.part { margin-top: 1.8rem; }
.part h2 { display: flex; align-items: center; gap: .7rem; font: 800 1.05rem system-ui, sans-serif; text-transform: uppercase; letter-spacing: .05em; margin: 0 0 1rem; padding-bottom: .5rem; border-bottom: 1px solid #e5e7eb; }
.letter { display: grid; place-items: center; width: 30px; height: 30px; border-radius: 8px; background: #111827; color: #fff; font-size: .9rem; }
.clause { display: grid; grid-template-columns: 38px 1fr; gap: .4rem; margin-bottom: .95rem; }
.clause .no { font: 700 .78rem system-ui, sans-serif; color: #007f3e; padding-top: .28rem; }
.clause h4 { margin: 0 0 .1rem; font: 700 .95rem system-ui, sans-serif; } .clause p { margin: 0; font-size: .95rem; color: #374151; text-align: justify; hyphens: auto; }
.sigblock { display: grid; grid-template-columns: 1fr 1fr; gap: 2.2rem; margin-top: 2.6rem; padding-top: 1.4rem; border-top: 2px solid #111827; font-family: system-ui, sans-serif; }
.sig { display: grid; gap: .15rem; font-size: .88rem; } .sig small { color: #6b7280; } .sig .muted { font-size: .72rem; margin-top: .3rem; }
.sigline { height: 54px; border-bottom: 1.5px solid #6b7280; display: flex; align-items: flex-end; margin-bottom: .4rem; }
.sigline span { color: #9ca3af; font-style: italic; font-size: .78rem; padding-bottom: .3rem; }
.confirm { position: sticky; bottom: 0; margin-top: 1.4rem; background: rgba(255,255,255,.96); backdrop-filter: blur(8px); border: 1px solid #e5e7eb; border-radius: 14px; padding: 1rem 1.2rem; box-shadow: 0 -6px 24px rgba(17,24,39,.08); display: grid; gap: .6rem; }
.confirm label { display: flex; gap: .65rem; align-items: flex-start; font-size: .9rem; cursor: pointer; } .confirm input { margin-top: .25rem; width: 17px; height: 17px; accent-color: #007f3e; }
.confirm-row { display: flex; align-items: center; justify-content: space-between; gap: 1rem; flex-wrap: wrap; margin-top: .2rem; }
.hint { color: #6b7280; font-size: .84rem; }

/* Done */
.status-card { background: #fff; border-radius: 20px; padding: 2.2rem 2rem; text-align: center; box-shadow: 0 12px 40px rgba(17,24,39,.1); border-top: 6px solid #f59e0b; }
.status-card.accepted, .status-card.active { border-top-color: #16a34a; } .status-card.rejected { border-top-color: #dc2626; }
.big-ico { font-size: 3.2rem; margin-bottom: .3rem; animation: pop .5s ease; } @keyframes pop { 0% { transform: scale(.4); opacity: 0; } 70% { transform: scale(1.12); } 100% { transform: scale(1); opacity: 1; } }
.status-card h1 { margin: .2rem 0 .5rem; font-size: 1.6rem; } .lead { color: #4b5563; max-width: 460px; margin: 0 auto 1.3rem; }
.ref-box { display: grid; grid-template-columns: repeat(3, 1fr); gap: .6rem; margin-bottom: 1.5rem; }
.ref-box > div { background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 10px; padding: .6rem .5rem; } .ref-box small { display: block; color: #9ca3af; font-size: .68rem; text-transform: uppercase; letter-spacing: .08em; } .ref-box b { font-size: .86rem; }
.timeline { list-style: none; margin: 0 auto 1.3rem; padding: 0; text-align: left; max-width: 360px; display: grid; gap: .1rem; }
.timeline li { display: flex; gap: .8rem; align-items: center; padding: .5rem 0; position: relative; color: #9ca3af; }
.timeline li:not(:last-child)::after { content: ''; position: absolute; left: 13px; top: 36px; bottom: -8px; width: 2px; background: #e5e7eb; }
.timeline i { flex: none; z-index: 1; display: grid; place-items: center; width: 28px; height: 28px; border-radius: 50%; background: #e5e7eb; color: #6b7280; font-style: normal; font-weight: 800; font-size: .8rem; }
.timeline li.done { color: #111827; } .timeline li.done i { background: #16a34a; color: #fff; }
.timeline li.now { color: #111827; } .timeline li.now i { background: #f59e0b; color: #fff; animation: pulse 1.6s infinite; }
@keyframes pulse { 0%, 100% { box-shadow: 0 0 0 0 rgba(245,158,11,.5); } 50% { box-shadow: 0 0 0 8px rgba(245,158,11,0); } }
.timeline small { display: block; color: #9ca3af; font-size: .74rem; }
.reason { text-align: left; background: #fef2f2; border: 1px solid #fecaca; border-radius: 10px; padding: .8rem 1rem; margin-bottom: 1.2rem; } .reason p { margin: .2rem 0 0; color: #7f1d1d; }
.foot { margin: 1.2rem 0 0; color: #9ca3af; font-size: .8rem; }

/* Sign dialog */
.ag-overlay { position: fixed; inset: 0; z-index: 50; background: rgba(17,24,39,.55); backdrop-filter: blur(3px); display: grid; place-items: center; padding: 1rem; }
.ag-modal { background: #fff; width: 100%; max-width: 440px; border-radius: 18px; padding: 1.8rem 1.6rem 1.4rem; box-shadow: 0 24px 60px rgba(0,0,0,.3); animation: pop .25s ease; }
.m-ico { font-size: 2rem; text-align: center; } .ag-modal h2 { text-align: center; margin: .2rem 0 .4rem; font-size: 1.3rem; } .m-lead { text-align: center; color: #4b5563; font-size: .9rem; margin: 0 0 1.1rem; }
.ag-modal label { display: block; font-size: .74rem; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; color: #374151; margin: .7rem 0 .3rem; }
.pw { display: flex; gap: .4rem; } .pw input { flex: 1; padding: .65rem .8rem; border: 1px solid #d1d5db; border-radius: 10px; font-size: 1rem; outline: none; } .pw input:focus { border-color: #007f3e; box-shadow: 0 0 0 3px rgba(0,127,62,.14); }
.pw button { border: 1px solid #d1d5db; background: #fff; border-radius: 10px; padding: 0 .8rem; cursor: pointer; font-size: .8rem; color: #4b5563; }
.m-note { font-size: .78rem; color: #6b7280; background: #f9fafb; border-radius: 8px; padding: .55rem .7rem; margin: 1rem 0 0; }
.m-actions { display: flex; justify-content: flex-end; gap: .6rem; margin-top: 1.1rem; }

/* The three packages always sit in one row; on small screens they just get tighter. */
@media (max-width: 640px) {
  .ag-plans { gap: .5rem; } .ag-plan { padding: .75rem .6rem; border-radius: 12px; }
  .ag-plan-head { flex-wrap: wrap; gap: .25rem; margin-bottom: .5rem; } .ag-plan-head .ico { font-size: 1.1rem; } .ag-plan-head .nm { font-size: .72rem; letter-spacing: .03em; }
  .ag-plan-head .chk { width: 18px; height: 18px; font-size: .65rem; }
  .rate b { font-size: 1rem; } .rate small { font-size: .62rem; }
  .total { padding: .4rem .45rem; margin-top: .6rem; } .total small { font-size: .6rem; } .total b { font-size: .8rem; }
  .ag-how ol { grid-template-columns: 1fr 1fr; }
}
@media (max-width: 520px) {
  .ag-top { gap: .4rem; padding: .6rem .7rem; } .ag-brand div { display: none; } .ag-steps { margin: 0 auto 0 0; }
  .ag-steps li { padding: .25rem .3rem; } .ag-steps li + li::before { display: none; } .ag-link { font-size: .8rem; white-space: nowrap; }
}
@media (max-width: 860px) {
  .ag-steps .lbl { display: none; }
  .paper { padding: 1.6rem 1.2rem; } .paper-head { grid-template-columns: 1fr; gap: 1.2rem; } .ph-right { border-left: 0; padding-left: 0; border-top: 1px solid #e5e7eb; padding-top: 1rem; }
  .parties, .sigblock { grid-template-columns: 1fr; } .ref-box { grid-template-columns: 1fr; }
}
.print-notice { display: none; }
.print-box { display: grid; gap: .4rem; justify-items: center; margin: 0 0 1.2rem; padding: .9rem; border: 1px dashed #d1d5db; border-radius: 12px; background: #f9fafb; }
.print-box.ready { border-style: solid; border-color: #bbf7d0; background: #f0fdf4; } .print-box small { color: #6b7280; font-size: .78rem; max-width: 340px; }
.sigline.done { border-bottom-color: #111827; } .sigtext { font: italic 1.5rem Georgia, serif; color: #111827 !important; padding-bottom: .15rem; }
.mono { font-family: ui-monospace, monospace; }
@media print {
  /* Only the countersigned copy prints; anything else shows a short notice instead. */
  .ag-root:not(.printable) > :not(.print-notice) { display: none !important; }
  .ag-root:not(.printable) .print-notice { display: block; padding: 2rem; font-size: 1.1rem; }
  .no-print { display: none !important; }
  .ag-root { background: #fff; } .ag-main { padding: 0; } .paper { box-shadow: none; border-radius: 0; padding: 0; }
  .clause, .ph-right, .party { break-inside: avoid; }
}
</style>
