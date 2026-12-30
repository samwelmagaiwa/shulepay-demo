<script setup>
import { ref, computed, watch, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import api from '@/services/api'
import { useAuthStore } from '@/stores/auth'
import { useSchoolStore } from '@/stores/school'
import { ROLES, getRoleLabel, getRoleIcon, getRoleBadgeColor, getRolesForLevel } from '@/utils/roles'
import XStats from '@/components/XStats.vue'
import XBar from '@/components/XBar.vue'
import XGrid from '@/components/XGrid.vue'

const { t } = useI18n()
const auth = useAuthStore()
const schoolStore = useSchoolStore()
const router = useRouter()

// ── State ─────────────────────────────────────────────────────────────────────
const users   = ref([])
const schools = ref([])
const loading = ref(false)
const error   = ref('')

const showForm   = ref(false)
const editTarget = ref(null)
const saving     = ref(false)
const formError  = ref('')

const search     = ref('')
const filterRole = ref('')

const form = ref(resetForm())

function resetForm() {
  return { name: '', email: '', phone: '', role: '', school_id: '' }
}

// ── Role definitions filtered by the current active school's level ────────────
// Universal roles (admin, accountant) appear for all schools.
// Level-specific roles only appear when the school matches.
const ALL_ROLES = computed(() => {
  const level = schoolStore.activeSchool?.level ?? null
  if (!level) return ROLES.filter(r => !['parent', 'superadmin'].includes(r.value))
  return getRolesForLevel(level)
})

// ── Available roles for the Add/Edit form (based on the school chosen in form) ─
const selectedSchool = computed(() =>
  schools.value.find(s => s.id == (form.value.school_id || auth.user?.school_id))
)

const availableRoles = computed(() => {
  const level = selectedSchool.value?.level ?? schoolStore.activeSchool?.level ?? 'primary'
  return getRolesForLevel(level)
})

// Roles that should NOT appear in staff management
const EXCLUDED_ROLES = ['parent', 'guardian']

// ── Filtered list ─────────────────────────────────────────────────────────────
const filtered = computed(() => {
  let list = users.value.filter(u => {
    const roleNames = u.roles?.map(r => r.name) ?? []
    // exclude parent/guardian accounts and users with no staff role
    return roleNames.length > 0 && !roleNames.every(r => EXCLUDED_ROLES.includes(r))
  })
  if (search.value) {
    const q = search.value.toLowerCase()
    list = list.filter(u => u.name.toLowerCase().includes(q) || u.email.toLowerCase().includes(q))
  }
  if (filterRole.value) {
    list = list.filter(u => u.roles?.some(r => r.name === filterRole.value))
  }
  return list
})

// ── Grid ──────────────────────────────────────────────────────────────────────
const page = ref(1)
const perPage = ref('20')
const lastPage = computed(() => Math.max(1, Math.ceil(filtered.value.length / Number(perPage.value))))
const currentPage = computed(() => Math.min(page.value, lastPage.value))
const pageRows = computed(() => {
  const size = Number(perPage.value)
  return filtered.value.slice((currentPage.value - 1) * size, currentPage.value * size)
})
const meta = computed(() => ({
  total: filtered.value.length, last_page: lastPage.value, per_page: Number(perPage.value), current_page: currentPage.value,
}))
watch([search, filterRole, perPage], () => { page.value = 1 })

const selId = ref(null)
// Only a row that is on screen can be acted on from the toolbar.
const sel = computed(() => pageRows.value.find(u => u.id === selId.value) || null)

const actions = computed(() => [
  { key: 'edit', label: `✏️ ${t('common.edit')}`, run: openEdit },
  ...(auth.isOwner || auth.isSuperAdmin
    ? [{ key: 'access', label: `🏫 ${t('staff.manageAccess')}`, run: openAccess }]
    : []),
  { key: 'delete', label: `🗑️ ${t('common.delete')}`, run: u => { confirmDelete.value = u }, danger: true },
])
const menuFor = () => actions.value

const columns = computed(() => [
  { key: 'name', label: t('common.name'), w: 'minmax(170px, 1.8fr)' },
  { key: 'email', label: t('common.email'), w: 'minmax(170px, 2fr)' },
  { key: 'phone', label: t('common.phone'), w: 'minmax(110px, 1fr)' },
  { key: 'role', label: t('staff.role'), w: 'minmax(190px, 1.7fr)' },
  { key: 'school', label: t('common.school'), w: 'minmax(150px, 1.5fr)' },
])

const hasRole = (user, role) => !!user.roles?.some(r => r.name === role)
const TONES = { info: 'blue', primary: 'blue', warning: 'amber', success: 'green', danger: 'red' }
const resetFilters = () => { search.value = ''; filterRole.value = '' }
const filtersActive = computed(() => !!(search.value || filterRole.value))

// The total, then one card per role (the counts ignore the search and filter).
const cards = computed(() => {
  const staff = users.value.filter(u => u.roles?.some(r => !EXCLUDED_ROLES.includes(r.name)))
  return [
    { label: t('staff.total'), value: staff.length, tone: 'blue' },
    ...ALL_ROLES.value.map(r => ({
      label: `${r.icon} ${getRoleLabel(r.value)}`,
      value: staff.filter(u => hasRole(u, r.value)).length,
      tone: TONES[getRoleBadgeColor(r.value)] ?? 'gray',
    })),
  ]
})

// ── Helpers (delegated to central role registry) ──────────────────────────────
const roleLabel      = getRoleLabel
const roleIcon       = getRoleIcon
const roleBadgeColor = getRoleBadgeColor
function schoolName(schoolId) {
  // Tenant DB users have no school_id column — they belong to the active school.
  const id = schoolId ?? schoolStore.activeSchoolId
  return schools.value.find(s => s.id == id)?.name ?? '—'
}

// ── Data loading ──────────────────────────────────────────────────────────────
// The API pages the list; search, filter and counts need all of it.
async function fetchAllUsers() {
  const all = []
  let page = 1
  let lastPage = 1
  do {
    const { data } = await api.get('/users', { params: { page } })
    all.push(...(data.data ?? data))
    lastPage = data.last_page ?? 1
    page += 1
  } while (page <= lastPage)
  return all
}

async function fetchData() {
  loading.value = true
  error.value   = ''
  try {
    const [allUsers, schoolsRes] = await Promise.all([
      fetchAllUsers(),
      api.get('/schools'),
    ])
    users.value   = allUsers
    schools.value = schoolsRes.data.data ?? schoolsRes.data
  } catch (e) {
    error.value = e?.response?.data?.message || 'Hitilafu wakati wa kupakia data'
  } finally {
    loading.value = false
  }
}

onMounted(fetchData)

// ── Create / Edit ──────────────────────────────────────────────────────────────
function openCreate() {
  editTarget.value = null
  form.value       = resetForm()
  // Tenant users have no school_id column — fall back to the active school
  form.value.school_id = auth.user?.school_id ?? schoolStore.activeSchoolId ?? ''
  formError.value  = ''
  showForm.value   = true
}

function openEdit(user) {
  editTarget.value = user
  form.value = {
    name:      user.name,
    email:     user.email,
    phone:     user.phone ?? '',
    role:      user.roles?.[0]?.name ?? '',
    school_id: user.school_id ?? schoolStore.activeSchoolId ?? '',
  }
  formError.value = ''
  showForm.value  = true
}

async function saveUser() {
  saving.value    = true
  formError.value = ''
  try {
    const payload = { ...form.value }
    delete payload.password

    if (editTarget.value) {
      await api.put(`/users/${editTarget.value.id}`, payload)
      showForm.value = false
      await fetchData()
    } else {
      await api.post('/users', payload)
      showForm.value = false
      router.push('/superadmin/roles')
    }
  } catch (e) {
    const errs = e?.response?.data?.errors
    if (errs) {
      formError.value = Object.values(errs).flat().join(' | ')
    } else {
      formError.value = e?.response?.data?.message || 'Hitilafu wakati wa kuhifadhi'
    }
  } finally {
    saving.value = false
  }
}

// ── School Access (multi-school) ──────────────────────────────────────────────
const showAccessModal  = ref(false)
const accessTarget     = ref(null)   // the User object being managed
const accessData       = ref(null)   // { primary_school_id, has_multi_school, accessible_schools }
const accessLoading    = ref(false)
const accessSaving     = ref(false)
const accessError      = ref('')
const grantSchoolId    = ref('')

async function openAccess(user) {
  accessTarget.value    = user
  showAccessModal.value = true
  accessLoading.value   = true
  accessData.value      = null
  accessError.value     = ''
  grantSchoolId.value   = ''
  try {
    const { data } = await api.get(`/user-school-access/${user.id}`)
    accessData.value  = data
    // Auto-select the first grantable school so the user doesn't have to
    // manually touch the dropdown before clicking Grant.
    grantSchoolId.value = grantableSchools.value[0]?.id ?? ''
  } finally {
    accessLoading.value = false
  }
}

async function grantAccess() {
  if (!grantSchoolId.value) return
  accessError.value  = ''
  accessSaving.value = true
  try {
    const { data } = await api.post('/user-school-access', {
      user_id:   accessTarget.value.id,
      school_id: Number(grantSchoolId.value),
    })
    accessData.value    = { ...accessData.value, ...data }
    grantSchoolId.value = grantableSchools.value[0]?.id ?? ''
    await fetchData()
  } catch (e) {
    accessError.value = e?.response?.data?.message || 'Hitilafu wakati wa kutoa ruhusa'
  } finally {
    accessSaving.value = false
  }
}

async function revokeAccess(schoolId) {
  accessError.value  = ''
  accessSaving.value = true
  try {
    const { data } = await api.delete(`/user-school-access/${accessTarget.value.id}/${schoolId}`)
    accessData.value    = { ...accessData.value, ...data }
    grantSchoolId.value = grantableSchools.value[0]?.id ?? ''
    await fetchData()
  } catch (e) {
    accessError.value = e?.response?.data?.message || 'Hitilafu wakati wa kuondoa ruhusa'
  } finally {
    accessSaving.value = false
  }
}

// Schools the user doesn't already have access to (excluding primary)
const grantableSchools = computed(() => {
  if (!accessData.value) return schools.value
  const already = new Set([
    accessData.value.primary_school_id,
    ...accessData.value.accessible_schools.map(s => s.id),
  ])
  return schools.value.filter(s => !already.has(s.id))
})

// ── Delete ────────────────────────────────────────────────────────────────────
const confirmDelete = ref(null)

async function deleteUser() {
  if (!confirmDelete.value) return
  const targetId = confirmDelete.value.id
  confirmDelete.value = null
  try {
    await api.delete(`/users/${targetId}`)
  } catch (e) {
    const status = e?.response?.status
    if (status !== 404 && status !== 204) {
      error.value = e?.response?.data?.message || 'Hitilafu wakati wa kufuta'
    }
  } finally {
    await fetchData()
  }
}
</script>

<template>
  <CContainer fluid class="xg-page">

    <XStats :cards="cards" />

    <XBar v-model:per-page="perPage" :meta="meta" :filters-active="filtersActive" @page="p => page = p">
      <template #actions>
        <CButton color="success" size="sm" class="text-nowrap" @click="openCreate">+ {{ t('staff.add') }}</CButton>
      </template>
      <template #filters>
        <CFormSelect v-model="filterRole">
          <option value="">— {{ t('staff.allRoles') }} —</option>
          <option v-for="r in ALL_ROLES" :key="r.value" :value="r.value">{{ r.icon }} {{ roleLabel(r.value) }}</option>
        </CFormSelect>
        <CFormInput v-model="search" class="xg-grow" :placeholder="t('staff.searchPlaceholder')" />
        <CButton color="secondary" variant="outline" size="sm" @click="resetFilters">{{ t('common.reset') }}</CButton>
      </template>
      <template #toolbar>
        <button
          v-for="a in actions" :key="a.key" type="button"
          class="xg-tb-btn" :class="{ 'is-danger': a.danger }" :disabled="!sel" @click="a.run(sel)"
        >{{ a.label }}</button>
      </template>
    </XBar>

    <!-- Error -->
    <CAlert v-if="error" color="danger" class="xg-alert" dismissible @close="error=''">{{ error }}</CAlert>

    <XGrid
      v-model:selected-id="selId" :columns="columns" :rows="pageRows" :loading="loading" :menu="menuFor"
      :min-width="880" :empty="t('staff.noResults')" @open="openEdit"
    >
      <template #cell-name="{ row }"><span class="xg-name">{{ row.name }}</span></template>
      <template #cell-role="{ row }">
        <template v-if="row.roles?.length">
          <CBadge v-for="r in row.roles" :key="r.name" :color="roleBadgeColor(r.name)" class="me-1">
            {{ roleIcon(r.name) }} {{ roleLabel(r.name) }}
          </CBadge>
        </template>
        <span v-else>—</span>
      </template>
      <template #cell-school="{ row }">
        {{ schoolName(row.school_id) }}
        <span v-if="row.multi_school_count > 0" class="xg-pill xg-pill--blue ms-1">
          +{{ row.multi_school_count }} {{ t('staff.extraSchools') }}
        </span>
      </template>
    </XGrid>

    <!-- Create / Edit Modal -->
    <CModal :visible="showForm" @close="showForm=false" size="lg" backdrop="static">
      <CModalHeader>
        <CModalTitle>{{ editTarget ? t('staff.edit') : t('staff.add') }}</CModalTitle>
      </CModalHeader>
      <CModalBody>
        <CAlert v-if="formError" color="danger" class="mb-3">{{ formError }}</CAlert>

        <!-- School selector (superadmin only) -->
        <div v-if="auth.isSuperAdmin" class="mb-3">
          <CFormLabel class="fw-semibold">{{ t('common.school') }} <span class="text-danger">*</span></CFormLabel>
          <CFormSelect v-model="form.school_id" @change="form.role=''">
            <option value="">— {{ t('common.selectSchool') }} —</option>
            <option v-for="s in schools" :key="s.id" :value="s.id">{{ s.name }}</option>
          </CFormSelect>
        </div>

        <CRow class="g-3">
          <CCol md="6">
            <CFormLabel class="fw-semibold">{{ t('staff.fullName') }} <span class="text-danger">*</span></CFormLabel>
            <CFormInput v-model="form.name" :placeholder="t('staff.fullNamePlaceholder')" />
          </CCol>
          <CCol md="6">
            <CFormLabel class="fw-semibold">{{ t('common.phone') }}</CFormLabel>
            <CFormInput v-model="form.phone" placeholder="+255 7xx xxx xxx" />
          </CCol>
          <CCol md="6">
            <CFormLabel class="fw-semibold">{{ t('common.email') }} <span class="text-danger">*</span></CFormLabel>
            <CFormInput v-model="form.email" type="email" placeholder="email@shule.tz" />
          </CCol>
          <CCol v-if="!editTarget" md="6">
            <CFormLabel class="fw-semibold">{{ t('staff.password') }}</CFormLabel>
            <CFormInput value="SHULEPAY" type="text" readonly class="bg-light text-muted fw-bold" />
          </CCol>
          <CCol md="12">
            <CFormLabel class="fw-semibold">{{ t('staff.role') }} <span class="text-danger">*</span></CFormLabel>
            <CRow class="g-2">
              <CCol v-for="r in availableRoles" :key="r.value" xs="6" md="4">
                <div
                  class="border rounded-3 p-3 text-center"
                  style="cursor:pointer; transition:all .2s;"
                  :style="form.role === r.value
                    ? 'border-color:#007f3e !important; background:rgba(0,127,62,.08);'
                    : 'border-color:#dee2e6;'"
                  @click="form.role = r.value"
                >
                  <div class="fs-3 mb-1">{{ r.icon }}</div>
                  <div class="fw-semibold small">{{ roleLabel(r.value) }}</div>
                  <div v-if="r.levels.length === 1" class="text-muted" style="font-size:.7rem;">
                    {{ r.levels[0] === 'primary' ? t('staff.primaryOnly') : t('staff.secondaryOnly') }}
                  </div>
                </div>
              </CCol>
            </CRow>
          </CCol>
        </CRow>
      </CModalBody>
      <CModalFooter>
        <CButton color="secondary" variant="ghost" @click="showForm=false">{{ t('common.cancel') }}</CButton>
        <CButton color="success" :disabled="saving || !form.name || !form.email || !form.role" @click="saveUser">
          <CSpinner v-if="saving" size="sm" class="me-1" />
          {{ editTarget ? t('common.saveChanges') : t('staff.add') }}
        </CButton>
      </CModalFooter>
    </CModal>

    <!-- School Access Modal -->
    <CModal :visible="showAccessModal" @close="showAccessModal=false" backdrop="static">
      <CModalHeader>
        <CModalTitle>🏫 {{ t('staff.manageAccess') }} — {{ accessTarget?.name }}</CModalTitle>
      </CModalHeader>
      <CModalBody>
        <CAlert v-if="accessError" color="danger" dismissible class="mb-3" @close="accessError=''">
          {{ accessError }}
        </CAlert>
        <div v-if="accessLoading" class="text-center py-4"><CSpinner /></div>
        <template v-else-if="accessData">
          <!-- Primary school (always, cannot revoke) -->
          <p class="fw-semibold mb-2">{{ t('staff.primarySchool') }}</p>
          <div class="d-flex align-items-center gap-2 mb-3">
            <CBadge color="success" class="px-3 py-2" style="font-size:.85rem;">
              🏠 {{ schoolName(accessData.primary_school_id) }}
            </CBadge>
            <span class="text-muted small">{{ t('staff.cannotRevoke') }}</span>
          </div>

          <!-- Extra granted schools -->
          <p class="fw-semibold mb-2">{{ t('staff.extraAccess') }}</p>
          <div v-if="accessData.accessible_schools.length === 0" class="text-muted small mb-3">
            {{ t('staff.noExtraSchools') }}
          </div>
          <div v-else class="d-flex flex-wrap gap-2 mb-3">
            <div v-for="s in accessData.accessible_schools" :key="s.id"
              class="d-flex align-items-center gap-2 border rounded px-3 py-1">
              <span>{{ s.name }}</span>
              <CButton size="sm" color="danger" variant="ghost"
                :disabled="accessSaving"
                @click="revokeAccess(s.id)">✕</CButton>
            </div>
          </div>

          <!-- Grant new school -->
          <div v-if="grantableSchools.length > 0">
            <p class="fw-semibold mb-2">{{ t('staff.grantSchool') }}</p>
            <div class="d-flex gap-2">
              <CFormSelect v-model="grantSchoolId" size="sm" class="flex-grow-1">
                <option value="">— {{ t('common.selectSchool') }} —</option>
                <option v-for="s in grantableSchools" :key="s.id" :value="s.id">{{ s.name }}</option>
              </CFormSelect>
              <CButton color="success" size="sm"
                :disabled="!grantSchoolId || accessSaving"
                @click="grantAccess">
                <CSpinner v-if="accessSaving" size="sm" class="me-1" />
                {{ t('staff.grant') }}
              </CButton>
            </div>
          </div>
          <div v-else class="text-muted small mt-2">{{ t('staff.allSchoolsGranted') }}</div>
        </template>
      </CModalBody>
      <CModalFooter>
        <CButton color="secondary" variant="ghost" @click="showAccessModal=false">{{ t('common.close') }}</CButton>
      </CModalFooter>
    </CModal>

    <!-- Delete Confirm Modal -->
    <CModal :visible="!!confirmDelete" @close="confirmDelete=null" size="sm">
      <CModalHeader><CModalTitle>{{ t('common.confirmDelete') }}</CModalTitle></CModalHeader>
      <CModalBody>
        {{ t('common.confirmDeleteMsg', { name: confirmDelete?.name }) }}
      </CModalBody>
      <CModalFooter>
        <CButton color="secondary" variant="ghost" @click="confirmDelete=null">{{ t('common.no') }}</CButton>
        <CButton color="danger" @click="deleteUser">{{ t('common.yesDelete') }}</CButton>
      </CModalFooter>
    </CModal>

  </CContainer>
</template>

<style scoped>
/* Six role cards must sit on one row from 1024px up. */
.xg-page :deep(.xg-stat) { min-width: 135px; }
</style>
