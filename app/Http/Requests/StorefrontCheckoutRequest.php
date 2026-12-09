<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorefrontCheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];
        foreach (['customer_name', 'customer_phone', 'address', 'reference', 'notes'] as $field) {
            $value = $this->input($field);
            if (is_string($value)) {
                $normalized[$field] = trim($value);
            }
        }
        if (isset($normalized['customer_name'])) {
            $normalized['customer_name'] = preg_replace('/\s+/u', ' ', $normalized['customer_name']);
        }
        if (isset($normalized['customer_phone']) && preg_match('/^\+?[0-9 ()-]+$/D', $normalized['customer_phone'])) {
            $normalized['customer_phone'] = preg_replace('/[ ()-]/', '', $normalized['customer_phone']);
        }
        $this->merge($normalized);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'customer_name' => ['required', 'string', 'max:120'],
            'customer_phone' => ['required', 'string', 'regex:/^\+?[0-9]{7,15}$/D'],
            'fulfillment' => ['required', Rule::in(['delivery', 'pickup'])],
            'address' => ['nullable', 'required_if:fulfillment,delivery', 'string', 'max:500'],
            'reference' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:40'],
            // A legacy client may send a price, but it is never used to price the order.
            'items.*' => ['required', 'array:variant_ulid,quantity,price,configuration,expected_unit_price'],
            'items.*.variant_ulid' => ['required', 'string'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:20'],
            'items.*.expected_unit_price' => ['required_with:items.*.configuration', 'string', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'],
            'items.*.configuration' => ['sometimes', 'array:pizzas'],
            'items.*.configuration.pizzas' => ['required_with:items.*.configuration', 'array', 'min:1', 'max:12'],
            'items.*.configuration.pizzas.*' => ['required', 'array:group,sections,modifiers,toppings'],
            'items.*.configuration.pizzas.*.group' => ['nullable', 'string', 'ulid'],
            'items.*.configuration.pizzas.*.sections' => ['required', 'array', 'min:1', 'max:4'],
            'items.*.configuration.pizzas.*.sections.*' => ['required', 'array:variant'],
            'items.*.configuration.pizzas.*.sections.*.variant' => ['required', 'string', 'ulid'],
            'items.*.configuration.pizzas.*.modifiers' => ['sometimes', 'array', 'max:30'],
            'items.*.configuration.pizzas.*.modifiers.*' => ['required', 'array:option,section_position'],
            'items.*.configuration.pizzas.*.modifiers.*.option' => ['required', 'string', 'ulid'],
            'items.*.configuration.pizzas.*.modifiers.*.section_position' => ['nullable', 'integer', 'min:1', 'max:4'],
            'items.*.configuration.pizzas.*.toppings' => ['sometimes', 'array', 'max:30'],
            'items.*.configuration.pizzas.*.toppings.*' => ['required', 'string', 'ulid'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'customer_name.required' => 'Indica tu nombre y apellido.',
            'customer_phone.required' => 'Indica tu teléfono celular.',
            'customer_phone.regex' => 'Ingresa un número de teléfono válido.',
            'address.required_if' => 'La dirección es obligatoria para delivery.',
            'items.required' => 'Agrega al menos un producto antes de continuar.',
            'items.min' => 'Agrega al menos un producto antes de continuar.',
            'items.*.quantity.integer' => 'La cantidad debe ser un número entero.',
            'items.*.quantity.min' => 'La cantidad debe ser al menos 1.',
            'items.*.quantity.max' => 'La cantidad máxima por producto es 20.',
        ];
    }
}
