// Strings for the school owner's access-control screen. Same keys as access.sw.js.
export default {
  intro: 'Choose what each staff role may do in your school, and fine-tune single people: give one person more, or take something away from them. You cannot grant school-management or cross-school access, and your own access and other owners are managed by the platform administrator.',
  rolesShared: 'On this plan roles are shared by all schools, so you can adjust individual staff members but only the platform administrator can change what a role can do.',
  enforceTitle: 'Enforce permissions',
  on: 'On',
  off: 'Off',
  enforceOff: 'Off: the ticks below are only a record. Staff keep the access their role always had, so nothing changes for anyone. Switch on when you have set things up the way you want.',
  enforceOn: 'On: staff can only do what is ticked for their role or granted to them personally, for students, fees, payments, expenses, payroll, staff, assets, budgets, reports and the other main modules. You never lose access. Switching on gives each role the access it has today, once, so you start from where you are.',
  enforceFailed: 'Could not change this setting. Please try again.',
  groups: {
    dashboard: 'Dashboard', students: 'Students', guardians: 'Guardians', invoices: 'Invoices', payments: 'Payments',
    installments: 'Instalments', refunds: 'Refunds', fee_structures: 'Fee structures', discounts: 'Discounts',
    clearance: 'Clearance', expenses: 'Expenses', petty_cash: 'Petty cash', payroll: 'Payroll', employees: 'Employees',
    suppliers: 'Suppliers', assets: 'Assets', budgets: 'Budgets', attendance: 'Attendance', exams: 'Exams',
    transport: 'Transport', inventory: 'Inventory', reports: 'Reports', sms: 'SMS', users: 'Users',
    schools: 'Schools', audit_log: 'Audit log', access: 'Access',
  },
  verbs: {
    view: 'view', create: 'create', edit: 'edit', delete: 'delete', bulk_import: 'import in bulk', generate: 'generate',
    mark_paid: 'mark as paid', approve: 'approve', dispose: 'dispose', activate: 'activate', mark: 'mark',
    manage: 'manage', adjustment: 'adjust stock', export: 'export', send: 'send', enter_marks: 'enter marks',
    comment: 'write comments', publish: 'publish results', issue: 'issue',
    edit_restricted: '🔒 restrict editing', multi_school: 'Multi-school access',
  },
}
