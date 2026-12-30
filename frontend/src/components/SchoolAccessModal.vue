<script setup>
import { ref, computed, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import api from '@/services/api'

const props = defineProps({
  user: { type: Object, default: null },        // the staff member being managed; null = closed
  schools: { type: Array, default: () => [] },
})
const emit = defineEmits(['close', 'changed'])

const { t } = useI18n()

const access = ref(null)
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const grantId = ref('')

const initials = computed(() =>
  (props.user?.name ?? '').split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase()
)
const schoolById = id => props.schools.find(s => s.id == id)
const primary = computed(() => (access.value?.primary_school_id ? schoolById(access.value.primary_school_id) : null))
const extra = computed(() => access.value?.accessible_schools ?? [])
const grantable = computed(() => {
  const taken = new Set([access.value?.primary_school_id, ...extra.value.map(s => s.id)])
  return props.schools.filter(s => !taken.has(s.id))
})
const levelLabel = level => (level === 'secondary' ? t('common.secondary') : t('common.primary'))
const preselect = () => { grantId.value = grantable.value[0]?.id ?? '' }

watch(() => props.user, async (user) => {
  if (!user) return
  access.value = null
  error.value = ''
  loading.value = true
  try {
    const { data } = await api.get(`/user-school-access/${user.id}`)
    if (props.user?.id !== user.id) return   // another person was opened meanwhile
    access.value = data
    preselect()
  } catch (e) {
    error.value = e?.response?.data?.message || t('common.error')
  } finally {
    loading.value = false
  }
})

async function change(request) {
  busy.value = true
  error.value = ''
  try {
    const { data } = await request()
    access.value = { ...access.value, ...data }
    preselect()
    emit('changed')
  } catch (e) {
    error.value = e?.response?.data?.message || t('common.error')
  } finally {
    busy.value = false
  }
}
const grant = () => change(() => api.post('/user-school-access', { user_id: props.user.id, grant_school_id: Number(grantId.value) }))
const revoke = schoolId => change(() => api.delete(`/user-school-access/${props.user.id}/${schoolId}`))
</script>

<template>
  <CModal :visible="!!user" alignment="center" backdrop="static" content-class="sam" @close="emit('close')">
    <header class="sam-hero">
      <span class="sam-avatar">{{ initials }}</span>
      <div class="sam-who">
        <div class="sam-kicker">{{ t('staff.manageAccess') }}</div>
        <div class="sam-name">{{ user?.name }}</div>
        <div class="sam-email">{{ user?.email }}</div>
      </div>
      <button type="button" class="sam-close" :aria-label="t('common.close')" @click="emit('close')">✕</button>
    </header>

    <div class="sam-body">
      <CAlert v-if="error" color="danger" class="mb-3 py-2">{{ error }}</CAlert>
      <div v-if="loading" class="text-center py-4"><CSpinner color="success" /></div>

      <div v-else-if="access && !access.central_account" class="sam-empty">
        <span class="sam-empty-icon">🔒</span>{{ t('staff.noCentralAccount') }}
      </div>

      <div v-else-if="access?.all_schools" class="sam-card sam-card--main">
        <span class="sam-tile">🌐</span>
        <span class="sam-school">{{ t('staff.allSchools') }}</span>
      </div>

      <template v-else-if="access">
        <template v-if="primary">
          <h6 class="sam-label">{{ t('staff.primarySchool') }}</h6>
          <div class="sam-card sam-card--main">
            <span class="sam-tile">🏠</span>
            <div class="sam-info">
              <div class="sam-school">{{ primary.name }}</div>
              <span class="sam-level">{{ levelLabel(primary.level) }}</span>
            </div>
            <span class="sam-lock" :title="t('staff.cannotRevoke')">🔒</span>
          </div>
        </template>

        <h6 class="sam-label">{{ t('staff.extraAccess') }} <span class="sam-count">{{ extra.length }}</span></h6>
        <div v-if="!extra.length" class="sam-empty">
          <span class="sam-empty-icon">🏫</span>{{ t('staff.noExtraSchools') }}
        </div>
        <div v-for="s in extra" :key="s.id" class="sam-card">
          <span class="sam-tile">🏫</span>
          <div class="sam-info">
            <div class="sam-school">{{ s.name }}</div>
            <span class="sam-level">{{ levelLabel(s.level) }}</span>
          </div>
          <button type="button" class="sam-remove" :disabled="busy" :aria-label="t('common.delete')" @click="revoke(s.id)">✕</button>
        </div>

        <h6 class="sam-label">{{ t('staff.grantSchool') }}</h6>
        <div v-if="grantable.length" class="sam-grant">
          <CFormSelect v-model="grantId">
            <option value="">— {{ t('common.selectSchool') }} —</option>
            <option v-for="s in grantable" :key="s.id" :value="s.id">{{ s.name }}</option>
          </CFormSelect>
          <CButton color="success" class="sam-grant-btn" :disabled="!grantId || busy" @click="grant">
            <CSpinner v-if="busy" size="sm" class="me-1" />{{ t('staff.grant') }}
          </CButton>
        </div>
        <div v-else class="sam-empty">{{ t('staff.allSchoolsGranted') }}</div>
      </template>
    </div>
  </CModal>
</template>

<style>
/* Not scoped: CModal renders its content outside this component. */
.sam { border: 0; border-radius: 18px; overflow: hidden; box-shadow: 0 24px 60px rgba(0, 30, 16, .28); }
.sam-hero { display: flex; align-items: center; gap: 14px; padding: 20px 22px; color: #fff;
  background: linear-gradient(135deg, #00934a 0%, #005c2d 100%); }
.sam-avatar { width: 52px; height: 52px; flex: 0 0 52px; border-radius: 50%; display: grid; place-items: center;
  font-weight: 700; font-size: 1.05rem; background: rgba(255, 255, 255, .18); border: 2px solid rgba(255, 255, 255, .55); }
.sam-who { flex: 1; min-width: 0; }
.sam-kicker { font-size: .68rem; font-weight: 700; letter-spacing: .09em; text-transform: uppercase; opacity: .75; }
.sam-name { font-size: 1.15rem; font-weight: 700; line-height: 1.3; overflow-wrap: anywhere; }
.sam-email { font-size: .82rem; opacity: .85; overflow-wrap: anywhere; }
.sam-close { align-self: flex-start; width: 30px; height: 30px; flex: 0 0 30px; border: 0; border-radius: 8px;
  color: #fff; background: rgba(255, 255, 255, .14); }
.sam-close:hover { background: rgba(255, 255, 255, .28); }
.sam-body { padding: 18px 22px 22px; }
.sam-label { margin: 18px 0 8px; font-size: .7rem; font-weight: 700; letter-spacing: .08em; text-transform: uppercase;
  color: var(--cui-secondary-color, #6b7785); }
.sam-label:first-child { margin-top: 0; }
.sam-count { display: inline-block; min-width: 20px; margin-left: 4px; padding: 1px 6px; border-radius: 99px;
  text-align: center; background: rgba(0, 127, 62, .12); color: #007f3e; }
.sam-card { display: flex; align-items: center; gap: 12px; padding: 11px 14px; margin-bottom: 8px; border-radius: 12px;
  border: 1px solid var(--cui-border-color, #e3e8ee); background: var(--cui-body-bg, #fff); }
.sam-card--main { border-color: rgba(0, 127, 62, .35); background: rgba(0, 127, 62, .06); }
.sam-tile { width: 38px; height: 38px; flex: 0 0 38px; border-radius: 10px; display: grid; place-items: center;
  font-size: 1.15rem; background: rgba(0, 127, 62, .12); }
.sam-info { flex: 1; min-width: 0; }
.sam-school { font-weight: 700; font-size: .92rem; overflow-wrap: anywhere; }
.sam-level { font-size: .74rem; color: var(--cui-secondary-color, #6b7785); }
.sam-lock { opacity: .6; cursor: help; }
.sam-remove { width: 30px; height: 30px; flex: 0 0 30px; border: 0; border-radius: 8px; color: #d93036;
  background: rgba(217, 48, 54, .09); }
.sam-remove:hover:not(:disabled) { background: rgba(217, 48, 54, .18); }
.sam-empty { display: flex; align-items: center; justify-content: center; gap: 8px; padding: 14px; border-radius: 12px;
  border: 1px dashed var(--cui-border-color, #cfd6de); font-size: .85rem; color: var(--cui-secondary-color, #6b7785); }
.sam-empty-icon { font-size: 1.2rem; }
.sam-grant { display: flex; gap: 8px; }
.sam-grant-btn { flex: 0 0 auto; padding-inline: 22px; font-weight: 600; }
</style>
