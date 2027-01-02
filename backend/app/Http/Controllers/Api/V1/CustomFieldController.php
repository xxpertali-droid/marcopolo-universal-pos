<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CustomFieldDefinition;
use App\Models\CustomFieldValue;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Custom fields for the GENERAL business vertical.
 *
 * An authorized admin defines fields (product / customer / supplier /
 * service_order) and attaches values to any subject. Definitions are
 * business-scoped and isolated per vertical by the `custom_fields` module gate;
 * values are EAV so no schema change is needed to add a field. Validation is
 * enforced server-side (a required field can never be saved blank, and a
 * select value must come from the definition's options) so custom
 * configuration can never bypass financial/data validation.
 */
class CustomFieldController extends Controller
{
    /**
     * List field definitions for the active business.
     */
    public function index(Request $request)
    {
        $query = CustomFieldDefinition::query()
            ->where(fn ($q) => $q->whereNull('business_type')->orWhere('business_type', Setting::activeBusinessType()))
            ->when($request->filled('applies_to'), fn ($q) => $q->where('applies_to', $request->string('applies_to')))
            ->orderBy('sort_order')
            ->orderBy('id');

        return response()->json([
            'success' => true,
            'message' => 'Custom field definitions retrieved',
            'data' => $query->get()->map(fn ($d) => $this->present($d)),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'applies_to' => ['required', Rule::in(CustomFieldDefinition::APPLIES_TO)],
            'field_key' => 'required|string|max:80|regex:/^[a-z][a-z0-9_]*$/',
            'label' => 'required|string|max:150',
            'field_type' => ['required', Rule::in(CustomFieldDefinition::FIELD_TYPES)],
            'options' => 'nullable|array',
            'options.*' => 'string|max:150',
            'is_required' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
            'sort_order' => 'nullable|integer|min:0',
        ]);

        $this->assertUniqueKey($data['applies_to'], $data['field_key']);

        $definition = CustomFieldDefinition::create([
            'business_type' => Setting::activeBusinessType(),
            'applies_to' => $data['applies_to'],
            'field_key' => $data['field_key'],
            'label' => $data['label'],
            'field_type' => $data['field_type'],
            'options' => $data['options'] ?? null,
            'is_required' => $data['is_required'] ?? false,
            'is_active' => $data['is_active'] ?? true,
            'sort_order' => $data['sort_order'] ?? 0,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Custom field created',
            'data' => $this->present($definition),
        ], 201);
    }

    public function update(Request $request, CustomFieldDefinition $definition)
    {
        $this->assertOwned($definition);

        $data = $request->validate([
            'label' => 'sometimes|string|max:150',
            'options' => 'nullable|array',
            'options.*' => 'string|max:150',
            'is_required' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
            'sort_order' => 'nullable|integer|min:0',
        ]);

        $definition->update([
            'label' => $data['label'] ?? $definition->label,
            'options' => array_key_exists('options', $data) ? $data['options'] : $definition->options,
            'is_required' => $data['is_required'] ?? $definition->is_required,
            'is_active' => $data['is_active'] ?? $definition->is_active,
            'sort_order' => $data['sort_order'] ?? $definition->sort_order,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Custom field updated',
            'data' => $this->present($definition->fresh()),
        ]);
    }

    public function destroy(CustomFieldDefinition $definition)
    {
        $this->assertOwned($definition);
        $definition->delete(); // values cascade

        return response()->json(['success' => true, 'message' => 'Custom field deleted']);
    }

    /**
     * Read the values attached to a subject.
     */
    public function values(Request $request)
    {
        $data = $request->validate([
            'subject_type' => ['required', Rule::in(CustomFieldDefinition::APPLIES_TO)],
            'subject_id' => 'required|integer|min:1',
        ]);

        $values = CustomFieldValue::where('subject_type', $data['subject_type'])
            ->where('subject_id', $data['subject_id'])
            ->with('definition')
            ->get()
            ->filter(fn ($v) => $this->definitionBelongsToActiveBusiness($v->definition))
            ->map(fn ($v) => [
                'definition_id' => $v->definition_id,
                'field_key' => $v->definition?->field_key,
                'label' => $v->definition?->label,
                'value' => $v->value,
            ])
            ->values();

        return response()->json(['success' => true, 'message' => 'Custom field values retrieved', 'data' => $values]);
    }

    /**
     * Bulk upsert values for a subject (idempotent; validation enforced).
     */
    public function saveValues(Request $request)
    {
        $data = $request->validate([
            'subject_type' => ['required', Rule::in(CustomFieldDefinition::APPLIES_TO)],
            'subject_id' => 'required|integer|min:1',
            'values' => 'nullable|array',
            'values.*.definition_id' => 'required|integer|exists:custom_field_definitions,id',
            'values.*.value' => 'nullable|string|max:2000',
        ]);

        $saved = [];
        foreach ($data['values'] ?? [] as $entry) {
            $definition = CustomFieldDefinition::find($entry['definition_id']);
            if (! $this->definitionBelongsToActiveBusiness($definition)) {
                continue;
            }
            if ($definition->applies_to !== $data['subject_type']) {
                throw ValidationException::withMessages([
                    'values' => "Field \"{$definition->label}\" does not apply to {$data['subject_type']}.",
                ]);
            }
            // Server-side validation so a required field or an invalid select
            // value can never be saved (custom config cannot bypass validation).
            $this->validateValue($definition, $entry['value'] ?? null);

            CustomFieldValue::updateOrCreate(
                [
                    'definition_id' => $definition->id,
                    'subject_type' => $data['subject_type'],
                    'subject_id' => $data['subject_id'],
                ],
                ['value' => $entry['value'] ?? null]
            );
            $saved[] = $definition->id;
        }

        return response()->json([
            'success' => true,
            'message' => 'Custom field values saved',
            'data' => ['saved' => $saved],
        ]);
    }

    private function validateValue(CustomFieldDefinition $definition, ?string $value): void
    {
        if ($definition->is_required && ($value === null || trim($value) === '')) {
            throw ValidationException::withMessages([
                'values' => "\"{$definition->label}\" is required.",
            ]);
        }

        if (in_array($definition->field_type, ['select', 'multiselect'], true)) {
            $options = $definition->options ?? [];
            if ($definition->field_type === 'select') {
                if ($value !== null && $value !== '' && ! in_array($value, $options, true)) {
                    throw ValidationException::withMessages([
                        'values' => "\"{$definition->label}\" must be one of: ".implode(', ', $options).'.',
                    ]);
                }
            } else {
                $picked = $value ? array_values(array_filter(array_map('trim', explode(',', $value)))) : [];
                foreach ($picked as $option) {
                    if (! in_array($option, $options, true)) {
                        throw ValidationException::withMessages([
                            'values' => "\"{$definition->label}\" contains an invalid option: {$option}.",
                        ]);
                    }
                }
            }
        }
    }

    private function assertUniqueKey(string $appliesTo, string $fieldKey): void
    {
        $exists = CustomFieldDefinition::where('applies_to', $appliesTo)
            ->where('field_key', $fieldKey)
            ->where(fn ($q) => $q->whereNull('business_type')->orWhere('business_type', Setting::activeBusinessType()))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'field_key' => "A custom field with key \"{$fieldKey}\" already exists for {$appliesTo}.",
            ]);
        }
    }

    private function assertOwned(CustomFieldDefinition $definition): void
    {
        if (! $this->definitionBelongsToActiveBusiness($definition)) {
            abort(403, 'This custom field belongs to another business type.');
        }
    }

    private function definitionBelongsToActiveBusiness(?CustomFieldDefinition $definition): bool
    {
        if (! $definition) {
            return false;
        }

        return $definition->business_type === null || $definition->business_type === Setting::activeBusinessType();
    }

    private function present(CustomFieldDefinition $d): array
    {
        return [
            'id' => $d->id,
            'business_type' => $d->business_type,
            'applies_to' => $d->applies_to,
            'field_key' => $d->field_key,
            'label' => $d->label,
            'field_type' => $d->field_type,
            'options' => $d->options ?? [],
            'is_required' => (bool) $d->is_required,
            'is_active' => (bool) $d->is_active,
            'sort_order' => (int) $d->sort_order,
            'created_at' => $d->created_at,
        ];
    }
}
