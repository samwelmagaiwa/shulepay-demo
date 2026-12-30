<?php

namespace App\Http\Controllers\Accountant;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExpenseCategoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = ExpenseCategory::with('subcategories');

        if (! $this->isTenantMode()) {
            $schoolId = $this->schoolIdForQuery($request);
            if ($schoolId) {
                $query->where(function ($q) use ($schoolId) {
                    $q->whereNull('school_id')->orWhere('school_id', $schoolId);
                });
            }
        }

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        // Return only top-level categories with their subcategories nested.
        // The flat list of all categories (parent + children) the frontend
        // already assembles from the nested structure as needed.
        $query->whereNull('parent_id')->orderBy('name');

        $categories = $query->get()->map(function ($cat) {
            return [
                'id' => $cat->id,
                'parent_id' => null,
                'name' => $cat->name,
                'type' => $cat->type,
                'description' => $cat->description,
                'subcategories' => $cat->subcategories->map(fn ($sub) => [
                    'id' => $sub->id,
                    'parent_id' => $sub->parent_id,
                    'name' => $sub->name,
                    'type' => $sub->type,
                    'description' => $sub->description,
                ]),
            ];
        });

        return response()->json($categories);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|min:2|max:100',
            'type' => 'required|in:operational,capital,staff,other',
            'description' => 'nullable|string|max:500',
            'parent_id' => 'nullable|integer|exists:expense_categories,id',
        ]);

        // A subcategory cannot itself be a parent — only one level of nesting allowed.
        if (! empty($data['parent_id'])) {
            $parent = ExpenseCategory::find($data['parent_id']);
            if (! $parent || $parent->parent_id !== null) {
                return response()->json([
                    'message' => __('messages.subcategory_nesting_not_allowed'),
                    'errors' => ['parent_id' => [__('messages.subcategory_nesting_not_allowed')]],
                ], 422);
            }
            // Subcategories inherit the parent's type — they cannot have a different accounting type
            $data['type'] = $parent->type;
        }

        if (! $this->isTenantMode()) {
            $schoolId = $this->schoolIdForQuery($request);
            if ($schoolId) {
                $data['school_id'] = $schoolId;
            }
        }

        $category = ExpenseCategory::create($data);
        AuditLog::record('expense_category.created', $category, [], $data);

        return response()->json($this->formatCategory($category->load('subcategories')), 201);
    }

    public function update(Request $request, ExpenseCategory $expenseCategory): JsonResponse
    {
        $data = $request->validate([
            'name' => 'sometimes|required|string|min:2|max:100',
            'type' => 'sometimes|required|in:operational,capital,staff,other',
            'description' => 'nullable|string|max:500',
            'parent_id' => 'nullable|integer|exists:expense_categories,id',
        ]);

        // Cannot move a parent-category under itself or under one of its own children.
        if (array_key_exists('parent_id', $data) && $data['parent_id'] !== null) {
            if ($data['parent_id'] === $expenseCategory->id) {
                return response()->json(['message' => __('messages.category_cannot_be_own_parent'), 'errors' => ['parent_id' => [__('messages.category_cannot_be_own_parent')]]], 422);
            }
            $proposedParent = ExpenseCategory::find($data['parent_id']);
            if (! $proposedParent || $proposedParent->parent_id !== null) {
                return response()->json(['message' => __('messages.subcategory_nesting_not_allowed'), 'errors' => ['parent_id' => [__('messages.subcategory_nesting_not_allowed')]]], 422);
            }
            // Cannot re-parent a category that already has subcategories (would create grandchildren)
            if ($expenseCategory->subcategories()->exists()) {
                return response()->json(['message' => __('messages.category_has_subcategories'), 'errors' => ['parent_id' => [__('messages.category_has_subcategories')]]], 422);
            }
            $data['type'] = $proposedParent->type;
        }

        $before = $expenseCategory->toArray();
        $expenseCategory->update($data);

        // If the type changed on a parent, cascade it to all subcategories
        if (isset($data['type']) && $expenseCategory->isParent()) {
            ExpenseCategory::where('parent_id', $expenseCategory->id)
                ->update(['type' => $data['type']]);
        }

        AuditLog::record('expense_category.updated', $expenseCategory, $before, $data);

        return response()->json($this->formatCategory($expenseCategory->fresh('subcategories')));
    }

    public function destroy(ExpenseCategory $expenseCategory): JsonResponse
    {
        // Count expenses filed directly against this category
        $inUse = $expenseCategory->expenses()->count();

        // Count expenses filed against any of its subcategories
        if ($expenseCategory->isParent()) {
            $subIds = $expenseCategory->subcategories()->pluck('id');
            $inUse += Expense::whereIn('category_id', $subIds)->count();
        }

        if ($inUse > 0) {
            return response()->json([
                'message' => "This category is used by {$inUse} expense(s) and cannot be deleted. Re-file those expenses under another category first.",
                'expenses_count' => $inUse,
            ], 422);
        }

        // Safe to delete — subcategories will have their parent_id nulled (nullOnDelete constraint)
        AuditLog::record('expense_category.deleted', $expenseCategory, $expenseCategory->toArray(), []);
        $expenseCategory->delete();

        return response()->json(['message' => __('messages.category_deleted')]);
    }

    private function formatCategory(ExpenseCategory $cat): array
    {
        return [
            'id' => $cat->id,
            'parent_id' => $cat->parent_id,
            'name' => $cat->name,
            'type' => $cat->type,
            'description' => $cat->description,
            'subcategories' => ($cat->subcategories ?? collect())->map(fn ($sub) => [
                'id' => $sub->id,
                'parent_id' => $sub->parent_id,
                'name' => $sub->name,
                'type' => $sub->type,
                'description' => $sub->description,
            ])->values(),
        ];
    }
}
