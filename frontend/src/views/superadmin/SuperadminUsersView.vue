<script setup>
import { ref, computed, watch, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import api from '@/services/api'
import XStats from '@/components/XStats.vue'
import XBar from '@/components/XBar.vue'
import XGrid from '@/components/XGrid.vue'

const { t } = useI18n()

// ── State ─────────────────────────────────────────────────────────────────────
const users       = ref([])
const schools     = ref([])
const allRoles    = ref([])
const allPermGrps = ref({})
const loading     = ref(false)
const error       = ref('')

// filters
const filterSearch = ref('')
const filterRole   = ref('')
const filterActive = ref('')
const filterSchool = ref('')
const viewMode     = ref('flat') // 'flat' | 'school'

// reset password
const showReset   = ref(false)
const resetTarget = ref(null)
const resetPwd    = ref('')
const resetting   = ref(false)

// create / edit
const showForm   = ref(false)
const editTarget = ref(null)
const saving     = ref(false)
const formError  = ref('')
const form       = ref(blankForm())
const formPerms  = ref(new Set())

// deactivate
const showDeactivate   = ref(false)
const deactivateTarget = ref(null)
const deactivateReason = ref('')
const deactivating     = ref(false)

// permissions editor (standalone)
const showPerms     = ref(false)
const permsTarget   = ref(null)
const editorPerms   = ref(new Set())
const savingPerms   = ref(false)

// restrict permissions
const showRestrict    = ref(false)
const restrictTarget  = ref(null)
const restrictedPerms = ref(new Set())   // perms that ARE forbidden
const savingRestrict  = ref(false)

// delete confirm
const confirmDelete = ref(null)

function blankForm() {
  return { name: '', email: '', phone: '', school_id: '', role: '', permissions: [] }
}

// ── Computed ──────────────────────────────────────────────────────────────────
const filtered = computed(() => {
  let list = users.value
  if (filterSearch.value) {
    const q = filterSearch.value.toLowerCase()
    list = list.filter(u => u.name.toLowerCase().includes(q) || u.email.toLowerCase().includes(q))
  }
  if (filterRole.value)   list = list.filter(u => u.roles?.some(r => r.name === filterRole.value))
  if (filterActive.value !== '') list = list.filter(u => String(u.is_active) === filterActive.value)
  if (filterSchool.value) list = list.filter(u => String(u.school_id) === filterSchool.value)
  return list
})

const totalActive   = computed(() => users.value.filter(u => u.is_active).length)
const totalFrozen   = computed(() => users.value.filter(u => !u.is_active).length)

// Group filtered users by school for the school view, admins first
const bySchool = computed(() => {
  const map = new Map()
  // "No school" bucket for superadmins etc.
  map.set(null, { school: null, admins: [], staff: [] })

  schools.value.forEach(s => map.set(s.id, { school: s, admins: [], staff: [] }))

  filtered.value.forEach(u => {
    const bucket = map.get(u.school_id) ?? map.get(null)
    if (u.roles?.[0]?.name === 'admin') bucket.admins.push(u)
    else bucket.staff.push(u)
  })

  return [...map.values()]
    .filter(b => b.admins.length || b.staff.length)
    .map(b => ({ ...b, rows: [...b.admins, ...b.staff] }))
})

// ── Grid ───────────────────────────────────────────────────────────────────────
// The flat list is paged like the other list pages; the school view shows every group.
const page = ref(1)
const perPage = ref('20')
const lastPage = computed(() => Math.max(1, Math.ceil(filtered.value.length / Number(perPage.value))))
const currentPage = computed(() => Math.min(page.value, lastPage.value))
const pageRows = computed(() => {
  const size = Number(perPage.value)
  return filtered.value.slice((currentPage.value - 1) * size, currentPage.value * size)
})
const meta = computed(() => (viewMode.value === 'flat'
  ? { total: filtered.value.length, last_page: lastPage.value, per_page: Number(perPage.value), current_page: currentPage.value }
  : {}))
watch([filterSearch, filterRole, filterActive, filterSchool, perPage], () => { page.value = 1 })

const selId = ref(null)
// Only a row that is on screen can be acted on from the toolbar.
const sel = computed(() => (viewMode.value === 'flat' ? pageRows : filtered).value.find(u => u.id === selId.value) || null)

const isSuperadmin = (u) => !!u.roles?.some(r => r.name === 'superadmin')
const isSchoolAdminRow = (u) => viewMode.value === 'school' && u.roles?.[0]?.name === 'admin'
// A school's own admin is not restricted or deleted from the school view.
const canRemove = (u) => !isSuperadmin(u) && !isSchoolAdminRow(u)

const actions = computed(() => [
  { key: 'edit', label: `✏️ ${t('common.edit')}`, run: openEdit },
  { key: 'reset', label: `🔑 ${t('ui.superadminUsersView.resetPassword')}`, run: openReset },
  { key: 'perms', label: `🛡️ ${t('ui.superadminUsersView.permissions')}`, run: openPermsEditor },
  { key: 'freeze', label: `🔒 ${t('ui.superadminUsersView.freezeAccount2')}`, run: openDeactivate, danger: true,
    allowed: u => u.is_active && !isSuperadmin(u) },
  { key: 'unfreeze', label: `🔓 ${t('ui.superadminUsersView.unfreeze')}`, run: doReactivate,
    allowed: u => !u.is_active },
  { key: 'restrict', label: `🚫 ${t('ui.superadminUsersView.restrictPerms')}`, run: openRestrict, allowed: canRemove },
  { key: 'delete', label: `🗑️ ${t('common.delete')}`, run: u => { confirmDelete.value = u }, danger: true, allowed: canRemove },
])

const isAllowed = (action, user) => !action.allowed || action.allowed(user)
const menuFor = (user) => actions.value.filter(a => isAllowed(a, user))
// The toolbar offers freeze or unfreeze, whichever fits the selected user.
const toolbarActions = computed(() =>
  actions.value.filter(a => a.key !== (sel.value && !sel.value.is_active ? 'freeze' : 'unfreeze')))

const columns = computed(() => [
  { key: 'name', label: t('audit.user'), w: 'minmax(190px, 2.2fr)' },
  { key: 'phone', label: t('common.phone'), w: 'minmax(100px, 1fr)' },
  { key: 'role', label: t('staff.role'), w: 'minmax(140px, 1.4fr)' },
  ...(viewMode.value === 'flat' ? [{ key: 'school', label: t('nav.schoolLife'), w: 'minmax(140px, 1.4fr)', value: u => schoolName(u.school_id) }] : []),
  { key: 'permissions', label: t('ui.superadminUsersView.permissions'), w: 'minmax(118px, .9fr)', align: 'center' },
  { key: 'status', label: t('common.status'), w: 'minmax(96px, .7fr)', align: 'center' },
])

const rowClass = (u) => (!u.is_active ? 'xg-row--bad' : isSchoolAdminRow(u) ? 'xg-row--good' : '')
const filtersActive = computed(() => !!(filterSearch.value || filterSchool.value || filterRole.value || filterActive.value !== ''))
function resetFilters() {
  filterSearch.value = ''
  filterSchool.value = ''
  filterRole.value = ''
  filterActive.value = ''
}
const cards = computed(() => [
  { label: t('ui.superadminUsersView.totalUsers'), value: users.value.length, tone: 'blue' },
  { label: t('common.active'), value: totalActive.value, tone: 'green' },
  { label: t('ui.superadminUsersView.frozen'), value: totalFrozen.value, tone: 'red' },
  { label: t('nav.schools'), value: schools.value.length, tone: 'gray' },
])

// ── Load ──────────────────────────────────────────────────────────────────────
async function load() {
  loading.value = true
  error.value   = ''
  try {
    const [usersRes, schoolsRes, rolesRes] = await Promise.all([
      api.get('/superadmin/users', { params: { per_page: 200 } }),
      api.get('/schools'),
      api.get('/superadmin/roles'),
    ])
    users.value    = usersRes.data.data ?? usersRes.data
    schools.value  = schoolsRes.data.data ?? schoolsRes.data
    allRoles.value = rolesRes.data.roles ?? []
    allPermGrps.value = rolesRes.data.all_permissions ?? {}
  } catch (e) {
    error.value = e?.response?.data?.message || 'Failed to load data'
  } finally {
    loading.value = false
  }
}

onMounted(load)

// ── Create / Edit ──────────────────────────────────────────────────────────────
function openCreateAdmin(school) {
  openCreate()
  form.value = { ...blankForm(), school_id: school?.id ?? '', role: 'admin' }
}

function openCreate() {
  editTarget.value = null
  form.value       = blankForm()
  formPerms.value  = new Set()
  formError.value  = ''
  showForm.value   = true
}

function openEdit(user) {
  editTarget.value = user
  form.value = {
    name:      user.name,
    email:     user.email,
    phone:     user.phone ?? '',
    school_id: user.school_id ?? '',
    role:      user.roles?.[0]?.name ?? '',
    permissions: [],
  }
  formPerms.value = new Set(user.permissions?.map(p => p.name) ?? [])
  formError.value = ''
  showForm.value  = true
}

async function saveUser() {
  saving.value    = true
  formError.value = ''
  try {
    const payload = {
      ...form.value,
      permissions: [...formPerms.value],
    }
    delete payload.password

    if (editTarget.value) {
      await api.put(`/superadmin/users/${editTarget.value.id}`, payload)
    } else {
      await api.post('/superadmin/users', payload)
    }
    showForm.value = false
    await load()
  } catch (e) {
    const errs = e?.response?.data?.errors
    formError.value = errs
      ? Object.values(errs).flat().join(' | ')
      : (e?.response?.data?.message || 'Failed to save')
  } finally {
    saving.value = false
  }
}

function toggleFormPerm(perm) {
  const s = new Set(formPerms.value)
  s.has(perm) ? s.delete(perm) : s.add(perm)
  formPerms.value = s
}

// ── Deactivate ─────────────────────────────────────────────────────────────────
function openDeactivate(user) {
  deactivateTarget.value = user
  deactivateReason.value = ''
  showDeactivate.value   = true
}

async function doDeactivate() {
  if (!deactivateTarget.value) return
  deactivating.value = true
  try {
    await api.post(`/superadmin/users/${deactivateTarget.value.id}/deactivate`, {
      reason: deactivateReason.value || null,
    })
    showDeactivate.value = false
    await load()
  } catch (e) {
    error.value = e?.response?.data?.message || 'Failed to deactivate'
    showDeactivate.value = false
  } finally {
    deactivating.value = false
  }
}

async function doReactivate(user) {
  try {
    await api.post(`/superadmin/users/${user.id}/reactivate`)
    await load()
  } catch (e) {
    error.value = e?.response?.data?.message || 'Failed to reactivate'
  }
}

// ── Standalone permissions editor ─────────────────────────────────────────────
function openPermsEditor(user) {
  permsTarget.value = user
  editorPerms.value = new Set(user.permissions?.map(p => p.name) ?? [])
  showPerms.value   = true
}

function toggleEditorPerm(perm) {
  const s = new Set(editorPerms.value)
  s.has(perm) ? s.delete(perm) : s.add(perm)
  editorPerms.value = s
}

function toggleEditorModule(perms) {
  const s   = new Set(editorPerms.value)
  const all = perms.every(p => s.has(p))
  perms.forEach(p => all ? s.delete(p) : s.add(p))
  editorPerms.value = s
}

async function saveEditorPerms() {
  if (!permsTarget.value) return
  savingPerms.value = true
  try {
    await api.put(`/superadmin/users/${permsTarget.value.id}/permissions`, {
      permissions: [...editorPerms.value],
    })
    showPerms.value = false
    await load()
  } catch (e) {
    error.value = e?.response?.data?.message || 'Failed to save permissions'
  } finally {
    savingPerms.value = false
  }
}

// ── Restrict Permissions ──────────────────────────────────────────────────────
function openRestrict(user) {
  restrictTarget.value  = user
  restrictedPerms.value = new Set(user.forbidden_permissions ?? [])
  showRestrict.value    = true
}

function toggleRestrict(perm) {
  const s = new Set(restrictedPerms.value)
  s.has(perm) ? s.delete(perm) : s.add(perm)
  restrictedPerms.value = s
}

function toggleRestrictModule(perms) {
  const s   = new Set(restrictedPerms.value)
  const all = perms.every(p => s.has(p))
  perms.forEach(p => all ? s.delete(p) : s.add(p))
  restrictedPerms.value = s
}

async function saveRestrict() {
  if (!restrictTarget.value) return
  savingRestrict.value = true
  try {
    await api.put(`/superadmin/users/${restrictTarget.value.id}/restrict`, {
      forbidden_permissions: [...restrictedPerms.value],
    })
    showRestrict.value = false
    await load()
  } catch (e) {
    error.value = e?.response?.data?.message || 'Failed to save restrictions'
    showRestrict.value = false
  } finally {
    savingRestrict.value = false
  }
}

// All permissions a user effectively has (role + direct), used as restrict candidates
function userAllPerms(user) {
  const set = new Set()
  const rolePermsMap = allPermGrps.value
  const role = user.roles?.[0]?.name
  if (role) {
    Object.values(rolePermsMap).flat().forEach(p => set.add(p))
  }
  user.permissions?.forEach(p => set.add(p.name))
  return set
}

// ── Reset Password ────────────────────────────────────────────────────────────
function openReset(user) {
  resetTarget.value = user
  resetPwd.value    = ''
  showReset.value   = true
}

async function doReset() {
  if (!resetTarget.value || !resetPwd.value) return
  resetting.value = true
  try {
    await api.put(`/superadmin/users/${resetTarget.value.id}`, { password: resetPwd.value })
    showReset.value = false
    error.value = ''
  } catch (e) {
    error.value = e?.response?.data?.message || 'Failed to reset password'
  } finally {
    resetting.value = false
  }
}

// ── Delete ────────────────────────────────────────────────────────────────────
async function doDelete() {
  if (!confirmDelete.value) return
  try {
    await api.delete(`/superadmin/users/${confirmDelete.value.id}`)
    confirmDelete.value = null
    await load()
  } catch (e) {
    error.value = e?.response?.data?.message || 'Failed to delete'
    confirmDelete.value = null
  }
}

// ── Helpers ───────────────────────────────────────────────────────────────────
function roleBadgeColor(name) {
  const m = { superadmin:'danger', admin:'success', accountant:'info',
    teacher:'primary', teacher_pri:'primary', teacher_sec:'primary', head_teacher:'primary', headmaster:'dark',
    academic_pri:'warning', academic_sec:'warning', parent:'secondary' }
  return m[name] ?? 'secondary'
}
function schoolName(id) { return schools.value.find(s => s.id == id)?.name ?? '—' }
function moduleActive(perms, set) { return perms.filter(p => set.has(p)).length }
</script>

<template>
  <CContainer fluid class="xg-page">

    <XStats :cards="cards" />

    <XBar
      v-model:per-page="perPage" :no-per-page="viewMode!=='flat'" :meta="meta" :total="filtered.length"
      :filters-active="filtersActive" @page="p => page = p"
    >
      <template #actions>
        <CButton size="sm" color="secondary" :variant="viewMode==='flat'?undefined:'outline'" @click="viewMode='flat'">{{ $t('ui.superadminUsersView.flatList') }}</CButton>
        <CButton size="sm" color="secondary" :variant="viewMode==='school'?undefined:'outline'" @click="viewMode='school'">{{ $t('ui.superadminUsersView.bySchool') }}</CButton>
        <CButton color="success" size="sm" @click="openCreate">{{ $t('ui.superadminUsersView.addUser') }}</CButton>
      </template>
      <template #filters>
        <CFormSelect v-model="filterSchool">
          <option value="">{{ $t('nav.allSchools') }}</option>
          <option v-for="s in schools" :key="s.id" :value="String(s.id)">{{ s.name }}</option>
        </CFormSelect>
        <CFormSelect v-model="filterRole">
          <option value="">{{ $t('staff.allRoles') }}</option>
          <option v-for="r in allRoles" :key="r.id" :value="r.name">{{ r.name }}</option>
        </CFormSelect>
        <CFormSelect v-model="filterActive">
          <option value="">{{ $t('ui.superadminUsersView.allStatus') }}</option>
          <option value="true">{{ $t('common.active') }}</option>
          <option value="false">{{ $t('ui.superadminUsersView.frozen') }}</option>
        </CFormSelect>
        <CFormInput v-model="filterSearch" class="xg-grow" :placeholder="$t('staff.searchPlaceholder')" />
        <CButton color="secondary" variant="outline" size="sm" @click="resetFilters">{{ $t('common.reset') }}</CButton>
      </template>
      <template #toolbar>
        <button
          v-for="a in toolbarActions" :key="a.key" type="button"
          class="xg-tb-btn" :class="{ 'is-danger': a.danger }"
          :disabled="!sel || !isAllowed(a, sel)" @click="a.run(sel)"
        >{{ a.label }}</button>
      </template>
    </XBar>

    <CAlert v-if="error" color="danger" class="xg-alert" dismissible @close="error=''">{{ error }}</CAlert>

    <!-- ── BY SCHOOL VIEW ──────────────────────────────────────────────────── -->
    <template v-if="viewMode==='school' && !loading">
      <div v-if="!bySchool.length" class="xg-wrap xg-empty">{{ $t('ui.superadminUsersView.noUsersFound') }}</div>

      <div v-for="bucket in bySchool" :key="bucket.school?.id ?? 'none'" class="mb-3">
        <div class="xg-toolbar">
          <div>
            <span class="fw-bold">🏫 {{ bucket.school?.name ?? $t('ui.rolesPermissionsView.noSchool') }}</span>
            <span class="text-muted small ms-2">
              <template v-if="bucket.school?.level">{{ bucket.school.level }} · </template>
              {{ $t('ui.superadminUsersView.usersCount', { n: bucket.rows.length }) }}
            </span>
          </div>
          <div v-if="bucket.school" class="d-flex align-items-center gap-2">
            <span class="xg-pill" :class="bucket.admins.length ? 'xg-pill--green' : 'xg-pill--red'">
              {{ bucket.admins.length ? $t('ui.superadminUsersView.adminSet') : $t('ui.superadminUsersView.noAdmin') }}
            </span>
            <button v-if="!bucket.admins.length" type="button" class="xg-tb-btn is-ok" @click="openCreateAdmin(bucket.school)">
              {{ $t('ui.superadminUsersView.addAdmin') }}
            </button>
          </div>
        </div>

        <XGrid v-model:selected-id="selId" :columns="columns" :rows="bucket.rows" :menu="menuFor" :row-class="rowClass" :min-width="760" @open="openEdit">
          <template #cell-name="{ row }">
            <div class="xg-two"><span class="xg-name">{{ row.name }}</span><span class="xg-sub">{{ row.email }}</span></div>
          </template>
          <template #cell-role="{ row }">
            <span v-if="isSchoolAdminRow(row)" class="xg-pill xg-pill--green">{{ $t('ui.superadminUsersView.schoolAdminDirector') }}</span>
            <template v-else>
              <CBadge v-for="r in row.roles" :key="r.name" :color="roleBadgeColor(r.name)" class="me-1">{{ r.name }}</CBadge>
              <span v-if="!row.roles?.length">—</span>
            </template>
          </template>
          <template #cell-permissions="{ row }">
            <button type="button" class="xg-tb-btn" @click.stop="openPermsEditor(row)">🔑 {{ row.permissions?.length ?? 0 }}</button>
            <span v-if="row.forbidden_permissions?.length" class="xg-pill xg-pill--red ms-1">🚫 {{ row.forbidden_permissions.length }}</span>
          </template>
          <template #cell-status="{ row }">
            <span class="xg-pill" :class="row.is_active ? 'xg-pill--green' : 'xg-pill--red'">
              {{ row.is_active ? $t('ui.addStudentModal.active') : $t('ui.superadminUsersView.frozen2') }}
            </span>
          </template>
        </XGrid>
      </div>
    </template>

    <!-- ── FLAT LIST VIEW ──────────────────────────────────────────────────── -->
    <XGrid
      v-else v-model:selected-id="selId" :columns="columns" :rows="pageRows" :loading="loading" :menu="menuFor"
      :row-class="rowClass" :min-width="900" :empty="$t('ui.superadminUsersView.noUsersFound')" @open="openEdit"
    >
      <template #cell-name="{ row }">
        <div class="xg-two"><span class="xg-name">{{ row.name }}</span><span class="xg-sub">{{ row.email }}</span></div>
      </template>
      <template #cell-role="{ row }">
        <CBadge v-for="r in row.roles" :key="r.name" :color="roleBadgeColor(r.name)" class="me-1">{{ r.name }}</CBadge>
        <span v-if="!row.roles?.length">—</span>
      </template>
      <template #cell-permissions="{ row }">
        <button type="button" class="xg-tb-btn" @click.stop="openPermsEditor(row)">🔑 {{ row.permissions?.length ?? 0 }}</button>
        <span v-if="row.forbidden_permissions?.length" class="xg-pill xg-pill--red ms-1">🚫 {{ row.forbidden_permissions.length }}</span>
      </template>
      <template #cell-status="{ row }">
        <span class="xg-pill" :class="row.is_active ? 'xg-pill--green' : 'xg-pill--red'">
          {{ row.is_active ? $t('ui.addStudentModal.active') : $t('ui.superadminUsersView.frozen2') }}
        </span>
      </template>
    </XGrid>

    <!-- ── Create / Edit User Modal ─────────────────────────────────────────── -->
    <CModal :visible="showForm" @close="showForm=false" size="xl" backdrop="static" scrollable>
      <CModalHeader>
        <CModalTitle>{{ editTarget ? `Edit: ${editTarget.name}` : $t('ui.superadminUsersView.addNewUser') }}</CModalTitle>
      </CModalHeader>
      <CModalBody>
        <CAlert v-if="formError" color="danger" class="small py-2">{{ formError }}</CAlert>

        <CRow class="g-3 mb-3">
          <CCol md="6">
            <CFormLabel class="fw-semibold">{{ $t('common.fullName') }} <span class="text-danger">*</span></CFormLabel>
            <CFormInput v-model="form.name" :placeholder="$t('common.fullName')" />
          </CCol>
          <CCol md="6">
            <CFormLabel class="fw-semibold">{{ $t('common.phone') }}</CFormLabel>
            <CFormInput v-model="form.phone" placeholder="+255 7xx xxx xxx" />
          </CCol>
          <CCol md="6">
            <CFormLabel class="fw-semibold">{{ $t('common.email') }} <span class="text-danger">*</span></CFormLabel>
            <CFormInput v-model="form.email" type="email" />
          </CCol>
          <CCol v-if="!editTarget" md="6">
            <CFormLabel class="fw-semibold">{{ $t('common.password') }}</CFormLabel>
            <CFormInput value="SCHOOL" type="text" readonly class="bg-light text-muted fw-bold" />
          </CCol>
          <CCol md="6">
            <CFormLabel class="fw-semibold">{{ $t('nav.schoolLife') }}</CFormLabel>
            <CFormSelect v-model="form.school_id">
              <option value="">{{ $t('ui.superadminUsersView.noSchool') }}</option>
              <option v-for="s in schools" :key="s.id" :value="s.id">{{ s.name }}</option>
            </CFormSelect>
          </CCol>
          <CCol md="6">
            <CFormLabel class="fw-semibold">{{ $t('staff.role') }} <span class="text-danger">*</span></CFormLabel>
            <CFormSelect v-model="form.role">
              <option value="">{{ $t('ui.superadminUsersView.selectRole') }}</option>
              <option v-for="r in allRoles" :key="r.id" :value="r.name">{{ r.name }}</option>
            </CFormSelect>
          </CCol>
        </CRow>

        <!-- Direct permissions (optional overrides) -->
        <div class="fw-semibold mb-2">{{ $t('ui.superadminUsersView.directPermissions') }}
        </div>
        <CRow class="g-2">
          <CCol v-for="(perms, module) in allPermGrps" :key="module" xs="12" sm="6" lg="4">
            <div class="border rounded-3 overflow-hidden">
              <div
                class="d-flex align-items-center justify-content-between px-3 py-2 fw-semibold small"
                style="cursor:pointer; background:#f8f9fa;"
                :style="moduleActive(perms, formPerms) === perms.length ? 'background:#e9f5ee; color:#007f3e;' : ''"
                @click="perms.forEach(p => { const s=new Set(formPerms); const all=perms.every(x=>s.has(x)); perms.forEach(x=>all?s.delete(x):s.add(x)); formPerms=s })"
              >
                {{ module }}
                <span class="text-muted" style="font-size:.72rem;">{{ moduleActive(perms, formPerms) }}/{{ perms.length }}</span>
              </div>
              <div class="p-2">
                <div
                  v-for="perm in perms" :key="perm"
                  class="d-flex align-items-center gap-2 px-2 py-1 rounded mb-1"
                  style="cursor:pointer; font-size:.8rem;"
                  :style="formPerms.has(perm) ? 'background:rgba(0,127,62,.08);' : ''"
                  @click="toggleFormPerm(perm)"
                >
                  <div class="rounded-circle flex-shrink-0"
                    style="width:14px;height:14px;border:2px solid #dee2e6;transition:all .15s;"
                    :style="formPerms.has(perm) ? 'background:#007f3e;border-color:#007f3e;' : ''"
                  />
                  <span :class="formPerms.has(perm) ? 'fw-semibold text-dark' : 'text-muted'">
                    {{ perm.split('.')[1]?.replace(/_/g,' ') }}
                  </span>
                </div>
              </div>
            </div>
          </CCol>
        </CRow>
      </CModalBody>
      <CModalFooter>
        <CButton color="secondary" variant="ghost" @click="showForm=false">{{ $t('common.cancel') }}</CButton>
        <CButton color="success" :disabled="saving || !form.name || !form.email || !form.role" @click="saveUser">
          <CSpinner v-if="saving" size="sm" class="me-1" />
          {{ editTarget ? $t('common.saveChanges') : $t('ui.superadminUsersView.createUser') }}
        </CButton>
      </CModalFooter>
    </CModal>

    <!-- ── Freeze / Deactivate Modal ─────────────────────────────────────────── -->
    <CModal :visible="showDeactivate" @close="showDeactivate=false" size="sm" backdrop="static">
      <CModalHeader style="border-bottom:2px solid #dc3545;">
        <CModalTitle class="text-danger">{{ $t('ui.superadminUsersView.freezeAccount') }}</CModalTitle>
      </CModalHeader>
      <CModalBody>
        <p>{{ $t('ui.superadminUsersView.youAreAboutTo') }} <strong>{{ $t('ui.superadminUsersView.freeze') }}</strong> {{ $t('ui.superadminUsersView.theAccountOf') }} <strong>{{ deactivateTarget?.name }}</strong>.</p>
        <p class="text-danger small mb-3">
          {{ $t('ui.superadminUsersView.allActiveSessionsAndTokens') }}
        </p>
        <CFormLabel class="fw-semibold">{{ $t('common.reason') }} <span class="text-muted fw-normal">{{ $t('ui.superadminUsersView.optional') }}</span></CFormLabel>
        <CFormTextarea v-model="deactivateReason" rows="3" :placeholder="$t('ui.superadminUsersView.eGSuspendedPendingInvestigation')" />
      </CModalBody>
      <CModalFooter>
        <CButton color="secondary" variant="ghost" @click="showDeactivate=false">{{ $t('common.cancel') }}</CButton>
        <CButton color="danger" :disabled="deactivating" @click="doDeactivate">
          <CSpinner v-if="deactivating" size="sm" class="me-1" />
          {{ $t('ui.superadminUsersView.freezeAccount2') }}
        </CButton>
      </CModalFooter>
    </CModal>

    <!-- ── Permissions Editor Modal ───────────────────────────────────────────── -->
    <CModal :visible="showPerms" @close="showPerms=false" size="xl" scrollable>
      <CModalHeader>
        <CModalTitle>🔑 Permissions — {{ permsTarget?.name }}</CModalTitle>
      </CModalHeader>
      <CModalBody>
        <CRow class="g-2">
          <CCol v-for="(perms, module) in allPermGrps" :key="module" xs="12" sm="6" lg="4">
            <div class="border rounded-3 overflow-hidden">
              <div
                class="d-flex align-items-center justify-content-between px-3 py-2 fw-semibold small"
                style="cursor:pointer;"
                :style="moduleActive(perms, editorPerms) === perms.length
                  ? 'background:#007f3e;color:#fff;'
                  : moduleActive(perms, editorPerms) > 0
                    ? 'background:#e9f5ee;color:#007f3e;'
                    : 'background:#f8f9fa;'"
                @click="toggleEditorModule(perms)"
              >
                {{ module }}
                <span style="font-size:.72rem;">{{ moduleActive(perms, editorPerms) }}/{{ perms.length }}</span>
              </div>
              <div class="p-2">
                <div
                  v-for="perm in perms" :key="perm"
                  class="d-flex align-items-center gap-2 px-2 py-1 rounded mb-1"
                  style="cursor:pointer;font-size:.8rem;"
                  :style="editorPerms.has(perm) ? 'background:rgba(0,127,62,.08);' : ''"
                  @click="toggleEditorPerm(perm)"
                >
                  <div class="rounded-circle flex-shrink-0"
                    style="width:14px;height:14px;border:2px solid #dee2e6;"
                    :style="editorPerms.has(perm) ? 'background:#007f3e;border-color:#007f3e;' : ''"
                  />
                  <span :class="editorPerms.has(perm) ? 'fw-semibold text-dark' : 'text-muted'">
                    {{ perm.split('.')[1]?.replace(/_/g,' ') }}
                  </span>
                </div>
              </div>
            </div>
          </CCol>
        </CRow>
      </CModalBody>
      <CModalFooter>
        <CButton color="secondary" variant="ghost" @click="showPerms=false">{{ $t('common.cancel') }}</CButton>
        <CButton color="success" :disabled="savingPerms" @click="saveEditorPerms">
          <CSpinner v-if="savingPerms" size="sm" class="me-1" />
          {{ $t('ui.rolesPermissionsView.savePermissions') }}
        </CButton>
      </CModalFooter>
    </CModal>

    <!-- ── Restrict Permissions Modal ──────────────────────────────────────────── -->
    <CModal :visible="showRestrict" @close="showRestrict=false" size="xl" scrollable backdrop="static">
      <CModalHeader style="border-bottom:2px solid #dc3545;">
        <CModalTitle>🚫 Restrict Permissions — {{ restrictTarget?.name }}</CModalTitle>
      </CModalHeader>
      <CModalBody>
        <CAlert color="warning" class="small py-2 mb-3">
          <strong>Warning:</strong> {{ $t('ui.superadminUsersView.togglingAPermissionHere') }} <em>{{ $t('ui.superadminUsersView.blocks') }}</em> {{ $t('ui.superadminUsersView.theUserFromUsingIt') }} <strong>{{ restrictedPerms.size }}</strong> {{ $t('ui.superadminUsersView.permissionSBlocked') }}
        </CAlert>
        <CRow class="g-2">
          <CCol v-for="(perms, module) in allPermGrps" :key="module" xs="12" sm="6" lg="4">
            <div class="border rounded-3 overflow-hidden">
              <div
                class="d-flex align-items-center justify-content-between px-3 py-2 fw-semibold small"
                style="cursor:pointer;"
                :style="perms.every(p => restrictedPerms.has(p))
                  ? 'background:#dc3545;color:#fff;'
                  : perms.some(p => restrictedPerms.has(p))
                    ? 'background:#fff3f3;color:#dc3545;'
                    : 'background:#f8f9fa;'"
                @click="toggleRestrictModule(perms)"
              >
                {{ module }}
                <span style="font-size:.72rem;">
                  {{ perms.filter(p => restrictedPerms.has(p)).length }}/{{ perms.length }} {{ $t('ui.superadminUsersView.blocked') }}
                </span>
              </div>
              <div class="p-2">
                <div
                  v-for="perm in perms" :key="perm"
                  class="d-flex align-items-center gap-2 px-2 py-1 rounded mb-1"
                  style="cursor:pointer;font-size:.8rem;"
                  :style="restrictedPerms.has(perm) ? 'background:rgba(220,53,69,.08);' : ''"
                  @click="toggleRestrict(perm)"
                >
                  <div class="rounded-circle flex-shrink-0"
                    style="width:14px;height:14px;border:2px solid #dee2e6;transition:all .15s;"
                    :style="restrictedPerms.has(perm) ? 'background:#dc3545;border-color:#dc3545;' : ''"
                  />
                  <span :class="restrictedPerms.has(perm) ? 'fw-semibold text-danger' : 'text-muted'">
                    {{ perm.split('.')[1]?.replace(/_/g,' ') ?? perm }}
                  </span>
                  <CBadge v-if="restrictedPerms.has(perm)" color="danger" class="ms-auto" style="font-size:.65rem;">{{ $t('ui.superadminUsersView.blocked') }}</CBadge>
                </div>
              </div>
            </div>
          </CCol>
        </CRow>
      </CModalBody>
      <CModalFooter>
        <CButton color="secondary" variant="ghost" @click="showRestrict=false">{{ $t('common.cancel') }}</CButton>
        <CButton color="danger" :disabled="savingRestrict" @click="saveRestrict">
          <CSpinner v-if="savingRestrict" size="sm" class="me-1" />
          {{ $t('ui.superadminUsersView.applyRestrictions') }}
        </CButton>
      </CModalFooter>
    </CModal>

    <!-- ── Reset Password Modal ──────────────────────────────────────────────── -->
    <CModal :visible="showReset" @close="showReset=false" size="sm" backdrop="static">
      <CModalHeader style="border-bottom:2px solid #0dcaf0;">
        <CModalTitle>🔑 Reset Password — {{ resetTarget?.name }}</CModalTitle>
      </CModalHeader>
      <CModalBody>
        <CFormLabel class="fw-semibold">{{ $t('profile.newPassword') }} <span class="text-danger">*</span></CFormLabel>
        <CFormInput v-model="resetPwd" :placeholder="$t('ui.superadminUsersView.min8Characters')" type="text" />
      </CModalBody>
      <CModalFooter>
        <CButton color="secondary" variant="ghost" @click="showReset=false">{{ $t('common.cancel') }}</CButton>
        <CButton color="info" :disabled="resetting || resetPwd.length < 8" @click="doReset">
          <CSpinner v-if="resetting" size="sm" class="me-1" />
          {{ $t('ui.superadminUsersView.resetPassword') }}
        </CButton>
      </CModalFooter>
    </CModal>

    <!-- ── Delete Confirm Modal ───────────────────────────────────────────────── -->
    <CModal :visible="!!confirmDelete" @close="confirmDelete=null" size="sm">
      <CModalHeader><CModalTitle>{{ $t('ui.superadminUsersView.deleteUser') }}</CModalTitle></CModalHeader>
      <CModalBody>
        {{ $t('ui.superadminUsersView.permanentlyDelete') }} <strong>{{ confirmDelete?.name }}</strong>{{ $t('ui.superadminUsersView.allTheirTokensAndData') }}
      </CModalBody>
      <CModalFooter>
        <CButton color="secondary" variant="ghost" @click="confirmDelete=null">{{ $t('common.cancel') }}</CButton>
        <CButton color="danger" @click="doDelete">{{ $t('ui.schools.deletePermanently') }}</CButton>
      </CModalFooter>
    </CModal>

  </CContainer>
</template>
