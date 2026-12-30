<script setup>
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useExamsStore } from '@/stores/exams'
import { useNotify } from '@/composables/useNotify'
import ReportCardView from '@/components/exams/ReportCardView.vue'

const props = defineProps({
  visible: { type: Boolean, default: false },
  /** { id, name } of the child whose published results are shown. */
  child: { type: Object, default: null },
})
const emit = defineEmits(['close'])

const { t } = useI18n()
const store = useExamsStore()
const notify = useNotify()

const exams = ref([])
const tab = ref('results')
const progress = ref(null)
const card = ref(null)
const activeExamId = ref(null)
const loading = ref(false)
const downloading = ref(false)

async function loadList() {
  card.value = null
  exams.value = []
  progress.value = null
  tab.value = 'results'
  loading.value = true
  try {
    exams.value = (await store.parentExams(props.child.id)).data
  } catch (e) {
    emit('close')
    await notify.fromError(e)
  } finally {
    loading.value = false
  }
}

async function loadProgress() {
  if (progress.value) return
  const childId = props.child.id
  loading.value = true
  try {
    const data = (await store.parentProgress(childId)).data
    // The modal may have been reopened for another child while this was loading.
    if (props.child?.id === childId) progress.value = data
  } catch (e) {
    tab.value = 'results'
    await notify.fromError(e)
  } finally {
    loading.value = false
  }
}

function showTab(name) {
  tab.value = name
  if (name === 'progress') loadProgress()
}

// 82.50 -> "82.5", null -> em dash.
const fmt = (n) => (n === null || n === undefined ? '—' : Number(Number(n).toFixed(2)))
const signed = (n) => (n > 0 ? `+${fmt(n)}` : String(fmt(n)))
const trendIcon = { up: '▲', down: '▼', steady: '●' }
const trendColor = { up: 'success', down: 'danger', steady: 'secondary' }

async function openCard(exam) {
  loading.value = true
  try {
    card.value = (await store.parentReportCard(exam.id, props.child.id)).data
    activeExamId.value = exam.id
  } catch (e) {
    await notify.fromError(e)
  } finally {
    loading.value = false
  }
}

async function download() {
  downloading.value = true
  try {
    await store.downloadPdf(
      `/parent/exam-results/${activeExamId.value}/pdf`,
      { student_id: props.child.id },
      'Report-Card.pdf',
    )
  } catch (e) {
    await notify.fromError(e)
  } finally {
    downloading.value = false
  }
}

watch(() => props.visible, (open) => { if (open && props.child) loadList() })
</script>

<template>
  <CModal :visible="visible" size="lg" alignment="center" scrollable @close="emit('close')">
    <CModalHeader>
      <CModalTitle>🎓 {{ t('exams.parent.title') }} — {{ child?.name }}</CModalTitle>
    </CModalHeader>
    <CModalBody>
      <CNav v-if="!card" variant="tabs" class="mb-3">
        <CNavItem>
          <CNavLink :active="tab === 'results'" style="cursor:pointer;" @click="showTab('results')">{{ t('exams.parent.tabResults') }}</CNavLink>
        </CNavItem>
        <CNavItem>
          <CNavLink :active="tab === 'progress'" style="cursor:pointer;" @click="showTab('progress')">{{ t('exams.parent.tabProgress') }}</CNavLink>
        </CNavItem>
      </CNav>

      <div v-if="loading" class="text-center py-5"><CSpinner color="primary" /></div>

      <template v-else-if="tab === 'progress' && !card">
        <div v-if="!progress?.exams.length" class="text-center text-body-secondary py-5">{{ t('exams.parent.none') }}</div>
        <CTable v-else small responsive hover class="align-middle progress-table">
          <CTableHead>
            <CTableRow>
              <CTableHeaderCell>{{ t('exams.parent.subject') }}</CTableHeaderCell>
              <CTableHeaderCell v-for="e in progress.exams" :key="e.id" class="text-center">
                <div>{{ e.name }}</div>
                <div class="small fw-normal text-body-secondary">{{ [e.term, e.academic_year].filter(Boolean).join(' · ') }}</div>
              </CTableHeaderCell>
              <CTableHeaderCell class="text-center">{{ t('exams.parent.change') }}</CTableHeaderCell>
            </CTableRow>
          </CTableHead>
          <CTableBody>
            <CTableRow v-for="s in progress.subjects" :key="s.subject_id">
              <CTableDataCell class="fw-semibold">{{ s.name }}</CTableDataCell>
              <CTableDataCell v-for="(c, i) in s.cells" :key="i" class="text-center">
                <span v-if="!c" class="text-body-secondary">—</span>
                <span v-else-if="c.absent" class="text-warning fst-italic">{{ t('exams.parent.absent') }}</span>
                <span v-else :class="c.passed ? 'text-success' : 'text-danger'">
                  <strong>{{ fmt(c.marks) }}</strong> <small>{{ c.grade }}</small>
                </span>
              </CTableDataCell>
              <CTableDataCell class="text-center text-nowrap">
                <template v-if="s.trend">
                  <span :class="`text-${trendColor[s.trend]} fw-semibold`">{{ trendIcon[s.trend] }} {{ signed(s.change) }}</span>
                  <CBadge v-if="s.recovered" color="success" class="ms-1">{{ t('exams.parent.recovered') }}</CBadge>
                </template>
                <span v-else class="text-body-secondary">—</span>
              </CTableDataCell>
            </CTableRow>
            <CTableRow class="table-light fw-bold">
              <CTableDataCell>{{ t('exams.parent.overall') }}</CTableDataCell>
              <CTableDataCell v-for="e in progress.exams" :key="e.id" class="text-center">{{ fmt(e.average) }} <small>{{ e.grade }}</small></CTableDataCell>
              <CTableDataCell class="text-center text-nowrap">
                <span v-if="progress.overall?.trend" :class="`text-${trendColor[progress.overall.trend]}`">
                  {{ trendIcon[progress.overall.trend] }} {{ signed(progress.overall.change) }}
                </span>
                <span v-else class="text-body-secondary">—</span>
              </CTableDataCell>
            </CTableRow>
          </CTableBody>
        </CTable>
      </template>

      <template v-else-if="card">
        <CButton color="link" class="p-0 mb-3" @click="card = null">‹ {{ t('exams.parent.back') }}</CButton>
        <ReportCardView :card="card" />
      </template>

      <div v-else-if="!exams.length" class="text-center text-body-secondary py-5">{{ t('exams.parent.none') }}</div>

      <CListGroup v-else>
        <CListGroupItem v-for="e in exams" :key="e.id" class="d-flex justify-content-between align-items-center gap-2">
          <div>
            <div class="fw-semibold">{{ e.name }}</div>
            <div class="small text-body-secondary">{{ [e.term, e.academic_year].filter(Boolean).join(' · ') }}</div>
          </div>
          <CBadge v-if="e.held" color="warning" :title="t('examx.parent.heldHint')">💰 {{ t('examx.parent.held') }}</CBadge>
          <CButton v-else size="sm" color="primary" variant="outline" @click="openCard(e)">{{ t('exams.parent.view') }}</CButton>
        </CListGroupItem>
      </CListGroup>
    </CModalBody>
    <CModalFooter>
      <CButton color="secondary" variant="outline" @click="emit('close')">{{ t('exams.notify.ok') }}</CButton>
      <CButton v-if="card" color="primary" :disabled="downloading" @click="download">
        <CSpinner v-if="downloading" size="sm" class="me-1" />📄 {{ t('exams.parent.download') }}
      </CButton>
    </CModalFooter>
  </CModal>
</template>
