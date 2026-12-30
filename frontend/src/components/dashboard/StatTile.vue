<script setup>
/**
 * One headline figure on a dashboard: plain white card, a straight coloured bar on
 * the left edge, strong shadow. Sizes are fluid so the card reads well from a
 * 320px phone to a wide desktop without per-breakpoint overrides.
 */
defineProps({
  icon: { type: String, default: '' },
  value: { type: [String, Number], default: '—' },
  label: { type: String, required: true },
  tone: { type: String, default: '#2563eb' },
  /** Smaller figure, for long values such as money. */
  compact: { type: Boolean, default: false },
})
</script>

<template>
  <div class="stat-tile" :style="{ '--tone': tone }">
    <div v-if="icon" class="stat-icon" aria-hidden="true">{{ icon }}</div>
    <div class="stat-value" :class="{ compact }">{{ value }}</div>
    <div class="stat-label">{{ label }}</div>
  </div>
</template>

<style scoped>
.stat-tile {
  position: relative;
  overflow: hidden; /* clips the bar to the rounded corners, so it stays straight */
  height: 100%;
  padding: clamp(.75rem, 3vw, 1.25rem) clamp(.6rem, 2.5vw, 1rem);
  text-align: center;
  border-radius: 14px;
  border: 1px solid var(--cui-border-color, #e5e7eb);
  background: var(--cui-body-bg, #fff); /* --cui-card-bg only exists inside .card, so it cannot be used here */
  color: var(--cui-body-color, #1f2937);
  box-shadow: 0 18px 44px rgba(15, 23, 42, .30), 0 5px 12px rgba(15, 23, 42, .18);
}
.stat-tile::before {
  content: '';
  position: absolute;
  inset: 0 auto 0 0;
  width: 6px;
  background: var(--tone);
}
.stat-icon  { font-size: clamp(1.4rem, 6vw, 1.8rem); margin-bottom: .25rem; line-height: 1.2; }
.stat-value { font-size: clamp(1.25rem, 5.5vw, 1.6rem); font-weight: 800; line-height: 1.1; overflow-wrap: anywhere; }
.stat-value.compact { font-size: clamp(.95rem, 4.2vw, 1.05rem); }
.stat-label {
  margin-top: .25rem;
  font-size: clamp(.65rem, 2.6vw, .75rem);
  font-weight: 600;
  text-transform: uppercase;
  letter-spacing: .03em;
  color: var(--cui-secondary-color, #6b7280);
  overflow-wrap: anywhere;
}
:global([data-coreui-theme='dark']) .stat-tile { background: #2a3140; }
</style>
