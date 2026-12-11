<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StorefrontSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $nullableString = function (string $key): ?string {
            $raw = $this->input($key);
            if (! is_string($raw) && ! is_numeric($raw)) {
                return null;
            }
            $trimmed = trim((string) $raw);

            return $trimmed === '' ? null : $trimmed;
        };

        $this->merge([
            'commercial_description' => $nullableString('commercial_description'),
            'contact_phone' => $nullableString('contact_phone'),
            'contact_email' => $nullableString('contact_email'),
            'whatsapp_number' => $nullableString('whatsapp_number'),
            'whatsapp_enabled' => $this->boolean('whatsapp_enabled'),
            'facebook_url' => $nullableString('facebook_url'),
            'facebook_enabled' => $this->boolean('facebook_enabled'),
            'instagram_url' => $nullableString('instagram_url'),
            'instagram_enabled' => $this->boolean('instagram_enabled'),
            'tiktok_url' => $nullableString('tiktok_url'),
            'tiktok_enabled' => $this->boolean('tiktok_enabled'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'commercial_description' => ['nullable', 'string', 'max:320'],
            'contact_phone' => ['nullable', 'string', 'max:40', 'regex:/^\+?[0-9][0-9 ()\-]{5,28}$/'],
            'contact_email' => ['nullable', 'string', 'email', 'max:255'],
            'whatsapp_enabled' => ['required', 'boolean'],
            'whatsapp_number' => ['nullable', 'required_if:whatsapp_enabled,true', 'string', 'max:30', 'regex:/^\+?[1-9][0-9 ()\-]{7,24}$/'],
            'facebook_enabled' => ['required', 'boolean'],
            'facebook_url' => ['nullable', 'required_if:facebook_enabled,true', 'string', 'max:500', 'url:http,https'],
            'instagram_enabled' => ['required', 'boolean'],
            'instagram_url' => ['nullable', 'required_if:instagram_enabled,true', 'string', 'max:500', 'url:http,https'],
            'tiktok_enabled' => ['required', 'boolean'],
            'tiktok_url' => ['nullable', 'required_if:tiktok_enabled,true', 'string', 'max:500', 'url:http,https'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $whatsapp = $this->input('whatsapp_number');
                if (is_string($whatsapp) && $whatsapp !== '') {
                    $digits = preg_replace('/\D+/', '', $whatsapp);
                    $length = is_string($digits) ? strlen($digits) : 0;
                    if ($length < 8 || $length > 15) {
                        $validator->errors()->add(
                            'whatsapp_number',
                            'Ingresa un número de WhatsApp válido incluyendo el código de país (por ejemplo, +591 70701234).'
                        );
                    }
                }

                $phone = $this->input('contact_phone');
                if (is_string($phone) && $phone !== '') {
                    $digits = preg_replace('/\D+/', '', $phone);
                    $length = is_string($digits) ? strlen($digits) : 0;
                    if ($length < 6 || $length > 15) {
                        $validator->errors()->add(
                            'contact_phone',
                            'Ingresa un teléfono de contacto válido.'
                        );
                    }
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'commercial_description.max' => 'La descripción comercial no puede superar los 320 caracteres.',
            'contact_phone.regex' => 'El teléfono de contacto solo puede contener números, espacios, guiones, paréntesis y el signo +.',
            'contact_email.email' => 'Ingresa un correo electrónico válido.',
            'whatsapp_number.required_if' => 'Ingresa el número de WhatsApp con código de país para activar el enlace.',
            'whatsapp_number.regex' => 'Ingresa el número de WhatsApp con código de país (por ejemplo, +591 70701234).',
            'facebook_url.required_if' => 'Ingresa la URL de Facebook para activarla.',
            'facebook_url.url' => 'La URL de Facebook debe comenzar con https:// o http://.',
            'instagram_url.required_if' => 'Ingresa la URL de Instagram para activarla.',
            'instagram_url.url' => 'La URL de Instagram debe comenzar con https:// o http://.',
            'tiktok_url.required_if' => 'Ingresa la URL de TikTok para activarla.',
            'tiktok_url.url' => 'La URL de TikTok debe comenzar con https:// o http://.',
        ];
    }
}
