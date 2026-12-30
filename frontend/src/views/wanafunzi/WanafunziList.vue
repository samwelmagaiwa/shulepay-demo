<template>
  <CContainer fluid>
    <!-- Sticky wrapper: topbar + filter panel + toolbar all stay pinned -->
    <div class="sg-sticky-header">

    <!-- Top info bar -->
    <div class="sg-topbar">
      <div class="sg-topbar-left">
        <span class="sg-count">
          {{ t('common.showing', { from: meta.total === 0 ? 0 : (meta.current_page - 1) * meta.per_page + 1, to: Math.min(meta.current_page * meta.per_page, meta.total), total: meta.total }) }}
        </span>
        <select v-model="perPage" @change="onPerPageChange" class="sg-perpage">
          <option value="10">10</option>
          <option value="20">20</option>
          <option value="50">50</option>
          <option value="100">100</option>
        </select>
        <span class="sg-count">{{ t('common.perPage') }}</span>
        <button class="sg-filter-btn" :class="{ active: showFilters || hasActiveFilters }" @click="showFilters = !showFilters">
          {{ t('ui.adaMadeni.filter') }}<span v-if="hasActiveFilters" class="sg-filter-dot"></span>
        </button>
      </div>
      <div class="sg-topbar-right">
        <CButton color="primary" size="sm" @click="showAddModal = true" class="sg-addbtn">
          <CIcon icon="cilPlus" class="me-1" /> {{ t('students.add') }}
        </CButton>
        <div v-if="meta.last_page > 1" class="sg-pager">
          <button class="sg-page-btn" :disabled="meta.current_page <= 1" @click="page = meta.current_page - 1; fetchData()">{{ t('common.prev') }}</button>
          <button v-for="p in visiblePages" :key="p" class="sg-page-btn" :class="{ active: p === meta.current_page }" @click="page = p; fetchData()">{{ p }}</button>
          <button class="sg-page-btn" :disabled="meta.current_page >= meta.last_page" @click="page = meta.current_page + 1; fetchData()">{{ t('common.next') }}</button>
        </div>
      </div>
    </div>

    <!-- Collapsible filter panel -->
    <div v-if="showFilters" class="sg-filters">
      <CFormInput v-model="filters.search" :placeholder="t('students.searchPlaceholder')" @input="debouncedFetch" class="sg-filter-input" />
      <CFormSelect v-model="filters.school_id" @update:modelValue="page = 1; fetchData()" class="sg-filter-select">
        <option value="">{{ t('common.allSchools') }}</option>
        <option v-for="s in schools" :key="s.id" :value="s.id">{{ s.name }}</option>
      </CFormSelect>
      <CFormSelect v-model="filters.status" @update:modelValue="page = 1; fetchData()" class="sg-filter-select">
        <option value="">{{ t('common.allStatuses') }}</option>
        <option value="active">{{ t('students.statuses.active') }}</option>
        <option value="sponsored">{{ t('students.statuses.sponsored') }}</option>
        <option value="half_sponsored">{{ t('students.statuses.half_sponsored') }}</option>
        <option value="orphaned">{{ t('students.statuses.orphaned') }}</option>
        <option value="transferred">{{ t('students.statuses.transferred') }}</option>
        <option value="graduated">{{ t('students.statuses.graduated') }}</option>
        <option value="dropped">{{ t('students.statuses.dropped') }}</option>
      </CFormSelect>
      <CFormSelect v-model="filters.sponsorship_type" @update:modelValue="page = 1; fetchData()" class="sg-filter-select">
        <option value="">🎗️ {{ t('students.allSponsorshipTypes') }}</option>
        <option value="none">{{ t('students.notSponsored') }}</option>
        <option value="half">{{ t('students.halfSponsored') }}</option>
        <option value="full_paid">{{ t('students.fullySponsoredPaid') }}</option>
        <option value="full">{{ t('students.fullySponsoredFree') }}</option>
      </CFormSelect>
      <CFormSelect v-model="filters.has_debt" @update:modelValue="page = 1; fetchData()" class="sg-filter-select">
        <option value="">💰 {{ t('students.allPaymentStatus') }}</option>
        <option value="1">🔴 {{ t('students.hasDebt') }}</option>
        <option value="partial">🟡 {{ t('students.partialPaid') }}</option>
        <option value="0">✅ {{ t('students.noDebt') }}</option>
      </CFormSelect>
      <CButton color="secondary" variant="outline" @click="resetFilters" class="sg-filter-reset">{{ t('common.reset') }}</CButton>
    </div>

    <!-- Sticky action toolbar -->
    <div class="sg-toolbar" ref="toolbarEl">
      <div class="sg-toolbar-actions">
        <button class="sg-tb-btn sg-tb-view"    :disabled="!selectedStudent2" @click="selectedStudent2 && openDetail(selectedStudent2)">● {{ t('common.view') }}</button>
        <button class="sg-tb-btn sg-tb-edit"    :disabled="!selectedStudent2" @click="selectedStudent2 && openEdit(selectedStudent2)">✏️ {{ t('common.edit') }}</button>
        <button class="sg-tb-btn sg-tb-promise" :disabled="!selectedStudent2" @click="selectedStudent2 && router.push({ name: 'MwanafunziDetail', params: { id: selectedStudent2.id }, query: { tab: 'ahadi' } })">🤝 {{ t('students.summary.recordPromise') }}</button>
        <button class="sg-tb-btn sg-tb-delete"  :disabled="!selectedStudent2" @click="selectedStudent2 && confirmDelete(selectedStudent2)">🗑️ {{ t('common.delete') }}</button>
      </div>
      <span class="sg-toolbar-hint">{{ t('ui.wanafunziList.doubleClickARowTo') }}</span>
    </div>

    </div><!-- /sg-sticky-header -->

    <!-- Table -->
    <div class="student-grid-wrap">
      <div v-if="studentsStore.loading" class="text-center py-5">
        <CSpinner color="primary" />
      </div>
      <template v-else>
        <div class="student-grid">
          <!-- Header -->
          <div class="sg-head">
            <div class="sg-cell sg-sort" @click="toggleSort('full_name')">
              {{ t('students.fullName') }}
              <span class="sg-arrow">{{ sortKey==='full_name' ? (sortDir==='asc' ? '▲' : '▼') : '⇅' }}</span>
            </div>
            <div class="sg-cell sg-sort" @click="toggleSort('admission_number')">
              {{ t('students.admission') }}
              <span class="sg-arrow">{{ sortKey==='admission_number' ? (sortDir==='asc' ? '▲' : '▼') : '⇅' }}</span>
            </div>
            <div class="sg-cell sg-sort" @click="toggleSort('date_of_birth')">
              {{ t('students.dob') }}
              <span class="sg-arrow">{{ sortKey==='date_of_birth' ? (sortDir==='asc' ? '▲' : '▼') : '⇅' }}</span>
            </div>
            <div class="sg-cell sg-sort" @click="toggleSort('school_class')">
              {{ t('common.class') }}
              <span class="sg-arrow">{{ sortKey==='school_class' ? (sortDir==='asc' ? '▲' : '▼') : '⇅' }}</span>
            </div>
            <div class="sg-cell">{{ t('common.school') || 'School' }}</div>
            <div class="sg-cell">{{ t('students.gender') }}</div>
            <div class="sg-cell">{{ t('students.sponsorshipLevel') }}</div>
            <div class="sg-cell sg-sort" @click="toggleSort('admitted_at')">
              {{ t('ui.wanafunziList.admitted') }}
              <span class="sg-arrow">{{ sortKey==='admitted_at' ? (sortDir==='asc' ? '▲' : '▼') : '⇅' }}</span>
            </div>
            <div class="sg-cell sg-sort" @click="toggleSort('outstanding_balance_cents')">
              {{ t('students.debt') }}
              <span class="sg-arrow">{{ sortKey==='outstanding_balance_cents' ? (sortDir==='asc' ? '▲' : '▼') : '⇅' }}</span>
            </div>
            <div class="sg-cell">{{ t('common.status') }}</div>
          </div>
          <!-- Rows -->
          <div
            v-for="(s, idx) in sortedStudents"
            :key="s.id"
            class="sg-row"
            :class="{ 'sg-row--selected': selectedRowId === s.id, 'sg-row--alt': idx % 2 === 1 }"
            @click="selectRow(s)"
            @dblclick="openDetail(s)"
            @contextmenu.prevent="toggleMenu(s.id, $event)"
          >
            <div class="sg-cell sg-name">{{ s.full_name }}</div>
            <div class="sg-cell sg-mono">{{ s.admission_number }}</div>
            <div class="sg-cell">{{ fmtDate(s.date_of_birth) }}</div>
            <div class="sg-cell">{{ s.school_class?.name || '—' }}</div>
            <div class="sg-cell">{{ s.school?.name || '—' }}</div>
            <div class="sg-cell">
              {{ s.gender === 'male' || s.gender === 'me' ? t('students.male') : s.gender === 'female' || s.gender === 'ke' ? t('students.female') : '—' }}
            </div>
            <div class="sg-cell">{{ fmtSponsorship(s.sponsorship_type) }}</div>
            <div class="sg-cell">{{ fmtDate(s.admitted_at) }}</div>
            <div class="sg-cell">
              <span v-if="!s.outstanding_balance_cents || s.outstanding_balance_cents <= 0" class="sg-paid">{{ t('ui.wanafunziList.paidUp') }}</span>
              <span v-else class="sg-debt">{{ formatMoney(s.outstanding_balance_cents) }}</span>
            </div>
            <div class="sg-cell"><StatusBadge :status="s.status" /></div>
          </div>
          <div v-if="sortedStudents.length === 0" class="sg-empty">
            {{ t('students.noStudents') }}
          </div>
        </div>
      </template>
    </div>

    <!-- Right-click context menu (teleported) -->
    <Teleport to="body">
      <div v-if="activeRow && menuPos" class="sg-dropdown"
           :style="{ top: menuPos.top + 'px', left: menuPos.left + 'px' }"
           @click.stop>
        <button class="sg-dd-item" @click="openDetail(menuStudent); activeRow = null">👁️ {{ t('common.view') }}</button>
        <button class="sg-dd-item" @click="openEdit(menuStudent); activeRow = null">✏️ {{ t('common.edit') }}</button>
        <button class="sg-dd-item" @click="router.push({ name: 'MwanafunziDetail', params: { id: menuStudent.id }, query: { tab: 'ahadi' } }); activeRow = null">🤝 {{ t('students.summary.recordPromise') }}</button>
        <button class="sg-dd-item sg-dd-item--danger" @click="confirmDelete(menuStudent); activeRow = null">🗑️ {{ t('common.delete') }}</button>
      </div>
    </Teleport>


    <!-- Student Detail Drawer -->
    <MwanafunziDrawer v-if="selectedStudent" :student="selectedStudent" @close="selectedStudent = null" />

    <!-- Invoices left behind by the student just deleted. -->
    <OrphanedInvoicesModal v-model:visible="showOrphanModal" />

    <!-- Delete Confirm -->
    <CModal :visible="showDeleteModal" @close="showDeleteModal = false" size="lg" class="modal-fullscreen-sm-down">
      <CModalHeader><CModalTitle>{{ t('students.deleteTitle') }}</CModalTitle></CModalHeader>
      <CModalBody>
        <p class="mb-2">{{ t('students.confirmDeleteMsg', { name: deleteTarget?.full_name }) }}</p>

        <div v-if="previewLoading" class="text-center py-3">
          <CSpinner size="sm" />
        </div>

        <!-- What the deletion leaves behind. Invoices are no longer destroyed
             with the student, so this is a statement of what survives, not a
             warning that it is about to be lost. -->
        <template v-else-if="preview && preview.invoice_count">
          <CTable small responsive class="mb-2" style="font-size:.82rem;">
            <CTableHead class="table-light">
              <CTableRow>
                <CTableHeaderCell>{{ t('students.invoiceNoColumn') }}</CTableHeaderCell>
                <CTableHeaderCell>{{ t('common.term') }}</CTableHeaderCell>
                <CTableHeaderCell class="text-end">{{ t('students.billedColumn') }}</CTableHeaderCell>
                <CTableHeaderCell class="text-end">{{ t('students.paidColumn') }}</CTableHeaderCell>
              </CTableRow>
            </CTableHead>
            <CTableBody>
              <CTableRow v-for="inv in preview.invoices" :key="inv.id">
                <CTableDataCell>{{ inv.invoice_number }}</CTableDataCell>
                <CTableDataCell>{{ inv.term }}</CTableDataCell>
                <CTableDataCell class="text-end">{{ fmtCents(inv.total_cents) }}</CTableDataCell>
                <CTableDataCell class="text-end text-success">{{ fmtCents(inv.paid_cents) }}</CTableDataCell>
              </CTableRow>
            </CTableBody>
          </CTable>

          <CAlert :color="preview.total_paid_cents > 0 ? 'warning' : 'info'" class="py-2 mb-0 small">
            {{ t('students.deleteKeepsInvoices', {
              invoices: preview.invoice_count,
              billed: fmtCents(preview.total_billed_cents),
              payments: preview.payment_count,
              paid: fmtCents(preview.total_paid_cents),
            }) }}
          </CAlert>
        </template>

        <CAlert v-else-if="preview" color="info" class="py-2 mb-0 small">
          {{ t('students.deleteNoInvoices') }}
        </CAlert>
      </CModalBody>
      <CModalFooter class="gap-2">
        <CButton color="secondary" @click="showDeleteModal = false" style="min-height:44px;">{{ t('common.cancel') }}</CButton>
        <CButton color="danger" :disabled="deleting" @click="doDelete" style="min-height:44px;">
          <CSpinner v-if="deleting" size="sm" class="me-1" />{{ t('common.delete') }}
        </CButton>
      </CModalFooter>
    </CModal>

    <!-- Add / Edit Student Modal — the full registration wizard doubles as the
         edit flow when opened with mode="edit" and an editStudentId. -->
    <AddStudentModal
      :visible="showAddModal || showEditModal"
      :mode="showEditModal ? 'edit' : 'create'"
      :edit-student-id="showEditModal ? editStudent?.id : null"
      @close="showAddModal = false; showEditModal = false"
      @saved="onStudentSaved"
      @refreshed="fetchData"
      @registered="onStudentRegistered"
    />
  </CContainer>
</template>

<script setup>
import { ref, computed, onMounted, onUnmounted, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { formatMonth } from '@/i18n'
import { useRouter } from 'vue-router'
import { CPagination, CPaginationItem } from '@coreui/vue'
import { useStudentsStore } from '@/stores/students'
import api from '@/services/api'
import OrphanedInvoicesModal from '@/components/OrphanedInvoicesModal.vue'
import { useSchoolsStore }  from '@/stores/schools'
import { useSchoolStore }   from '@/stores/school'
import StatusBadge         from '@/components/StatusBadge.vue'
import MwanafunziDrawer    from '@/components/MwanafunziDrawer.vue'
import AddStudentModal     from '@/components/AddStudentModal.vue'

const { t } = useI18n()
const router = useRouter()
const studentsStore = useStudentsStore()
const schoolsStore  = useSchoolsStore()
const schoolStore   = useSchoolStore()

const filters        = ref({ search: '', school_id: '', status: '', sponsorship_type: '', has_debt: '' })
const showFilters    = ref(false)
const hasActiveFilters = computed(() =>
  !!(filters.value.search || filters.value.school_id || filters.value.status || filters.value.sponsorship_type || filters.value.has_debt)
)
const selectedStudent  = ref(null)
const selectedRowId    = ref(null)
const showAddModal     = ref(false)
const showEditModal    = ref(false)
const editStudent      = ref(null)
const activeRow        = ref(null)
const showDeleteModal  = ref(false)
const sortKey          = ref('full_name')
const sortDir          = ref('asc')
const menuPos          = ref(null)
const menuStudent      = ref(null)
const selectedStudent2 = ref(null)   // tracks toolbar-selected student
const toolbarEl        = ref(null)

const sortedStudents = computed(() => {
  const list = [...(studentsStore.students || [])]
  if (!sortKey.value) return list
  return list.sort((a, b) => {
    const av = a[sortKey.value] ?? ''
    const bv = b[sortKey.value] ?? ''
    if (typeof av === 'number' && typeof bv === 'number') {
      return sortDir.value === 'asc' ? av - bv : bv - av
    }
    return sortDir.value === 'asc'
      ? String(av).localeCompare(String(bv))
      : String(bv).localeCompare(String(av))
  })
})

function toggleSort(key) {
  if (sortKey.value === key) {
    sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc'
  } else {
    sortKey.value = key
    sortDir.value = 'asc'
  }
}

function selectRow(student) {
  selectedRowId.value = student.id
  selectedStudent2.value = student
}

function fmtDate(d) {
  if (!d) return '—'
  const [y, m, day] = d.split('-')
  return `${parseInt(day)}-${formatMonth(parseInt(m))}-${y}`
}

function fmtSponsorship(type) {
  const map = { none: 'notSponsored', half: 'halfSponsored', full_paid: 'fullySponsoredPaid', full: 'fullySponsoredFree' }
  return map[type] ? t(`students.${map[type]}`) : type || '—'
}

function toggleMenu(id, event) {
  if (activeRow.value === id && !event.type?.includes('context')) {
    activeRow.value = null; menuPos.value = null; return
  }
  menuStudent.value = sortedStudents.value.find(s => s.id === id) || null
  activeRow.value = id
  // Position near cursor (right-click) or below element (eye button)
  const x = event.clientX ?? (event.currentTarget?.getBoundingClientRect().right ?? 0)
  const y = event.clientY ?? (event.currentTarget?.getBoundingClientRect().bottom ?? 0)
  menuPos.value = { top: y + 4, left: x - 175 }
  requestAnimationFrame(() => {
    const dd = document.querySelector('.sg-dropdown')
    if (dd) {
      const h = dd.offsetHeight
      const vh = window.innerHeight
      if (y + 4 + h > vh) menuPos.value = { ...menuPos.value, top: y - h - 4 }
    }
  })
}
const deleteTarget     = ref(null)
const deleting         = ref(false)
const page            = ref(1)
const perPage         = ref('20')
const meta            = ref({ total: 0, last_page: 1, per_page: 20, current_page: 1 })
let   debounceTimer   = null

const visiblePages = computed(() => {
  const total = meta.value.last_page
  const cur   = meta.value.current_page
  const delta = 2
  const start = Math.max(1, cur - delta)
  const end   = Math.min(total, cur + delta)
  return Array.from({ length: end - start + 1 }, (_, i) => start + i)
})

const schools = computed(() => schoolsStore.schools)

// Sync with nav school switcher
watch(() => schoolStore.activeSchoolId, (id) => {
  filters.value.school_id = id ? String(id) : ''
  page.value = 1
  fetchData()
})

function formatMoney(cents) {
  return 'TZS ' + Number(cents / 100).toLocaleString('sw-TZ', { minimumFractionDigits: 0 })
}

async function fetchData() {
  const params = { page: page.value, per_page: perPage.value }
  if (filters.value.search)    params.search    = filters.value.search
  if (filters.value.school_id) params.school_id = filters.value.school_id
  if (filters.value.status)    params.status    = filters.value.status
  if (filters.value.sponsorship_type) params.sponsorship_type = filters.value.sponsorship_type
  if (filters.value.has_debt !== '') params.has_debt = filters.value.has_debt
  await studentsStore.fetchStudents(params)
  meta.value = studentsStore.pagination || meta.value
}

function onPerPageChange() {
  page.value = 1
  fetchData()
}

function debouncedFetch() {
  clearTimeout(debounceTimer)
  debounceTimer = setTimeout(() => { page.value = 1; fetchData() }, 350)
}

function resetFilters() {
  filters.value = { search: '', school_id: '', status: '', sponsorship_type: '', has_debt: '' }
  if (schoolStore.activeSchoolId) {
    filters.value.school_id = String(schoolStore.activeSchoolId)
  }
  page.value = 1
  fetchData()
}

function openDetail(student) {
  selectedStudent.value = student
}

function openEdit(student) {
  editStudent.value = student
  showEditModal.value = true
}

const showOrphanModal = ref(false)
const preview = ref(null)
const previewLoading = ref(false)

const fmtCents = (c) => 'TZS ' + Math.round((c || 0) / 100).toLocaleString()

async function confirmDelete(student) {
  deleteTarget.value = student
  preview.value = null
  showDeleteModal.value = true

  // Fetched per open rather than cached: an invoice may have been raised or paid
  // since the list was loaded, and this is the number the decision rests on.
  previewLoading.value = true
  try {
    const { data } = await api.get(`/students/${student.id}/deletion-preview`)
    preview.value = data
  } catch {
    // A failed preview must not block the delete — it is context, not a gate.
    preview.value = null
  } finally {
    previewLoading.value = false
  }
}

async function doDelete() {
  deleting.value = true
  // Captured before the request, because the preview is cleared with the modal
  // and this decides whether there is anything left to review afterwards.
  const hadInvoices = (preview.value?.invoice_count || 0) > 0
  try {
    await studentsStore.deleteStudent(deleteTarget.value.id)
    showDeleteModal.value = false
    fetchData()

    // The student is gone but their invoices are not. Open the list of invoices
    // left behind so they can be cleared now, rather than leaving the user to
    // find the screen later and remember why they wanted it.
    if (hadInvoices) showOrphanModal.value = true
  } catch (e) {
    alert(e?.response?.data?.message || 'Imeshindwa kufuta.')
  } finally {
    deleting.value = false
  }
}

// A completed registration refreshes the list but leaves the modal open on its
// confirmation card. Closing here would put the operator straight back on the
// list with nothing said, which is the ambiguity that produced duplicate
// registrations; the modal closes when they acknowledge it.
function onStudentRegistered() {
  fetchData()
}

function onStudentSaved() {
  showAddModal.value = false
  showEditModal.value = false
  fetchData()
}

function onDocClick() { activeRow.value = null }

onMounted(async () => {
  document.addEventListener('click', onDocClick)
  // Initialize school_id filter from store
  if (schoolStore.activeSchoolId) {
    filters.value.school_id = String(schoolStore.activeSchoolId)
  }
  try { await schoolsStore.fetchSchools() } catch {}
  try { await fetchData() } catch {}
})

onUnmounted(() => {
  document.removeEventListener('click', onDocClick)
})
</script>

<style scoped>
/* ── Top bar (scrolls away) ── */
.sg-topbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px;
  padding: 6px 4px 4px;
}
.sg-topbar-left { display: flex; align-items: center; gap: 6px; font-size: 13px; color: #4a5568; }
.sg-topbar-right { display: flex; align-items: center; gap: 8px; }
.sg-count { white-space: nowrap; }
.sg-perpage {
  padding: 2px 4px; font-size: 13px; border: 1px solid #c8d3e0;
  border-radius: 3px; background: #fff; cursor: pointer;
}
.sg-addbtn { white-space: nowrap; }

/* ── Sticky outer wrapper (filters + toolbar together) ── */
.sg-sticky-header {
  position: sticky;
  top: 0;
  z-index: 100;
  background: #f4f6f8;
  padding-bottom: 0;
  margin-bottom: 0;
}

/* ── Filter toggle button (in topbar) ── */
.sg-filter-btn {
  position: relative;
  border: 1px solid #c8d3e0;
  border-radius: 4px;
  padding: 3px 10px;
  font-size: 13px;
  background: #fff;
  cursor: pointer;
  color: #1a2a3a;
  white-space: nowrap;
  transition: background 0.1s, border-color 0.1s;
}
.sg-filter-btn:hover { background: #e8f0fe; border-color: #1565c0; }
.sg-filter-btn.active { background: #e8f0fe; border-color: #1565c0; color: #1565c0; font-weight: 600; }
.sg-filter-dot {
  position: absolute;
  top: 3px; right: 3px;
  width: 6px; height: 6px;
  border-radius: 50%;
  background: #e53935;
}

/* ── Filters panel (sticky, inside wrapper, collapsible) ── */
.sg-filters {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 6px 4px 5px;
  flex-wrap: nowrap;
  background: #eef2f7;
  border-bottom: 1px solid #c8d3e0;
}
.sg-filters .sg-filter-input  { flex: 1.2; min-width: 0; width: auto !important; font-size: 13px; }
.sg-filters .sg-filter-select { flex: 1;   min-width: 0; width: auto !important; font-size: 13px; }
.sg-filter-reset { flex-shrink: 0; white-space: nowrap; font-size: 13px; }

/* Pager */
.sg-pager { display: flex; gap: 2px; }
.sg-page-btn {
  background: #fff; border: 1px solid #c8d3e0; color: #1a2a3a;
  padding: 3px 9px; font-size: 12px; border-radius: 3px; cursor: pointer;
  transition: background 0.1s;
}
.sg-page-btn:hover:not(:disabled) { background: #e8f0fe; }
.sg-page-btn.active { background: #1565c0; color: #fff; border-color: #1565c0; }
.sg-page-btn:disabled { opacity: 0.45; cursor: default; }

/* ── Sticky toolbar ── */
.sg-toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 5px 8px;
  background: #f0f4f8;
  border: 1px solid #c8d3e0;
  border-bottom: none;
  border-radius: 4px 4px 0 0;
  gap: 8px;
  flex-wrap: wrap;
}
.sg-toolbar-actions { display: flex; gap: 4px; flex-wrap: wrap; }
.sg-tb-btn {
  border: 1px solid #b0bec5; border-radius: 3px; padding: 4px 12px;
  font-size: 13px; cursor: pointer; background: #fff;
  transition: background 0.1s, opacity 0.1s;
  white-space: nowrap;
}
.sg-tb-btn:disabled { opacity: 0.38; cursor: default; }
.sg-tb-view:not(:disabled):hover    { background: #e3f2fd; }
.sg-tb-edit:not(:disabled):hover    { background: #e8f5e9; }
.sg-tb-promise:not(:disabled):hover { background: #fff8e1; }
.sg-tb-delete:not(:disabled):hover  { background: #ffebee; color: #c62828; }
.sg-toolbar-hint { font-size: 11px; color: #90a4ae; white-space: nowrap; }

/* ── Grid ── */
.student-grid-wrap {
  border: 1px solid #c8d3e0;
  border-radius: 0 0 4px 4px;
  overflow: visible;
  background: #fff;
  font-size: 13px;
}
.student-grid { display: flex; flex-direction: column; overflow: visible; }

/* 10-column layout */
.sg-head,
.sg-row {
  display: grid;
  grid-template-columns:
    minmax(130px, 1.8fr)  /* Name */
    minmax(110px, 1.3fr)  /* Admission */
    110px                 /* DOB */
    minmax(90px,  1fr)    /* Class */
    minmax(100px, 1.2fr)  /* School */
    60px                  /* Gender */
    minmax(90px,  1fr)    /* Sponsorship */
    100px                 /* Admitted */
    minmax(80px,  0.9fr)  /* Outstanding */
    80px;                 /* Status */
  align-items: center;
  border-bottom: 1px solid #d0dae6;
}

.sg-head {
  background: #dce8f5;
  font-weight: 700;
  font-size: 12px;
  color: #1a2a3a;
  user-select: none;
  border-bottom: 2px solid #9cb8d8;
  position: sticky;
  top: 0; /* sticks within the scroll container, below the fixed sg-sticky-header */
  z-index: 40;
}

.sg-cell {
  padding: 5px 8px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  border-right: 1px solid #c8d3e0;
  line-height: 1.3;
}
.sg-cell:last-child { border-right: none; }

.sg-sort { cursor: pointer; display: flex; align-items: center; gap: 4px; }
.sg-sort:hover { background: #c6d9ef; }
.sg-arrow { font-size: 10px; color: #5a7a9a; flex-shrink: 0; }

.sg-row {
  background: #fff;
  cursor: pointer;
  transition: background 0.07s;
  overflow: visible;
  position: relative;
}
.sg-row--alt { background: #f2f6fb; }
.sg-row:hover:not(.sg-row--selected) { background: #dbeeff; }
.sg-row--selected { background: #1565c0 !important; color: #fff !important; }
.sg-row--selected .sg-paid,
.sg-row--selected .sg-debt,
.sg-row--selected .sg-mono { color: #fff !important; }

.sg-name  { font-weight: 600; }
.sg-mono  { font-family: 'Consolas','Courier New',monospace; color: #0d47a1; letter-spacing:.02em; }
.sg-paid  { color: #1b7a3e; font-weight: 600; font-size: 12px; }
.sg-debt  { color: #c62828; font-weight: 700; font-size: 12px; }
.sg-empty { padding: 32px; text-align: center; color: #6c757d; font-size: 14px; }
</style>

<!-- Dropdown is teleported to <body>; must be un-scoped -->
<style>
.sg-dropdown {
  position: fixed;
  background: #fff;
  border: 1px solid #c8d3e0;
  border-radius: 5px;
  box-shadow: 0 6px 20px rgba(0,0,0,.18);
  z-index: 9999;
  min-width: 175px;
  padding: 3px;
  display: flex;
  flex-direction: column;
}
.sg-dd-item {
  background: none;
  border: none;
  text-align: left;
  padding: 7px 12px;
  font-size: 13px;
  cursor: pointer;
  border-radius: 3px;
  color: #1a2a3a;
  white-space: nowrap;
  width: 100%;
}
.sg-dd-item:hover { background: #eaf2ff; }
.sg-dd-item--danger { color: #c62828; }
.sg-dd-item--danger:hover { background: #fdecea; }
</style>
