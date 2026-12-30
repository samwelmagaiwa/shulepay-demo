<script setup>
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useExpensesStore } from '@/stores/expenses'

const props = defineProps({ visible: Boolean })
const emit = defineEmits(['update:visible', 'changed'])

const { t } = useI18n()
const store = useExpensesStore()

const TYPES = ['operational', 'capital', 'staff', 'other']

// ── Main category form ────────────────────────────────────────────────────────
const form = ref({ id: null, name: '', type: 'operational', description: '' })
const busy = ref(false)
const error = ref('')
const deleteTarget = ref(null)

function reset() {
  form.value = { id: null, name: '', type: 'operational', description: '' }
  error.value = ''
  deleteTarget.value = null
}

function edit(category) {
  form.value = { id: category.id, name: category.name || '', type: category.type || 'operational', description: category.description || '' }
  error.value = ''
  expandedParentId.value = null
}

async function save() {
  if (!form.value.name.trim()) { error.value = t('expenseCategories.nameRequired'); return }
  busy.value = true; error.value = ''
  try {
    const payload = { name: form.value.name.trim(), type: form.value.type, description: form.value.description?.trim() || null }
    if (form.value.id) await store.updateCategory(form.value.id, payload)
    else await store.createCategory(payload)
    reset(); emit('changed')
  } catch (e) {
    error.value = e?.response?.data?.message || Object.values(e?.response?.data?.errors || {})[0]?.[0] || t('expenseCategories.saveFailed')
  } finally { busy.value = false }
}

async function remove() {
  busy.value = true; error.value = ''
  try {
    await store.deleteCategory(deleteTarget.value.id)
    deleteTarget.value = null; emit('changed')
  } catch (e) {
    error.value = e?.response?.data?.message || t('expenseCategories.deleteFailed')
    deleteTarget.value = null
  } finally { busy.value = false }
}

// ── Subcategory panel ─────────────────────────────────────────────────────────
const expandedParentId = ref(null)
const subForm = ref({ id: null, parentId: null, name: '', description: '' })
const subBusy = ref(false)
const subError = ref('')
const subDeleteTarget = ref(null)

function toggleSubcategories(parentId) {
  if (expandedParentId.value === parentId) {
    expandedParentId.value = null
    resetSubForm()
  } else {
    expandedParentId.value = parentId
    resetSubForm(parentId)
    if (form.value.id) reset()
  }
}

function resetSubForm(parentId = null) {
  subForm.value = { id: null, parentId, name: '', description: '' }
  subError.value = ''
}

function editSub(sub) {
  subForm.value = { id: sub.id, parentId: sub.parent_id, name: sub.name || '', description: sub.description || '' }
  subError.value = ''
}

async function saveSub() {
  if (!subForm.value.name.trim()) { subError.value = t('expenseCategories.nameRequired'); return }
  subBusy.value = true; subError.value = ''
  try {
    const payload = { name: subForm.value.name.trim(), description: subForm.value.description?.trim() || null, parent_id: subForm.value.parentId, type: 'operational' }
    if (subForm.value.id) await store.updateCategory(subForm.value.id, payload)
    else await store.createCategory(payload)
    resetSubForm(subForm.value.parentId)
    emit('changed')
  } catch (e) {
    subError.value = e?.response?.data?.message || Object.values(e?.response?.data?.errors || {})[0]?.[0] || t('expenseCategories.saveFailed')
  } finally { subBusy.value = false }
}

async function removeSub() {
  subBusy.value = true; subError.value = ''
  try {
    await store.deleteCategory(subDeleteTarget.value.id)
    subDeleteTarget.value = null; emit('changed')
  } catch (e) {
    subError.value = e?.response?.data?.message || t('expenseCategories.deleteFailed')
    subDeleteTarget.value = null
  } finally { subBusy.value = false }
}

watch(() => props.visible, (open) => {
  if (open) { reset(); resetSubForm(); expandedParentId.value = null; store.fetchCategories() }
})
</script>

<template>
  <CModal :visible="visible" size="lg" alignment="center" @close="emit('update:visible', false)">
    <CModalHeader>
      <CModalTitle>{{ t('expenseCategories.title') }}</CModalTitle>
    </CModalHeader>

    <CModalBody class="p-3">
      <CAlert v-if="error" color="danger" class="py-2 small mb-3">{{ error }}</CAlert>

      <!-- Add / edit MAIN category form -->
      <CRow class="g-2 align-items-end mb-3">
        <CCol xs="12" md="4">
          <label class="form-label small fw-semibold mb-1">
            {{ t('expenseCategories.name') }} <span class="text-danger">*</span>
          </label>
          <CFormInput v-model="form.name" size="sm" :placeholder="t('expenseCategories.namePlaceholder')" @keyup.enter="save" />
        </CCol>
        <CCol xs="12" md="3">
          <label class="form-label small fw-semibold mb-1">{{ t('expenseCategories.type') }}</label>
          <CFormSelect v-model="form.type" size="sm">
            <option v-for="ty in TYPES" :key="ty" :value="ty">
              {{ t('expenseCategories.types.' + ty) }} — {{ t('expenseCategories.typeHints.' + ty) }}
            </option>
          </CFormSelect>
          <div class="form-text" style="font-size:.7rem;">{{ t('expenseCategories.typeHints.' + form.type) }}</div>
        </CCol>
        <CCol xs="12" md="3">
          <label class="form-label small fw-semibold mb-1">{{ t('expenseCategories.description') }}</label>
          <CFormInput v-model="form.description" size="sm" :placeholder="t('common.optional')" @keyup.enter="save" />
        </CCol>
        <CCol xs="12" md="2" class="d-flex gap-1">
          <CButton color="primary" size="sm" class="flex-fill" :disabled="busy" @click="save">
            <CSpinner v-if="busy" size="sm" class="me-1" />
            {{ form.id ? t('common.save') : t('common.add') }}
          </CButton>
          <CButton v-if="form.id" color="secondary" variant="outline" size="sm" :disabled="busy" @click="reset">✕</CButton>
        </CCol>
      </CRow>

      <!-- Empty state -->
      <div v-if="!store.categories.length" class="text-center text-muted py-5 border rounded bg-light">
        <div style="font-size:2rem;opacity:.35;">📂</div>
        <div class="small mt-1">{{ t('expenseCategories.none') }}</div>
      </div>

      <!-- Category table -->
      <div v-else class="ec-table-wrap">
        <table class="ec-table">
          <thead>
            <tr>
              <th>{{ t('expenseCategories.name') }}</th>
              <th>{{ t('expenseCategories.type') }}</th>
              <th>{{ t('expenseCategories.description') }}</th>
              <th>{{ t('expenseCategories.subcategoriesCol') }}</th>
              <th class="text-end">{{ t('common.actions') }}</th>
            </tr>
          </thead>
          <tbody>
            <template v-for="c in store.categories" :key="c.id">

              <!-- Main category row -->
              <tr class="ec-row" :class="{ 'ec-row--active': expandedParentId === c.id }">
                <td class="ec-name">{{ c.name }}</td>
                <td>
                  <span class="ec-badge" :class="'ec-badge--' + (c.type || 'other')">
                    {{ t('expenseCategories.types.' + (c.type || 'other')) }}
                  </span>
                </td>
                <td class="ec-desc">{{ c.description || '—' }}</td>
                <td>
                  <button class="ec-sub-btn" :class="{ 'ec-sub-btn--open': expandedParentId === c.id }"
                          @click.prevent="toggleSubcategories(c.id)">
                    <span class="ec-sub-arrow">{{ expandedParentId === c.id ? '▾' : '▸' }}</span>
                    {{ t('expenseCategories.subcategoriesCol') }}
                    <span class="ec-sub-count">{{ c.subcategories?.length ?? 0 }}</span>
                  </button>
                </td>
                <td class="ec-actions">
                  <button class="ec-btn ec-btn--edit" @click.prevent="edit(c)">✏️</button>
                  <button class="ec-btn ec-btn--del" @click.prevent="deleteTarget = c">🗑️</button>
                </td>
              </tr>

              <!-- Subcategory accordion row -->
              <tr v-if="expandedParentId === c.id" :key="'sub-' + c.id" class="ec-sub-row">
                <td colspan="5" class="p-0">
                  <div class="sub-panel">

                    <div class="sub-panel-head">
                      <span class="sub-panel-title">📂 {{ t('expenseCategories.subcategoriesOf', { name: c.name }) }}</span>
                      <span class="sub-panel-hint">{{ t('expenseCategories.subcategoryHint') }}</span>
                    </div>

                    <CAlert v-if="subError" color="danger" class="py-1 small mb-2">{{ subError }}</CAlert>

                    <!-- Existing subcategory chips -->
                    <div v-if="c.subcategories && c.subcategories.length" class="sub-chips">
                      <div v-for="sub in c.subcategories" :key="sub.id"
                           class="sub-chip" :class="{ 'sub-chip--editing': subForm.id === sub.id }">
                        <span class="sub-chip-name">{{ sub.name }}</span>
                        <span v-if="sub.description" class="sub-chip-desc">{{ sub.description }}</span>
                        <div class="sub-chip-actions">
                          <button class="sub-chip-btn" @click.prevent="editSub(sub)">✏️</button>
                          <button class="sub-chip-btn sub-chip-btn--del" @click.prevent="subDeleteTarget = sub">×</button>
                        </div>
                      </div>
                    </div>
                    <div v-else class="sub-empty">{{ t('expenseCategories.noSubcategories') }}</div>

                    <!-- Add / edit sub form -->
                    <div class="sub-form">
                      <div class="sub-form-label">
                        {{ subForm.id ? t('expenseCategories.editSubcategory') : t('expenseCategories.addSubcategory') }}
                      </div>
                      <div class="sub-form-row">
                        <CFormInput v-model="subForm.name" size="sm"
                                    :placeholder="t('expenseCategories.subcategoryNamePlaceholder')"
                                    class="sub-form-name" @keyup.enter="saveSub" />
                        <CFormInput v-model="subForm.description" size="sm"
                                    :placeholder="t('common.optional') + ' (' + t('expenseCategories.description') + ')'"
                                    class="sub-form-desc" @keyup.enter="saveSub" />
                        <CButton color="success" size="sm" :disabled="subBusy" @click.prevent="saveSub">
                          <CSpinner v-if="subBusy" size="sm" class="me-1" />
                          {{ subForm.id ? t('common.save') : '+ ' + t('common.add') }}
                        </CButton>
                        <CButton v-if="subForm.id" color="secondary" variant="outline" size="sm"
                                 :disabled="subBusy" @click.prevent="resetSubForm(c.id)">
                          {{ t('common.cancel') }}
                        </CButton>
                      </div>
                    </div>
                  </div>
                </td>
              </tr>

            </template>
          </tbody>
        </table>
      </div>
    </CModalBody>

    <CModalFooter>
      <CButton color="secondary" variant="ghost" @click="emit('update:visible', false)">
        {{ t('common.close') }}
      </CButton>
    </CModalFooter>
  </CModal>

  <!-- Delete main category confirm -->
  <CModal :visible="!!deleteTarget" size="sm" alignment="center" @close="deleteTarget = null">
    <CModalHeader><CModalTitle>{{ t('expenseCategories.deleteTitle') }}</CModalTitle></CModalHeader>
    <CModalBody class="small">{{ t('expenseCategories.deleteBody', { name: deleteTarget?.name }) }}</CModalBody>
    <CModalFooter class="gap-2">
      <CButton color="secondary" @click="deleteTarget = null">{{ t('common.cancel') }}</CButton>
      <CButton color="danger" :disabled="busy" @click="remove">
        <CSpinner v-if="busy" size="sm" class="me-1" />{{ t('common.delete') }}
      </CButton>
    </CModalFooter>
  </CModal>

  <!-- Delete subcategory confirm -->
  <CModal :visible="!!subDeleteTarget" size="sm" alignment="center" @close="subDeleteTarget = null">
    <CModalHeader><CModalTitle>{{ t('expenseCategories.deleteTitle') }}</CModalTitle></CModalHeader>
    <CModalBody class="small">{{ t('expenseCategories.deleteBody', { name: subDeleteTarget?.name }) }}</CModalBody>
    <CModalFooter class="gap-2">
      <CButton color="secondary" @click="subDeleteTarget = null">{{ t('common.cancel') }}</CButton>
      <CButton color="danger" :disabled="subBusy" @click="removeSub">
        <CSpinner v-if="subBusy" size="sm" class="me-1" />{{ t('common.delete') }}
      </CButton>
    </CModalFooter>
  </CModal>
</template>

<style scoped>
/* ── category table ── */
.ec-table-wrap { border: 1px solid #d0dae8; border-radius: 8px; overflow: hidden; }
.ec-table { width: 100%; border-collapse: collapse; font-size: .85rem; }

.ec-table thead tr {
  background: #f0f4fa;
  border-bottom: 2px solid #d0dae8;
}
.ec-table thead th {
  padding: 9px 12px; font-weight: 700; font-size: .78rem;
  text-transform: uppercase; letter-spacing: .04em; color: #3a5070;
  white-space: nowrap;
}

.ec-row { border-bottom: 1px solid #e8edf4; background: #fff; transition: background .08s; }
.ec-row:last-child { border-bottom: none; }
.ec-row:hover { background: #f5f8ff; }
.ec-row--active { background: #eef3ff !important; }
.ec-row td { padding: 10px 12px; vertical-align: middle; }

.ec-name { font-weight: 600; color: #1a2a3a; }
.ec-desc { color: #6b7c93; max-width: 200px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

.ec-badge {
  display: inline-block; padding: 3px 10px; border-radius: 999px;
  font-size: .72rem; font-weight: 700; text-transform: uppercase; letter-spacing: .03em; white-space: nowrap;
}
.ec-badge--operational { background: #e3f2fd; color: #1565c0; }
.ec-badge--capital      { background: #e8f5e9; color: #2e7d32; }
.ec-badge--staff        { background: #fff3e0; color: #e65100; }
.ec-badge--other        { background: #f3e5f5; color: #6a1b9a; }

/* Sub-categories column button */
.ec-sub-btn {
  display: inline-flex; align-items: center; gap: 6px;
  border: 1.5px solid #c0cfe8; border-radius: 6px;
  background: #fff; color: #1565c0; cursor: pointer;
  padding: 4px 10px; font-size: .8rem; font-weight: 600;
  transition: background .12s, border-color .12s;
  white-space: nowrap;
}
.ec-sub-btn:hover { background: #e8f0fe; border-color: #1565c0; }
.ec-sub-btn--open { background: #e8f0fe; border-color: #1565c0; }

.ec-sub-arrow { font-size: .75rem; }
.ec-sub-count {
  display: inline-flex; align-items: center; justify-content: center;
  min-width: 20px; height: 20px; padding: 0 4px;
  background: #1565c0; color: #fff;
  border-radius: 10px; font-size: .68rem; font-weight: 800;
}

.ec-actions { text-align: right; white-space: nowrap; }
.ec-btn { background: none; border: none; cursor: pointer; padding: 3px 5px; border-radius: 4px; font-size: .88rem; opacity: .65; transition: opacity .15s, background .15s; }
.ec-btn:hover { opacity: 1; background: #f0f0f0; }

/* ── subcategory accordion panel ── */
.ec-sub-row { background: #f4f8ff; }
.sub-panel {
  border-top: 1px solid #d0dae8;
  border-left: 4px solid #1565c0;
  padding: 14px 18px 16px 22px;
}
.sub-panel-head { display: flex; align-items: baseline; gap: 10px; margin-bottom: 10px; }
.sub-panel-title { font-weight: 700; font-size: .83rem; color: #1a3a6a; }
.sub-panel-hint  { font-size: .71rem; color: #8899aa; }

/* chips */
.sub-chips { display: flex; flex-wrap: wrap; gap: 7px; margin-bottom: 12px; }
.sub-chip {
  display: inline-flex; align-items: center; gap: 6px;
  background: #fff; border: 1.5px solid #c5d5e8; border-radius: 20px;
  padding: 4px 6px 4px 12px; font-size: .81rem;
  box-shadow: 0 1px 3px rgba(0,0,0,.06); transition: border-color .15s;
}
.sub-chip:hover { border-color: #1565c0; }
.sub-chip--editing { border-color: #1565c0; background: #e8f0fe; }
.sub-chip-name { font-weight: 600; color: #1a2a3a; }
.sub-chip-desc { color: #6b7c93; font-size: .75rem; }
.sub-chip-actions { display: flex; gap: 2px; }
.sub-chip-btn { background: none; border: none; cursor: pointer; padding: 2px 5px; border-radius: 50%; font-size: .78rem; color: #6b7c93; transition: background .15s, color .15s; }
.sub-chip-btn:hover { background: #e0e0e0; color: #333; }
.sub-chip-btn--del { font-size: 1rem; font-weight: 800; }
.sub-chip-btn--del:hover { background: #ffebee; color: #c62828; }

.sub-empty { font-size: .8rem; color: #8899aa; font-style: italic; margin-bottom: 12px; }

/* add/edit sub form */
.sub-form { background: #fff; border: 1px dashed #bad0ea; border-radius: 8px; padding: 10px 12px; }
.sub-form-label { font-size: .72rem; font-weight: 800; text-transform: uppercase; letter-spacing: .04em; color: #3a6090; margin-bottom: 7px; }
.sub-form-row { display: flex; gap: 8px; align-items: center; flex-wrap: nowrap; }
.sub-form-name { flex: 1 1 0; min-width: 0; }
.sub-form-desc { flex: 1.5 1 0; min-width: 0; }
</style>
