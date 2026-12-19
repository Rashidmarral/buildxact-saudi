<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\FixedAssetCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * "we need to manually add categories it should select categorey from
 * the list user have ability to create more categories" — a per-company
 * managed list for the Fixed Asset form's category picker, the same
 * pattern Expense Categories already use (ExpenseCategoryController),
 * simplified: no parent/child grouping or VAT/direct-cost flags — those
 * are expense-specific, not meaningful for an asset register.
 */
class FixedAssetCategoryController extends Controller
{
    public function index(Request $request)
    {
        FixedAssetCategory::seedDefaults(Auth::user()->company_id);

        $categories = FixedAssetCategory::withCount('fixedAssets')
            ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%'.$request->query('search').'%'))
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        return view('user.fixed-asset-categories.index', compact('categories'));
    }

    public function create()
    {
        return view('user.fixed-asset-categories.form', ['category' => new FixedAssetCategory]);
    }

    public function store(Request $request)
    {
        $category = FixedAssetCategory::create($this->validated($request));

        AuditLog::record('fixed_asset_category.create', $category, __('Created fixed asset category :name', ['name' => $category->name]));

        return redirect()->route('app.fixed-asset-categories.index')->with('status', __('Category added.'));
    }

    public function edit(FixedAssetCategory $fixedAssetCategory)
    {
        return view('user.fixed-asset-categories.form', ['category' => $fixedAssetCategory]);
    }

    public function update(Request $request, FixedAssetCategory $fixedAssetCategory)
    {
        $fixedAssetCategory->update($this->validated($request, $fixedAssetCategory));

        AuditLog::record('fixed_asset_category.update', $fixedAssetCategory, __('Updated fixed asset category :name', ['name' => $fixedAssetCategory->name]));

        return redirect()->route('app.fixed-asset-categories.index')->with('status', __('Category updated.'));
    }

    public function destroy(FixedAssetCategory $fixedAssetCategory)
    {
        if ($fixedAssetCategory->fixedAssets()->exists()) {
            return back()->withErrors(['fixed_asset_category' => __('This category has assets registered against it and cannot be deleted. Deactivate it instead.')]);
        }

        AuditLog::record('fixed_asset_category.delete', $fixedAssetCategory, __('Deleted fixed asset category :name', ['name' => $fixedAssetCategory->name]));

        $fixedAssetCategory->delete();

        return redirect()->route('app.fixed-asset-categories.index')->with('status', __('Category deleted.'));
    }

    private function validated(Request $request, ?FixedAssetCategory $category = null): array
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'name' => [
                'required', 'string', 'max:255',
                Rule::unique('fixed_asset_categories', 'name')
                    ->where(fn ($q) => $q->where('company_id', $companyId))
                    ->ignore($category?->id),
            ],
            'name_ar' => ['nullable', 'string', 'max:255'],
        ]);

        $data['is_active'] = $request->boolean('is_active', true);

        return $data;
    }
}
