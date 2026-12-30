<template>
  <div class="p-3 max-w-7xl mx-auto">

    <!-- Filters -->
    <div class="d-flex gap-2 mb-3 flex-wrap align-items-center">
      <input
        v-model="search"
        type="text"
        :placeholder="t('regRequests.searchPlaceholder')"
        class="form-control form-control-sm"
        style="max-width:280px"
        @input="load"
      />
      <select v-model="statusFilter" class="form-select form-select-sm" style="max-width:150px" @change="load">
        <option value="">{{ t('regRequests.allStatuses') }}</option>
        <option value="pending">{{ t('regRequests.statusPending') }}</option>
        <option value="approved">{{ t('regRequests.statusApproved') }}</option>
        <option value="rejected">{{ t('regRequests.statusRejected') }}</option>
      </select>
      <CBadge color="warning" class="ms-auto">{{ pendingCount }} {{ t('regRequests.pending') }}</CBadge>
    </div>

    <!-- Table -->
    <CCard>
      <CCardBody class="p-0">
        <div v-if="loading" class="p-4 text-center text-secondary">{{ t('common.loading') }}</div>
        <div v-else-if="!requests.length" class="p-4 text-center text-secondary">{{ t('regRequests.empty') }}</div>
        <CTable v-else hover responsive small class="mb-0">
          <CTableHead color="light">
            <CTableRow>
              <CTableHeaderCell>{{ t('regRequests.colRef') }}</CTableHeaderCell>
              <CTableHeaderCell>{{ t('regRequests.colSchool') }}</CTableHeaderCell>
              <CTableHeaderCell>{{ t('regRequests.colContact') }}</CTableHeaderCell>
              <CTableHeaderCell>{{ t('regRequests.colPlan') }}</CTableHeaderCell>
              <CTableHeaderCell>{{ t('regRequests.colStudents') }}</CTableHeaderCell>
              <CTableHeaderCell>{{ t('regRequests.colStatus') }}</CTableHeaderCell>
              <CTableHeaderCell>{{ t('regRequests.colDate') }}</CTableHeaderCell>
              <CTableHeaderCell>{{ t('regRequests.colActions') }}</CTableHeaderCell>
            </CTableRow>
          </CTableHead>
          <CTableBody>
            <CTableRow
              v-for="req in requests"
              :key="req.id"
              style="cursor:pointer"
              @click="openDetail(req)"
            >
              <CTableDataCell class="font-monospace text-primary small">{{ req.reference }}</CTableDataCell>
              <CTableDataCell>
                <div class="fw-semibold">{{ req.school_name }}</div>
                <div class="text-secondary small text-capitalize">{{ req.school_level }} · {{ req.region }}</div>
              </CTableDataCell>
              <CTableDataCell>
                <div>{{ req.contact_name }}</div>
                <div class="text-secondary small">{{ req.contact_phone }}</div>
              </CTableDataCell>
              <CTableDataCell class="text-capitalize">{{ req.preferred_plan }}</CTableDataCell>
              <CTableDataCell>{{ req.approx_students ?? '–' }}</CTableDataCell>
              <CTableDataCell>
                <CBadge :color="statusColor(req.status)" class="text-capitalize">
                  {{ t('regRequests.status_' + req.status) }}
                </CBadge>
              </CTableDataCell>
              <CTableDataCell class="small text-secondary">{{ formatDate(req.created_at) }}</CTableDataCell>
              <CTableDataCell @click.stop>
                <div v-if="req.status === 'pending'" class="d-flex gap-1">
                  <CButton size="sm" color="success" @click="openAction(req, 'approve')">{{ t('regRequests.approve') }}</CButton>
                  <CButton size="sm" color="danger" @click="openAction(req, 'reject')">{{ t('regRequests.reject') }}</CButton>
                </div>
                <div v-else-if="req.status === 'approved' && !req.school" class="d-flex flex-column gap-1">
                  <!-- Step 1: confirm payment -->
                  <CButton v-if="req.payment_status !== 'paid'" size="sm" color="warning" @click="openPayment(req)">
                    {{ t('ui.registrationRequestsView.confirmPayment') }}
                  </CButton>
                  <!-- Step 2: provision (only after payment) -->
                  <CButton v-else size="sm" color="primary" @click="openProvision(req)">
                    ⚡ {{ t('regRequests.provisionNow') }}
                  </CButton>
                  <span v-if="req.payment_status === 'paid'" class="text-success small">{{ t('ui.registrationRequestsView.paymentReceived') }}</span>
                </div>
                <div v-else-if="req.school" class="d-flex flex-column gap-1">
                  <span class="text-success small fw-semibold">✓ {{ req.school.name }}</span>
                  <CButton size="sm" color="light" variant="outline" @click="router.push({ name: 'SchoolHistory', params: { id: req.school.id } })">
                    {{ t('ui.registrationRequestsView.viewHistory') }}
                  </CButton>
                </div>
                <span v-else class="text-secondary small">–</span>
              </CTableDataCell>
            </CTableRow>
          </CTableBody>
        </CTable>
      </CCardBody>
    </CCard>

    <!-- Detail modal -->
    <Teleport to="body">
      <CModal :visible="!!detailReq" size="lg" @close="detailReq = null">
        <CModalHeader>
          <CModalTitle>{{ detailReq?.reference }}</CModalTitle>
        </CModalHeader>
        <CModalBody v-if="detailReq">
          <CRow class="g-2 small">
            <CCol :sm="6"><strong>{{ t('regRequests.fieldSchoolName') }}:</strong> {{ detailReq.school_name }}</CCol>
            <CCol :sm="6"><strong>{{ t('regRequests.fieldLevel') }}:</strong> <span class="text-capitalize">{{ detailReq.school_level }}</span></CCol>
            <CCol :sm="6"><strong>{{ t('regRequests.fieldContactName') }}:</strong> {{ detailReq.contact_name }}</CCol>
            <CCol :sm="6"><strong>{{ t('regRequests.fieldRole') }}:</strong> {{ detailReq.contact_role || '–' }}</CCol>
            <CCol :sm="6"><strong>{{ t('regRequests.fieldPhone') }}:</strong> {{ detailReq.contact_phone }}</CCol>
            <CCol :sm="6"><strong>{{ t('regRequests.fieldEmail') }}:</strong> {{ detailReq.contact_email || '–' }}</CCol>
            <CCol :sm="6"><strong>{{ t('regRequests.fieldRegion') }}:</strong> {{ detailReq.region || '–' }}</CCol>
            <CCol :sm="6"><strong>{{ t('regRequests.fieldDistrict') }}:</strong> {{ detailReq.district || '–' }}</CCol>
            <CCol :sm="6"><strong>{{ t('regRequests.fieldStudents') }}:</strong> {{ detailReq.approx_students ?? '–' }}</CCol>
            <CCol :sm="6"><strong>{{ t('regRequests.fieldPlan') }}:</strong> <span class="text-capitalize">{{ detailReq.preferred_plan }}</span></CCol>
            <CCol :sm="12"><strong>{{ t('regRequests.fieldNotes') }}:</strong><br/><span class="text-secondary">{{ detailReq.notes || '–' }}</span></CCol>
            <template v-if="detailReq.reviewer">
              <CCol :sm="6"><strong>{{ t('regRequests.fieldReviewer') }}:</strong> {{ detailReq.reviewer }}</CCol>
              <CCol :sm="12"><strong>{{ t('regRequests.fieldReviewNotes') }}:</strong> {{ detailReq.review_notes || '–' }}</CCol>
            </template>
            <CCol v-if="detailReq.school" :sm="12">
              <CAlert color="success" class="mb-0 py-2 d-flex align-items-center justify-content-between flex-wrap gap-2">
                <span>✓ {{ t('regRequests.provisionedAs') }}: <strong>{{ detailReq.school.name }}</strong></span>
                <CButton size="sm" color="success" variant="outline" @click="router.push({ name: 'SchoolHistory', params: { id: detailReq.school.id } })">
                  {{ t('ui.registrationRequestsView.viewClientHistory') }}
                </CButton>
              </CAlert>
            </CCol>
          </CRow>
        </CModalBody>
        <CModalFooter>
          <CButton color="secondary" @click="detailReq = null">{{ t('common.close') }}</CButton>
          <template v-if="detailReq?.status === 'pending'">
            <CButton color="danger" @click="openAction(detailReq, 'reject')">{{ t('regRequests.reject') }}</CButton>
            <CButton color="success" @click="openAction(detailReq, 'approve')">{{ t('regRequests.approve') }}</CButton>
          </template>
          <template v-else-if="detailReq?.status === 'approved' && !detailReq?.school">
            <CButton v-if="detailReq.payment_status !== 'paid'" color="warning" @click="openPayment(detailReq)">
              {{ t('ui.registrationRequestsView.confirmPayment') }}
            </CButton>
            <CButton v-else color="primary" @click="openProvision(detailReq)">
              ⚡ {{ t('regRequests.provisionNow') }}
            </CButton>
          </template>
        </CModalFooter>
      </CModal>

      <!-- Approve / Reject modal -->
      <CModal :visible="actionModal.show" @close="actionModal.show = false">
        <CModalHeader>
          <CModalTitle>
            {{ actionModal.type === 'approve' ? t('regRequests.approveTitle') : t('regRequests.rejectTitle') }}
          </CModalTitle>
        </CModalHeader>
        <CModalBody>
          <p class="text-secondary">{{ actionModal.req?.school_name }}</p>
          <CFormLabel>{{ t('regRequests.reviewNotes') }}</CFormLabel>
          <CFormTextarea v-model="actionModal.notes" rows="3" :placeholder="t('regRequests.reviewNotesPlaceholder')" />
        </CModalBody>
        <CModalFooter>
          <CButton color="secondary" @click="actionModal.show = false">{{ t('common.cancel') }}</CButton>
          <CButton
            :color="actionModal.type === 'approve' ? 'success' : 'danger'"
            :disabled="actionModal.saving"
            @click="submitAction"
          >
            {{ actionModal.saving ? t('common.saving') : (actionModal.type === 'approve' ? t('regRequests.approve') : t('regRequests.reject')) }}
          </CButton>
        </CModalFooter>
      </CModal>

      <!-- Provision modal -->
      <CModal :visible="provisionModal.show" size="lg" @close="provisionModal.show = false">
        <CModalHeader>
          <CModalTitle>⚡ {{ t('regRequests.provisionTitle') }}</CModalTitle>
        </CModalHeader>
        <CModalBody v-if="provisionModal.show">
          <!-- Success state -->
          <div v-if="provisionModal.success" class="provision-success">
            <!-- Hero -->
            <div class="provision-success__hero">
              <div class="provision-success__icon">🎉</div>
              <h3 class="provision-success__title">{{ t('ui.registrationRequestsView.schoolProvisioned') }}</h3>
              <p class="provision-success__school">{{ provisionModal.schoolName }}</p>
            </div>

            <!-- Delivery badges -->
            <div class="d-flex justify-content-center gap-2 mb-4">
              <span class="badge rounded-pill" :class="provisionModal.smsSent ? 'bg-success' : 'bg-secondary'">
                {{ provisionModal.smsSent ? t('ui.registrationRequestsView.smsSent') : t('ui.registrationRequestsView.smsNotSent') }}
              </span>
              <span class="badge rounded-pill" :class="provisionModal.emailSent ? 'bg-success' : 'bg-secondary'">
                {{ provisionModal.emailSent ? t('ui.registrationRequestsView.emailSent') : t('ui.registrationRequestsView.emailNotSent') }}
              </span>
            </div>

            <!-- Credentials card -->
            <div class="provision-success__creds">
              <div class="provision-success__creds-header">
                <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                {{ t('regRequests.credentialsTitle') }}
              </div>
              <div class="provision-success__creds-body">
                <div class="provision-success__cred-row">
                  <span class="provision-success__cred-label">{{ t('common.email') }}</span>
                  <span class="provision-success__cred-value">
                    {{ provisionModal.adminEmail || '—' }}
                  </span>
                </div>
                <div class="provision-success__cred-row">
                  <span class="provision-success__cred-label">{{ t('common.password') }}</span>
                  <span v-if="provisionModal.tempPassword" class="provision-success__cred-value provision-success__cred-value--mono">
                    {{ provisionModal.tempPassword }}
                  </span>
                  <span v-else class="provision-success__cred-value text-secondary fst-italic">
                    {{ t('ui.registrationRequestsView.accountAlreadyExistedUseExisting') }}
                  </span>
                </div>
              </div>
              <div class="provision-success__creds-note">
                {{ provisionModal.credentialsNote || t('ui.registrationRequestsView.shareTheseCredentialsWithThe') }}
              </div>
            </div>
          </div>

          <!-- Form -->
          <template v-else>
            <!-- Provision type selector -->
            <div class="d-flex gap-2 mb-3">
              <button
                type="button"
                class="flex-fill btn btn-sm"
                :class="provisionForm.provision_type === 'trial' ? 'btn-primary' : 'btn-outline-secondary'"
                @click="provisionForm.provision_type = 'trial'"
              >
                {{ t('ui.registrationRequestsView.startTrial') }}
              </button>
              <button
                type="button"
                class="flex-fill btn btn-sm"
                :class="provisionForm.provision_type === 'paid' ? 'btn-success' : 'btn-outline-secondary'"
                :disabled="provisionModal.req?.payment_status !== 'paid'"
                @click="provisionForm.provision_type = 'paid'"
              >
                {{ t('ui.registrationRequestsView.paidActivation') }}
              </button>
            </div>

            <!-- Trial info banner -->
            <CAlert v-if="provisionForm.provision_type === 'trial'" color="info" class="small mb-3 py-2">
              <strong>{{ t('ui.registrationRequestsView.trialMode') }}</strong> {{ t('ui.registrationRequestsView.noPaymentRequiredSchoolGets') }}
            </CAlert>
            <!-- Paid info banner -->
            <CAlert v-else-if="provisionModal.req?.payment_status === 'paid'" color="success" class="small mb-3 py-2">
              <strong>{{ t('ui.registrationRequestsView.paidActivation2') }}</strong> Payment confirmed ({{ provisionModal.req?.payment_method }}). School will be activated immediately with the plan from their subscription.
            </CAlert>
            <CAlert v-else color="warning" class="small mb-3 py-2">
              {{ t('ui.registrationRequestsView.confirmPaymentFirstBeforePaid') }}
            </CAlert>

            <CRow class="g-3">
              <CCol :sm="8">
                <CFormLabel>{{ t('regRequests.fieldSchoolName') }} *</CFormLabel>
                <CFormInput v-model="provisionForm.name" required />
              </CCol>
              <CCol :sm="4">
                <CFormLabel>{{ t('regRequests.fieldCode') }} *</CFormLabel>
                <CFormInput v-model="provisionForm.code" maxlength="10" style="text-transform:uppercase" @input="provisionForm.code = provisionForm.code.toUpperCase()" />
              </CCol>
              <CCol :sm="6">
                <CFormLabel>{{ t('regRequests.fieldLevel') }} *</CFormLabel>
                <CFormSelect v-model="provisionForm.level">
                  <option value="primary">{{ t('landing.levelPrimary') }}</option>
                  <option value="secondary">{{ t('landing.levelSecondary') }}</option>
                </CFormSelect>
              </CCol>
              <CCol :sm="6">
                <CFormLabel>{{ t('regRequests.fieldRegNo') }}</CFormLabel>
                <CFormInput v-model="provisionForm.registration_number" />
              </CCol>
              <CCol :sm="6">
                <CFormLabel>{{ t('regRequests.fieldOwnerName') }}</CFormLabel>
                <CFormInput v-model="provisionForm.owner_name" />
              </CCol>
              <CCol :sm="6">
                <CFormLabel>{{ t('regRequests.fieldPhone') }}</CFormLabel>
                <CFormInput v-model="provisionForm.phone" />
              </CCol>
              <CCol :sm="6">
                <CFormLabel>{{ t('regRequests.fieldEmail') }}</CFormLabel>
                <CFormInput v-model="provisionForm.email" type="email" />
              </CCol>
              <CCol :sm="6">
                <CFormLabel>{{ t('regRequests.fieldRegion') }}</CFormLabel>
                <CFormInput v-model="provisionForm.region" />
              </CCol>
              <CCol :sm="6">
                <CFormLabel>{{ t('regRequests.fieldDistrict') }}</CFormLabel>
                <CFormInput v-model="provisionForm.district" />
              </CCol>

              <!-- Trial-only fields -->
              <template v-if="provisionForm.provision_type === 'trial'">
                <CCol :sm="6">
                  <CFormLabel>{{ t('ui.registrationRequestsView.trialPlanAccess') }}</CFormLabel>
                  <CFormSelect v-model="provisionForm.trial_plan">
                    <option value="basic">{{ t('ui.registrationRequestsView.basicCoreFeaturesOnly') }}</option>
                    <option value="pro">{{ t('ui.registrationRequestsView.proAllStandardFeatures') }}</option>
                    <option value="enterprise">{{ t('ui.registrationRequestsView.enterpriseFullAccess') }}</option>
                  </CFormSelect>
                </CCol>
                <CCol :sm="6">
                  <CFormLabel>{{ t('ui.registrationRequestsView.trialDurationDays') }}</CFormLabel>
                  <CFormInput v-model.number="provisionForm.trial_days" type="number" min="1" max="365" />
                  <div class="text-secondary small mt-1">
                    {{ t('ui.registrationRequestsView.trialEnds') }}
                    <strong>{{ trialEndDate }}</strong>
                  </div>
                </CCol>
              </template>
            </CRow>

            <CAlert v-if="provisionModal.error" color="danger" class="mt-3 small">{{ provisionModal.error }}</CAlert>
          </template>
        </CModalBody>
        <CModalFooter>
          <template v-if="provisionModal.success">
            <CButton color="primary" @click="provisionModal.show = false; load()">{{ t('common.close') }}</CButton>
          </template>
          <template v-else>
            <CButton color="secondary" @click="provisionModal.show = false">{{ t('common.cancel') }}</CButton>
            <CButton color="primary" :disabled="provisionModal.saving" @click="submitProvision">
              <span v-if="provisionModal.saving">⏳ {{ t('regRequests.provisioning') }}</span>
              <span v-else>⚡ {{ t('regRequests.provisionBtn') }}</span>
            </CButton>
          </template>
        </CModalFooter>
      </CModal>
      <!-- Payment Confirmation Modal -->
      <CModal :visible="paymentModal.show" @close="paymentModal.show = false">
        <CModalHeader>
          <CModalTitle>{{ t('ui.registrationRequestsView.confirmPaymentReceived') }}</CModalTitle>
        </CModalHeader>
        <CModalBody v-if="paymentModal.show">
          <CAlert color="info" class="small mb-3">
            {{ t('ui.registrationRequestsView.recordThePaymentReceivedFrom') }} <strong>{{ paymentModal.req?.school_name }}</strong> {{ t('ui.registrationRequestsView.beforeProvisioning') }}
          </CAlert>
          <CRow class="g-3">
            <CCol :sm="12">
              <CFormLabel>{{ t('suppliers.payMethod') }}</CFormLabel>
              <CFormSelect v-model="paymentForm.payment_method">
                <option value="">{{ t('ui.registrationRequestsView.selectMethod') }}</option>
                <option value="M-Pesa">M-Pesa</option>
                <option value="Tigo Pesa">{{ t('ui.registrationRequestsView.tigoPesa') }}</option>
                <option value="Airtel Money">{{ t('ui.registrationRequestsView.airtelMoney') }}</option>
                <option value="Bank Transfer">{{ t('payments.methods.bank') }}</option>
                <option value="Cash">{{ t('common.cash') }}</option>
              </CFormSelect>
            </CCol>
            <CCol :sm="12">
              <CFormLabel>{{ t('ui.registrationRequestsView.transactionReferenceNo') }}</CFormLabel>
              <CFormInput v-model="paymentForm.payment_reference" :placeholder="t('ui.registrationRequestsView.eGQk78abc12345')" />
            </CCol>
            <CCol :sm="12">
              <CFormLabel>{{ t('ui.registrationRequestsView.amountPaidTzs') }}</CFormLabel>
              <CFormInput v-model.number="paymentForm.payment_amount" type="number" min="1" placeholder="e.g. 5000" />
            </CCol>
          </CRow>
          <CAlert v-if="paymentModal.error" color="danger" class="mt-3 small">{{ paymentModal.error }}</CAlert>
        </CModalBody>
        <CModalFooter>
          <CButton color="secondary" @click="paymentModal.show = false">{{ t('common.cancel') }}</CButton>
          <CButton color="warning" :disabled="paymentModal.saving" @click="submitPayment">
            <span v-if="paymentModal.saving">{{ t('ui.registrationRequestsView.saving') }}</span>
            <span v-else>{{ t('ui.registrationRequestsView.confirmPayment2') }}</span>
          </CButton>
        </CModalFooter>
      </CModal>
    </Teleport>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, reactive } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import api from '@/services/api'

const { t } = useI18n()
const router = useRouter()

const requests = ref([])
const loading = ref(false)
const search = ref('')
const statusFilter = ref('pending')
const detailReq = ref(null)

const actionModal = reactive({ show: false, type: '', req: null, notes: '', saving: false })

const paymentModal = reactive({ show: false, req: null, saving: false, error: '' })
const paymentForm = reactive({ payment_method: '', payment_reference: '', payment_amount: '' })

const provisionModal = reactive({
  show: false,
  req: null,
  saving: false,
  error: '',
  success: false,
  schoolName: '',
  adminEmail: '',
  tempPassword: '',
})

const provisionForm = reactive({
  provision_type: 'trial',
  name: '',
  code: '',
  level: 'primary',
  registration_number: '',
  owner_name: '',
  phone: '',
  email: '',
  region: '',
  district: '',
  trial_plan: 'basic',
  trial_days: 30,
})

const pendingCount = computed(() => requests.value.filter(r => r.status === 'pending').length)

const trialEndDate = computed(() => {
  const days = parseInt(provisionForm.trial_days) || 0
  if (!days) return '–'
  const d = new Date()
  d.setDate(d.getDate() + days)
  return d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' })
})

async function load() {
  loading.value = true
  try {
    const params = {}
    if (statusFilter.value) params.status = statusFilter.value
    if (search.value.trim()) params.search = search.value.trim()
    const { data } = await api.get('/superadmin/registration-requests', { params })
    requests.value = data.data
  } finally {
    loading.value = false
  }
}

function openDetail(req) { detailReq.value = req }

function openAction(req, type) {
  Object.assign(actionModal, { show: true, type, req, notes: '', saving: false })
}

async function submitAction() {
  actionModal.saving = true
  try {
    const { req, type, notes } = actionModal
    const { data } = await api.post(`/superadmin/registration-requests/${req.id}/${type}`, { review_notes: notes })
    const idx = requests.value.findIndex(r => r.id === req.id)
    if (idx !== -1) requests.value[idx] = data.data
    if (detailReq.value?.id === req.id) detailReq.value = data.data
    actionModal.show = false
  } finally {
    actionModal.saving = false
  }
}

function openPayment(req) {
  Object.assign(paymentForm, { payment_method: '', payment_reference: '', payment_amount: '' })
  Object.assign(paymentModal, { show: true, req, saving: false, error: '' })
}

async function submitPayment() {
  if (!paymentForm.payment_method) { paymentModal.error = 'Please select a payment method.'; return }
  paymentModal.saving = true
  paymentModal.error = ''
  try {
    const { data } = await api.post(
      `/superadmin/registration-requests/${paymentModal.req.id}/confirm-payment`,
      {
        payment_method: paymentForm.payment_method,
        payment_reference: paymentForm.payment_reference || undefined,
        payment_amount_cents: paymentForm.payment_amount ? Math.round(paymentForm.payment_amount * 100) : undefined,
      }
    )
    const idx = requests.value.findIndex(r => r.id === paymentModal.req.id)
    if (idx !== -1) requests.value[idx] = data.data
    if (detailReq.value?.id === paymentModal.req.id) detailReq.value = data.data
    paymentModal.show = false
  } catch (e) {
    paymentModal.error = e.response?.data?.message || 'Failed to confirm payment.'
  } finally {
    paymentModal.saving = false
  }
}

function openProvision(req) {
  // Pre-fill from request data; default to trial unless payment already confirmed
  const defaultType = req.payment_status === 'paid' ? 'paid' : 'trial'
  Object.assign(provisionForm, {
    provision_type: defaultType,
    name: req.school_name,
    code: '',
    level: req.school_level || 'primary',
    registration_number: req.registration_number || '',
    owner_name: req.contact_name,
    phone: req.contact_phone,
    email: req.contact_email || '',
    region: req.region || '',
    district: req.district || '',
    trial_plan: 'basic',
    trial_days: 30,
  })
  Object.assign(provisionModal, {
    show: true,
    req,
    saving: false,
    error: '',
    success: false,
    schoolName: '',
    adminEmail: '',
    tempPassword: '',
  })
}

async function submitProvision() {
  if (!provisionForm.name || !provisionForm.code) {
    provisionModal.error = t('regRequests.provisionValidation')
    return
  }
  provisionModal.saving = true
  provisionModal.error = ''
  try {
    const payload = {
      provision_type: provisionForm.provision_type,
      name: provisionForm.name,
      code: provisionForm.code,
      level: provisionForm.level,
      registration_number: provisionForm.registration_number || undefined,
      owner_name: provisionForm.owner_name || undefined,
      phone: provisionForm.phone || undefined,
      email: provisionForm.email || undefined,
      region: provisionForm.region || undefined,
      district: provisionForm.district || undefined,
    }
    if (provisionForm.provision_type === 'trial') {
      payload.trial_plan = provisionForm.trial_plan
      payload.trial_days = provisionForm.trial_days
    }
    const { data } = await api.post(
      `/superadmin/registration-requests/${provisionModal.req.id}/provision`,
      payload
    )
    provisionModal.success = true
    provisionModal.schoolName = data.school?.name
    provisionModal.adminEmail = data.admin?.email || ''
    provisionModal.tempPassword = data.admin?.temp_password || ''
    provisionModal.isNewAccount = data.admin?.is_new_account ?? true
    provisionModal.smsSent = data.admin?.sms_sent ?? false
    provisionModal.emailSent = data.admin?.email_sent ?? false
    provisionModal.credentialsNote = data.admin?.note || ''
    // Update the request in the list
    const idx = requests.value.findIndex(r => r.id === provisionModal.req.id)
    if (idx !== -1) {
      requests.value[idx] = {
        ...requests.value[idx],
        school: data.school,
      }
    }
    if (detailReq.value?.id === provisionModal.req.id) {
      detailReq.value = { ...detailReq.value, school: data.school }
    }
  } catch (err) {
    provisionModal.error = err.response?.data?.message || t('regRequests.provisionError')
  } finally {
    provisionModal.saving = false
  }
}

function statusColor(status) {
  return { pending: 'warning', approved: 'success', rejected: 'danger' }[status] ?? 'secondary'
}

function formatDate(dt) {
  if (!dt) return '–'
  return new Date(dt).toLocaleDateString()
}

onMounted(load)
</script>

<style scoped>
/* ── Provision success card ───────────────────────────────────────────── */
.provision-success {
  padding: 1.5rem 1rem;
}

.provision-success__hero {
  text-align: center;
  margin-bottom: 1.25rem;
}

.provision-success__icon {
  font-size: 3.5rem;
  line-height: 1;
  margin-bottom: .5rem;
  filter: drop-shadow(0 4px 12px rgba(99,102,241,.35));
  animation: pop .4s cubic-bezier(.34,1.56,.64,1) both;
}

@keyframes pop {
  from { transform: scale(.4); opacity: 0; }
  to   { transform: scale(1);  opacity: 1; }
}

.provision-success__title {
  font-size: 1.5rem;
  font-weight: 700;
  background: linear-gradient(135deg, #6366f1, #06b6d4);
  -webkit-background-clip: text;
  -webkit-text-fill-color: transparent;
  background-clip: text;
  margin: 0 0 .25rem;
}

.provision-success__school {
  color: #64748b;
  font-size: .95rem;
  margin: 0;
}

/* ── Credentials card ─────────────────────────────────────────────────── */
.provision-success__creds {
  background: linear-gradient(135deg, #fefce8 0%, #fef9c3 100%);
  border: 1.5px solid #fde047;
  border-radius: 12px;
  overflow: hidden;
  box-shadow: 0 4px 16px rgba(234,179,8,.15);
}

.provision-success__creds-header {
  display: flex;
  align-items: center;
  gap: .5rem;
  background: linear-gradient(135deg, #facc15, #fbbf24);
  color: #78350f;
  font-weight: 700;
  font-size: .9rem;
  padding: .7rem 1.1rem;
}

.provision-success__creds-body {
  padding: .75rem 1.1rem;
  display: flex;
  flex-direction: column;
  gap: .6rem;
}

.provision-success__cred-row {
  display: flex;
  align-items: baseline;
  gap: .75rem;
  flex-wrap: wrap;
}

.provision-success__cred-label {
  font-size: .78rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: .06em;
  color: #92400e;
  min-width: 80px;
}

.provision-success__cred-value {
  font-size: .95rem;
  color: #1c1917;
  word-break: break-all;
}

.provision-success__cred-value--mono {
  font-family: 'Courier New', monospace;
  font-size: 1rem;
  font-weight: 700;
  background: #fff7ed;
  border: 1px solid #fed7aa;
  border-radius: 6px;
  padding: .15rem .5rem;
  letter-spacing: .08em;
}

.provision-success__creds-note {
  border-top: 1px solid #fde68a;
  padding: .6rem 1.1rem;
  font-size: .78rem;
  color: #92400e;
  background: #fffbeb;
}
</style>
