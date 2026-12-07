<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class VirtualNumberOrder extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'api_order_id',
        'api_idempotency_key',
        'api_request_hash',
        'phone_number',
        'country',
        'operator',
        'server',
        'provider_key',
        'daisy_extra_activation_id',
        'daisy_extra_activation_status',
        'daisy_extra_activation_requested_at',
        'daisy_extra_activation_fee',
        'daisy_extra_sms_code',
        'daisy_extra_sms_text',
        'product',
        'cost',
        'provider_cost',
        'provider_supplier_id',
        'provider_quote_usd',
        'provider_returned_operator',
        'status',
        'sms_text',
        'sms_code',
        'expires_at',
        'cancel_available_at',
        'fivesim_id',
        'coupon_code',
        'discount',
    ];

    public function setFivesimIdAttribute($value): void
    {
        $this->attributes['api_order_id'] = $value;
    }

    public function getFivesimIdAttribute(): ?string
    {
        return $this->attributes['api_order_id'] ?? null;
    }

    protected $hidden = ['provider_key'];

    protected $appends = ['supports_resend', 'resend_fee_notice', 'resend_fee_label'];

    public function getSupportsResendAttribute(): bool
    {
        return true;
    }

    public function getResendFeeLabelAttribute(): string
    {
        if (($this->provider_key ?? null) !== 'daisysms') {
            return 'Resend Code / Reuse';
        }

        $rate = 1500.0;
        try {
            $rate = (float) app(\App\Services\ProductPricingService::class)
                ->getFixRate(\App\Services\ProductPricingService::PRODUCT_VIRTUAL_NUMBERS);
        } catch (\Throwable $e) {
            $rate = (float) Setting::get('provider_usd_rate', 1500.0);
        }

        return '₦' . number_format(0.20 * max(1.0, $rate), 2);
    }

    public function getResendFeeNoticeAttribute(): ?string
    {
        return ($this->provider_key ?? null) === 'daisysms'
            ? $this->resend_fee_label . ' (USD $0.20 at the current Virtual Numbers exchange rate) is deducted when you request another SMS.'
            : null;
    }

    protected $casts = [
        'expires_at' => 'datetime',
        'cancel_available_at' => 'datetime',
        'daisy_extra_activation_requested_at' => 'datetime',
        'daisy_extra_activation_fee' => 'decimal:4',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
