<template>
  <CContainer fluid class="p-2 p-md-3">

    <div v-if="loading" class="text-center py-5"><CSpinner color="primary" /></div>

    <div v-else-if="!children.length" class="text-center py-5 text-muted">
      <div style="font-size:3rem;">👶</div>
      <div>{{ t('dashboard.noChildren') }}</div>
    </div>

    <div v-else>
      <!-- Summary stat cards -->
      <CRow class="g-3 mb-4">
        <CCol xs="6" md="3"><StatTile icon="👶" :value="children.length" :label="t('dashboard.myChildren')" tone="#7c3aed" /></CCol>
        <CCol xs="6" md="3"><StatTile icon="💳" :value="fmtCents(totalBalance)" :label="t('dashboard.totalBalance')" tone="#dc2626" compact /></CCol>
        <CCol xs="6" md="3"><StatTile icon="✅" :value="clearedCount" :label="t('dashboard.feesCleared')" tone="#16a34a" /></CCol>
        <CCol xs="6" md="3"><StatTile icon="⏳" :value="pendingCount" :label="t('dashboard.feesPending')" tone="#d97706" /></CCol>
      </CRow>

      <!-- Per-child cards + Recent Payments -->
      <CRow class="g-3">
        <CCol xs="12" xl="5">
          <CRow class="g-3">
            <CCol v-for="child in children" :key="child.id" xs="12" md="6" xl="12">
              <div class="child-card">
                <!-- Card header -->
                <div class="child-header">
                  <div class="child-avatar">{{ childInitials(child) }}</div>
                  <div class="flex-grow-1 overflow-hidden">
                    <div class="child-name text-truncate">{{ child.name }}</div>
                    <div class="child-meta">{{ child.school_class }} &bull; {{ child.admission_number }}</div>
                  </div>
                  <div class="child-school-badge">{{ child.school }}</div>
                </div>

                <div class="child-body" v-if="child.invoice_count">
                  <!-- Fee summary row -->
                  <div class="fee-summary-row">
                    <div class="fee-col">
                      <div class="fee-col-label">{{ t('common.total') }}</div>
                      <div class="fee-col-value">{{ fmtCents(child.billed_cents) }}</div>
                    </div>
                    <div class="fee-col">
                      <div class="fee-col-label">{{ t('invoices.amountPaid') }}</div>
                      <div class="fee-col-value text-success">{{ fmtCents(child.paid_cents) }}</div>
                    </div>
                    <div class="fee-col">
                      <div class="fee-col-label">{{ t('payments.balanceDue') }}</div>
                      <div class="fee-col-value fw-bold"
                           :style="{ color: child.balance_cents === 0 ? '#198754' : '#dc3545' }">
                        {{ fmtCents(child.balance_cents) }}
                      </div>
                    </div>
                  </div>

                  <!-- Payment progress bar -->
                  <div class="progress-wrap mb-3">
                    <div class="progress-bar-track">
                      <div class="progress-bar-fill"
                           :style="{ width: Math.min(100, Math.round(child.paid_cents / child.billed_cents * 100)) + '%',
                                     background: child.balance_cents === 0 ? '#198754' : '#16a34a' }">
                      </div>
                    </div>
                    <div class="progress-label">
                      {{ Math.round(child.paid_cents / child.billed_cents * 100) }}% {{ t('invoices.amountPaid').toLowerCase() }}
                    </div>
                  </div>

                  <!-- Per-term breakdown -->
                  <div v-if="child.terms.length" class="terms-section mb-3">
                    <div class="section-label">{{ t('dashboard.perTerm') }}</div>
                    <div v-for="tr in child.terms" :key="tr.invoice_id" class="term-row">
                      <span class="term-name">{{ tr.term || '—' }}</span>
                      <span class="term-status" :class="tr.balance_cents === 0 ? 'paid' : 'owing'">
                        {{ tr.balance_cents === 0 ? t('ui.parentDashboard.paid') : fmtCents(tr.balance_cents) }}
                      </span>
                    </div>
                  </div>

                  <!-- Status badge -->
                  <div class="status-badge" :class="child.balance_cents === 0 ? 'badge-success' : 'badge-danger'">
                    {{ child.balance_cents === 0 ? '✅ ' + t('dashboard.allClear') : '⚠️ ' + t('dashboard.balanceOwing') + ': ' + fmtCents(child.balance_cents) }}
                  </div>
                </div>
                <div v-else class="child-body text-muted small text-center py-3">{{ t('dashboard.noInvoice') }}</div>

                <!-- Attendance strip -->
                <div class="att-strip">
                  <div class="att-strip-title">📋 {{ t('attendance.title') }} — {{ t('dashboard.last30Days') }}</div>
                  <div v-if="child.attendance?.marked_days" class="att-strip-chips">
                    <span class="att-chip-sm present">✓ {{ child.attendance.present }}</span>
                    <span class="att-chip-sm late">⏱ {{ child.attendance.late }}</span>
                    <span class="att-chip-sm absent">✕ {{ child.attendance.absent }}</span>
                    <span class="att-rate ms-auto"
                          :class="child.attendance.rate >= 80 ? 'text-success' : 'text-danger'">
                      {{ child.attendance.rate }}%
                    </span>
                  </div>
                  <div v-else class="text-muted small">{{ t('dashboard.noAttendance') }}</div>
                </div>

                <!-- Action buttons -->
                <div class="child-actions">
                  <button class="action-btn primary" @click="downloadStatement(child)" :disabled="child._downloading">
                    <CSpinner v-if="child._downloading" size="sm" />
                    <span v-else>📄</span>
                    {{ t('dashboard.downloadStatement') }}
                  </button>
                  <button class="action-btn secondary" @click="openAttendance(child)">
                    📋 {{ t('dashboard.viewAttendance') }}
                  </button>
                  <button v-if="sub.isPro" class="action-btn success" @click="openResults(child)">
                    🎓 {{ t('exams.parent.button') }}
                  </button>
                </div>
              </div>
            </CCol>
          </CRow>
        </CCol>

        <!-- At a glance: attendance for every child, and the latest published exam results -->
        <CCol xs="12" md="6" xl="4">
          <div class="side-panel mb-3">
            <div class="side-header">📋 {{ t('attendance.title') }} — {{ t('dashboard.last30Days') }}</div>
            <div class="side-body">
              <div v-for="child in children" :key="child.id" class="side-item">
                <div class="side-item-head">
                  <span class="side-item-name">{{ child.name }}</span>
                  <span v-if="child.attendance?.marked_days" class="att-rate"
                        :class="child.attendance.rate >= 80 ? 'text-success' : 'text-danger'">{{ child.attendance.rate }}%</span>
                </div>
                <template v-if="child.attendance?.marked_days">
                  <div class="rate-track">
                    <div class="rate-fill" :style="{ width: child.attendance.rate + '%', background: child.attendance.rate >= 80 ? '#16a34a' : '#dc2626' }"></div>
                  </div>
                  <div class="att-strip-chips">
                    <span class="att-chip-sm present">✓ {{ child.attendance.present }} {{ t('attendance.present') }}</span>
                    <span class="att-chip-sm late">⏱ {{ child.attendance.late }} {{ t('attendance.late') }}</span>
                    <span class="att-chip-sm absent">✕ {{ child.attendance.absent }} {{ t('attendance.absent') }}</span>
                  </div>
                </template>
                <div v-else class="side-item-sub mt-1">{{ t('dashboard.noAttendance') }}</div>
              </div>
            </div>
          </div>

          <div v-if="sub.isPro" class="side-panel exam">
            <div class="side-header">🎓 {{ t('exams.parent.title') }}</div>
            <div class="side-body">
              <div v-for="child in children" :key="child.id" class="side-item">
                <div class="side-item-head">
                  <span class="side-item-name">{{ child.name }}</span>
                  <button v-if="latestResults[child.id]" type="button" class="action-btn success" style="flex:none; min-width:0;"
                          @click="openResults(child)">{{ t('exams.parent.view') }}</button>
                </div>
                <template v-if="latestResults[child.id]">
                  <div class="side-item-sub">
                    {{ latestResults[child.id].exam.name }} · {{ latestResults[child.id].exam.term }}
                  </div>
                  <div class="result-tiles">
                    <div class="result-tile"><b>{{ latestResults[child.id].summary.grade ?? '—' }}</b><small>{{ t('exams.parent.grade') }}</small></div>
                    <div class="result-tile">
                      <b>{{ latestResults[child.id].summary.position ?? '—' }}</b>
                      <small>{{ t('exams.parent.position') }}<template v-if="latestResults[child.id].summary.position"> / {{ latestResults[child.id].summary.class_size }}</template></small>
                    </div>
                    <div class="result-tile"><b>{{ latestResults[child.id].summary.average ?? '—' }}</b><small>{{ t('exams.parent.average') }}</small></div>
                  </div>
                </template>
                <div v-else class="side-item-sub mt-1">{{ t('exams.parent.none') }}</div>
              </div>
            </div>
          </div>
        </CCol>

        <!-- Recent payments -->
        <CCol xs="12" md="6" xl="3">
          <div v-if="recentPayments.length" class="payments-panel">
            <div class="payments-header">🧾 {{ t('dashboard.recentPayments') }}</div>
            <div class="payments-list">
              <div v-for="p in recentPayments" :key="p.id" class="payment-row">
                <div class="payment-left">
                  <div class="payment-student">{{ p.student_name }}</div>
                  <div class="payment-meta">{{ p.term || '—' }} &bull; {{ p.method_label }} &bull; {{ p.paid_at || '—' }}</div>
                </div>
                <div class="payment-right">
                  <div class="payment-amount">{{ fmtCents(p.amount_cents) }}</div>
                  <CButton v-if="p.receipt_id" size="sm" color="success" variant="outline"
                           :disabled="printingId === p.receipt_id"
                           @click="printReceipt(p.student_id, p.receipt_id)"
                           style="font-size:.7rem; padding:2px 8px;">
                    <CSpinner v-if="printingId === p.receipt_id" size="sm" />
                    <span v-else>🖨</span>
                  </CButton>
                </div>
              </div>
            </div>
          </div>
        </CCol>
      </CRow>

      <CAlert v-if="actionError" color="danger" dismissible class="mt-3 py-2"
              @close="actionError = ''">
        {{ actionError }}
      </CAlert>
    </div>

    <!-- ── Attendance calendar ─────────────────────────────────────────── -->
    <CModal :visible="attOpen" @close="attOpen = false" size="lg" alignment="center">
      <CModalHeader>
        <CModalTitle>📋 {{ t('attendance.title') }} — {{ attChild?.name }}</CModalTitle>
      </CModalHeader>
      <CModalBody>
        <!-- Month navigation -->
        <div class="d-flex align-items-center justify-content-between mb-3">
          <CButton size="sm" color="light" @click="shiftMonth(-1)" :disabled="attLoading">‹</CButton>
          <div class="fw-bold">{{ attData?.month_label || '—' }}</div>
          <CButton size="sm" color="light" @click="shiftMonth(1)"
                   :disabled="attLoading || attMonth >= currentMonth">›</CButton>
        </div>

        <div v-if="attLoading" class="text-center py-5"><CSpinner color="primary" /></div>

        <template v-else-if="attData">
          <!-- Summary chips, same colour language as the staff register -->
          <div class="d-flex gap-2 flex-wrap mb-3">
            <span class="att-chip" style="background:rgba(25,135,84,.1);color:#198754;">
              ✓ {{ attData.summary.present }} {{ t('attendance.present') }}
            </span>
            <span class="att-chip" style="background:rgba(253,126,20,.1);color:#fd7e14;">
              ⏱ {{ attData.summary.late }} {{ t('attendance.late') }}
            </span>
            <span class="att-chip" style="background:rgba(220,53,69,.1);color:#dc3545;">
              ✕ {{ attData.summary.absent }} {{ t('attendance.absent') }}
            </span>
            <span v-if="attData.summary.rate !== null" class="att-chip ms-auto"
                  :style="attData.summary.rate >= 80
                    ? 'background:rgba(25,135,84,.1);color:#198754;'
                    : 'background:rgba(220,53,69,.1);color:#dc3545;'">
              {{ attData.summary.rate }}% {{ t('dashboard.attendanceRate') }}
            </span>
          </div>

          <div v-if="!attData.summary.marked_days" class="text-center text-muted py-4">
            {{ t('dashboard.noAttendanceMonth') }}
          </div>

          <template v-else>
            <!-- Calendar grid -->
            <div class="att-grid mb-2">
              <div v-for="d in weekdayLabels" :key="d" class="att-head">{{ d }}</div>
              <div v-for="b in (attData.first_weekday - 1)" :key="'b'+b" class="att-cell att-blank"></div>
              <div v-for="day in attData.days_in_month" :key="day"
                   class="att-cell" :style="dayStyle(day)" :title="dayTitle(day)">
                {{ day }}
              </div>
            </div>
            <div class="d-flex gap-3 flex-wrap small text-muted">
              <span><span class="dot" style="background:#198754;"></span> {{ t('attendance.present') }}</span>
              <span><span class="dot" style="background:#fd7e14;"></span> {{ t('attendance.late') }}</span>
              <span><span class="dot" style="background:#dc3545;"></span> {{ t('attendance.absent') }}</span>
              <span><span class="dot" style="background:#e9ecef;"></span> {{ t('dashboard.notMarked') }}</span>
            </div>

            <!-- Days needing attention -->
            <div v-if="flaggedDays.length" class="mt-3">
              <div class="text-muted text-uppercase mb-1" style="font-size:.65rem; letter-spacing:.05em;">
                {{ t('dashboard.daysNeedingAttention') }}
              </div>
              <div v-for="r in flaggedDays" :key="r.date"
                   class="d-flex justify-content-between align-items-center py-1 small"
                   style="border-bottom:1px dotted var(--cui-border-color,#e0e0e0);">
                <span>{{ r.date }}</span>
                <span class="fw-semibold" :style="{ color: statusColor(r.status) }">
                  {{ t('attendance.' + r.status) }}
                  <span v-if="r.remarks" class="text-muted fw-normal ms-1">— {{ r.remarks }}</span>
                </span>
              </div>
            </div>
          </template>
        </template>
      </CModalBody>
      <CModalFooter>
        <CButton color="secondary" variant="outline" @click="attOpen = false">{{ t('common.close') }}</CButton>
      </CModalFooter>
    </CModal>

    <ParentExamResults :visible="resultsOpen" :child="resultsChild" @close="resultsOpen = false" />
  </CContainer>
</template>

<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import api from '@/services/api'
import { useSubscriptionStore } from '@/stores/subscription'
import { useExamsStore } from '@/stores/exams'
import ParentExamResults from '@/components/exams/ParentExamResults.vue'
import StatTile from '@/components/dashboard/StatTile.vue'

const { t } = useI18n()
const auth = useAuthStore()
const sub = useSubscriptionStore()
const examsStore = useExamsStore()

// childId -> { exam, summary } for the newest published exam that child sat.
const latestResults = ref({})

async function loadLatestResults() {
  if (!sub.isPro || !children.value.length) return
  await Promise.all(children.value.map(async (child) => {
    try {
      const [latest] = (await examsStore.parentExams(child.id)).data
      if (!latest) return
      const card = (await examsStore.parentReportCard(latest.id, child.id)).data
      latestResults.value[child.id] = { exam: latest, summary: card.summary }
    } catch {
      // A side panel: if results cannot be loaded it simply shows "none yet"
      // rather than interrupting the parent with an error.
    }
  }))
}

const children       = ref([])
const recentPayments = ref([])
const summary        = ref(null)
const loading        = ref(true)
const actionError    = ref('')
const printingId     = ref(null)

// Totals come from the server, which computes them from the same invoices it
// scoped to this parent — no client-side re-derivation to drift out of sync.
const totalBalance = computed(() => summary.value?.total_balance_cents ?? 0)
const clearedCount = computed(() => summary.value?.cleared_count ?? 0)
const pendingCount = computed(() => summary.value?.pending_count ?? 0)

function childInitials(child) {
  return (child.name || '').split(' ').filter(Boolean).map(p => p[0]).join('').toUpperCase().slice(0, 2)
}

function fmtCents(cents) {
  if (cents === null || cents === undefined) return '—'
  return 'TZS ' + Math.round(cents / 100).toLocaleString('en-TZ', { maximumFractionDigits: 0 })
}

async function downloadStatement(child) {
  child._downloading = true
  actionError.value = ''
  try {
    const resp = await api.get('/parent/statement/pdf', {
      params: { student_id: child.id },
      responseType: 'blob',
    })
    const url = window.URL.createObjectURL(new Blob([resp.data], { type: 'application/pdf' }))
    const a = document.createElement('a')
    a.href = url
    a.download = `statement-${child.admission_number || child.id}.pdf`
    document.body.appendChild(a)
    a.click()
    a.remove()
    window.URL.revokeObjectURL(url)
  } catch (e) {
    actionError.value = e?.response?.data?.message || t('common.loadFailed')
  } finally {
    child._downloading = false
  }
}

let printFrame = null

// Prints the consolidated all-terms statement for the payment's student,
// not just that one payment's receipt — so "Print Receipt" here shows the
// same full picture (every term's debt/paid/balance) the accountant's
// Invoices page prints, instead of only the single payment clicked.
// Parents use their own scoped route; the staff one is role-gated.
// Fetched via axios so the auth token is attached (a bare iframe src is not).
async function printReceipt(studentId, receiptId) {
  if (!studentId) return
  printingId.value = receiptId
  actionError.value = ''
  try {
    const { data } = await api.get(`/parent/students/${studentId}/statement-receipt`, { responseType: 'blob' })
    if (data.type && !data.type.includes('pdf')) throw new Error('Not a PDF')

    if (printFrame) printFrame.remove()
    const url = URL.createObjectURL(data)
    const frame = document.createElement('iframe')
    frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;'
    frame.src = url
    frame.onload = () => {
      try { frame.contentWindow.focus(); frame.contentWindow.print() }
      catch { window.open(url, '_blank', 'noopener') }
    }
    document.body.appendChild(frame)
    printFrame = frame
  } catch (e) {
    actionError.value = e?.response?.data?.message || t('payments.receiptPrintFailed')
  } finally {
    printingId.value = null
  }
}

// ── Attendance ──────────────────────────────────────────────────────────────
const attOpen    = ref(false)
const attChild   = ref(null)

// ── Exam results ────────────────────────────────────────────────────────────
const resultsOpen  = ref(false)
const resultsChild = ref(null)

function openResults(child) {
  resultsChild.value = child
  resultsOpen.value = true
}
const attData    = ref(null)
const attLoading = ref(false)
const attMonth   = ref('')

const currentMonth = new Date().toISOString().slice(0, 7)
const weekdayLabels = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']

// day number -> record, so the calendar can colour cells without re-scanning.
const recordsByDay = computed(() => {
  const m = {}
  for (const r of attData.value?.records || []) m[r.day] = r
  return m
})

const flaggedDays = computed(() =>
  (attData.value?.records || []).filter(r => r.status !== 'present')
)

function statusColor(status) {
  return { present: '#198754', late: '#fd7e14', absent: '#dc3545' }[status] || '#6c757d'
}

function dayStyle(day) {
  const r = recordsByDay.value[day]
  if (!r) return { background: '#e9ecef', color: '#adb5bd' }
  const c = statusColor(r.status)
  return { background: c, color: '#fff', fontWeight: '600' }
}

function dayTitle(day) {
  const r = recordsByDay.value[day]
  if (!r) return t('dashboard.notMarked')
  return t('attendance.' + r.status) + (r.remarks ? ` — ${r.remarks}` : '')
}

async function loadAttendance() {
  if (!attChild.value) return
  attLoading.value = true
  actionError.value = ''
  try {
    const { data } = await api.get('/parent/attendance', {
      params: { student_id: attChild.value.id, month: attMonth.value },
    })
    attData.value = data
    attMonth.value = data.month
  } catch (e) {
    attData.value = null
    actionError.value = e?.response?.data?.message || t('common.loadFailed')
  } finally {
    attLoading.value = false
  }
}

function openAttendance(child) {
  attChild.value = child
  attMonth.value = currentMonth
  attData.value = null
  attOpen.value = true
  loadAttendance()
}

function shiftMonth(delta) {
  const [y, m] = attMonth.value.split('-').map(Number)
  const d = new Date(y, m - 1 + delta, 1)
  const next = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`
  if (next > currentMonth) return   // no future months to show
  attMonth.value = next
  loadAttendance()
}

// The plan arrives from a separate request, so reload when either it or the children land.
watch([() => sub.isPro, children], loadLatestResults)

onMounted(async () => {
  try {
    // One request for the whole page. This previously issued a /parent/children
    // call plus a /parent/statement call per child.
    const { data } = await api.get('/parent/dashboard')
    summary.value        = data.summary || null
    children.value       = (data.children || []).map(c => ({ ...c, _downloading: false }))
    recentPayments.value = data.recent_payments || []
  } catch (e) {
    actionError.value = e?.response?.data?.message || t('common.loadFailed')
  } finally {
    loading.value = false
  }
})
</script>

<style scoped>
/* All cards share one strong shadow. Colour appears only as a border line and small
   outlined accents; every surface stays plain white. */
.child-card,
.payments-panel,
.side-panel {
  --card-shadow: 0 18px 44px rgba(15, 23, 42, .30), 0 5px 12px rgba(15, 23, 42, .18);
  box-shadow: var(--card-shadow);
  border-radius: 16px;
  background: var(--cui-body-bg, #fff);
  color: var(--cui-body-color, #1f2937);
}

/* ── Child card ─────────────────────────────────────────────────────────── */
.child-card {
  overflow: hidden;
  border: 2px solid #7c3aed;
  display: flex;
  flex-direction: column;
}

.child-header {
  padding: 1rem 1rem .85rem;
  display: flex;
  align-items: center;
  gap: .75rem;
  border-bottom: 1px solid var(--cui-border-color, #e5e7eb);
}
.child-avatar {
  width: 42px; height: 42px;
  border-radius: 50%;
  border: 2px solid #7c3aed;
  color: #7c3aed;
  display: flex; align-items: center; justify-content: center;
  font-weight: 800; font-size: .85rem;
  flex-shrink: 0;
}
.child-name  { font-weight: 700; font-size: .95rem; }
.child-meta  { font-size: .72rem; color: var(--cui-secondary-color, #6b7280); margin-top: 1px; }
.child-school-badge {
  margin-left: auto;
  border: 1px solid #7c3aed;
  color: #7c3aed;
  font-size: .65rem;
  font-weight: 600;
  padding: .2rem .5rem;
  border-radius: 999px;
  white-space: nowrap;
  flex-shrink: 0;
  display: none; /* hide on small cards */
}

.child-body  { padding: 1rem; flex: 1; }

/* Fee summary 3-col strip */
.fee-summary-row {
  display: flex;
  gap: .5rem;
  margin-bottom: .9rem;
}
.fee-col {
  flex: 1;
  border: 1px solid var(--cui-border-color, #e5e7eb);
  border-radius: 10px;
  padding: .5rem .4rem;
  text-align: center;
}
.fee-col-label { font-size: .65rem; color: var(--cui-secondary-color, #6c757d); text-transform: uppercase; letter-spacing: .03em; }
.fee-col-value { font-size: .78rem; font-weight: 700; margin-top: .15rem; }

@media (max-width: 420px) {
  .fee-summary-row { flex-direction: column; gap: .4rem; }
  .fee-col { display: flex; justify-content: space-between; align-items: center; text-align: left; padding: .45rem .75rem; }
  .fee-col-value { margin-top: 0; font-size: .85rem; }
}

/* Progress bar */
.progress-bar-track {
  height: 8px;
  background: var(--cui-tertiary-bg, #e9ecef);
  border-radius: 999px;
  overflow: hidden;
}
.progress-bar-fill {
  height: 100%;
  border-radius: 999px;
  transition: width .4s ease;
}
.progress-label {
  font-size: .68rem;
  color: var(--cui-secondary-color, #6c757d);
  margin-top: .25rem;
  text-align: right;
}

/* Per-term breakdown */
.section-label {
  font-size: .65rem;
  text-transform: uppercase;
  letter-spacing: .06em;
  color: var(--cui-secondary-color, #6c757d);
  font-weight: 600;
  margin-bottom: .4rem;
}
.term-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: .3rem 0;
  border-bottom: 1px dashed var(--cui-border-color, #e5e7eb);
  font-size: .8rem;
}
.term-row:last-child { border-bottom: none; }
.term-status { font-weight: 700; font-size: .75rem; padding: .1rem .5rem; border-radius: 999px; border: 1px solid currentColor; }
.term-status.paid  { color: #15803d; }
.term-status.owing { color: #dc2626; }

/* Status badge */
.status-badge {
  text-align: center;
  font-size: .78rem;
  font-weight: 600;
  padding: .4rem;
  border-radius: 8px;
  margin-top: .6rem;
  border: 1px solid currentColor;
}
.badge-success { color: #15803d; }
.badge-danger  { color: #dc2626; }

/* Attendance strip */
.att-strip {
  padding: .65rem 1rem;
  border-top: 1px solid var(--cui-border-color, #e5e7eb);
}
.att-strip-title {
  font-size: .65rem;
  text-transform: uppercase;
  letter-spacing: .06em;
  color: var(--cui-secondary-color, #6c757d);
  font-weight: 600;
  margin-bottom: .4rem;
}
.att-strip-chips { display: flex; align-items: center; gap: .4rem; flex-wrap: wrap; }
.att-chip-sm {
  display: inline-flex; align-items: center;
  padding: .15rem .5rem;
  border-radius: 999px;
  border: 1px solid currentColor;
  font-size: .72rem;
  font-weight: 700;
  white-space: nowrap;
}
.att-chip-sm.present { color: #15803d; }
.att-chip-sm.late    { color: #b45309; }
.att-chip-sm.absent  { color: #dc2626; }
.att-rate { font-weight: 800; font-size: .8rem; }

/* Action buttons: outlined, never filled */
.child-actions {
  display: flex;
  gap: .5rem;
  padding: .75rem;
  border-top: 1px solid var(--cui-border-color, #e5e7eb);
  flex-wrap: wrap;
}
.action-btn {
  flex: 1;
  min-width: 80px;
  padding: .45rem .6rem;
  border-radius: 999px;
  font-size: .75rem;
  font-weight: 600;
  background: var(--cui-body-bg, #fff);
  border: 1.5px solid var(--tone);
  color: var(--tone);
  cursor: pointer;
  transition: transform .1s, box-shadow .15s;
  white-space: nowrap;
}
.action-btn:hover   { transform: translateY(-1px); box-shadow: 0 4px 10px rgba(15, 23, 42, .15); }
.action-btn:active  { transform: translateY(0); }
.action-btn:disabled { opacity: .5; cursor: default; transform: none; box-shadow: none; }
.action-btn.primary   { --tone: #7c3aed; }
.action-btn.secondary { --tone: var(--cui-body-color, #4b5563); }
.action-btn.success   { --tone: #15803d; }

/* ── Side panels (middle + payments columns) ────────────────────────────── */
.side-panel,
.payments-panel {
  overflow: hidden;
  display: flex;
  flex-direction: column;
}
.side-panel      { border: 2px solid #16a34a; }
.side-panel.exam { border-color: #d97706; }
.payments-panel  { border: 2px solid #0f4c81; height: 100%; }

.side-header,
.payments-header {
  font-weight: 700;
  font-size: .9rem;
  padding: .85rem 1rem;
  border-bottom: 1px solid var(--cui-border-color, #e5e7eb);
}
.side-body { padding: .35rem 1rem .75rem; }

.side-item { padding: .7rem 0; border-bottom: 1px dashed var(--cui-border-color, #e5e7eb); }
.side-item:last-child { border-bottom: none; }
.side-item-head { display: flex; justify-content: space-between; align-items: baseline; gap: .5rem; }
.side-item-name { font-weight: 600; font-size: .85rem; }
.side-item-sub  { font-size: .7rem; color: var(--cui-secondary-color, #6c757d); }

.rate-track { height: 8px; border-radius: 999px; background: var(--cui-tertiary-bg, #e9ecef); overflow: hidden; margin: .4rem 0 .35rem; }
.rate-fill  { height: 100%; border-radius: 999px; }

.result-tiles { display: flex; gap: .5rem; margin-top: .5rem; }
.result-tile {
  flex: 1;
  text-align: center;
  border: 1px solid var(--cui-border-color, #e5e7eb);
  border-radius: 10px;
  padding: .35rem .2rem;
}
.result-tile b     { display: block; font-size: 1rem; line-height: 1.2; }
.result-tile small { font-size: .62rem; text-transform: uppercase; letter-spacing: .04em; color: var(--cui-secondary-color, #6c757d); }

.payments-list { overflow-y: auto; flex: 1; }
.payment-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: .5rem;
  padding: .65rem 1rem;
  border-bottom: 1px solid var(--cui-border-color, #f0f0f0);
}
.payment-row:last-child { border-bottom: none; }
.payment-row:hover { background: var(--cui-tertiary-bg, #f8f9fa); }
.payment-student { font-size: .82rem; font-weight: 600; }
.payment-meta    { font-size: .7rem; color: var(--cui-secondary-color, #6c757d); margin-top: 1px; }
.payment-right   { display: flex; align-items: center; gap: .4rem; flex-shrink: 0; }
.payment-amount  { font-size: .82rem; font-weight: 700; color: #15803d; }

/* Dark mode: a slightly lighter surface than the page so cards still stand apart. */
:global([data-coreui-theme='dark']) .child-card,
:global([data-coreui-theme='dark']) .side-panel,
:global([data-coreui-theme='dark']) .payments-panel { background: #2a3140; }

/* ── Calendar (unchanged from before) ──────────────────────────────────── */
.att-grid {
  display: grid;
  grid-template-columns: repeat(7, 1fr);
  gap: 4px;
}
.att-head {
  text-align: center;
  font-size: .68rem;
  text-transform: uppercase;
  letter-spacing: .04em;
  color: var(--cui-secondary-color, #6c757d);
  padding-bottom: 2px;
}
.att-cell {
  aspect-ratio: 1 / 1;
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: 6px;
  font-size: .8rem;
}
.att-blank { background: transparent; }
.dot {
  display: inline-block;
  width: 10px; height: 10px;
  border-radius: 50%;
  margin-right: 4px;
  vertical-align: middle;
}
</style>
