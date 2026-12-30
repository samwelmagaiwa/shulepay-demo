<script setup>
import { computed } from 'vue'
import { useNotify } from '@/composables/useNotify'

const notify = useNotify()
const state = notify.state

const palette = computed(
  () =>
    ({
      success: { color: 'var(--cui-success, #2eb85c)', path: 'M5 13l4 4L19 7' },
      error: { color: 'var(--cui-danger, #e55353)', path: 'M6 6l12 12M18 6L6 18' },
      warning: { color: 'var(--cui-warning, #f9b115)', path: 'M12 7v6M12 16.5v.5' },
      info: { color: 'var(--cui-info, #39f)', path: 'M12 11v6M12 7.5v.5' },
    })[state.kind] || {},
)

// Clicking the backdrop or pressing Esc counts as "no" for a confirmation and
// simply closes a plain notice.
const onClose = () => (state.confirmMode ? notify.dismiss() : notify.accept())
</script>

<template>
  <CModal
    :visible="state.visible"
    alignment="center"
    size="sm"
    :backdrop="state.confirmMode ? 'static' : true"
    class="notify-modal"
    @close="onClose"
  >
    <CModalBody class="text-center px-4 pt-4 pb-3">
      <div class="notify-icon mx-auto mb-3" :style="{ '--tone': palette.color }" aria-hidden="true">
        <svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" stroke-width="2.6"
             stroke-linecap="round" stroke-linejoin="round">
          <path :d="palette.path" />
        </svg>
      </div>

      <h5 v-if="state.title" class="fw-bold mb-2">{{ state.title }}</h5>
      <p v-if="state.message" class="text-body-secondary mb-0 notify-message" role="status">{{ state.message }}</p>

      <ul v-if="state.items.length" class="notify-items text-start small mt-3 mb-0">
        <li v-for="item in state.items" :key="item">{{ item }}</li>
      </ul>
    </CModalBody>

    <CModalFooter class="border-0 justify-content-center gap-2 pt-0 pb-4">
      <template v-if="state.confirmMode">
        <CButton color="secondary" variant="outline" @click="notify.dismiss()">{{ state.cancelText }}</CButton>
        <CButton :color="state.danger ? 'danger' : 'primary'" @click="notify.accept()">{{ state.confirmText }}</CButton>
      </template>
      <CButton v-else color="primary" class="px-4" @click="notify.accept()">{{ state.confirmText }}</CButton>
    </CModalFooter>
  </CModal>
</template>

<style scoped>
.notify-icon {
  width: 64px;
  height: 64px;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  color: var(--tone);
  background: color-mix(in srgb, var(--tone) 14%, transparent);
  border: 2px solid color-mix(in srgb, var(--tone) 35%, transparent);
}
.notify-message {
  white-space: pre-line;
  word-break: break-word;
}
.notify-items {
  max-height: 200px;
  overflow-y: auto;
  padding: 0.6rem 0.9rem 0.6rem 1.9rem;
  border-radius: 0.5rem;
  background: var(--cui-tertiary-bg, #f3f4f7);
}
.notify-items li + li {
  margin-top: 0.25rem;
}
</style>
