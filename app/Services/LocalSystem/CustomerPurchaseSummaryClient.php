<?php

namespace App\Services\LocalSystem;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Fetches a customer's total eligible spend from the local system (PSGDC)
 * through the Cloudflare tunnel.
 *
 * PSGDC holds every purchase (in-store invoices + online orders converted to
 * invoices), so its total must be used on its own: do NOT add mystore `orders`
 * on top, or online orders would be counted twice.
 */
class CustomerPurchaseSummaryClient
{
    /** Seconds a successful answer is cached, to absorb repeated "apply" taps. */
    public const CACHE_TTL = 60;

    /**
     * @param mixed $checkoutUser WholesalesUser|SupermarketUser (uses ApplicationUserCheckoutTrait)
     * @param string[] $departments
     * @return float|null Total spend, or null when the tunnel cannot provide a trustworthy answer.
     */
    public function getTotal($checkoutUser, Carbon $from, Carbon $to, array $departments = []): ?float
    {
        $config = config('services.invoice_validation', []);
        $url = $config['purchase_summary_url'] ?? null;

        if (empty($config['enabled']) || empty($url)) {
            return null;
        }

        $customerId = method_exists($checkoutUser, 'localSystemCustomerId') ? $checkoutUser->localSystemCustomerId() : null;
        $phone = method_exists($checkoutUser, 'localSystemPhoneNumber') ? $checkoutUser->localSystemPhoneNumber() : null;

        if (empty($customerId) && empty($phone)) {
            return null;
        }

        $payload = array_filter([
            'customer_id' => $customerId,
            'phone_number' => $phone,
            'from_date' => $from->toDateString(),
            'to_date' => $to->toDateString(),
            'departments' => array_values($departments),
        ], fn ($v) => $v !== null && $v !== []);

        $cacheKey = 'local_purchase_summary:' . md5(json_encode($payload));

        $cached = Cache::get($cacheKey);
        if ($cached !== null) {
            return (float) $cached;
        }

        try {
            $request = Http::acceptJson()
                ->asJson()
                ->connectTimeout($config['connect_timeout'] ?? 3)
                ->timeout($config['timeout'] ?? 8);

            if (!empty($config['api_key'])) {
                $request = $request->withHeaders(['X-API-KEY' => $config['api_key']]);
            }

            $response = $request->post($url, $payload);
        } catch (\Throwable $e) {
            Log::warning('Purchase summary tunnel unavailable: ' . $e->getMessage());
            return null;
        }

        if (!$response->successful()) {
            Log::warning('Purchase summary tunnel returned HTTP ' . $response->status() . '.');
            return null;
        }

        $body = $response->json();

        if (!is_array($body)
            || ($body['status'] ?? null) !== true
            || !isset($body['data']) || !is_array($body['data'])
            || !array_key_exists('total', $body['data'])
            || !is_numeric($body['data']['total'])) {
            Log::warning('Purchase summary tunnel returned an unexpected response.');
            return null;
        }

        $total = round((float) $body['data']['total'], 2);

        Cache::put($cacheKey, $total, self::CACHE_TTL);

        return $total;
    }
}
