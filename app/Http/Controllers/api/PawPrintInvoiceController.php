<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Services\PlatformInvoice\PlatformInvoiceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Receives platform subscription invoices from the PawPrint WordPress site.
 * Authenticated by the VerifyPawPrintSignature middleware (HMAC).
 */
class PawPrintInvoiceController extends Controller
{
    public function __construct(private PlatformInvoiceService $invoices)
    {
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->json()->all(), [
            'uuid' => ['required', 'uuid'],
            'invoice_number' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9\-]+$/'],
            'facility_owner_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'min:0.50', 'max:999999.99', 'decimal:0,2'],
            'currency' => ['required', 'string', 'size:3', 'alpha'],
            'due_date' => ['required', 'date_format:Y-m-d'],
            'period_start' => ['required', 'date_format:Y-m-d'],
            'period_end' => ['required', 'date_format:Y-m-d', 'after_or_equal:period_start'],
            'grace_period_days' => ['required', 'integer', 'min:0', 'max:90'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'issued_at' => ['nullable', 'date'],
            'callback_url' => ['required', 'url:http,https', 'max:500'],
            'callback_secret' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Invalid invoice data.', 'errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();

        // The middleware verified the WordPress signature and that the invoice
        // was addressed to this platform's host.
        [$invoice, $created] = $this->invoices->receive($data);

        return response()->json([
            'message' => $created ? 'Invoice received.' : 'Invoice already received.',
            'duplicate' => !$created,
            'invoice' => [
                'uuid' => $invoice->uuid,
                'invoice_number' => $invoice->invoice_number,
                'status' => $invoice->status,
            ],
        ], $created ? 201 : 200);
    }
}
