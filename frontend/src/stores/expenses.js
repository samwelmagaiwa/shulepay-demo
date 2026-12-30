import { ref, computed } from 'vue'
import { defineStore } from 'pinia'
import api from '@/services/api'

export const useExpensesStore = defineStore('expenses', () => {
  const expenses = ref([])
  // categories: nested array — each top-level item may have a subcategories[] array
  const categories = ref([])
  const loading = ref(false)
  const error = ref('')
  const pagination = ref({})
  // Totals of everything the filters match, not just the page on screen
  const summary = ref({})

  // Flat list of all selectable categories for dropdowns:
  // - If a category has subcategories, only the subcategories are selectable (not the parent)
  // - If a category has no subcategories, the category itself is selectable
  const selectableCategories = computed(() => {
    const result = []
    for (const cat of categories.value) {
      if (cat.subcategories && cat.subcategories.length > 0) {
        for (const sub of cat.subcategories) {
          result.push({ ...sub, _parentName: cat.name })
        }
      } else {
        result.push({ ...cat, _parentName: null })
      }
    }
    return result
  })

  // Flat list including all categories (parents and children) — used for filter dropdowns
  const allCategories = computed(() => {
    const result = []
    for (const cat of categories.value) {
      result.push(cat)
      if (cat.subcategories) result.push(...cat.subcategories)
    }
    return result
  })

  async function fetchExpenses(params = {}) {
    loading.value = true
    error.value = ''
    try {
      const { data } = await api.get('/expenses', { params })
      expenses.value = data.data || data
      pagination.value = data.meta || {}
      summary.value = data.summary || {}
    } catch (e) {
      error.value = e?.response?.data?.message || 'Hitilafu wakati wa kupakia data'
    } finally {
      loading.value = false
    }
  }

  async function fetchCategories() {
    try {
      const { data } = await api.get('/expense-categories')
      categories.value = data.data || data
    } catch (e) {
      categories.value = []
    }
  }

  async function createCategory(payload) {
    const { data } = await api.post('/expense-categories', payload)
    await fetchCategories()
    return data
  }

  async function updateCategory(id, payload) {
    const { data } = await api.put(`/expense-categories/${id}`, payload)
    await fetchCategories()
    return data
  }

  async function deleteCategory(id) {
    const { data } = await api.delete(`/expense-categories/${id}`)
    await fetchCategories()
    return data
  }

  async function createExpense(payload) {
    const { data } = await api.post('/expenses', payload)
    return data
  }

  // Only pending expenses may be edited; the backend enforces that and returns
  // 422 for anything approved, which the caller surfaces rather than swallows.
  async function updateExpense(id, payload) {
    const { data } = await api.put(`/expenses/${id}`, payload)
    return data
  }

  async function approveExpense(id) {
    const { data } = await api.post(`/expenses/${id}/approve`)
    return data
  }

  async function rejectExpense(id, reason) {
    const { data } = await api.post(`/expenses/${id}/reject`, { reason })
    return data
  }

  // an approved expense needs a reason; it is kept in the audit trail
  async function deleteExpense(id, reason) {
    await api.delete(`/expenses/${id}`, { data: reason ? { reason } : {} })
  }

  return {
    expenses, categories, selectableCategories, allCategories, loading, error, pagination, summary,
    fetchExpenses, fetchCategories, createExpense, updateExpense, approveExpense, rejectExpense, deleteExpense,
    createCategory, updateCategory, deleteCategory,
  }
})
