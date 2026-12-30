<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExpenseCategory extends Model
{
    protected $fillable = ['school_id', 'parent_id', 'name', 'type', 'description'];

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    /** The parent category, if this is a subcategory. */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'parent_id');
    }

    /** Direct subcategories of this category. */
    public function subcategories(): HasMany
    {
        return $this->hasMany(ExpenseCategory::class, 'parent_id')->orderBy('name');
    }

    /** True when this category is a top-level (parent) category. */
    public function isParent(): bool
    {
        return $this->parent_id === null;
    }

    /** True when this category is a subcategory. */
    public function isSubcategory(): bool
    {
        return $this->parent_id !== null;
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class, 'category_id');
    }
}
