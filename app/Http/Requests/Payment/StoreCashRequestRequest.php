<?php

namespace App\Http\Requests\Payment;

use App\Enums\PaymentMethod;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Body of POST /events/{event}/cash-requests:
 * `{ "amount": 1001, "method"?: "cash"|"upi", "utr"?: "412345678901", "member_id"?: 12, "note"?: "..." }`.
 * For UPI, the 12-digit UTR and a `screenshot` image (sent as multipart) are both optional proof.
 */
class StoreCashRequestRequest extends ContributionRequest
{
    public const MAX_AMOUNT = 10_000_000;

    public const MAX_SCREENSHOT_KILOBYTES = 5120;

    protected function maxAmount(): int
    {
        return self::MAX_AMOUNT;
    }

    /**
     * UPI apps often show the UTR with spaces: keep the digits only.
     */
    protected function prepareForValidation(): void
    {
        if ($this->filled('utr')) {
            $this->merge(['utr' => preg_replace('/\s+/', '', (string) $this->input('utr'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isUpi = $this->input('method') === PaymentMethod::Upi->value;

        return [
            ...parent::rules(),
            'method' => ['sometimes', Rule::enum(PaymentMethod::class)->only(PaymentMethod::organiserConfirmed())],
            'utr' => [
                'nullable',
                Rule::prohibitedIf(! $isUpi),
                'regex:/^[0-9]{12}$/',
            ],
            'screenshot' => [
                'nullable',
                Rule::prohibitedIf(! $isUpi),
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:'.self::MAX_SCREENSHOT_KILOBYTES,
            ],
            'note' => ['nullable', 'string', 'max:250'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($this->input('method') === PaymentMethod::Upi->value && ! $this->event()->acceptsUpi()) {
                    $validator->errors()->add('method', "The organiser hasn't added a UPI ID for this event.");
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
            ...parent::messages(),
            'utr.regex' => 'The UPI reference (UTR) is the 12-digit number in your UPI app.',
            'utr.prohibited' => 'A UPI reference is only needed for UPI payments.',
            'screenshot.prohibited' => 'A screenshot is only needed for UPI payments.',
            'screenshot.max' => 'The screenshot must be 5 MB or smaller.',
        ];
    }

    public function paymentMethod(): PaymentMethod
    {
        return PaymentMethod::from($this->validated('method', PaymentMethod::Cash->value));
    }

    public function utr(): ?string
    {
        return $this->validated('utr');
    }

    public function screenshot(): ?UploadedFile
    {
        return $this->file('screenshot');
    }

    public function note(): ?string
    {
        return $this->validated('note');
    }
}
