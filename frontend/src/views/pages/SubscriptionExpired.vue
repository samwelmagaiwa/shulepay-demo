<script setup>
import { computed, ref, onMounted } from 'vue'
import api from '@/services/api'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'

const { t } = useI18n()

const route = useRoute()
const code = computed(() => route.query.code || 'EXPIRED')
const visible = ref(false)

// The contact details the superadmin keeps in Platform Settings. Public, because this page is
// shown to people who are blocked and cannot log in.
const contact = ref({ name: '', phone: null, email: null })
const digits = computed(() => (contact.value.phone || '').replace(/\D/g, ''))
// A local number (0712...) becomes international for WhatsApp.
const waNumber = computed(() => digits.value.startsWith('0') ? '255' + digits.value.slice(1) : digits.value)

onMounted(async () => {
  setTimeout(() => { visible.value = true }, 50)
  try { contact.value = (await api.get('/platform/contact')).data } catch { /* the page still works without it */ }
})

const configs = {
  TRIAL_EXPIRED: {
    title: t('ui.subscriptionExpired.trialHasEnded2'),
    subtitle: t('expiredPage.TRIAL_EXPIRED.badge'),
    body: t('expiredPage.TRIAL_EXPIRED.body'),
    accentColor: '#007f3e',
    glowColor: 'rgba(0,127,62,0.10)',
    badgeColor: 'rgba(245,158,11,0.14)',
    badgeBorder: 'rgba(245,158,11,0.40)',
    badgeText: '#b45309',
    svgIcon: `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
      <circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>
    </svg>`,
  },
  EXPIRED: {
    title: t('ui.subscriptionExpired.subscriptionHasEnded2'),
    subtitle: t('expiredPage.EXPIRED.badge'),
    body: t('expiredPage.EXPIRED.body'),
    accentColor: '#007f3e',
    glowColor: 'rgba(0,127,62,0.10)',
    badgeColor: 'rgba(245,158,11,0.14)',
    badgeBorder: 'rgba(245,158,11,0.40)',
    badgeText: '#b45309',
    svgIcon: `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
      <rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>
    </svg>`,
  },
  GRACE_EXPIRED: {
    title: t('ui.subscriptionExpired.gracePeriodHasEnded2'),
    subtitle: t('expiredPage.GRACE_EXPIRED.badge'),
    body: t('expiredPage.GRACE_EXPIRED.body'),
    accentColor: '#007f3e',
    glowColor: 'rgba(0,127,62,0.10)',
    badgeColor: 'rgba(245,158,11,0.14)',
    badgeBorder: 'rgba(245,158,11,0.40)',
    badgeText: '#b45309',
    svgIcon: `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
      <path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>
    </svg>`,
  },
  SUSPENDED: {
    title: t('ui.subscriptionExpired.accountSuspended'),
    subtitle: t('expiredPage.SUSPENDED.badge'),
    body: t('expiredPage.SUSPENDED.body'),
    accentColor: '#007f3e',
    glowColor: 'rgba(0,127,62,0.10)',
    badgeColor: 'rgba(245,158,11,0.14)',
    badgeBorder: 'rgba(245,158,11,0.40)',
    badgeText: '#b45309',
    svgIcon: `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
      <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0110 0v4"/>
    </svg>`,
  },
  NO_SUBSCRIPTION: {
    title: t('ui.subscriptionExpired.noSubscription2'),
    subtitle: t('expiredPage.NO_SUBSCRIPTION.badge'),
    body: t('expiredPage.NO_SUBSCRIPTION.body'),
    accentColor: '#007f3e',
    glowColor: 'rgba(0,127,62,0.10)',
    badgeColor: 'rgba(0,127,62,0.10)',
    badgeBorder: 'rgba(0,127,62,0.30)',
    badgeText: '#007f3e',
    svgIcon: `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
      <path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/>
    </svg>`,
  },
}

const info = computed(() => configs[code.value] || configs.EXPIRED)

function isOwner() {
  try { return JSON.parse(localStorage.getItem('shulepay_user') || 'null')?.role === 'admin' } catch { return false }
}
const owner = isOwner()
const canSign = computed(() => owner && ['TRIAL_EXPIRED', 'EXPIRED', 'GRACE_EXPIRED'].includes(code.value))

function isSuperAdmin() {
  try { return JSON.parse(localStorage.getItem('shulepay_user') || 'null')?.role === 'superadmin' } catch { return false }
}
const superAdmin = isSuperAdmin()

function logout() {
  localStorage.removeItem('shulepay_user')
  window.location.href = '/login'
}

function goToAdmin() {
  // Navigate back to the central superadmin domain
  const host = window.location.hostname
  const parts = host.split('.')
  // Strip school subdomain to get base domain, then go to superadmin
  const baseDomain = parts.length >= 3 ? parts.slice(1).join('.') : host
  window.location.href = `${window.location.protocol}//${baseDomain}/superadmin/subscriptions`
}
</script>

<template>
  <div class="wall-root">
    <!-- Plain brand background -->
    <div class="bg-layer">
      <svg viewBox="0 0 1440 900" preserveAspectRatio="xMidYMid slice" xmlns="http://www.w3.org/2000/svg">
        <defs>
          <linearGradient id="wsky" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0%" stop-color="#080c14"/>
            <stop offset="100%" stop-color="#0d1929"/>
          </linearGradient>
          <radialGradient id="wglow" cx="50%" cy="40%" r="55%">
            <stop offset="0%" :stop-color="info.accentColor" stop-opacity="0.08"/>
            <stop offset="100%" stop-color="transparent" stop-opacity="0"/>
          </radialGradient>
        </defs>
        <rect width="1440" height="900" fill="url(#wsky)"/>
        <rect width="1440" height="900" fill="url(#wglow)"/>
        <!-- Grid lines -->
        <line x1="0" y1="180" x2="1440" y2="180" stroke="white" stroke-opacity="0.02" stroke-width="1"/>
        <line x1="0" y1="360" x2="1440" y2="360" stroke="white" stroke-opacity="0.02" stroke-width="1"/>
        <line x1="0" y1="540" x2="1440" y2="540" stroke="white" stroke-opacity="0.02" stroke-width="1"/>
        <line x1="0" y1="720" x2="1440" y2="720" stroke="white" stroke-opacity="0.02" stroke-width="1"/>
        <line x1="240" y1="0" x2="240" y2="900" stroke="white" stroke-opacity="0.02" stroke-width="1"/>
        <line x1="480" y1="0" x2="480" y2="900" stroke="white" stroke-opacity="0.02" stroke-width="1"/>
        <line x1="720" y1="0" x2="720" y2="900" stroke="white" stroke-opacity="0.02" stroke-width="1"/>
        <line x1="960" y1="0" x2="960" y2="900" stroke="white" stroke-opacity="0.02" stroke-width="1"/>
        <line x1="1200" y1="0" x2="1200" y2="900" stroke="white" stroke-opacity="0.02" stroke-width="1"/>
        <!-- Scattered stars -->
        <circle cx="100" cy="80" r="1.5" fill="white" opacity="0.4"/>
        <circle cx="320" cy="50" r="1" fill="white" opacity="0.3"/>
        <circle cx="580" cy="120" r="1.5" fill="white" opacity="0.5"/>
        <circle cx="870" cy="40" r="1" fill="white" opacity="0.3"/>
        <circle cx="1100" cy="90" r="1.5" fill="white" opacity="0.4"/>
        <circle cx="1380" cy="60" r="1" fill="white" opacity="0.3"/>
        <circle cx="200" cy="200" r="1" fill="white" opacity="0.2"/>
        <circle cx="1250" cy="150" r="1" fill="white" opacity="0.2"/>
        <circle cx="720" cy="60" r="2" fill="white" opacity="0.3"/>
      </svg>
    </div>
    <div class="bg-overlay"/>

    <!-- Card -->
    <transition name="slide-up">
      <div v-if="visible" class="card-wrapper">
        <div class="glass-card" :style="{ '--accent': info.accentColor, '--glow': info.glowColor }">

          <!-- Top accent bar -->
          <div class="accent-bar"/>

          <!-- Icon circle -->
          <div class="icon-ring">
            <div class="icon-inner" v-html="info.svgIcon"/>
          </div>

          <!-- Badge -->
          <div class="status-badge" :style="{ background: info.badgeColor, border: `1px solid ${info.badgeBorder}`, color: info.badgeText }">
            {{ info.subtitle }}
          </div>

          <!-- Title & body -->
          <h1 class="card-title">{{ info.title }}</h1>
          <p class="card-body">{{ info.body }}</p>

          <!-- The school owner continues by choosing a package and signing the agreement -->
          <a v-if="canSign" href="/subscription/agreement" class="sign-cta">
            📝 {{ t('agreement.cta') }} <span aria-hidden="true">→</span>
          </a>

          <!-- Divider -->
          <div class="divider"/>

          <!-- Contact block -->
          <p class="contact-label">{{ $t('ui.trialBanner.contactUs') }}</p>
          <div class="contact-row">
            <a v-if="contact.phone" :href="'tel:+' + waNumber" class="contact-btn phone">
              <svg class="btn-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M22 16.92v3a2 2 0 01-2.18 2 19.79 19.79 0 01-8.63-3.07A19.5 19.5 0 013.09 9.81a19.79 19.79 0 01-3.07-8.67A2 2 0 012 .9h3a2 2 0 012 1.72c.127.96.361 1.903.7 2.81a2 2 0 01-.45 2.11L6.09 8.91a16 16 0 006 6l1.27-1.27a2 2 0 012.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0122 16.92z"/>
              </svg>
              {{ contact.phone }}
            </a>
            <a v-if="contact.phone" :href="'https://wa.me/' + waNumber" target="_blank" rel="noopener" class="contact-btn whatsapp">
              <svg class="btn-icon" viewBox="0 0 24 24" fill="currentColor">
                <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/>
                <path d="M11.948 0C5.354 0 0 5.354 0 11.948c0 2.083.543 4.037 1.49 5.733L.055 23.4a.5.5 0 00.613.613l5.719-1.435a11.895 11.895 0 005.561 1.37C18.542 23.948 24 18.594 24 12c0-6.594-5.354-12-12.052-12zm0 21.948a9.9 9.9 0 01-5.078-1.397l-.363-.216-3.765.944.96-3.765-.235-.375A9.9 9.9 0 012 11.948C2 6.457 6.457 2 11.948 2 17.543 2 22 6.457 22 12c0 5.493-4.457 9.948-10.052 9.948z"/>
              </svg>
              WhatsApp
            </a>
            <a v-if="contact.email" :href="'mailto:' + contact.email" class="contact-btn mail">
              <svg class="btn-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 7l-10 6L2 7"/>
              </svg>
              {{ contact.email }}
            </a>
          </div>

          <!-- Data safety note -->
          <div class="safety-note">
            <svg class="safety-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
            </svg>
            {{ $t('ui.subscriptionExpired.yourDataIsSafeIt') }}
          </div>

          <!-- Superadmin: go back to admin panel instead of being stuck -->
          <div v-if="superAdmin" style="display:flex;flex-direction:column;gap:0.75rem;margin-bottom:1.5rem;">
            <button class="admin-btn" @click="goToAdmin">
              <svg class="btn-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M15 19l-7-7 7-7"/>
              </svg>
              {{ $t('ui.subscriptionExpired.backToSubscriptionManagement') }}
            </button>
            <button class="logout-btn" @click="logout">
              <svg class="btn-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>
              </svg>
              {{ $t('ui.subscriptionExpired.logOut') }}
            </button>
          </div>

          <!-- Regular user: logout only -->
          <button v-else class="logout-btn" @click="logout">
            <svg class="btn-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>
            </svg>
            {{ $t('ui.subscriptionExpired.logOut') }}
          </button>

          <!-- Footer -->
          <p class="card-footer">&copy; {{ new Date().getFullYear() }} ShulePay — nexoryaTECH</p>
        </div>
      </div>
    </transition>
  </div>
</template>

<style scoped>
.sign-cta { display: flex; align-items: center; justify-content: center; gap: .6rem; margin: 1.2rem 1.5rem .2rem; padding: .95rem 1.2rem; border-radius: 14px; background: linear-gradient(135deg, #007f3e, #00a651); color: #fff; font-weight: 700; text-decoration: none; box-shadow: 0 8px 22px rgba(0,127,62,.3); transition: transform .12s; }
.sign-cta:hover { transform: translateY(-2px); color: #fff; }
.wall-root { min-height: 100vh; min-height: 100dvh; display: flex; align-items: center; justify-content: center; position: relative; overflow-x: hidden; background: #f0f2f7; padding: 1rem; box-sizing: border-box; }

/* The old dark artwork is not used: the page follows the app's light look. */
.bg-layer, .bg-overlay { display: none; }

.card-wrapper { position: relative; z-index: 10; width: 100%; max-width: 640px; margin: auto; }
.glass-card { background: #fff; border-radius: 20px; border: 1px solid #e5e7eb; padding: 0 0 1.1rem; box-shadow: 0 12px 36px rgba(17,24,39,.10); text-align: center; overflow: hidden; }

.accent-bar { height: 5px; background: linear-gradient(90deg, #007f3e, #00a651); margin-bottom: 1.1rem; }

.icon-ring { width: 64px; height: 64px; border-radius: 50%; background: var(--glow); border: 1.5px solid rgba(0,127,62,.25); display: flex; align-items: center; justify-content: center; margin: 0 auto .8rem; }
.icon-inner { color: var(--accent); width: 30px; height: 30px; display: flex; align-items: center; justify-content: center; }
.icon-inner :deep(svg) { width: 30px; height: 30px; }

.status-badge { display: inline-block; font-size: 0.72rem; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; padding: 0.35rem 0.9rem; border-radius: 999px; margin-bottom: .7rem; }

.card-title { font-size: 1.5rem; font-weight: 800; color: #111827; margin: 0 1.5rem .5rem; line-height: 1.2; }
.card-body { font-size: 0.9rem; color: #4b5563; line-height: 1.5; margin: 0 2rem 1rem; }

.divider { height: 1px; background: #e5e7eb; margin: 0 2rem .9rem; }

.contact-label { font-size: 0.7rem; font-weight: 700; letter-spacing: 0.1em; color: #6b7280; margin: 0 0 .6rem; }
.contact-row { display: flex; gap: .5rem; justify-content: center; flex-wrap: wrap; margin: 0 1.5rem 1rem; }
.contact-btn { display: inline-flex; align-items: center; gap: 0.5rem; padding: .55rem 1rem; border-radius: 12px; font-size: 0.85rem; font-weight: 600; text-decoration: none; transition: transform 0.15s, box-shadow 0.15s, background 0.15s; border: 1px solid transparent; }
.contact-btn:hover { transform: translateY(-2px); }
.contact-btn.phone { background: #007f3e; color: #fff; box-shadow: 0 6px 16px rgba(0,127,62,.25); }
.contact-btn.phone:hover { background: #006a34; color: #fff; }
.contact-btn.whatsapp { background: #f0fdf4; border-color: #86efac; color: #15803d; }
.contact-btn.whatsapp:hover { background: #dcfce7; }
.contact-btn.mail { background: #fff; border-color: #d1d5db; color: #374151; }
.contact-btn.mail:hover { border-color: #007f3e; color: #007f3e; }
.btn-icon { width: 16px; height: 16px; flex-shrink: 0; }

.safety-note { display: inline-flex; align-items: center; gap: 0.45rem; font-size: 0.78rem; color: #166534; margin: 0 1.5rem 1rem; line-height: 1.4; background: #f0fdf4; border-radius: 10px; padding: 0.6rem 1rem; border: 1px solid #bbf7d0; }
.safety-icon { width: 14px; height: 14px; flex-shrink: 0; color: #16a34a; }

.admin-btn { display: inline-flex; align-items: center; gap: 0.5rem; padding: 0.65rem 1.5rem; border-radius: 10px; border: 1px solid #007f3e; background: #f0fdf4; color: #007f3e; font-size: 0.9rem; font-weight: 600; cursor: pointer; transition: background 0.2s; width: 100%; justify-content: center; }
.admin-btn:hover { background: #dcfce7; }

.logout-btn { display: inline-flex; align-items: center; gap: 0.5rem; background: #fff; border: 1px solid #d1d5db; color: #4b5563; padding: .5rem 1.4rem; border-radius: 12px; font-size: 0.85rem; font-weight: 600; cursor: pointer; transition: border-color 0.2s, color 0.2s, background 0.2s; margin-bottom: .8rem; }
.logout-btn:hover { border-color: #ef4444; color: #dc2626; background: #fef2f2; }

.card-footer { font-size: 0.72rem; color: #9ca3af; margin: 0; }

.slide-up-enter-active { transition: all 0.5s cubic-bezier(0.16, 1, 0.3, 1); }
.slide-up-enter-from  { opacity: 0; transform: translateY(24px); }

@media (max-height: 760px) {
  .accent-bar { margin-bottom: .7rem; }
  .icon-ring { width: 48px; height: 48px; margin-bottom: .5rem; }
  .icon-inner, .icon-inner :deep(svg) { width: 24px; height: 24px; }
  .card-body { line-height: 1.4; margin-bottom: .7rem; }
  .divider { margin-bottom: .6rem; }
}

@media (max-width: 520px) {
  .card-title { font-size: 1.35rem; }
  .card-body { margin: 0 1.2rem .8rem; }
  .contact-row { margin: 0 1rem .8rem; }
  .contact-btn { padding: .5rem .8rem; font-size: .8rem; }
}
</style>
