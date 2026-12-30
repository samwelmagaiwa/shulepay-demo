<template>
  <CContainer fluid class="p-2 p-md-3">

    <!-- Stat cards -->
    <CRow class="g-3 mb-4">
      <CCol xs="6" md="3"><StatTile icon="👥" :value="stats.students ?? '—'" :label="t('dashboard.myStudents')" tone="#2563eb" /></CCol>
      <CCol xs="6" md="3"><StatTile icon="✅" :value="stats.presentToday ?? '—'" :label="t('dashboard.presentToday')" tone="#198754" /></CCol>
      <CCol xs="6" md="3"><StatTile icon="❌" :value="stats.absentToday ?? '—'" :label="t('dashboard.absentToday')" tone="#dc3545" /></CCol>
      <CCol xs="6" md="3"><StatTile icon="📋" :value="(stats.attendanceRate ?? '—') + '%'" :label="t('dashboard.attendanceRate')" tone="#d97706" /></CCol>
    </CRow>

    <CRow class="g-3">
      <!-- Quick actions -->
      <CCol xs="12" md="4">
        <CCard class="h-100">
          <CCardHeader class="fw-semibold">⚡ {{ t('dashboard.quickActions') }}</CCardHeader>
          <CCardBody class="d-flex flex-column gap-2 p-3">
            <CButton color="primary" @click="$router.push('/mahudhurio')" class="w-100" style="min-height:44px;">
              📋 {{ t('nav.attendance') }}
            </CButton>
            <CButton color="outline-secondary" @click="$router.push('/arifa')" class="w-100" style="min-height:44px;">
              🔔 {{ t('nav.notifications') }}
            </CButton>
          </CCardBody>
        </CCard>
      </CCol>

      <!-- Today's attendance summary -->
      <CCol xs="12" md="8">
        <CCard class="h-100">
          <CCardHeader class="fw-semibold">📊 {{ t('dashboard.attendanceSummary') }}</CCardHeader>
          <CCardBody class="p-3">
            <div v-if="loadingAtt" class="text-center py-4"><CSpinner color="primary" /></div>
            <div v-else-if="!attendanceSummary.length" class="text-muted text-center py-4">
              {{ t('dashboard.noAttendanceToday') }}
            </div>
            <CTable v-else responsive hover small class="mb-0">
              <CTableHead class="table-light">
                <CTableRow>
                  <CTableHeaderCell>{{ t('common.class') }}</CTableHeaderCell>
                  <CTableHeaderCell class="text-center">{{ t('dashboard.present') }}</CTableHeaderCell>
                  <CTableHeaderCell class="text-center">{{ t('dashboard.absent') }}</CTableHeaderCell>
                  <CTableHeaderCell class="text-center">%</CTableHeaderCell>
                </CTableRow>
              </CTableHead>
              <CTableBody>
                <CTableRow v-for="row in attendanceSummary" :key="row.class_id">
                  <CTableDataCell class="fw-semibold class-cell">{{ row.class_name }}</CTableDataCell>
                  <CTableDataCell class="text-center text-success">{{ row.present }}</CTableDataCell>
                  <CTableDataCell class="text-center text-danger">{{ row.absent }}</CTableDataCell>
                  <CTableDataCell class="text-center">
                    <CBadge :color="row.rate >= 80 ? 'success' : row.rate >= 60 ? 'warning' : 'danger'">
                      {{ row.rate }}%
                    </CBadge>
                  </CTableDataCell>
                </CTableRow>
              </CTableBody>
            </CTable>
          </CCardBody>
        </CCard>
      </CCol>
    </CRow>
  </CContainer>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import api from '@/services/api'
import StatTile from '@/components/dashboard/StatTile.vue'

const { t } = useI18n()
const auth = useAuthStore()

const stats = ref({ students: null, presentToday: null, absentToday: null, attendanceRate: null })
const attendanceSummary = ref([])
const loadingAtt = ref(true)

onMounted(async () => {
  try {
    const { data } = await api.get('/attendance/summary', { params: { date: new Date().toISOString().slice(0, 10) } })
    const rows = Array.isArray(data) ? data : (data.data || [])
    attendanceSummary.value = rows.map(r => ({
      class_id:   r.school_class_id || r.class_id,
      class_name: r.class_name || r.school_class?.name || '—',
      present:    r.present_count ?? r.present ?? 0,
      absent:     r.absent_count  ?? r.absent  ?? 0,
      rate:       r.attendance_rate ?? (r.present_count && r.total ? Math.round(r.present_count / r.total * 100) : 0),
    }))
    const totals = attendanceSummary.value.reduce((a, r) => { a.p += r.present; a.ab += r.absent; return a }, { p: 0, ab: 0 })
    const total = totals.p + totals.ab
    stats.value = {
      students:      total,
      presentToday:  totals.p,
      absentToday:   totals.ab,
      attendanceRate: total ? Math.round(totals.p / total * 100) : 0,
    }
  } catch { /* no data yet */ } finally {
    loadingAtt.value = false
  }
})
</script>

<style scoped>
/* Keep long class names readable; the table scrolls sideways inside its card
   rather than squeezing this column on a phone. */
.class-cell { min-width: 9rem; }
</style>
