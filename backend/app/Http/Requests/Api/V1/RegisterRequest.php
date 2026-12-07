<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class RegisterRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'phone' => 'required|string|unique:users,phone|min:10|max:20',
            'password' => 'required|string|min:8|regex:/[A-Za-z]/|regex:/[0-9]/|confirmed',
        ];
    }

    public function messages(): array
    {
        return [
            'email.unique' => 'This email is already registered',
            'phone.unique' => 'This phone number is already registered',
            'password.min' => 'Password must be at least 8 characters',
            'password.regex' => 'Password must contain at least one letter and one number',
            'password.confirmed' => 'Password confirmation does not match',
        ];
    }
}
