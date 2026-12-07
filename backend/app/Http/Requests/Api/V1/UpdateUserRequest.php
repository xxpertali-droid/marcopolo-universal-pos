<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use App\Support\RoleHierarchy;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $userId = $this->route('user') ? $this->route('user')->id : $this->route('id');

        return [
            'name' => 'sometimes|required|string|max:255',
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($userId)],
            'phone' => ['nullable', 'string', 'max:20', Rule::unique('users', 'phone')->ignore($userId)],
            'password' => 'sometimes|nullable|string|min:8|regex:/[A-Za-z]/|regex:/[0-9]/|confirmed',
            'role' => ['sometimes', Rule::in(RoleHierarchy::all())],
            'status' => 'sometimes|in:active,inactive,suspended',
            'branch_id' => 'nullable|integer|exists:branches,id',
        ];
    }
}
