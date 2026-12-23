<?php

namespace App\Http\Controllers\Api\Campaign;

use App\Http\Controllers\ApiController;
use App\Services\Campaign\CampaignConditionsService;
use App\Services\Campaign\CampaignDeliveryService;
use App\Services\Campaign\CampaignEligibilityService;
use App\Services\Campaign\CampaignPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * CampaignsController
 *
 * Returns eligible in-app campaigns for a given trigger event and store type.
 * Called by the React Native app on:
 *   - App open / foreground
 *   - Navigation events
 *   - Cart changes
 *   - Login/signup
 */
class CampaignsController extends ApiController
{
    public function __construct(
        private readonly CampaignEligibilityService $eligibility,
        private readonly CampaignDeliveryService    $delivery,
    ) {}

    /** Default temporary cache TTL in seconds (5 minutes). */
    public const CACHE_TTL = 300;

    public static function userVersionKey(int $userId): string
    {
        return "campaign_eligible_ver:{$userId}";
    }

    public static function bumpUserCache(int $userId): void
    {
        $key = self::userVersionKey($userId);
        $next = ((int) Cache::get($key, 1)) + 1;
        Cache::put($key, $next, 3600);
    }

    /**
     * GET /campaign/eligible?trigger=APP_OPEN&store_type=supermarket
     *
     * Returns campaigns eligible for in-app display.
     * Temporarily cached per user + trigger + context to reduce DB load.
     */
    public function eligible(Request $request): JsonResponse
    {
        $user      = $request->user();
        $trigger   = (string) $request->get('trigger', 'APP_OPEN');
        $storeType = (string) $request->get('store_type', 'supermarket');
        $sessionId = (string) $request->get('session_id', '');

        $context = [
            'store_type'      => $storeType,
            'session_id'      => $sessionId,
            'cart_total'      => (float) $request->get('cart_total', 0),
            'cart_item_count' => (int)   $request->get('cart_item_count', 0),
            'platform'        => $request->get('platform'),
            'app_version'     => $request->get('app_version'),
        ];

        $ttl = (int) env('CAMPAIGN_ELIGIBLE_CACHE_TTL', self::CACHE_TTL);

        if ($ttl <= 0) {
            return $this->sendSuccessResponse($this->buildEligiblePayload($user, $trigger, $storeType, $sessionId, $context));
        }

        $version = (int) Cache::get(self::userVersionKey((int) $user->id), 1);
        $cacheKey = 'campaign_eligible:' . $user->id . ':v' . $version . ':' . md5(json_encode([
            'trigger'         => $trigger,
            'store_type'      => $storeType,
            'cart_total'      => $context['cart_total'],
            'cart_item_count' => $context['cart_item_count'],
            'platform'        => $context['platform'],
            'app_version'     => $context['app_version'],
        ]));

        $payload = Cache::remember($cacheKey, $ttl, function () use ($user, $trigger, $storeType, $sessionId, $context) {
            return $this->buildEligiblePayload($user, $trigger, $storeType, $sessionId, $context);
        });

        return $this->sendSuccessResponse($payload);
    }

    private function buildEligiblePayload($user, string $trigger, string $storeType, string $sessionId, array $context): array
    {
        $campaigns = $this->eligibility->resolveEligible($user, $trigger, $storeType, $context);

        // Filter to in-app delivery only (push campaigns are handled server-side)
        $inAppCampaigns = $campaigns->filter(fn($c) => in_array($c->delivery_channel, ['in_app', 'both']));

        return $this->delivery->formatForApi($inAppCampaigns, $user->id, $sessionId);
    }
}
