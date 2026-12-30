import { createRouter, createWebHistory } from 'vue-router'
import { CLASSROOM_ROLES, EXAM_MANAGERS, EXAM_STAFF, MARK_ENTRY_ROLES } from '@/utils/examRoles'

const routes = [
  {
    path: '/landing',
    name: 'Landing',
    component: () => import('@/views/pages/LandingPage.vue'),
  },
  {
    path: '/login',
    name: 'Login',
    component: () => import('@/views/pages/Login.vue'),
  },
  {
    // Reachable while the trial wall is up: that is exactly when the owner needs it.
    path: '/subscription/agreement',
    name: 'ServiceAgreement',
    component: () => import('@/views/subscription/AgreementView.vue'),
    meta: { requiresAuth: true, roles: ['admin'] },
  },
  {
    path: '/subscription-expired',
    name: 'SubscriptionExpired',
    component: () => import('@/views/pages/SubscriptionExpired.vue'),
  },
  {
    path: '/billing',
    name: 'BillingHistory',
    component: () => import('@/views/pages/BillingHistoryView.vue'),
    meta: { requiresAuth: true },
  },
  {
    path: '/change-password',
    name: 'ChangePassword',
    component: () => import('@/views/auth/ChangePasswordView.vue'),
    meta: { requiresAuth: true },
  },
  {
    path: '/',
    component: () => import('@/layouts/DefaultLayout.vue'),
    children: [
      { path: '', redirect: '/dashibodi' },
      {
        path: 'dashibodi',
        name: 'Dashibodi',
        component: () => import('@/views/dashboard/DashboardRouter.vue'),
        meta: { requiresAuth: true },
      },
      // Students
      {
        path: 'wanafunzi',
        name: 'Wanafunzi',
        component: () => import('@/views/wanafunzi/WanafunziList.vue'),
        meta: { requiresAuth: true, roles: ['accountant', 'admin'] },
      },
      {
        path: 'wanafunzi/:id',
        name: 'MwanafunziDetail',
        component: () => import('@/views/wanafunzi/MwanafunziDetail.vue'),
        meta: { requiresAuth: true, roles: ['accountant', 'admin'] },
      },
      {
        // Read-only review screen; no merge or delete, by design.
        path: 'wanafunzi/duplicates',
        name: 'DuplicateStudents',
        component: () => import('@/views/wanafunzi/DuplicateStudents.vue'),
        meta: { requiresAuth: true, roles: ['accountant', 'admin'] },
      },
      {
        path: 'wanafunzi/clearance',
        name: 'Clearance',
        component: () => import('@/views/wanafunzi/ClearanceCertificate.vue'),
        meta: { requiresAuth: true, roles: ['accountant', 'admin'] },
      },
      // Finance / Fees
      {
        path: 'ada-madeni',
        name: 'AdaMadeni',
        component: () => import('@/views/ada/AdaMadeni.vue'),
        meta: { requiresAuth: true, roles: ['accountant', 'admin'] },
      },
      {
        path: 'ada/muundo',
        name: 'MuundoWaAda',
        component: () => import('@/views/ada/MuundoWaAda.vue'),
        meta: { requiresAuth: true, roles: ['accountant', 'admin'] },
      },
      {
        path: 'ada/msingi',
        name: 'PrimaryFees',
        component: () => import('@/views/ada/PrimaryFees.vue'),
        meta: { requiresAuth: true, roles: ['accountant', 'admin'] },
      },
      {
        path: 'malipo/rekodi',
        name: 'RekodaMalipo',
        component: () => import('@/views/malipo/RekodaMalipo.vue'),
        meta: { requiresAuth: true, roles: ['accountant', 'admin'] },
      },
      {
        path: 'malipo/refunds',
        name: 'Refunds',
        component: () => import('@/views/malipo/RefundList.vue'),
        meta: { requiresAuth: true, roles: ['accountant', 'admin'] },
      },
      {
        path: 'installments',
        name: 'Installments',
        component: () => import('@/views/installments/InstallmentList.vue'),
        meta: { requiresAuth: true, roles: ['accountant', 'admin'] },
      },
      // Guardians
      {
        path: 'walezi',
        name: 'WaleziList',
        component: () => import('@/views/walezi/WaleziList.vue'),
        meta: { requiresAuth: true, roles: ['accountant', 'admin'] },
      },
      // Reports
      {
        path: 'ripoti',
        name: 'Reports',
        component: () => import('@/views/reports/Reports.vue'),
        meta: { requiresAuth: true, roles: ['accountant', 'admin', 'superadmin'] },
      },
      // Expenses & Petty Cash
      {
        path: 'matumizi',
        name: 'Expenses',
        component: () => import('@/views/matumizi/MatumiziList.vue'),
        meta: { requiresAuth: true, roles: ['accountant', 'admin'], plan: 'pro' },
      },
      {
        path: 'matumizi/petty-cash',
        name: 'PettyCash',
        component: () => import('@/views/matumizi/PettyCashView.vue'),
        meta: { requiresAuth: true, roles: ['accountant', 'admin'], plan: 'pro' },
      },
      // Payroll
      {
        path: 'payroll',
        name: 'Payroll',
        component: () => import('@/views/payroll/PayrollView.vue'),
        meta: { requiresAuth: true, roles: ['accountant', 'admin'], plan: 'pro' },
      },
      {
        path: 'payroll/employees',
        name: 'Employees',
        component: () => import('@/views/payroll/EmployeeList.vue'),
        meta: { requiresAuth: true, roles: ['accountant', 'admin'], plan: 'pro' },
      },
      // Suppliers
      {
        path: 'wasambazaji',
        name: 'Suppliers',
        component: () => import('@/views/wasambazaji/SupplierList.vue'),
        meta: { requiresAuth: true, roles: ['accountant', 'admin'], plan: 'pro' },
      },
      // Assets → merged into Inventory
      { path: 'mali', redirect: '/inventory' },
      // Admin — Schools
      {
        path: 'admin/schools',
        name: 'Schools',
        component: () => import('@/views/admin/Schools.vue'),
        meta: { requiresAuth: true, roles: ['admin'] },
      },
      {
        path: 'admin/branding',
        name: 'Branding',
        component: () => import('@/views/admin/SchoolBranding.vue'),
        meta: { requiresAuth: true, roles: ['admin', 'superadmin'] },
      },
      {
        path: 'admin/wafanyakazi',
        name: 'Wafanyakazi',
        component: () => import('@/views/admin/WafanyakaziView.vue'),
        meta: { requiresAuth: true, roles: ['admin', 'superadmin'] },
      },
      {
        path: 'admin/session-timeout',
        name: 'SessionTimeoutSettings',
        component: () => import('@/views/admin/SessionTimeoutSettings.vue'),
        meta: { requiresAuth: true, roles: ['admin', 'superadmin'] },
      },
      {
        path: 'admin/access',
        name: 'SchoolAccess',
        component: () => import('@/views/superadmin/RolesPermissionsView.vue'),
        meta: { requiresAuth: true, roles: ['admin', 'superadmin'] },
      },
      {
        path: 'superadmin/roles',
        name: 'RolesPermissions',
        component: () => import('@/views/superadmin/RolesPermissionsView.vue'),
        meta: { requiresAuth: true, roles: ['superadmin'] },
      },
      {
        path: 'superadmin/users',
        name: 'SuperadminUsers',
        component: () => import('@/views/superadmin/SuperadminUsersView.vue'),
        meta: { requiresAuth: true, roles: ['superadmin'] },
      },
      {
        path: 'superadmin/registration-requests',
        name: 'RegistrationRequests',
        component: () => import('@/views/superadmin/RegistrationRequestsView.vue'),
        meta: { requiresAuth: true, roles: ['superadmin'] },
      },
      {
        path: 'superadmin/agreements',
        name: 'SuperadminAgreements',
        component: () => import('@/views/superadmin/AgreementsView.vue'),
        meta: { requiresAuth: true, roles: ['superadmin'] },
      },
      {
        path: 'superadmin/company-profile',
        name: 'CompanyProfile',
        component: () => import('@/views/superadmin/CompanyProfileView.vue'),
        meta: { requiresAuth: true, roles: ['superadmin'] },
      },
      {
        path: 'superadmin/sms-service',
        name: 'SmsService',
        component: () => import('@/views/superadmin/SmsServiceView.vue'),
        meta: { requiresAuth: true, roles: ['superadmin'] },
      },
      {
        path: 'superadmin/subscriptions',
        name: 'SchoolSubscriptions',
        component: () => import('@/views/superadmin/SchoolSubscriptionsView.vue'),
        meta: { requiresAuth: true, roles: ['superadmin'] },
      },
      {
        path: 'superadmin/schools/:id/history',
        name: 'SchoolHistory',
        component: () => import('@/views/superadmin/SchoolHistoryView.vue'),
        meta: { requiresAuth: true, roles: ['superadmin'] },
      },
      {
        path: 'admin/academic-years',
        name: 'AcademicYears',
        component: () => import('@/views/admin/AcademicYearsView.vue'),
        meta: { requiresAuth: true, roles: ['accountant', 'admin', 'superadmin', 'academic_pri', 'academic_sec'] },
      },
      {
        path: 'admin/terms',
        name: 'Terms',
        component: () => import('@/views/admin/TermsView.vue'),
        meta: { requiresAuth: true, roles: ['accountant', 'admin', 'superadmin', 'academic_pri', 'academic_sec'] },
      },
      {
        path: 'admin/rollover',
        name: 'Rollover',
        component: () => import('@/views/admin/RolloverWizard.vue'),
        meta: { requiresAuth: true, roles: ['admin'] },
      },
      {
        path: 'admin/bulk-import',
        name: 'BulkImport',
        component: () => import('@/views/admin/BulkImport.vue'),
        meta: { requiresAuth: true, roles: ['admin'] },
      },
      // Budget
      {
        path: 'bajeti',
        name: 'Bajeti',
        component: () => import('@/views/budgets/BudgetView.vue'),
        meta: { requiresAuth: true, roles: ['admin'] },
      },
      // Audit
      {
        path: 'audit',
        name: 'AuditLog',
        component: () => import('@/views/audit/AuditLog.vue'),
        meta: { requiresAuth: true, roles: ['admin'] },
      },
      // Shule modules
      { path: 'usafiri', name: 'Usafiri', component: () => import('@/views/usafiri/UsafiriView.vue'), meta: { requiresAuth: true, plan: 'enterprise' } },
      { path: 'inventory', name: 'Inventory', component: () => import('@/views/inventory/InventoryView.vue'), meta: { requiresAuth: true, plan: 'enterprise' } },
      { path: 'mahudhurio/historia', name: 'MahudhurioHistoria', component: () => import('@/views/mahudhurio/AttendanceHistoryView.vue'), meta: { requiresAuth: true, roles: ['teacher_pri', 'teacher_sec', 'head_teacher', 'headmaster', 'academic_pri', 'academic_sec', 'accountant', 'admin', 'superadmin'] } },
      { path: 'mahudhurio', name: 'Mahudhurio', component: () => import('@/views/mahudhurio/MahudhurioView.vue'), meta: { requiresAuth: true, roles: ['teacher_pri', 'teacher_sec', 'head_teacher', 'headmaster', 'academic_pri', 'academic_sec', 'accountant', 'admin', 'superadmin'] } },
      // Exams (Pro plan): teachers enter marks; heads, coordinators and the owner set exams up.
      { path: 'my-classes', name: 'MyClasses', component: () => import('@/views/teaching/MyClassesView.vue'), meta: { requiresAuth: true, roles: CLASSROOM_ROLES, plan: 'pro' } },
      { path: 'mitihani', name: 'Exams', component: () => import('@/views/exams/ExamListView.vue'), meta: { requiresAuth: true, roles: MARK_ENTRY_ROLES, plan: 'pro' } },
      { path: 'mitihani/mipangilio', name: 'ExamSettings', component: () => import('@/views/exams/ExamSettingsView.vue'), meta: { requiresAuth: true, roles: EXAM_MANAGERS, plan: 'pro' } },
      { path: 'mitihani/mchanganyiko', name: 'ExamCombined', component: () => import('@/views/exams/ExamCombinedView.vue'), meta: { requiresAuth: true, roles: EXAM_STAFF, plan: 'pro' } },
      { path: 'mitihani/:id/alama', name: 'ExamMarks', component: () => import('@/views/exams/MarksEntryView.vue'), meta: { requiresAuth: true, roles: MARK_ENTRY_ROLES, plan: 'pro' } },
      { path: 'mitihani/:id/matokeo', name: 'ExamResults', component: () => import('@/views/exams/ExamResultsView.vue'), meta: { requiresAuth: true, roles: EXAM_STAFF, plan: 'pro' } },
      { path: 'arifa', name: 'Arifa', component: () => import('@/views/arifa/ArifaView.vue'), meta: { requiresAuth: true } },
      // Profile
      { path: 'profile', name: 'Profile', component: () => import('@/views/auth/ProfileView.vue'), meta: { requiresAuth: true } },
      // Stationary
      { path: 'stationary/mine', name: 'MyStationary', component: () => import('@/views/stationary/MyStationaryView.vue'), meta: { requiresAuth: true, roles: ['teacher_pri', 'teacher_sec', 'head_teacher', 'headmaster', 'academic_pri', 'academic_sec'], plan: 'enterprise' } },
      // Self-service payslips — any staff member views their own salary history.
      // superadmin is excluded: it's a platform role with no Employee record in
      // any tenant school, so the page could only ever show "not linked" for it.
      { path: 'my-payslips', name: 'MyPayslips', component: () => import('@/views/payroll/MyPayslipsView.vue'), meta: { requiresAuth: true, roles: ['teacher', 'teacher_pri', 'teacher_sec', 'head_teacher', 'headmaster', 'academic_pri', 'academic_sec', 'accountant', 'admin'], plan: 'pro' } },
      { path: 'stationary/manage', name: 'StationaryManage', component: () => import('@/views/stationary/StationaryManageView.vue'), meta: { requiresAuth: true, roles: ['accountant', 'admin', 'superadmin'], plan: 'enterprise' } },
      // ShuleAI — office and teaching staff with school-wide access; not parents or plain teachers.
      { path: 'ai', name: 'ShuleAI', component: () => import('@/views/ai/AiChatView.vue'), meta: { requiresAuth: true, roles: ['admin', 'accountant', 'head_teacher', 'headmaster', 'academic_pri', 'academic_sec', 'teacher_pri', 'teacher_sec'] } },
    ],
  },
  { path: '/:pathMatch(.*)*', redirect: '/landing' },
]

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes,
})

router.beforeEach((to, _from, next) => {
  // Authentication is now cookie-based (httpOnly shulepay_session).
  // The presence of user data in localStorage is a lightweight proxy for
  // "was logged in" — the server authoritative check happens on the first API call.
  const userStr = localStorage.getItem('shulepay_user')
  const valid = !!userStr && userStr !== 'undefined' && userStr !== 'null'

  // Redirect authenticated users away from the landing page
  if (to.name === 'Landing' && valid) return next('/dashibodi')

  if (!to.meta.requiresAuth) return next()

  if (!valid) return next('/landing')

  // Force password change before accessing any page
  try {
    const raw = localStorage.getItem('shulepay_user')
    const user = raw ? JSON.parse(raw) : null
    if (user?.must_change_password && to.name !== 'ChangePassword') {
      return next('/change-password')
    }
  } catch { }

  if (to.meta.roles) {
    try {
      const raw = localStorage.getItem('shulepay_user')
      const user = raw ? JSON.parse(raw) : null
      if (user?.role && user.role !== 'superadmin' && !to.meta.roles.includes(user.role)) return next('/dashibodi')
    } catch { }
  }

  if (to.meta.plan) {
    try {
      const PLAN_RANK = { basic: 1, pro: 2, enterprise: 3 }
      const raw = localStorage.getItem('shulepay_sub')
      const sub = raw ? JSON.parse(raw) : null
      const inIntroOffer = sub?.in_intro_offer ?? false
      const role = JSON.parse(localStorage.getItem('shulepay_user') ?? 'null')?.role
      if (role === 'superadmin') return next()
      const currentPlan = sub?.plan ?? 'basic'
      const hasAccess = inIntroOffer || (PLAN_RANK[currentPlan] ?? 1) >= (PLAN_RANK[to.meta.plan] ?? 1)
      if (!hasAccess) return next('/dashibodi')
    } catch { }
  }

  next()
})

export default router
