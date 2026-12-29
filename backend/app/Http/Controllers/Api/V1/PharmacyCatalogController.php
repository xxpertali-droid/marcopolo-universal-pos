<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\ActiveIngredient;
use App\Models\DosageForm;
use App\Models\DrugInteraction;
use App\Models\GenericMedicine;
use App\Models\MedicineAlternative;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Pharmacy reference catalogs: generic medicines, active ingredients, dosage
 * forms, medicine alternatives and drug–drug interaction reference data.
 *
 * Every catalog is business-scoped (a record created under the medical vertical
 * is invisible under any other). The whole controller is mounted behind the
 * medical `prescriptions` module gate, so no other vertical can reach it.
 *
 * Interaction and alternative data is REFERENCE INFORMATION: it is surfaced to
 * the pharmacist as a warning/suggestion and never makes a clinical decision.
 */
class PharmacyCatalogController extends Controller
{
    use GuardsBusinessType;

    // ------------------------------------------------------------------
    // Generic medicines
    // ------------------------------------------------------------------
    public function generics(Request $request)
    {
        $rows = GenericMedicine::inActiveBusiness()
            ->when($request->filled('q'), fn ($q) => $q->where('name', 'like', '%'.trim($request->string('q')).'%'))
            ->withCount('products')
            ->orderBy('name')
            ->get();

        return $this->ok($rows, 'Generic medicines retrieved');
    }

    public function storeGeneric(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
        ]);
        $data['business_type'] = Setting::activeBusinessType();

        $row = GenericMedicine::create($data);

        return $this->ok($row, 'Generic medicine created', 201);
    }

    public function updateGeneric(Request $request, GenericMedicine $generic)
    {
        $this->assertInActiveBusiness($generic);
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
        ]);
        $generic->update($data);

        return $this->ok($generic->fresh(), 'Generic medicine updated');
    }

    public function destroyGeneric(GenericMedicine $generic)
    {
        $this->assertInActiveBusiness($generic);
        $generic->delete();

        return $this->ok(null, 'Generic medicine deleted');
    }

    // ------------------------------------------------------------------
    // Active ingredients
    // ------------------------------------------------------------------
    public function ingredients(Request $request)
    {
        $rows = ActiveIngredient::inActiveBusiness()
            ->when($request->filled('q'), fn ($q) => $q->where('name', 'like', '%'.trim($request->string('q')).'%'))
            ->orderBy('name')
            ->get();

        return $this->ok($rows, 'Active ingredients retrieved');
    }

    public function storeIngredient(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
        ]);
        $data['business_type'] = Setting::activeBusinessType();

        $row = ActiveIngredient::create($data);

        return $this->ok($row, 'Active ingredient created', 201);
    }

    public function updateIngredient(Request $request, ActiveIngredient $ingredient)
    {
        $this->assertInActiveBusiness($ingredient);
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
        ]);
        $ingredient->update($data);

        return $this->ok($ingredient->fresh(), 'Active ingredient updated');
    }

    public function destroyIngredient(ActiveIngredient $ingredient)
    {
        $this->assertInActiveBusiness($ingredient);
        $ingredient->delete();

        return $this->ok(null, 'Active ingredient deleted');
    }

    // ------------------------------------------------------------------
    // Dosage forms
    // ------------------------------------------------------------------
    public function dosageForms(Request $request)
    {
        $rows = DosageForm::inActiveBusiness()->orderBy('name')->get();

        return $this->ok($rows, 'Dosage forms retrieved');
    }

    public function storeDosageForm(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'description' => 'nullable|string|max:500',
        ]);
        $data['business_type'] = Setting::activeBusinessType();

        $row = DosageForm::create($data);

        return $this->ok($row, 'Dosage form created', 201);
    }

    public function updateDosageForm(Request $request, DosageForm $dosageForm)
    {
        $this->assertInActiveBusiness($dosageForm);
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'description' => 'nullable|string|max:500',
        ]);
        $dosageForm->update($data);

        return $this->ok($dosageForm->fresh(), 'Dosage form updated');
    }

    public function destroyDosageForm(DosageForm $dosageForm)
    {
        $this->assertInActiveBusiness($dosageForm);
        $dosageForm->delete();

        return $this->ok(null, 'Dosage form deleted');
    }

    // ------------------------------------------------------------------
    // Medicine alternatives (reference)
    // ------------------------------------------------------------------
    public function alternatives(Request $request)
    {
        $query = MedicineAlternative::query()
            ->where(Setting::activeBusinessScope())
            ->with(['product:id,name,generic_name,dosage_strength,selling_price', 'alternative:id,name,generic_name,dosage_strength,selling_price']);

        if ($request->filled('product_id')) {
            $query->where('product_id', (int) $request->input('product_id'));
        }

        return $this->ok($query->get(), 'Medicine alternatives retrieved');
    }

    public function storeAlternative(Request $request)
    {
        $data = $request->validate([
            'product_id' => 'required|integer|exists:products,id',
            'alternative_product_id' => 'required|integer|exists:products,id|different:product_id',
            'note' => 'nullable|string|max:255',
            'source' => 'nullable|string|max:120',
        ]);

        // Both medicines must belong to the active business.
        foreach ([$data['product_id'], $data['alternative_product_id']] as $pid) {
            $product = Product::find($pid);
            if (! $product || ! $this->belongsToActiveBusiness($product->business_type)) {
                abort(403, 'A medicine belongs to another business type.');
            }
        }

        $row = MedicineAlternative::updateOrCreate(
            ['product_id' => $data['product_id'], 'alternative_product_id' => $data['alternative_product_id']],
            [
                'note' => $data['note'] ?? null,
                'source' => $data['source'] ?? null,
                'business_type' => Setting::activeBusinessType(),
            ]
        );

        return $this->ok($row, 'Medicine alternative saved', 201);
    }

    public function destroyAlternative(MedicineAlternative $alternative)
    {
        $this->assertInActiveBusiness($alternative);
        $alternative->delete();

        return $this->ok(null, 'Medicine alternative removed');
    }

    // ------------------------------------------------------------------
    // Drug interaction reference data
    // ------------------------------------------------------------------
    public function interactions(Request $request)
    {
        $query = DrugInteraction::query()->where(Setting::activeBusinessScope());

        if ($request->filled('q')) {
            $s = trim($request->string('q'));
            $query->where(fn ($w) => $w
                ->where('ingredient_a', 'like', "%{$s}%")
                ->orWhere('ingredient_b', 'like', "%{$s}%"));
        }
        if ($request->filled('severity')) {
            $query->where('severity', $request->input('severity'));
        }

        return $this->ok($query->orderBy('severity')->orderBy('ingredient_a')->get(), 'Drug interactions retrieved');
    }

    public function storeInteraction(Request $request)
    {
        $data = $request->validate([
            'ingredient_a' => 'required|string|max:120',
            'ingredient_b' => 'required|string|max:120|different:ingredient_a',
            'severity' => ['required', Rule::in(DrugInteraction::SEVERITIES)],
            'description' => 'nullable|string|max:2000',
            'management' => 'nullable|string|max:2000',
            'source' => 'nullable|string|max:160',
        ]);
        $data['business_type'] = Setting::activeBusinessType();

        $row = DrugInteraction::create($data);

        return $this->ok($row, 'Drug interaction created', 201);
    }

    public function updateInteraction(Request $request, DrugInteraction $interaction)
    {
        $this->assertInActiveBusiness($interaction);
        $data = $request->validate([
            'ingredient_a' => 'required|string|max:120',
            'ingredient_b' => 'required|string|max:120',
            'severity' => ['required', Rule::in(DrugInteraction::SEVERITIES)],
            'description' => 'nullable|string|max:2000',
            'management' => 'nullable|string|max:2000',
            'source' => 'nullable|string|max:160',
        ]);
        $interaction->update($data);

        return $this->ok($interaction->fresh(), 'Drug interaction updated');
    }

    public function destroyInteraction(DrugInteraction $interaction)
    {
        $this->assertInActiveBusiness($interaction);
        $interaction->delete();

        return $this->ok(null, 'Drug interaction deleted');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------
    private function ok($data, string $message, int $status = 200)
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
        ], $status);
    }
}
