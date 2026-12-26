<?php

namespace App\Http\Requests\Event;

use App\Models\Event;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;

/**
 * Body of POST /events/{event}/upi-qr: multipart with a `qr` image of the organiser's UPI QR code.
 */
class UpdateUpiQrRequest extends FormRequest
{
    public const MAX_KILOBYTES = 5120;

    public function authorize(): bool
    {
        return $this->user()->can('update', $this->event());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'qr' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.self::MAX_KILOBYTES],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if (! $this->event()->acceptsUpi()) {
                    $validator->errors()->add('qr', 'Add your UPI ID before the QR code.');
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['qr.max' => 'The QR code must be 5 MB or smaller.'];
    }

    public function qr(): UploadedFile
    {
        return $this->file('qr');
    }

    private function event(): Event
    {
        return $this->route('event');
    }
}
