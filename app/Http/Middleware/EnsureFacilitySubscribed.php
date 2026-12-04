<?php

namespace App\Http\Middleware;

use App\Services\PlatformInvoice\PlatformInvoiceService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureFacilitySubscribed
{
    // Routes that stay reachable while access is restricted, so the owner can
    // still see billing notices and pay the outstanding invoice.
    private const EXEMPT_ROUTES = [
        'logout',
        'subscription.*',
        'list-notification-user',
        'open-notification',
        'mark-notification-read',
        'mark-notification-read-user',
    ];

    public function __construct(private PlatformInvoiceService $invoices)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (!auth()->check() || $request->routeIs(...self::EXEMPT_ROUTES) || $this->invoices->hasPortalAccess()) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Payment is required to continue using the platform.',
                'redirect' => route('subscription.required'),
            ], 402);
        }

        return redirect()->route('subscription.required');
    }
}
