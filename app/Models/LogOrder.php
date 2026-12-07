<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LogOrder extends Model
{
    protected $fillable = [
        'user_id', 'log_product_id', 'api_product_key', 'product_name',
        'quantity', 'unit_cost', 'total_cost', 'amount_usd', 'external_order_id', 
        'status', 'delivered_items', 'provider_order_id', 'provider_charge',
        'api_idempotency_key', 'api_request_hash'
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function product()
    {
        return $this->belongsTo(LogProduct::class, 'log_product_id');
    }
}
