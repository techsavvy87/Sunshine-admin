<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Delivery record of one grace period reminder to one facility owner.
 */
class PlatformInvoiceReminder extends Model
{
    protected $fillable = [
        'platform_invoice_id',
        'user_id',
        'stage',
        'notified_at',
        'emailed_at',
        'email_attempts',
    ];

    protected $casts = [
        'notified_at' => 'datetime',
        'emailed_at' => 'datetime',
        'email_attempts' => 'integer',
    ];
}
