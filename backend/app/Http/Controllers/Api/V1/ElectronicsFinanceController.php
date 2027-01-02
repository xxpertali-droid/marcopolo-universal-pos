<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\InstallmentPayment;
use App\Models\InstallmentPlan;
use App\Models\Setting;
use Illuminate\Http\Request;

/**
 * Financing management for installment / EMI sales: provider details, approval,
 * processing fees and a per-provider portfolio summary.
 */
class ElectronicsFinanceController extends Controller
{
    use GuardsBusinessType;

    public function approve(Request $request, InstallmentPlan $installmentPlan)
    {
        $this->assertInActiveBusiness($installmentPlan);
        $data = $request->validate([
            'finance_provider' => 'nullable|string|max:100',
            'finance_reference' => 'nullable|string|max:100',
            'processing_fee' => 'nullable|numeric|min:0',
        ]);

        $installmentPlan->update(array_merge($data, [
            'approved_at' => $installmentPlan->approved_at ?? now(),
        ]));

        return response()->json([
            'success' => true,
            'message' => 'Financing approved',
            'data' => [
                'id' => $installmentPlan->id,
                'plan_number' => $installmentPlan->plan_number,
                'status' => $installmentPlan->status,
                'finance_provider' => $installmentPlan->finance_provider,
                'finance_reference' => $installmentPlan->finance_reference,
                'processing_fee' => (float) $installmentPlan->processing_fee,
                'approved_at' => $installmentPlan->approved_at?->toDateTimeString(),
            ],
        ]);
    }

    /**
     * Financing portfolio grouped by provider.
     */
    public function providers(Request $request)
    {
        $plans = InstallmentPlan::with('payments')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            })->get();

        $groups = $plans->groupBy(fn ($p) => $p->finance_provider ?: 'in-house')->map(function ($group, $provider) {
            $financed = round($group->sum('financed_amount'), 2);
            $paid = round($group->sum(fn ($p) => $p->totalPaid()), 2);

            return [
                'provider' => $provider,
                'plans' => $group->count(),
                'active' => $group->where('status', InstallmentPlan::ACTIVE)->count(),
                'defaulted' => $group->where('status', InstallmentPlan::DEFAULTED)->count(),
                'financed_amount' => $financed,
                'collected' => $paid,
                'outstanding' => round(max(0, $financed - $paid), 2),
                'processing_fees' => round($group->sum('processing_fee'), 2),
                'overdue_installments' => $group->sum(fn ($p) => $p->payments->where('status', InstallmentPayment::OVERDUE)->count()),
            ];
        })->values();

        return response()->json([
            'success' => true,
            'message' => 'Financing providers retrieved',
            'data' => [
                'totals' => [
                    'plans' => $plans->count(),
                    'financed_amount' => round($plans->sum('financed_amount'), 2),
                    'collected' => round($plans->sum(fn ($p) => $p->totalPaid()), 2),
                    'outstanding' => round($plans->sum(fn ($p) => max(0, (float) $p->financed_amount - $p->totalPaid())), 2),
                ],
                'providers' => $groups,
            ],
        ]);
    }
}
