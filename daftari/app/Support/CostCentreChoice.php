<?php

namespace App\Support;

use App\Models\Company;
use App\Models\CostCenter;
use App\Models\CostCenterLink;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;

/**
 * The cost-centre dropdown on the document forms (invoice, bill, direct
 * expense, expense claim). Invoices and bills keep using CostCenterLink so
 * the Cost Centres page, the retag tool and the P&L by cost centre all keep
 * working; a form choice is simply a single 100% link.
 */
class CostCentreChoice
{
    /** Active cost centres this company may pick — empty when the plan lacks the feature. */
    public static function available(?Company $company): Collection
    {
        if (! $company || ! $company->hasFeature('cost_centers')) {
            return new Collection;
        }

        $scope = $company->costCenterScopeTypes();

        return CostCenter::where('company_id', $company->id)
            ->where('is_active', true)
            ->when($scope !== [], fn ($q) => $q->whereIn('type', $scope))
            ->orderBy('name')
            ->get();
    }

    public static function rule(int $companyId): array
    {
        return ['nullable', Rule::exists('cost_centers', 'id')->where('company_id', $companyId)->where('is_active', true)];
    }

    /**
     * What the form should show for a document that already has links:
     * 'id' when exactly one link carries 100% (editable here), otherwise
     * 'split' = how many links there are (edited on the Cost Centres page).
     *
     * @return array{id: ?int, split: int}
     */
    public static function currentFor(string $entityType, ?int $entityId): array
    {
        if (! $entityId) {
            return ['id' => null, 'split' => 0];
        }

        $links = CostCenterLink::where('entity_type', $entityType)->where('entity_id', $entityId)->get();

        if ($links->isEmpty()) {
            return ['id' => null, 'split' => 0];
        }

        if ($links->count() === 1 && (float) $links->first()->allocation_percent >= 99.99) {
            return ['id' => (int) $links->first()->cost_center_id, 'split' => 0];
        }

        return ['id' => null, 'split' => $links->count()];
    }

    /** Replace a document's links with one 100% link, or clear them. */
    public static function sync(int $companyId, string $entityType, int $entityId, ?int $costCenterId): void
    {
        CostCenterLink::where('company_id', $companyId)
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->delete();

        if ($costCenterId) {
            CostCenterLink::create([
                'company_id' => $companyId,
                'cost_center_id' => $costCenterId,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'allocation_percent' => 100,
            ]);
        }
    }
}
