<template>
  <component :is="dashboardComponent" v-if="dashboardComponent" />
  <div v-else class="d-flex justify-content-center align-items-center" style="min-height: 200px">
    <CSpinner color="primary" />
  </div>
</template>

<script setup>
import { computed, defineAsyncComponent } from 'vue'
import { useAuthStore } from '@/stores/auth'
import { CSpinner } from '@coreui/vue'

const auth = useAuthStore()

const TEACHER_ROLES = ['teacher_pri', 'teacher_sec', 'head_teacher']
const ACADEMIC_ROLES = ['headmaster', 'academic_pri', 'academic_sec']

const dashboardComponent = computed(() => {
  const role = auth.role
  if (!role) return null // still loading from fetchMe
  // A subject teacher's home is their own classes; the dashboards show school-wide figures.
  if (role === 'teacher') return defineAsyncComponent(() => import('../teaching/MyClassesView.vue'))
  if (TEACHER_ROLES.includes(role)) return defineAsyncComponent(() => import('./TeacherDashboard.vue'))
  if (ACADEMIC_ROLES.includes(role)) return defineAsyncComponent(() => import('./AcademicDashboard.vue'))
  if (role === 'parent') return defineAsyncComponent(() => import('./ParentDashboard.vue'))
  return defineAsyncComponent(() => import('./Dashboard.vue'))
})
</script>
