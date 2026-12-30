<script setup>
import { ref, computed, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useBrandingStore } from '@/stores/branding'
import { useSchoolStore } from '@/stores/school'
import { useAuthStore } from '@/stores/auth'
import api from '@/services/api'

const { t } = useI18n()
const branding    = useBrandingStore()
const schoolStore = useSchoolStore()
const auth        = useAuthStore()

// The superadmin uses the platform routes: inside a school the API drops school_id,
// so the school picked here would be ignored.
const brandingUrl = computed(() => (auth.isSuperAdmin ? '/superadmin/branding' : '/branding'))

// ── Schools list (superadmin only) ──────────────────────────────────────────
const schools = ref([])
const selectedSchoolId = ref(null)
const loadingSchools = ref(false)

if (auth.isSuperAdmin) {
  loadingSchools.value = true
  api.get('/schools', { params: { all: true } })
    .then(r => { schools.value = r.data.data ?? r.data })
    .finally(() => { loadingSchools.value = false })
}

// ── Form state ───────────────────────────────────────────────────────────────
const appName         = ref('')
const appTagline      = ref('')
const schoolPhone     = ref('')
const schoolEmail     = ref('')
const schoolCode      = ref('')
const schoolCodeOrig  = ref('')   // to warn only when it actually changes
const schoolLevel     = ref('')
const fieldErrors     = ref({})
// Letterhead lines printed on receipts, statements and reports.
const lh = ref({ phone_2: '', phone_3: '', po_box: '', address_line1: '', address_line2: '', city_country: '', website: '', motto: '' })
const logoFile        = ref(null)
const savedLogo       = ref(null)    // what the server holds, to fall back to
const logoPreview     = ref(null)
const logoLoadError   = ref(false)   // true when server URL failed to render — does NOT clear logoPreview
const saving          = ref(false)
const removing        = ref(false)
const loadingBranding = ref(false)
const success         = ref('')
const error           = ref('')
const fileInputKey    = ref(0)       // increment to reset <input type="file">

async function fetchBranding(id) {
  loadingBranding.value = true
  logoLoadError.value   = false
  error.value           = ''
  logoFile.value        = null
  fieldErrors.value     = {}
  fileInputKey.value++
  try {
    const params = id ? { school_id: id } : {}
    const res = await api.get(brandingUrl.value, { params })
    appName.value       = res.data.app_name    || ''
    appTagline.value    = res.data.app_tagline || ''
    savedLogo.value     = res.data.logo_url    || null
    logoPreview.value   = savedLogo.value
    schoolPhone.value   = res.data.phone || ''
    schoolEmail.value   = res.data.email || ''
    schoolCode.value    = res.data.code  || ''
    schoolCodeOrig.value = res.data.code || ''
    schoolLevel.value   = res.data.level || ''
    lh.value.phone_2 = res.data.phone_2 || ''
    lh.value.phone_3 = res.data.phone_3 || ''
    lh.value.po_box = res.data.po_box || ''
    lh.value.address_line1 = res.data.address_line1 || ''
    lh.value.address_line2 = res.data.address_line2 || ''
    lh.value.city_country = res.data.city_country || ''
    lh.value.website = res.data.website || ''
    lh.value.motto = res.data.motto || ''
  } catch {
    error.value = t('ui.schoolBranding.failedToLoadBranding')
  } finally {
    loadingBranding.value = false
  }
}

// Load on mount and whenever school selection changes
watch(selectedSchoolId, (id) => fetchBranding(id), { immediate: true })

async function save() {
  saving.value  = true
  error.value   = ''
  success.value = ''
  fieldErrors.value = {}
  try {
    const fd = new FormData()
    fd.append('app_name', appName.value)
    fd.append('app_tagline', appTagline.value)
    // These belong to a school record; system defaults have none.
    if (!isSystemDefault.value) {
      fd.append('phone', schoolPhone.value ?? '')
      fd.append('email', schoolEmail.value ?? '')
      if (schoolCode.value) fd.append('code', schoolCode.value.toUpperCase())
      Object.entries(lh.value).forEach(([k, v]) => fd.append(k, v ?? ''))
    }
    if (logoFile.value) fd.append('logo', logoFile.value)
    if (auth.isSuperAdmin && selectedSchoolId.value) {
      fd.append('school_id', selectedSchoolId.value)
    }

    const { data } = await api.post(brandingUrl.value, fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    })

    logoFile.value    = null
    logoLoadError.value = false
    // Always update the preview from the server response — this confirms the saved logo URL.
    savedLogo.value   = data.logo_url ?? savedLogo.value
    logoPreview.value = savedLogo.value
    schoolPhone.value    = data.phone ?? schoolPhone.value
    schoolEmail.value    = data.email ?? schoolEmail.value
    schoolCode.value     = data.code  ?? schoolCode.value
    schoolCodeOrig.value = data.code  ?? schoolCodeOrig.value
    Object.keys(lh.value).forEach(k => { if (data[k] !== undefined) lh.value[k] = data[k] || '' })
    success.value     = data.message || t('ui.schoolBranding.saved')
    setTimeout(() => { success.value = '' }, 3000)

    // If the saved school is the active school, refresh the header/sidebar branding immediately.
    const editedId = auth.isSuperAdmin && selectedSchoolId.value
      ? Number(selectedSchoolId.value)
      : schoolStore.activeSchoolId
    if (!editedId || editedId === schoolStore.activeSchoolId) {
      branding.applyFromSchool({
        app_name:    data.app_name    || null,
        app_tagline: data.app_tagline || null,
        logo_url:    data.logo_url    || null,
      })
    }
  } catch (e) {
    fieldErrors.value = e.response?.data?.errors || {}
    const first = Object.values(fieldErrors.value)[0]
    error.value = (Array.isArray(first) ? first[0] : first)
               || e.response?.data?.message
               || t('ui.schoolBranding.failedToSave')
  } finally {
    saving.value = false
  }
}

async function removeLogo() {
  // A file picked but not yet saved is only discarded; the stored logo stays.
  if (logoFile.value) {
    logoFile.value      = null
    logoLoadError.value = false
    logoPreview.value   = savedLogo.value
    fileInputKey.value++
    return
  }
  removing.value = true
  error.value    = ''
  try {
    const params = auth.isSuperAdmin && selectedSchoolId.value
      ? { school_id: selectedSchoolId.value }
      : {}
    await api.delete(`${brandingUrl.value}/logo`, { params })
    savedLogo.value     = null
    logoPreview.value   = null
    logoFile.value      = null
    logoLoadError.value = false

    const deletedId = auth.isSuperAdmin && selectedSchoolId.value
      ? Number(selectedSchoolId.value)
      : schoolStore.activeSchoolId
    if (!deletedId || deletedId === schoolStore.activeSchoolId) {
      branding.applyFromSchool({ app_name: null, app_tagline: null, logo_url: null })
    }
  } catch (e) {
    error.value = e.response?.data?.message || t('ui.schoolBranding.failedToRemoveLogo')
  } finally {
    removing.value = false
  }
}

const dragging  = ref(false)
const fileInput = ref(null)

// The server validates type and size again; this only keeps a wrong drop out of the preview.
function setLogo(file) {
  if (!file || loadingBranding.value) return
  if (!/^image\/(png|jpeg|svg\+xml|webp)$/.test(file.type)) return
  logoFile.value      = file
  logoLoadError.value = false
  logoPreview.value   = URL.createObjectURL(file)
}
const onLogoChange = e => setLogo(e.target.files[0])
function onLogoDrop(e) {
  dragging.value = false
  setLogo(e.dataTransfer.files[0])
}
const hasLogo = computed(() => !!logoPreview.value && !logoLoadError.value)

const previewName    = computed(() => appName.value    || 'ShulePay')
const previewTagline = computed(() => appTagline.value || 'nexoryaTECH')
// The receipt preview follows the printed letterhead: empty lines are left out,
// and a motto replaces the tagline.
const previewLines = computed(() => {
  if (isSystemDefault.value) return []
  const l = lh.value
  const phones = [schoolPhone.value, l.phone_2, l.phone_3].filter(Boolean).join(' / ')
  return [
    l.address_line1, l.address_line2,
    [l.po_box, l.city_country].filter(Boolean).join(', '),
    phones, schoolEmail.value, l.website,
  ].filter(Boolean)
})

// Admission-number prefix mirrors SchoolLevel::admissionPrefix() on the backend.
const admissionPrefix = computed(() => (schoolLevel.value === 'secondary' ? 'SEC' : 'PRM'))
const currentYear = new Date().getFullYear()
// "System Default" has no school behind it, so the school record fields
// (phone, email, code, letterhead) have nowhere to be saved. Hide them rather
// than accept input that would be silently discarded.
const isSystemDefault = computed(() => auth.isSuperAdmin && !selectedSchoolId.value)

const codeChanged = computed(() =>
  !!schoolCodeOrig.value &&
  !!schoolCode.value &&
  schoolCode.value.toUpperCase() !== schoolCodeOrig.value.toUpperCase()
)
</script>

<template>
  <div class="container-fluid brd">

    <div v-if="success" class="alert alert-success py-2 small mb-3">✅ {{ success }}</div>
    <div v-if="error" class="alert alert-danger py-2 small mb-3">⚠️ {{ error }}</div>

    <!-- Superadmin: which school is being edited -->
    <div v-if="auth.isSuperAdmin" class="brd-bar">
      <span class="brd-tile">🏫</span>
      <label class="brd-bar-label" for="brd-school">{{ t('ui.schoolBranding.configureFor') }}</label>
      <select id="brd-school" v-model="selectedSchoolId" class="form-select brd-bar-select" :disabled="loadingSchools">
        <option :value="null">{{ t('ui.schoolBranding.systemDefaultAllSchools') }}</option>
        <option v-for="s in schools" :key="s.id" :value="s.id">{{ s.name }}</option>
      </select>
    </div>

    <div class="brd-grid">
      <div class="brd-main">
        <div v-if="loadingBranding" class="brd-loading">
          <div class="spinner-border text-success" role="status" />
          <span>{{ t('ui.schoolBranding.loadingConfiguration') }}</span>
        </div>

        <!-- Identity -->
        <section class="brd-card">
          <h2 class="brd-head"><span class="brd-tile">🎓</span>{{ t('ui.schoolBranding.identity') }}</h2>
          <div class="brd-identity">
            <div class="brd-logo">
              <button
                type="button" class="brd-drop" :class="{ 'is-over': dragging, 'has-logo': hasLogo }"
                :disabled="loadingBranding" @click="fileInput.click()"
                @dragover.prevent="dragging = true" @dragleave="dragging = false" @drop.prevent="onLogoDrop"
              >
                <img v-if="hasLogo" :src="logoPreview" :alt="t('ui.schoolBranding.currentLogo')" @error="logoLoadError = true" />
                <template v-else>
                  <span class="brd-drop-icon">⬆️</span>
                  <span>{{ t('ui.schoolBranding.dropLogo') }}</span>
                </template>
              </button>
              <input
                :key="fileInputKey" ref="fileInput" type="file" class="d-none"
                accept="image/png,image/jpeg,image/svg+xml,image/webp" @change="onLogoChange"
              />
              <button
                v-if="hasLogo" type="button" class="btn btn-sm btn-outline-danger"
                :disabled="removing || loadingBranding" @click="removeLogo"
              >
                <span v-if="removing" class="spinner-border spinner-border-sm me-1" />
                {{ removing ? t('ui.schoolBranding.removing') : t('ui.schoolBranding.removeLogo') }}
              </button>
            </div>

            <div class="brd-fields">
              <div>
                <label class="form-label">{{ t('ui.schoolBranding.appName') }} <span class="text-danger">*</span></label>
                <input v-model="appName" type="text" class="form-control" placeholder="ShulePay" maxlength="80" :disabled="loadingBranding" />
              </div>
              <div>
                <label class="form-label">{{ t('ui.schoolBranding.taglineDeveloperName') }}</label>
                <input v-model="appTagline" type="text" class="form-control" placeholder="nexoryaTECH" maxlength="80" :disabled="loadingBranding" />
              </div>
              <template v-if="!isSystemDefault">
                <div>
                  <label class="form-label">{{ t('regRequests.fieldCode') }}</label>
                  <input
                    v-model="schoolCode" type="text" class="form-control brd-code" :class="{ 'is-invalid': fieldErrors.code }"
                    placeholder="SHULE" maxlength="10" :disabled="loadingBranding || !schoolCodeOrig"
                  />
                  <div v-if="fieldErrors.code" class="invalid-feedback d-block">{{ fieldErrors.code[0] }}</div>
                </div>
                <div>
                  <label class="form-label">{{ t('schools.motto') }}</label>
                  <input v-model="lh.motto" type="text" class="form-control" placeholder="Education for Excellence" maxlength="120" :disabled="loadingBranding" />
                </div>
              </template>
            </div>
          </div>

          <!-- Changing the code only affects numbers issued from now on -->
          <div v-if="!isSystemDefault && codeChanged" class="alert alert-warning small py-2 px-3 mt-3 mb-0">
            <strong>{{ t('ui.schoolBranding.headsUp') }}</strong> {{ t('ui.schoolBranding.studentsAlreadyRegisteredKeepTheir') }}<code>{{ admissionPrefix }}/{{ schoolCodeOrig }}/…</code>{{ t('ui.schoolBranding.onlyNewRegistrationsWillUse') }} <code>{{ schoolCode.toUpperCase() }}</code>.
          </div>
        </section>

        <!-- "System Default" has no school record to attach contacts or an address to -->
        <template v-if="!isSystemDefault">
          <section class="brd-card">
            <h2 class="brd-head"><span class="brd-tile">📞</span>{{ t('ui.schoolBranding.contacts') }}</h2>
            <div class="brd-fields brd-fields--three">
              <div>
                <label class="form-label">{{ t('ui.schoolBranding.schoolPhone') }}</label>
                <input v-model="schoolPhone" type="tel" class="form-control" :class="{ 'is-invalid': fieldErrors.phone }" placeholder="+255 7xx xxx xxx" maxlength="20" :disabled="loadingBranding" />
                <div v-if="fieldErrors.phone" class="invalid-feedback d-block">{{ fieldErrors.phone[0] }}</div>
              </div>
              <div>
                <label class="form-label">{{ t('ui.schoolBranding.phone2') }}</label>
                <input v-model="lh.phone_2" type="tel" class="form-control" placeholder="+255 7xx xxx xxx" maxlength="30" :disabled="loadingBranding" />
              </div>
              <div>
                <label class="form-label">{{ t('ui.schoolBranding.phone3') }}</label>
                <input v-model="lh.phone_3" type="tel" class="form-control" placeholder="+255 7xx xxx xxx" maxlength="30" :disabled="loadingBranding" />
              </div>
            </div>
            <div class="brd-fields mt-3">
              <div>
                <label class="form-label">{{ t('ui.schoolBranding.schoolEmail') }}</label>
                <input v-model="schoolEmail" type="email" class="form-control" :class="{ 'is-invalid': fieldErrors.email }" placeholder="info@school.ac.tz" maxlength="255" :disabled="loadingBranding" />
                <div v-if="fieldErrors.email" class="invalid-feedback d-block">{{ fieldErrors.email[0] }}</div>
              </div>
              <div>
                <label class="form-label">{{ t('schools.website') }}</label>
                <input v-model="lh.website" type="text" class="form-control" placeholder="www.school.ac.tz" maxlength="120" :disabled="loadingBranding" />
              </div>
            </div>
          </section>

          <section class="brd-card">
            <h2 class="brd-head"><span class="brd-tile">📍</span>{{ t('ui.schoolBranding.address') }}</h2>
            <div class="brd-fields">
              <div>
                <label class="form-label">{{ t('ui.schoolBranding.addressLine1') }}</label>
                <input v-model="lh.address_line1" type="text" class="form-control" maxlength="80" :disabled="loadingBranding" />
              </div>
              <div>
                <label class="form-label">{{ t('ui.schoolBranding.addressLine2') }}</label>
                <input v-model="lh.address_line2" type="text" class="form-control" maxlength="80" :disabled="loadingBranding" />
              </div>
              <div>
                <label class="form-label">{{ t('ui.schoolBranding.pOBox') }}</label>
                <input v-model="lh.po_box" type="text" class="form-control" placeholder="P.O. Box" maxlength="60" :disabled="loadingBranding" />
              </div>
              <div>
                <label class="form-label">{{ t('ui.schoolBranding.cityCountry') }}</label>
                <input v-model="lh.city_country" type="text" class="form-control" maxlength="80" :disabled="loadingBranding" />
              </div>
            </div>
          </section>
        </template>

        <div class="brd-card brd-save">
          <button type="button" class="btn btn-success brd-save-btn" :disabled="saving || loadingBranding" @click="save">
            <span v-if="saving" class="spinner-border spinner-border-sm me-2" />
            {{ saving ? t('exams.marks.saving') : t('ui.schoolBranding.saveBranding') }}
          </button>
        </div>
      </div>

      <!-- Live preview -->
      <aside class="brd-side">
        <div class="brd-card brd-preview">
          <h2 class="brd-head"><span class="brd-tile">👁️</span>{{ t('ui.schoolBranding.livePreview') }}</h2>

          <div class="brd-header-mock">
            <span class="brd-mark">
              <img v-if="hasLogo" :src="logoPreview" :alt="t('schools.logo')" />
              <span v-else>🎓</span>
            </span>
            <div class="min-w-0">
              <div class="brd-name">{{ previewName }}</div>
              <div class="brd-tag">{{ previewTagline }}</div>
            </div>
          </div>

          <div class="brd-receipt">
            <img v-if="hasLogo" :src="logoPreview" alt="" class="brd-receipt-logo" />
            <div class="brd-receipt-name">{{ previewName }}</div>
            <div class="brd-tag">{{ (!isSystemDefault && lh.motto) || previewTagline }}</div>
            <div v-for="(line, i) in previewLines" :key="i" class="brd-receipt-line">{{ line }}</div>
            <hr />
            <div class="brd-receipt-no">{{ t('ui.schoolBranding.receipt0001') }}</div>
            <div class="brd-row"><span>{{ t('common.student') }}</span><span>J. Doe</span></div>
            <div class="brd-row"><span>{{ t('common.method') }}</span><span>{{ t('common.cash') }}</span></div>
            <div class="brd-row brd-total"><span>{{ t('common.amount') }}</span><span>TZS 50,000</span></div>
            <hr />
            <div class="brd-thanks">{{ t('ui.schoolBranding.thankYou') }}</div>
          </div>
        </div>
      </aside>
    </div>
  </div>
</template>

<style scoped>
.brd { max-width: 1320px; padding: 18px 24px; }
.brd-bar, .brd-card { background: var(--cui-body-bg, #fff); border: 1px solid var(--cui-border-color, #e6ebf1);
  border-radius: 16px; box-shadow: 0 4px 18px rgba(16, 42, 67, .06); }
.brd-bar { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; padding: 12px 18px; margin-bottom: 16px; }
.brd-bar-label { margin: 0; font-size: .74rem; font-weight: 700; letter-spacing: .07em; text-transform: uppercase;
  color: var(--cui-secondary-color, #6b7785); }
.brd-bar-select { max-width: 340px; }
.brd-grid { display: grid; grid-template-columns: minmax(0, 1fr); gap: 16px; align-items: start; }
@media (min-width: 992px) {
  .brd-grid { grid-template-columns: minmax(0, 1fr) 340px; }
  .brd-preview { position: sticky; top: 90px; }
}
.brd-main { position: relative; display: flex; flex-direction: column; gap: 16px; }
.brd-loading { position: absolute; inset: 0; z-index: 5; display: flex; flex-direction: column; align-items: center;
  justify-content: center; gap: 8px; border-radius: 16px; background: rgba(var(--cui-body-bg-rgb, 255, 255, 255), .75); }
.brd-card { padding: 20px 22px; }
.brd-head { display: flex; align-items: center; gap: 10px; margin: 0 0 16px; font-size: .95rem; font-weight: 700; }
.brd-tile { width: 34px; height: 34px; flex: 0 0 34px; display: inline-grid; place-items: center; border-radius: 10px;
  font-size: 1rem; background: rgba(0, 127, 62, .11); }
.brd-identity { display: flex; gap: 22px; flex-wrap: wrap; }
.brd-logo { display: flex; flex-direction: column; align-items: center; gap: 8px; }
.brd-drop { width: 148px; height: 148px; display: flex; flex-direction: column; align-items: center; justify-content: center;
  gap: 6px; padding: 10px; border-radius: 16px; border: 2px dashed var(--cui-border-color, #cbd5df);
  background: var(--cui-tertiary-bg, #f6f8fa); color: var(--cui-secondary-color, #6b7785); font-size: .8rem;
  transition: border-color .15s, background .15s; }
.brd-drop:hover:not(:disabled), .brd-drop.is-over { border-color: #007f3e; background: rgba(0, 127, 62, .07); }
.brd-drop.has-logo { border-style: solid; background: #fff; }
.brd-drop img { max-width: 100%; max-height: 100%; object-fit: contain; }
.brd-drop-icon { font-size: 1.6rem; }
.brd-fields { flex: 1 1 320px; display: grid; gap: 14px; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); align-content: start; }
.brd-fields--three { grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); }
.brd :deep(.form-label) { margin-bottom: 5px; font-size: .82rem; font-weight: 600; }
.brd .form-control { border-radius: 10px; padding: .55rem .8rem; }
.brd .form-control:focus { border-color: #007f3e; box-shadow: 0 0 0 .2rem rgba(0, 127, 62, .14); }
.brd-code { text-transform: uppercase; letter-spacing: 1px; font-weight: 700; }
/* stays above the fixed page footer */
.brd-save { position: sticky; bottom: 68px; z-index: 4; display: flex; justify-content: flex-end; padding: 12px 16px; }
.brd-save-btn { min-width: 190px; padding: .65rem 1.6rem; border-radius: 12px; font-weight: 700; color: #fff;
  box-shadow: 0 6px 16px rgba(0, 127, 62, .28); }

/* preview */
.min-w-0 { min-width: 0; }
.brd-header-mock { display: flex; align-items: center; gap: 12px; padding: 12px; margin-bottom: 14px; border-radius: 12px;
  border: 1px solid var(--cui-border-color, #e6ebf1); }
.brd-mark { width: 46px; height: 46px; flex: 0 0 46px; display: grid; place-items: center; overflow: hidden;
  border-radius: 50%; border: 2px solid #007f3e; background: #fff; }
.brd-mark img { width: 100%; height: 100%; object-fit: contain; }
.brd-name { font-weight: 800; color: #007f3e; line-height: 1.2; overflow-wrap: anywhere; }
.brd-tag { font-size: .62rem; font-weight: 700; letter-spacing: 1px; text-transform: uppercase; color: #003082; overflow-wrap: anywhere; }
/* paper stays white in dark mode */
.brd-receipt { padding: 18px 16px; text-align: center; font-family: ui-monospace, Consolas, monospace; font-size: .72rem;
  color: #223; background: #fff; border: 1px solid #e3e8ee; border-radius: 12px; box-shadow: 0 6px 16px rgba(16, 42, 67, .09); }
.brd-receipt hr { margin: 10px 0; border: 0; border-top: 1px dashed #9aa5b1; opacity: 1; }
.brd-receipt-logo { width: 44px; height: 44px; object-fit: contain; margin-bottom: 6px; }
.brd-receipt-name { font-size: .86rem; font-weight: 800; color: #007f3e; overflow-wrap: anywhere; }
.brd-receipt-line { color: #52606d; overflow-wrap: anywhere; }
.brd-receipt-no { font-weight: 700; margin-bottom: 6px; }
.brd-row { display: flex; justify-content: space-between; gap: 10px; }
.brd-total { margin-top: 4px; font-weight: 800; font-size: .8rem; }
.brd-thanks { color: #6b7785; }
</style>
