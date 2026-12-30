<script setup>
import { onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { useNotificationsStore } from '@/stores/notifications'

const store = useNotificationsStore()
const router = useRouter()

// Where a notice leads: the page where the thing it talks about can be dealt with.
function targetFor(notif) {
  const d = notif.data || {}
  switch (notif.type) {
    case 'supplier_bill_pending':       return { path: '/wasambazaji', query: { tab: 'bills' } }
    case 'supplier_payment_pending':    return { path: '/wasambazaji', query: { tab: 'payments' } }
    case 'supplier_document_expiry':    return { path: '/wasambazaji', query: { tab: 'documents' } }
    case 'vehicle_document_expiry':     return { path: '/usafiri' }
    case 'absence_alert':               return { path: '/mahudhurio' }
    case 'exam_published':              return d.exam_id ? { path: `/mitihani/${d.exam_id}/matokeo` } : { path: '/mitihani' }
    case 'low_stock':                   return { path: '/inventory' }
    default:                           return null
  }
}

function formatTime(dateStr) {
  if (!dateStr) return ''
  const d = new Date(dateStr)
  return d.toLocaleString('sw-TZ', { dateStyle: 'medium', timeStyle: 'short' })
}

function notifIcon(type) {
  const icons = {
    absence_alert:  '🔔',
    low_stock:      '📦',
    payment:        '💰',
    general:        '📢',
  }
  return icons[type] || '🔔'
}

async function handleClickNotif(notif) {
  if (!notif.is_read) {
    await store.markRead(notif.id)
  }
  const target = targetFor(notif)
  if (target) router.push(target)
}

onMounted(async () => {
  await store.fetchNotifications()
})
</script>

<template>
  <CContainer class="py-3" style="max-width:800px;">
    <div class="d-flex align-items-center justify-content-between mb-3">
      <h4 class="mb-0 fw-bold">
        {{ $t('ui.arifaView.notifications') }}
        <CBadge v-if="store.unreadCount > 0" color="danger" class="ms-2">{{ store.unreadCount }}</CBadge>
      </h4>
      <CButton
        v-if="store.notifications.length > 0"
        color="secondary"
        variant="ghost"
        size="sm"
        @click="store.markAllRead"
      >
        {{ $t('ui.arifaView.markAllAsRead') }}
      </CButton>
    </div>

    <div v-if="store.loading" class="text-center py-5">
      <CSpinner />
    </div>

    <template v-else-if="store.notifications.length > 0">
      <CCard
        v-for="notif in store.notifications"
        :key="notif.id"
        class="mb-2 border-0 shadow-sm"
        :style="notif.is_read ? '' : 'background-color:#eff8ff; border-left:4px solid #0d6efd !important;'"
        style="cursor:pointer; transition:all .2s;"
        @click="handleClickNotif(notif)"
      >
        <CCardBody class="py-3 px-3">
          <div class="d-flex align-items-start gap-3">
            <div class="fs-3 flex-shrink-0">{{ notifIcon(notif.type) }}</div>
            <div class="flex-grow-1">
              <div class="fw-bold" :class="notif.is_read ? '' : 'text-primary'">{{ notif.title }}</div>
              <div class="text-muted mt-1">{{ notif.body }}</div>
              <div class="text-muted small mt-1">{{ formatTime(notif.created_at) }}</div>
            </div>
            <div v-if="!notif.is_read" class="flex-shrink-0">
              <span class="badge rounded-pill bg-primary">{{ $t('ui.arifaView.new') }}</span>
            </div>
          </div>
        </CCardBody>
      </CCard>
    </template>

    <div v-else class="text-center text-muted py-5">
      <div class="display-6 mb-2">🔔</div>
      <div>{{ $t('ui.arifaView.noNewNotifications') }}</div>
    </div>
  </CContainer>
</template>
