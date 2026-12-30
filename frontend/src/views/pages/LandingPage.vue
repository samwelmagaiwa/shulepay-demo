<template>
  <div class="lp">

    <!-- ── Navbar ──────────────────────────────────────────── -->
    <nav class="lp-nav">
      <div class="lp-wrap lp-nav-inner">
        <div class="lp-brand">
          <div class="lp-logo">SP</div>
          <span class="lp-brand-name">ShulePay</span>
        </div>
        <div class="lp-nav-links">
          <a href="#plans" class="lp-nav-link">{{ t('ui.landingPage.pricing') }}</a>
          <a href="#offer" class="lp-nav-link">{{ t('ui.landingPage.30DayOffer') }}</a>
          <button class="lp-btn-ghost" type="button" :title="locale === 'sw' ? 'English' : 'Kiswahili'" @click="toggleLang">{{ locale === 'sw' ? '🇬🇧 EN' : '🇹🇿 SW' }}</button>
          <router-link to="/login" class="lp-btn-ghost">{{ t('landing.login') }}</router-link>
          <button class="lp-btn-cta" @click="openRegister()">{{ t('landing.register') }}</button>
        </div>
        <button class="lp-burger" @click="mobileOpen = !mobileOpen">☰</button>
      </div>
      <div v-if="mobileOpen" class="lp-mobile-menu">
        <button class="lp-mobile-link" type="button" @click="toggleLang">{{ locale === 'sw' ? '🇬🇧 English' : '🇹🇿 Kiswahili' }}</button>
        <router-link to="/login" class="lp-mobile-link" @click="mobileOpen=false">{{ t('landing.login') }}</router-link>
        <button class="lp-btn-cta w-full" @click="openRegister(); mobileOpen=false">{{ t('landing.register') }}</button>
      </div>
    </nav>

    <!-- ── Hero ────────────────────────────────────────────── -->
    <section class="lp-hero">
      <!-- School scene background illustration -->
      <div class="lp-school-bg" aria-hidden="true">
        <!-- School building silhouette -->
        <svg class="lp-school-building" viewBox="0 0 900 340" xmlns="http://www.w3.org/2000/svg" preserveAspectRatio="xMidYMax meet">
          <!-- Main building -->
          <rect x="140" y="120" width="280" height="220" fill="rgba(30,58,138,0.25)" rx="4"/>
          <!-- Clock tower -->
          <rect x="225" y="60" width="110" height="80" fill="rgba(30,58,138,0.3)" rx="3"/>
          <rect x="255" y="30" width="50" height="40" fill="rgba(30,58,138,0.35)" rx="2"/>
          <!-- Clock face -->
          <circle cx="280" cy="90" r="18" fill="none" stroke="rgba(99,102,241,0.4)" stroke-width="2"/>
          <line x1="280" y1="78" x2="280" y2="90" stroke="rgba(99,102,241,0.5)" stroke-width="1.5"/>
          <line x1="280" y1="90" x2="290" y2="90" stroke="rgba(99,102,241,0.5)" stroke-width="1.5"/>
          <!-- Flag on top -->
          <line x1="280" y1="10" x2="280" y2="32" stroke="rgba(99,102,241,0.4)" stroke-width="2"/>
          <polygon points="280,10 300,18 280,26" fill="rgba(99,102,241,0.4)"/>
          <!-- Windows main building -->
          <rect x="160" y="140" width="40" height="35" fill="rgba(99,102,241,0.15)" rx="3" stroke="rgba(99,102,241,0.25)" stroke-width="1"/>
          <rect x="220" y="140" width="40" height="35" fill="rgba(99,102,241,0.15)" rx="3" stroke="rgba(99,102,241,0.25)" stroke-width="1"/>
          <rect x="300" y="140" width="40" height="35" fill="rgba(99,102,241,0.15)" rx="3" stroke="rgba(99,102,241,0.25)" stroke-width="1"/>
          <rect x="360" y="140" width="40" height="35" fill="rgba(99,102,241,0.15)" rx="3" stroke="rgba(99,102,241,0.25)" stroke-width="1"/>
          <rect x="160" y="195" width="40" height="35" fill="rgba(99,102,241,0.12)" rx="3" stroke="rgba(99,102,241,0.2)" stroke-width="1"/>
          <rect x="220" y="195" width="40" height="35" fill="rgba(99,102,241,0.12)" rx="3" stroke="rgba(99,102,241,0.2)" stroke-width="1"/>
          <rect x="300" y="195" width="40" height="35" fill="rgba(99,102,241,0.12)" rx="3" stroke="rgba(99,102,241,0.2)" stroke-width="1"/>
          <rect x="360" y="195" width="40" height="35" fill="rgba(99,102,241,0.12)" rx="3" stroke="rgba(99,102,241,0.2)" stroke-width="1"/>
          <!-- Door -->
          <rect x="255" y="270" width="50" height="70" fill="rgba(99,102,241,0.2)" rx="25 25 0 0" stroke="rgba(99,102,241,0.3)" stroke-width="1"/>
          <!-- Right wing -->
          <rect x="420" y="160" width="180" height="180" fill="rgba(30,58,138,0.18)" rx="3"/>
          <rect x="440" y="180" width="35" height="30" fill="rgba(99,102,241,0.1)" rx="2" stroke="rgba(99,102,241,0.2)" stroke-width="1"/>
          <rect x="490" y="180" width="35" height="30" fill="rgba(99,102,241,0.1)" rx="2" stroke="rgba(99,102,241,0.2)" stroke-width="1"/>
          <rect x="540" y="180" width="35" height="30" fill="rgba(99,102,241,0.1)" rx="2" stroke="rgba(99,102,241,0.2)" stroke-width="1"/>
          <rect x="440" y="225" width="35" height="30" fill="rgba(99,102,241,0.08)" rx="2" stroke="rgba(99,102,241,0.18)" stroke-width="1"/>
          <rect x="490" y="225" width="35" height="30" fill="rgba(99,102,241,0.08)" rx="2" stroke="rgba(99,102,241,0.18)" stroke-width="1"/>
          <rect x="540" y="225" width="35" height="30" fill="rgba(99,102,241,0.08)" rx="2" stroke="rgba(99,102,241,0.18)" stroke-width="1"/>
          <!-- Trees -->
          <ellipse cx="100" cy="240" rx="28" ry="50" fill="rgba(6,182,212,0.08)"/>
          <rect x="96" y="280" width="8" height="60" fill="rgba(6,182,212,0.1)"/>
          <ellipse cx="640" cy="230" rx="24" ry="44" fill="rgba(6,182,212,0.07)"/>
          <rect x="636" y="268" width="8" height="72" fill="rgba(6,182,212,0.08)"/>
          <ellipse cx="700" cy="240" rx="20" ry="38" fill="rgba(6,182,212,0.07)"/>
          <rect x="696" y="272" width="8" height="68" fill="rgba(6,182,212,0.08)"/>
          <!-- Ground line -->
          <line x1="0" y1="340" x2="900" y2="340" stroke="rgba(99,102,241,0.1)" stroke-width="1"/>
          <!-- Finance chart bar overlay (right side) -->
          <rect x="760" y="220" width="18" height="80" fill="rgba(99,102,241,0.12)" rx="3"/>
          <rect x="785" y="190" width="18" height="110" fill="rgba(6,182,212,0.12)" rx="3"/>
          <rect x="810" y="250" width="18" height="80" fill="rgba(168,85,247,0.12)" rx="3"/>
          <rect x="835" y="200" width="18" height="130" fill="rgba(99,102,241,0.1)" rx="3"/>
          <polyline points="769,220 794,190 819,250 844,200" fill="none" stroke="rgba(99,102,241,0.3)" stroke-width="1.5"/>
        </svg>
        <!-- Floating school icons -->
        <div class="lp-float lp-float--1">📚</div>
        <div class="lp-float lp-float--2">🎓</div>
        <div class="lp-float lp-float--3">✏️</div>
        <div class="lp-float lp-float--4">📊</div>
        <div class="lp-float lp-float--5">🧮</div>
        <div class="lp-float lp-float--6">💳</div>
      </div>

      <div class="lp-hero-glow lp-hero-glow--1"></div>
      <div class="lp-hero-glow lp-hero-glow--2"></div>
      <div class="lp-hero-glow lp-hero-glow--3"></div>
      <div class="lp-hero-inner">

        <!-- LEFT: headline + CTA -->
        <div class="lp-hero-left">
          <h1 class="lp-hero-title">
            {{ t('ui.landingPage.theSmarterWayTo') }} <span class="lp-hero-gradient">{{ t('ui.landingPage.manageYourSchool') }}</span>
          </h1>
          <div class="lp-hero-actions">
            <button class="lp-btn-hero" @click="openRegister()">{{ t('ui.landingPage.getStartedFree') }}</button>
            <a href="#plans" class="lp-btn-hero-ghost">{{ t('ui.landingPage.viewPricing') }}</a>
          </div>
        </div>

        <!-- RIGHT: stats -->
        <div class="lp-hero-center" ref="statsEl">
          <div class="lp-stat">
            <span class="lp-stat-num">{{ statVals[0] }}+</span>
            <span class="lp-stat-label">{{ t('nav.schools') }}</span>
          </div>
          <div class="lp-stat-div"></div>
          <div class="lp-stat">
            <span class="lp-stat-num">{{ statVals[1] }}</span>
            <span class="lp-stat-label">{{ t('ui.landingPage.dayFreeTrial') }}</span>
          </div>
          <div class="lp-stat-div"></div>
          <div class="lp-stat">
            <span class="lp-stat-num">{{ statVals[2] }}</span>
            <span class="lp-stat-label">{{ t('ui.landingPage.plans') }}</span>
          </div>
        </div>

      </div>

      <!-- Full-width animated marquee ticker -->
      <div class="lp-marquee lp-marquee--full">
        <div class="lp-marquee-track">
          <!-- Set 1 -->
          <div v-for="f in featureStrip" :key="'a-' + f.icon" class="lp-hero-feat">
            <span>{{ f.icon }}</span><span>{{ f.name }}</span>
          </div>
          <!-- Set 2 (duplicate for seamless loop) -->
          <div v-for="f in featureStrip" :key="'b-' + f.icon" class="lp-hero-feat" aria-hidden="true">
            <span>{{ f.icon }}</span><span>{{ f.name }}</span>
          </div>
        </div>
      </div>
    </section>

    <!-- ── Plans ───────────────────────────────────────────── -->
    <section id="plans" class="lp-section">
      <div class="lp-wrap">
        <div class="lp-section-head">
          <div class="lp-section-tag">{{ t('ui.landingPage.pricing') }}</div>
          <h2 class="lp-section-title">{{ t('ui.landingPage.30DayFree') }}</h2>
          <div class="lp-period">
            <span class="lp-period-label">{{ t('landing.billingPeriod') }}</span>
            <div class="lp-period-seg" role="group" :aria-label="t('landing.billingPeriod')">
              <button
                v-for="m in PERIODS" :key="m" type="button"
                :class="{ on: period === m }" :aria-pressed="period === m"
                @click="period = m"
              >{{ periodLabel(m) }}</button>
            </div>
          </div>
          <p class="lp-section-sub">{{ t('landing.pricingSubtitle') }}</p>
        </div>

        <div v-if="tiersLoading" class="lp-loading">
          <div class="lp-spinner"></div>
          <span>{{ t('common.loading') }}</span>
        </div>

        <div v-else class="lp-plans">
          <div
            v-for="plan in plans"
            :key="plan.key"
            :class="['lp-plan', `lp-plan--${plan.key}`, plan.featured ? 'lp-plan--featured' : '']"
          >
            <!-- Popular ribbon -->
            <div v-if="plan.featured" class="lp-plan-ribbon">{{ t('landing.popular') }}</div>

            <div class="lp-plan-inner">
            <!-- Colored header with wave bottom -->
            <div :class="['lp-plan-header', `lp-plan-header--${plan.key}`]">
              <div class="lp-plan-icon">{{ plan.icon }}</div>
              <h3 class="lp-plan-name">{{ plan.key === 'enterprise' ? 'ENTERPRISE' : plan.key.toUpperCase() }}</h3>
              <p class="lp-plan-cycle">{{ periodUnit }}</p>
              <!-- Wave SVG -->
              <svg class="lp-wave" viewBox="0 0 400 36" xmlns="http://www.w3.org/2000/svg" preserveAspectRatio="none">
                <path d="M0,0 C60,36 140,36 200,18 C260,0 340,0 400,18 L400,36 L0,36 Z" fill="#fff"/>
              </svg>
            </div>

            <!-- White body -->
            <div class="lp-plan-body">

              <!-- Price display -->
              <div :class="['lp-price-display', `lp-price-display--${plan.key}`]">
                <template v-if="tiersByPlan[plan.key]">
                  <span class="lp-price-main">TZS {{ (tiersByPlan[plan.key].price_per_student * period).toLocaleString() }}</span>
                  <span class="lp-price-sub">{{ periodUnit }}</span>
                </template>
                <template v-else>
                  <span class="lp-price-main" style="font-size:18px">{{ t('ui.landingPage.contactUs') }}</span>
                  <span class="lp-price-sub">{{ t('ui.landingPage.customPricing') }}</span>
                </template>
              </div>

              <!-- Features -->
              <ul class="lp-features">
                <li v-for="feat in plan.features" :key="feat.key" :class="['lp-feat', feat.included ? 'lp-feat--yes' : 'lp-feat--no']">
                  <span :class="['lp-feat-icon', feat.included ? `lp-feat-icon--${plan.key}` : 'lp-feat-icon--no']">
                    {{ feat.included ? '✓' : '✕' }}
                  </span>
                  <span class="lp-feat-text">{{ t('landing.feat_' + feat.key) }}</span>
                </li>
              </ul>

              <!-- Offer note -->
              <div :class="['lp-offer-note', `lp-offer-note--${plan.key}`]">
                <span class="lp-offer-icon">🎁</span>
                <span>{{ plan.key !== 'enterprise' ? t('landing.introOfferDesc') : t('landing.introOfferEnterprise') }}</span>
              </div>

              <!-- CTA -->
              <button :class="['lp-plan-btn', `lp-plan-btn--${plan.key}`]" @click="openRegister(plan.key)">
                {{ t('ui.landingPage.buyNow') }}
              </button>
            </div>
            </div><!-- /.lp-plan-inner -->
          </div>
        </div>
      </div>
    </section>

    <!-- ── Footer ──────────────────────────────────────────── -->
    <footer class="lp-footer">
      <div class="lp-wrap lp-footer-inner">
        <div class="lp-brand">
          <div class="lp-logo">SP</div>
          <span class="lp-brand-name" style="color:#94a3b8">ShulePay</span>
        </div>
        <p class="lp-footer-copy">© {{ new Date().getFullYear() }} ShulePay. All rights reserved.</p>
        <div class="lp-footer-links">
          <router-link to="/login" class="lp-footer-link">{{ t('landing.login') }}</router-link>
          <a href="#plans" class="lp-footer-link">{{ t('ui.landingPage.pricing') }}</a>
        </div>
      </div>
    </footer>

    <!-- ── Register Modal ──────────────────────────────────── -->
    <Teleport to="body">
      <div v-if="showModal" class="lp-modal-overlay" @click.self="showModal = false">
        <div class="lp-modal">
          <div v-if="!submitSuccess" class="lp-modal-close" @click="showModal = false">&times;</div>

          <div v-if="submitSuccess" class="lp-success">
            <!-- Confetti dots -->
            <div class="lp-success-confetti" aria-hidden="true">
              <span v-for="i in 12" :key="i" :class="`lp-dot lp-dot--${i}`"></span>
            </div>

            <!-- Animated check ring -->
            <div class="lp-success-ring">
              <svg class="lp-check-svg" viewBox="0 0 80 80" fill="none" xmlns="http://www.w3.org/2000/svg">
                <circle class="lp-check-circle" cx="40" cy="40" r="36" stroke="url(#cg)" stroke-width="4" stroke-linecap="round"/>
                <polyline class="lp-check-mark" points="24,40 35,52 56,28" stroke="#fff" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"/>
                <defs>
                  <linearGradient id="cg" x1="0" y1="0" x2="80" y2="80" gradientUnits="userSpaceOnUse">
                    <stop offset="0%" stop-color="#a855f7"/>
                    <stop offset="100%" stop-color="#38bdf8"/>
                  </linearGradient>
                </defs>
              </svg>
            </div>

            <h3 class="lp-success-title">{{ t('landing.submitSuccess') }}</h3>
            <p class="lp-success-sub">{{ t('ui.landingPage.ourTeamWillContactYou') }} <strong>{{ t('ui.landingPage.24Hours') }}</strong>.</p>

            <div class="lp-success-ref-wrap">
              <span class="lp-success-ref-label">{{ t('ui.landingPage.referenceId') }}</span>
              <div class="lp-success-ref">{{ submitReference }}</div>
            </div>

            <button class="lp-success-btn" @click="showModal = false">{{ t('ui.landingPage.gotItThanks') }}</button>
          </div>

          <form v-else @submit.prevent="submitRegister">
            <div class="lp-modal-header">
              <h2>{{ t('landing.register') }}</h2>
              <p>{{ t('ui.landingPage.fillInTheDetailsBelow') }}</p>
            </div>

            <div class="lp-form-grid">
              <div class="lp-field lp-field--full">
                <label>{{ t('ui.landingPage.schoolName') }}</label>
                <input v-model="form.school_name" required :placeholder="t('ui.landingPage.eGMwangaSecondarySchool')" />
              </div>
              <div class="lp-field">
                <label>{{ t('ui.landingPage.schoolLevel') }}</label>
                <select v-model="form.school_level" required>
                  <option value="">{{ t('landing.selectLevel') }}</option>
                  <option value="primary">{{ t('common.primary') }}</option>
                  <option value="secondary">{{ t('common.secondary') }}</option>
                </select>
              </div>
              <div class="lp-field">
                <label>{{ t('regRequests.fieldPlan') }}</label>
                <select v-model="form.preferred_plan">
                  <option value="">{{ t('landing.notSure') }}</option>
                  <option value="basic">{{ t('subscriptions.pricing.plans.basic') }}</option>
                  <option value="pro">{{ t('subscriptions.pricing.plans.pro') }}</option>
                  <option value="enterprise">{{ t('subscriptions.pricing.plans.enterprise') }}</option>
                </select>
              </div>
              <div class="lp-field">
                <label>{{ t('ui.landingPage.yourName') }}</label>
                <input v-model="form.contact_name" required :placeholder="t('common.fullName')" />
              </div>
              <div class="lp-field">
                <label>{{ t('ui.landingPage.yourRole') }}</label>
                <input v-model="form.contact_role" :placeholder="t('ui.landingPage.eGDirectorBursarOwner')" />
              </div>
              <div class="lp-field">
                <label>{{ t('ui.landingPage.phoneNumber') }}</label>
                <input v-model="form.contact_phone" required type="tel" placeholder="+255 7XX XXX XXX" />
              </div>
              <div class="lp-field">
                <label>{{ t('landing.fieldEmail') }}</label>
                <input v-model="form.contact_email" type="email" placeholder="your@email.com" />
              </div>
              <div class="lp-field">
                <label>{{ t('students.region') }}</label>
                <input v-model="form.region" :placeholder="t('ui.landingPage.eGDarEsSalaam')" />
              </div>
              <div class="lp-field">
                <label>{{ t('students.district') }}</label>
                <input v-model="form.district" :placeholder="t('ui.landingPage.eGKinondoni')" />
              </div>
              <div class="lp-field">
                <label>{{ t('ui.landingPage.schoolRegNumber') }}</label>
                <input v-model="form.registration_number" placeholder="e.g. S.4321 / SM/021/2019" />
              </div>
              <div class="lp-field">
                <label>{{ t('ui.landingPage.estNoOfStudents') }}</label>
                <input v-model.number="form.approx_students" type="number" min="1" placeholder="e.g. 350" />
              </div>
              <div class="lp-field lp-field--full">
                <label>{{ t('students.additionalNotes') }}</label>
                <textarea v-model="form.notes" rows="1" :placeholder="t('ui.landingPage.anythingElseYouDLike')"></textarea>
              </div>
            </div>

            <div v-if="submitError" class="lp-form-error">{{ submitError }}</div>

            <button type="submit" :disabled="submitting" class="lp-plan-btn lp-plan-btn--pro" style="width:100%;margin-top:8px;font-size:15px">
              {{ submitting ? t('ui.landingPage.submitting') : t('ui.landingPage.submitRegistrationRequest') }}
            </button>
          </form>
        </div>
      </div>
    </Teleport>
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted, onUnmounted } from 'vue'
import { useI18n } from 'vue-i18n'
import axios from 'axios'
import { setLocale } from '@/i18n'

const { t, locale } = useI18n()
const toggleLang = () => setLocale(locale.value === 'sw' ? 'en' : 'sw')

const showModal   = ref(false)
const mobileOpen  = ref(false)
const submitting  = ref(false)
const submitSuccess = ref(false)
const submitReference = ref('')
const submitError = ref('')
const tiersLoading = ref(true)
const tiersByPlan  = ref({})

// Billing period selector: prices are per student per month, shown multiplied by the period.
const PERIODS = [1, 3, 6, 12]
const period = ref(1)
const periodLabel = m => (m === 12 ? t('landing.periodYear') : t('landing.periodMonths', { n: m }))
const periodUnit = computed(() => (period.value === 1
  ? t('ui.landingPage.perStudentMonth')
  : t('landing.perStudentPeriod', { p: period.value === 12 ? t('landing.periodYearLower') : t('landing.periodMonths', { n: period.value }) })))

const plans = computed(() => [
  {
    key: 'basic',
    icon: '🏫',
    featured: false,
    features: [
      { key: 'fees',      included: true },
      { key: 'students',  included: true },
      { key: 'invoices',  included: true },
      { key: 'reports',   included: true },
      { key: 'sms_basic', included: true },
      { key: 'exams',     included: false },
      { key: 'payroll',   included: false },
      { key: 'transport', included: false },
    ],
  },
  {
    key: 'pro',
    icon: '🚀',
    featured: true,
    features: [
      { key: 'fees',        included: true },
      { key: 'students',    included: true },
      { key: 'invoices',    included: true },
      { key: 'reports',     included: true },
      { key: 'sms_blast',   included: true },
      { key: 'exams',       included: true },
      { key: 'attendance',  included: true },
      { key: 'expenses',    included: true },
      { key: 'payroll',     included: true },
      { key: 'transport',   included: false },
      { key: 'inventory',   included: false },
    ],
  },
  {
    key: 'enterprise',
    icon: '🏆',
    featured: false,
    features: [
      { key: 'fees',       included: true },
      { key: 'students',   included: true },
      { key: 'invoices',   included: true },
      { key: 'reports',    included: true },
      { key: 'sms_blast',  included: true },
      { key: 'exams',      included: true },
      { key: 'attendance', included: true },
      { key: 'expenses',   included: true },
      { key: 'payroll',    included: true },
      { key: 'transport',  included: true },
      { key: 'inventory',  included: true },
      { key: 'assets',     included: true },
      { key: 'budget',     included: true },
      { key: 'api',        included: true },
    ],
  },
])

const featureStrip = computed(() => [
  { icon: '💰', name: t('ui.landingPage.feeCollection') },
  { icon: '🧾', name: t('ui.landingPage.invoicing') },
  { icon: '👨‍🎓', name: t('ui.landingPage.studentRecords') },
  { icon: '📊', name: t('landing.feat_reports') },
  { icon: '📱', name: t('landing.feat_sms_basic') },
  { icon: '📝', name: t('landing.feat_exams') },
  { icon: '✅', name: t('nav.attendance') },
  { icon: '💼', name: t('nav.payroll') },
  { icon: '🚌', name: t('nav.transport') },
  { icon: '📦', name: t('nav.inventory') },
])

const form = reactive({
  school_name: '', school_level: '', contact_name: '', contact_phone: '',
  contact_email: '', contact_role: '', region: '', district: '',
  registration_number: '', approx_students: '', preferred_plan: '', notes: '',
})

// Public endpoints (pricing, school registration). On a developer's machine they must hit the local
// API — never production — so localhost uses the same-origin /api that the dev proxy / local nginx forwards.
const onLocalhost = ['localhost', '127.0.0.1'].includes(window.location.hostname) || window.location.hostname.endsWith('.localhost')
const baseUrl = import.meta.env.VITE_API_PUBLIC_URL || (onLocalhost ? '/api' : 'https://shulepay.nexoryatech.com/api')

function lowestTier(planKey) {
  const entry = tiersByPlan.value[planKey]
  if (!entry) return null
  return entry.price_per_student.toLocaleString()
}

function openRegister(plan = '') {
  form.preferred_plan = plan
  submitSuccess.value = false
  submitError.value = ''
  showModal.value = true
}

async function loadTiers() {
  tiersLoading.value = true
  try {
    const res = await axios.get(`${baseUrl}/pricing-tiers/public`)
    console.log('[Landing] pricing raw:', res.data)
    tiersByPlan.value = res.data?.data ?? {}
    console.log('[Landing] tiersByPlan:', tiersByPlan.value)
  } catch (e) {
    console.error('[Landing] pricing load error:', e)
  } finally {
    tiersLoading.value = false
  }
}

async function submitRegister() {
  submitting.value = true
  submitError.value = ''
  try {
    const { data } = await axios.post(`${baseUrl}/register-request`, {
      ...form,
      approx_students: form.approx_students || undefined,
      preferred_plan:  form.preferred_plan  || undefined,
    })
    submitReference.value = data.reference
    submitSuccess.value   = true
  } catch (err) {
    submitError.value = err.response?.data?.message || 'Something went wrong. Please try again.'
  } finally {
    submitting.value = false
  }
}

// ── Stat count-up ────────────────────────────────────────
const statsEl   = ref(null)
const statTargets = [87, 30, 3]
const statVals  = ref([0, 0, 0])
let countObserver = null
let countLoopTimer = null

function runCountLoop() {
  const duration = 1800
  const pause    = 800
  const fps = 60
  const steps = Math.round(duration / (1000 / fps))

  function oneRound() {
    statVals.value = [0, 0, 0]
    let frame = 0
    const interval = setInterval(() => {
      frame++
      const ease = 1 - Math.pow(1 - frame / steps, 3)
      statVals.value = statTargets.map(t => Math.round(t * ease))
      if (frame >= steps) {
        statVals.value = [...statTargets]
        clearInterval(interval)
        countLoopTimer = setTimeout(oneRound, pause)
      }
    }, 1000 / fps)
  }
  oneRound()
}

onMounted(() => {
  loadTiers()
  countObserver = new IntersectionObserver(
    (entries) => { entries.forEach(e => { if (e.isIntersecting) runCountLoop() }) },
    { threshold: 0.5 }
  )
  if (statsEl.value) countObserver.observe(statsEl.value)
})

onUnmounted(() => {
  countObserver?.disconnect()
  clearTimeout(countLoopTimer)
})
</script>

<style scoped>
/* ─── Reset & root ──────────────────────────────────────── */
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
.lp {
  min-height: 100vh;
  background: linear-gradient(145deg, #0d0628 0%, #0a1a4a 35%, #061830 65%, #0d0628 100%);
  color: #fff;
  font-family: 'Inter', system-ui, sans-serif;
  overflow-x: hidden;
}
.lp-wrap { max-width: 1140px; margin: 0 auto; padding: 0 24px; }

/* ─── Navbar ─────────────────────────────────────────────── */
.lp-nav {
  position: fixed; top: 0; left: 0; right: 0; z-index: 200;
  background: rgba(6,11,26,0.92);
  backdrop-filter: blur(12px);
  border-bottom: 1px solid rgba(255,255,255,0.06);
}
.lp-nav-inner {
  display: flex; align-items: center; justify-content: space-between;
  height: 64px;
}
.lp-brand { display: flex; align-items: center; gap: 10px; }
.lp-logo {
  width: 36px; height: 36px; border-radius: 10px;
  background: linear-gradient(135deg,#6366f1,#06b6d4);
  display: flex; align-items: center; justify-content: center;
  font-weight: 900; font-size: 13px; color: #fff;
  box-shadow: 0 0 16px rgba(99,102,241,0.5);
}
.lp-brand-name { font-size: 18px; font-weight: 800; letter-spacing: -0.5px; }
.lp-nav-links { display: flex; align-items: center; gap: 8px; }
.lp-nav-link {
  padding: 8px 14px; font-size: 14px; color: #94a3b8;
  text-decoration: none; border-radius: 8px; transition: color .2s;
}
.lp-nav-link:hover { color: #fff; }
.lp-btn-ghost {
  padding: 8px 18px; font-size: 14px; border-radius: 10px;
  border: 1px solid rgba(255,255,255,0.15); color: #e2e8f0;
  background: transparent; text-decoration: none;
  cursor: pointer; transition: border-color .2s, background .2s;
}
.lp-btn-ghost:hover { border-color: #6366f1; background: rgba(99,102,241,0.08); }
.lp-btn-cta {
  padding: 9px 20px; font-size: 14px; font-weight: 700; border: none;
  border-radius: 10px; cursor: pointer;
  background: linear-gradient(135deg,#6366f1,#06b6d4);
  color: #fff;
  box-shadow: 0 4px 18px rgba(99,102,241,0.4);
  transition: opacity .2s, transform .1s;
}
.lp-btn-cta:hover { opacity: 0.9; transform: translateY(-1px); }
.lp-burger {
  display: none; background: none; border: none; font-size: 22px;
  color: #fff; cursor: pointer;
}
.lp-mobile-menu {
  padding: 16px 24px; display: flex; flex-direction: column; gap: 10px;
  border-top: 1px solid rgba(255,255,255,0.06);
}
.lp-mobile-link {
  color: #94a3b8; text-decoration: none; font-size: 15px; padding: 6px 0;
}
.w-full { width: 100%; }

/* ─── Hero ───────────────────────────────────────────────── */
.lp-hero {
  position: relative; overflow: hidden;
  padding: 80px 0 24px; /* 64px nav height + 16px top spacing */
  background: radial-gradient(ellipse 80% 60% at 50% 0%, rgba(99,102,241,0.15) 0%, transparent 70%);
}
.lp-hero-glow {
  position: absolute; border-radius: 50%;
  filter: blur(80px); pointer-events: none;
}
.lp-hero-glow--1 {
  width: 500px; height: 500px; top: -150px; left: -100px;
  background: rgba(99,102,241,0.18);
}
.lp-hero-glow--2 {
  width: 400px; height: 400px; top: -50px; right: -80px;
  background: rgba(6,182,212,0.15);
}
.lp-hero-glow--3 {
  width: 300px; height: 300px; bottom: -80px; left: 40%;
  background: rgba(168,85,247,0.12);
}
.lp-hero-inner {
  position: relative; z-index: 2;
  display: grid;
  grid-template-columns: 1fr auto;
  gap: 40px;
  align-items: flex-start;
  min-height: auto;
  width: 100%;
  padding: 0 56px;
  box-sizing: border-box;
}
.lp-hero-badge {
  display: inline-block; padding: 5px 14px; border-radius: 100px;
  border: 1px solid rgba(99,102,241,0.4);
  background: rgba(99,102,241,0.1);
  font-size: 12px; color: #a5b4fc; font-weight: 600;
  margin-bottom: 14px; letter-spacing: 0.3px;
}
.lp-hero-title {
  font-size: clamp(24px,2.4vw,40px); font-weight: 900;
  line-height: 1.2; margin-bottom: 12px;
  letter-spacing: -1px; color: #f1f5f9;
  white-space: nowrap;
}
.lp-hero-gradient {
  background: linear-gradient(90deg,#6366f1,#06b6d4,#a855f7);
  -webkit-background-clip: text; background-clip: text;
  -webkit-text-fill-color: transparent;
}
.lp-hero-sub {
  font-size: 14px; color: #94a3b8;
  margin: 0 0 20px; line-height: 1.6;
}
.lp-hero-actions { display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 0; }
.lp-btn-hero {
  padding: 14px 32px; font-size: 16px; font-weight: 700;
  border: none; border-radius: 14px; cursor: pointer;
  background: linear-gradient(135deg,#6366f1,#06b6d4);
  color: #fff;
  box-shadow: 0 8px 32px rgba(99,102,241,0.45);
  transition: transform .15s, box-shadow .15s;
  text-decoration: none; display: inline-block;
}
.lp-btn-hero:hover { transform: translateY(-2px); box-shadow: 0 12px 40px rgba(99,102,241,0.55); }
.lp-btn-hero-ghost {
  padding: 14px 32px; font-size: 16px; font-weight: 600;
  border: 1px solid rgba(255,255,255,0.15); border-radius: 14px;
  color: #e2e8f0; background: rgba(255,255,255,0.05);
  text-decoration: none; display: inline-block;
  transition: border-color .2s, background .2s;
}
.lp-btn-hero-ghost:hover { border-color: #6366f1; background: rgba(99,102,241,0.08); }
.lp-hero-stats {
  display: inline-flex; align-items: center; justify-content: center; gap: 20px;
  background: rgba(255,255,255,0.04);
  border: 1px solid rgba(255,255,255,0.08);
  border-radius: 14px; padding: 14px 28px;
}
.lp-stat { text-align: center; }
.lp-stat-num { display: block; font-size: 22px; font-weight: 800; color: #f1f5f9; }
.lp-stat-label { font-size: 11px; color: #64748b; text-transform: uppercase; letter-spacing: 0.8px; }
.lp-stat-div { width: 1px; height: 36px; background: rgba(255,255,255,0.08); }

/* ── Hero 3-column layout ───────────────────────────── */

/* LEFT column — flush to left corner */
.lp-hero-left {
  display: flex; flex-direction: column; align-items: flex-start;
  text-align: left; justify-self: start;
}

/* CENTER column — stats horizontal row */
.lp-hero-center {
  display: flex; flex-direction: row; align-items: center;
  gap: 0;
  background: rgba(255,255,255,0.04);
  border: 1px solid rgba(255,255,255,0.09);
  border-radius: 20px; padding: 20px 28px;
  text-align: center;
  white-space: nowrap;
}
.lp-hero-stats { display: contents; }
.lp-stat { padding: 0 20px; }
.lp-stat-num { display: block; font-size: 32px; font-weight: 900; color: #f1f5f9; line-height: 1; }
.lp-stat-label { font-size: 11px; color: #64748b; text-transform: uppercase; letter-spacing: 1px; margin-top: 3px; display: block; }
.lp-stat-div {
  width: 1px; height: 40px;
  background: rgba(255,255,255,0.1); flex-shrink: 0;
}

/* RIGHT column — flush to right corner */
.lp-hero-right {
  display: flex; flex-direction: column; gap: 14px;
  align-items: flex-start; justify-self: end;
  width: 100%;
}

/* Offer card */
.lp-hero-offer {
  display: flex; flex-direction: column; gap: 8px;
  background: rgba(99,102,241,0.1);
  border: 1px solid rgba(99,102,241,0.25);
  border-radius: 16px; padding: 16px 18px;
  cursor: pointer; transition: background .2s;
  width: 100%;
}
.lp-hero-offer:hover { background: rgba(99,102,241,0.18); }
.lp-hero-offer-badge {
  display: inline-flex; align-items: center;
  background: linear-gradient(135deg,#6366f1,#a855f7);
  color: #fff; font-size: 11px; font-weight: 800;
  letter-spacing: 1px; padding: 4px 12px; border-radius: 100px;
  width: fit-content;
}
.lp-hero-offer-text {
  font-size: 12.5px; color: #94a3b8; line-height: 1.5; margin: 0;
}
.lp-hero-offer-cta {
  font-size: 13px; font-weight: 700; color: #a5b4fc;
}

/* ── Marquee ticker ───────────────────────────────────── */
.lp-marquee {
  width: 100%;
  overflow: hidden;
  -webkit-mask-image: linear-gradient(to right, transparent 0%, #000 12%, #000 88%, transparent 100%);
  mask-image: linear-gradient(to right, transparent 0%, #000 12%, #000 88%, transparent 100%);
}
.lp-marquee--full {
  position: relative; z-index: 2;
  width: 100%;
  margin-top: 16px;
  padding: 0;
}
.lp-marquee-track {
  display: flex;
  gap: 10px;
  width: max-content;
  animation: marquee-scroll 22s linear infinite;
}
.lp-marquee:hover .lp-marquee-track { animation-play-state: paused; }

@keyframes marquee-scroll {
  0%   { transform: translateX(0); }
  100% { transform: translateX(-50%); }
}

.lp-hero-feat {
  display: inline-flex; align-items: center; gap: 6px;
  background: rgba(255,255,255,0.05);
  border: 1px solid rgba(255,255,255,0.1);
  border-radius: 100px; padding: 7px 14px;
  font-size: 12.5px; color: #94a3b8;
  white-space: nowrap; flex-shrink: 0;
  transition: border-color .2s, color .2s, background .2s;
  cursor: default;
}
.lp-hero-feat:hover {
  border-color: rgba(99,102,241,0.55);
  color: #e2e8f0;
  background: rgba(99,102,241,0.1);
}

/* ─── Section shared ─────────────────────────────────────── */
.lp-section { padding: 48px 0; }
.lp-section-head { text-align: center; margin-bottom: 36px; }
.lp-section-tag {
  display: inline-block; font-size: 11px; font-weight: 800;
  letter-spacing: 2px; color: #6366f1;
  text-transform: uppercase; margin-bottom: 12px;
}
.lp-section-title { font-size: 36px; font-weight: 800; margin-bottom: 12px; color: #0f172a; }
.lp-period { display: flex; align-items: center; justify-content: center; gap: 14px; flex-wrap: wrap; margin: 0 auto 18px; }
.lp-period-label { font-weight: 700; color: #1e293b; font-size: 15px; }
.lp-period-seg { display: inline-flex; background: #e5e7eb; border-radius: 999px; padding: 4px; }
.lp-period-seg button { border: 0; background: transparent; padding: 7px 18px; border-radius: 999px; font-weight: 600; font-size: 14px; color: #475569; cursor: pointer; transition: background .15s, color .15s; }
.lp-period-seg button:hover:not(.on) { color: #0f172a; }
.lp-period-seg button.on { background: #fff; color: #007f3e; box-shadow: 0 1px 4px rgba(0,0,0,.18); }
.lp-section-sub { font-size: 16px; color: #64748b; max-width: 500px; margin: 0 auto; }

/* ─── Loading ────────────────────────────────────────────── */
.lp-loading {
  text-align: center; padding: 60px; color: #64748b;
  display: flex; flex-direction: column; align-items: center; gap: 14px;
}
.lp-spinner {
  width: 36px; height: 36px; border: 3px solid rgba(99,102,241,0.2);
  border-top-color: #6366f1; border-radius: 50%;
  animation: spin .7s linear infinite;
}
@keyframes spin { to { transform: rotate(360deg); } }

/* ─── Plan cards ─────────────────────────────────────────── */
.lp-section { background: #eef2f7; }

.lp-plans {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 28px;
  align-items: start;
}

.lp-plan {
  border-radius: 20px; overflow: hidden;
  background: #fff;
  box-shadow: 0 8px 40px rgba(0,0,0,0.12);
  position: relative;
  transition: transform .2s, box-shadow .2s;
}
.lp-plan:hover {
  transform: translateY(-8px);
  box-shadow: 0 20px 60px rgba(0,0,0,0.18);
}
.lp-plan--featured {
  box-shadow: 0 12px 60px rgba(124,58,237,0.3);
  transform: scale(1.04);
}
.lp-plan--featured:hover { transform: scale(1.04) translateY(-8px); }

/* Ribbon */
.lp-plan-ribbon {
  position: absolute;
  top: 22px; right: -28px;
  width: 140px;
  background: linear-gradient(90deg, #6d28d9, #a855f7);
  color: #fff;
  font-size: 9px; font-weight: 900;
  letter-spacing: 2px;
  text-align: center;
  padding: 7px 0;
  transform: rotate(35deg);
  transform-origin: center center;
  z-index: 20;
  overflow: hidden;
  border-radius: 2px;
  animation: ribbon-pulse 2.8s ease-in-out infinite;
}
.lp-plan-ribbon::before {
  content: '';
  position: absolute;
  top: 0; left: -80%;
  width: 50%; height: 100%;
  background: linear-gradient(
    105deg,
    transparent 15%,
    rgba(255,255,255,0.65) 50%,
    transparent 85%
  );
  animation: ribbon-shimmer 2.8s ease-in-out infinite;
}
@keyframes ribbon-shimmer {
  0%        { left: -80%; opacity: 0; }
  15%       { opacity: 1; }
  55%       { left: 160%; opacity: 1; }
  56%, 100% { left: 160%; opacity: 0; }
}
@keyframes ribbon-pulse {
  0%, 100% {
    box-shadow: 0 3px 12px rgba(124,58,237,0.45);
    background: linear-gradient(90deg, #6d28d9, #a855f7);
  }
  50% {
    box-shadow: 0 6px 28px rgba(168,85,247,0.8), 0 0 40px rgba(168,85,247,0.35);
    background: linear-gradient(90deg, #7c3aed, #c084fc);
  }
}

/* Inner clip wrapper — keeps card content clipped at border-radius
   while the outer .lp-plan is overflow:visible for the ribbon */
.lp-plan-inner {
  border-radius: 20px;
  overflow: hidden;
}

/* Colored headers */
.lp-plan-header {
  padding: 28px 24px 0; text-align: center;
  position: relative; overflow: hidden;
}
.lp-plan-header--basic      { background: linear-gradient(160deg,#00c6ff,#38bdf8); }
.lp-plan-header--pro        { background: linear-gradient(160deg,#7c3aed,#a855f7); }
.lp-plan-header--enterprise { background: linear-gradient(160deg,#f953c6,#b91d73); }

.lp-plan-icon { font-size: 28px; margin-bottom: 4px; }
.lp-plan-name {
  font-size: 26px; font-weight: 900; letter-spacing: 3px;
  text-transform: uppercase; color: #fff; margin-bottom: 2px;
}
.lp-plan-cycle { font-size: 13px; color: rgba(255,255,255,0.8); margin-bottom: 16px; font-weight: 500; }

/* Wave divider */
.lp-wave { display: block; width: 100%; height: 36px; margin-bottom: -1px; }

/* White body */
.lp-plan-body { padding: 0 24px 28px; background: #fff; }

/* Price pill display */
.lp-price-display {
  border-radius: 100px; padding: 14px 24px;
  text-align: center; margin: 0 -4px 20px;
  display: flex; flex-direction: column; align-items: center; gap: 2px;
}
.lp-price-display--basic      { background: rgba(0,198,255,0.1); }
.lp-price-display--pro        { background: rgba(124,58,237,0.1); }
.lp-price-display--enterprise { background: rgba(249,83,198,0.1); }

.lp-price-main { font-size: 26px; font-weight: 900; line-height: 1.1; }
.lp-price-display--basic      .lp-price-main { color: #00aadd; }
.lp-price-display--pro        .lp-price-main { color: #7c3aed; }
.lp-price-display--enterprise .lp-price-main { color: #c0188e; }

.lp-price-sub { font-size: 11px; color: #94a3b8; font-weight: 500; }

/* Tier block */
.lp-tier-block {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 12px; overflow: hidden; margin-bottom: 16px;
}
.lp-tier-label {
  font-size: 10px; font-weight: 700; letter-spacing: 1px;
  text-transform: uppercase; color: #94a3b8;
  padding: 7px 14px; border-bottom: 1px solid #e2e8f0;
  background: #f1f5f9;
}
.lp-tier-row {
  display: flex; justify-content: space-between; align-items: center;
  padding: 8px 14px; border-bottom: 1px solid #f1f5f9;
  font-size: 12.5px;
}
.lp-tier-row:last-child { border-bottom: none; }
.lp-tier-range { color: #64748b; }
.lp-tier-price { font-weight: 700; font-size: 12.5px; }
.lp-tier-price--basic      { color: #00aadd; }
.lp-tier-price--pro        { color: #7c3aed; }
.lp-tier-price--enterprise { color: #c0188e; }

/* Features list */
.lp-features { list-style: none; margin-bottom: 20px; display: flex; flex-direction: column; }
.lp-feat {
  display: flex; align-items: flex-start; gap: 10px;
  padding: 10px 0; border-bottom: 1px solid #f1f5f9;
  font-size: 13.5px;
}
.lp-feat:last-child { border-bottom: none; }
.lp-feat--yes .lp-feat-text { color: #334155; }
.lp-feat--no  .lp-feat-text { color: #94a3b8; text-decoration: line-through; }

.lp-feat-icon {
  width: 20px; height: 20px; border-radius: 50%;
  display: flex; align-items: center; justify-content: center;
  font-size: 10px; font-weight: 900; flex-shrink: 0; margin-top: 1px;
}
.lp-feat-icon--basic      { background: rgba(0,198,255,0.12); color: #00aadd; }
.lp-feat-icon--pro        { background: rgba(124,58,237,0.12); color: #7c3aed; }
.lp-feat-icon--enterprise { background: rgba(249,83,198,0.12); color: #c0188e; }
.lp-feat-icon--no         { background: #f1f5f9; color: #cbd5e1; }

/* Offer note */
.lp-offer-note {
  border-radius: 10px; padding: 9px 12px;
  font-size: 11.5px; margin-bottom: 18px; line-height: 1.5;
  display: flex; gap: 7px; align-items: flex-start;
}
.lp-offer-note--basic      { background: rgba(0,198,255,0.07);   border: 1px solid rgba(0,198,255,0.2);   color: #0284c7; }
.lp-offer-note--pro        { background: rgba(124,58,237,0.07);  border: 1px solid rgba(124,58,237,0.2);  color: #7c3aed; }
.lp-offer-note--enterprise { background: rgba(249,83,198,0.07);  border: 1px solid rgba(249,83,198,0.2);  color: #be185d; }
.lp-offer-icon { flex-shrink: 0; margin-top: 1px; }

/* Plan buttons — pill shaped like reference */
.lp-plan-btn {
  width: 100%; padding: 13px; font-size: 14px; font-weight: 800;
  letter-spacing: 2px; text-transform: uppercase;
  border: none; border-radius: 100px; cursor: pointer;
  transition: opacity .2s, transform .15s, box-shadow .15s;
}
.lp-plan-btn:hover { opacity: 0.9; transform: translateY(-2px); }
.lp-plan-btn--basic      { background: linear-gradient(135deg,#00c6ff,#38bdf8); color: #fff; box-shadow: 0 6px 24px rgba(0,198,255,0.45); }
.lp-plan-btn--pro        { background: linear-gradient(135deg,#7c3aed,#a855f7); color: #fff; box-shadow: 0 6px 24px rgba(124,58,237,0.45); }
.lp-plan-btn--enterprise { background: linear-gradient(135deg,#f953c6,#b91d73); color: #fff; box-shadow: 0 6px 24px rgba(249,83,198,0.45); }


/* ─── Footer ─────────────────────────────────────────────── */
.lp-footer {
  padding: 32px 0;
  border-top: 1px solid rgba(255,255,255,0.05);
  background: rgba(0,0,0,0.2);
}
.lp-footer-inner {
  display: flex; align-items: center;
  justify-content: space-between; flex-wrap: wrap; gap: 16px;
}
.lp-footer-copy { font-size: 13px; color: #475569; }
.lp-footer-links { display: flex; gap: 20px; }
.lp-footer-link { font-size: 13px; color: #475569; text-decoration: none; }
.lp-footer-link:hover { color: #94a3b8; }

/* ─── Modal ──────────────────────────────────────────────── */
.lp-modal-overlay {
  position: fixed; inset: 0; z-index: 9999;
  background: linear-gradient(135deg, rgba(99,102,241,0.55) 0%, rgba(6,182,212,0.4) 50%, rgba(168,85,247,0.5) 100%);
  backdrop-filter: blur(16px);
  display: flex; align-items: center; justify-content: center;
  padding: 16px;
}
.lp-modal {
  background: linear-gradient(160deg, #1a1060 0%, #0d1b4b 40%, #0a2540 100%);
  border: 1px solid rgba(255,255,255,0.1);
  border-radius: 20px;
  padding: 24px 28px 28px;
  width: 100%; max-width: 580px;
  max-height: calc(100vh - 32px);
  overflow-y: auto;
  box-shadow: 0 24px 80px rgba(0,0,0,0.6);
  position: relative;
}
.lp-modal-close {
  position: absolute; top: 14px; right: 18px;
  font-size: 24px; color: #475569; cursor: pointer; line-height: 1;
}
.lp-modal-close:hover { color: #e2e8f0; }
.lp-modal-header { margin-bottom: 14px; }
.lp-modal-header h2 { font-size: 20px; font-weight: 800; color: #f1f5f9; margin-bottom: 3px; }
.lp-modal-header p  { font-size: 13px; color: #94a3b8; line-height: 1.4; }

/* Form */
.lp-form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.lp-field { display: flex; flex-direction: column; gap: 3px; }
.lp-field--full { grid-column: 1 / -1; }
.lp-field label { font-size: 11px; font-weight: 700; color: #cbd5e1; letter-spacing: 0.3px; }
.lp-field input,
.lp-field select,
.lp-field textarea {
  background: rgba(255,255,255,0.08);
  border: 1px solid rgba(255,255,255,0.18);
  border-radius: 8px; padding: 7px 12px;
  font-size: 13px; color: #f1f5f9; font-family: inherit;
  outline: none; transition: border-color .15s;
}
.lp-field input::placeholder,
.lp-field select::placeholder,
.lp-field textarea::placeholder { color: #7e8fa8; }
.lp-field input:focus,
.lp-field select:focus,
.lp-field textarea:focus {
  border-color: #6366f1;
  box-shadow: 0 0 0 3px rgba(99,102,241,0.15);
}
.lp-field select option { background: #1e293b; }
.lp-form-error {
  background: rgba(244,63,94,0.1); border: 1px solid rgba(244,63,94,0.3);
  border-radius: 10px; padding: 10px 14px;
  font-size: 13px; color: #fda4af; margin-top: 8px;
}

/* ── Success State ─────────────────────────────────────── */
/* pull success card flush with modal edges, covering its bg */
.lp-success {
  position: relative;
  text-align: center;
  padding: 8px 0 20px;
  overflow: hidden;
  background: linear-gradient(160deg, #0f172a 0%, #1e1b4b 50%, #0f172a 100%);
  border-radius: 16px;
  margin: -24px -28px -28px;
}

/* Confetti dots */
.lp-success-confetti { position: absolute; inset: 0; pointer-events: none; }
.lp-dot {
  position: absolute;
  width: 8px; height: 8px;
  border-radius: 50%;
  animation: dot-burst 1s ease-out forwards;
  opacity: 0;
}
.lp-dot--1  { top:10%; left:15%; background:#f472b6; animation-delay:.05s; }
.lp-dot--2  { top:8%;  left:50%; background:#38bdf8; animation-delay:.1s;  width:6px;height:6px; }
.lp-dot--3  { top:12%; left:82%; background:#a78bfa; animation-delay:.08s; }
.lp-dot--4  { top:35%; left:5%;  background:#fbbf24; animation-delay:.15s; width:6px;height:6px; }
.lp-dot--5  { top:35%; left:92%; background:#34d399; animation-delay:.12s; }
.lp-dot--6  { top:65%; left:8%;  background:#38bdf8; animation-delay:.18s; width:10px;height:10px; }
.lp-dot--7  { top:65%; left:88%; background:#f472b6; animation-delay:.14s; width:7px;height:7px; }
.lp-dot--8  { top:85%; left:20%; background:#a78bfa; animation-delay:.2s;  }
.lp-dot--9  { top:88%; left:50%; background:#fbbf24; animation-delay:.22s; width:6px;height:6px; }
.lp-dot--10 { top:85%; left:78%; background:#34d399; animation-delay:.16s; }
.lp-dot--11 { top:20%; left:30%; background:#38bdf8; animation-delay:.25s; width:5px;height:5px; }
.lp-dot--12 { top:20%; left:70%; background:#f472b6; animation-delay:.2s;  width:5px;height:5px; }
@keyframes dot-burst {
  0%   { transform: scale(0) translateY(0);  opacity: 0; }
  30%  { opacity: 1; }
  80%  { opacity: 0.6; }
  100% { transform: scale(1) translateY(-18px); opacity: 0; }
}

/* Check ring */
.lp-success-ring {
  position: relative;
  width: 100px; height: 100px;
  margin: 32px auto 20px;
  background: radial-gradient(circle at 40% 40%, rgba(168,85,247,.25), transparent 70%);
  border-radius: 50%;
  animation: ring-pop .5s cubic-bezier(.34,1.56,.64,1) forwards;
  transform: scale(0);
}
@keyframes ring-pop {
  to { transform: scale(1); }
}
.lp-check-svg { width: 100%; height: 100%; }
.lp-check-circle {
  stroke-dasharray: 226;
  stroke-dashoffset: 226;
  animation: draw-circle .7s .2s ease-out forwards;
}
@keyframes draw-circle {
  to { stroke-dashoffset: 0; }
}
.lp-check-mark {
  stroke-dasharray: 50;
  stroke-dashoffset: 50;
  animation: draw-check .4s .8s ease-out forwards;
}
@keyframes draw-check {
  to { stroke-dashoffset: 0; }
}

/* Text */
.lp-success-title {
  font-size: 26px; font-weight: 900;
  background: linear-gradient(90deg, #a855f7, #38bdf8);
  -webkit-background-clip: text; -webkit-text-fill-color: transparent;
  margin-bottom: 10px;
  animation: fade-up .5s .5s both;
}
.lp-success-sub {
  color: #94a3b8; font-size: 15px; line-height: 1.6;
  margin-bottom: 24px;
  animation: fade-up .5s .6s both;
}
.lp-success-sub strong { color: #e2e8f0; }

/* Reference box */
.lp-success-ref-wrap {
  display: inline-block;
  background: rgba(255,255,255,.06);
  border: 1px solid rgba(168,85,247,.3);
  border-radius: 14px;
  padding: 14px 32px;
  margin-bottom: 28px;
  animation: fade-up .5s .7s both;
}
.lp-success-ref-label {
  display: block;
  font-size: 10px; font-weight: 700; letter-spacing: 2px;
  color: #64748b; text-transform: uppercase; margin-bottom: 6px;
}
.lp-success-ref {
  font-family: monospace; font-size: 28px; font-weight: 900;
  background: linear-gradient(90deg, #a855f7, #38bdf8);
  -webkit-background-clip: text; -webkit-text-fill-color: transparent;
}

/* Button */
.lp-success-btn {
  display: block; width: 100%;
  padding: 16px;
  background: linear-gradient(90deg, #7c3aed, #38bdf8);
  color: #fff; font-size: 14px; font-weight: 800;
  letter-spacing: 1px; text-transform: uppercase;
  border: none; border-radius: 14px; cursor: pointer;
  box-shadow: 0 8px 30px rgba(124,58,237,.45);
  transition: transform .15s, box-shadow .15s;
  animation: fade-up .5s .8s both;
}
.lp-success-btn:hover {
  transform: translateY(-2px);
  box-shadow: 0 12px 40px rgba(124,58,237,.6);
}
@keyframes fade-up {
  from { opacity: 0; transform: translateY(14px); }
  to   { opacity: 1; transform: translateY(0); }
}

/* ─── School background ──────────────────────────────────── */
.lp-school-bg {
  position: absolute; inset: 0; overflow: hidden; pointer-events: none; z-index: 0;
}
.lp-school-building {
  position: absolute; bottom: 0; left: 50%; transform: translateX(-50%);
  width: 100%; max-width: 900px; height: auto; opacity: 0.55;
}
/* Floating emoji icons */
.lp-float {
  position: absolute; font-size: 22px; opacity: 0.12;
  animation: float 6s ease-in-out infinite;
  filter: drop-shadow(0 0 8px rgba(99,102,241,0.3));
}
.lp-float--1 { top: 18%; left: 6%;  animation-delay: 0s;   animation-duration: 7s; }
.lp-float--2 { top: 30%; left: 88%; animation-delay: 1.2s; animation-duration: 8s; }
.lp-float--3 { top: 55%; left: 4%;  animation-delay: 2.4s; animation-duration: 6s; }
.lp-float--4 { top: 12%; left: 82%; animation-delay: 0.6s; animation-duration: 9s; }
.lp-float--5 { top: 65%; left: 92%; animation-delay: 3s;   animation-duration: 7s; }
.lp-float--6 { top: 40%; left: 2%;  animation-delay: 1.8s; animation-duration: 8s; }
@keyframes float {
  0%, 100% { transform: translateY(0px) rotate(-5deg); }
  50%       { transform: translateY(-18px) rotate(5deg); }
}

/* ─── Responsive ──────────────────────────────────────────── */
@media (max-width: 1024px) {
  .lp-hero-inner { grid-template-columns: 1fr; gap: 20px; padding: 0 28px; }
  .lp-hero-title { white-space: normal; font-size: clamp(22px,5vw,36px); }
  .lp-hero-left { align-items: center; text-align: center; justify-self: center; }
  .lp-hero-actions { justify-content: center; }
  .lp-hero-center { justify-self: center; }
  .lp-marquee { width: 100%; }
}
@media (max-width: 900px) {
  .lp-plans { grid-template-columns: 1fr; max-width: 420px; margin: 0 auto; }
  .lp-plan--featured { transform: none; }
  .lp-plan--featured:hover { transform: translateY(-6px); }
}
@media (max-width: 640px) {
  .lp-nav-links { display: none; }
  .lp-burger { display: block; }
  .lp-hero { padding: 100px 0 48px; }
  .lp-hero-inner { grid-template-columns: 1fr; gap: 20px; padding: 0 20px; }
  .lp-hero-title { white-space: normal; font-size: clamp(20px,6vw,32px); }
  .lp-hero-left { align-items: center; text-align: center; justify-self: center; }
  .lp-hero-actions { justify-content: center; }
  .lp-hero-center { padding: 20px 28px; justify-self: center; }
  .lp-marquee { width: 100%; }
  .lp-form-grid { grid-template-columns: 1fr; }
}
</style>
