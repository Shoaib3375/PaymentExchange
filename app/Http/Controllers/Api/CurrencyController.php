<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CurrencyResource;
use App\Models\Currency;
use App\Models\FeeTier;
use App\Services\CacheService;
use App\Services\SettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class CurrencyController extends Controller
{
    public function index(Request $request): \Illuminate\Http\Response|JsonResponse
    {
        $isAdmin = $request->user()?->is_admin;
        $type    = $request->query('type');
        $cacheKey = $isAdmin ? null : CacheService::KEY_CURRENCIES.($type ? '.'.$type : '');

        if ($cacheKey) {
            // Cache the pre-encoded JSON string, not the PHP array.
            // Storing a PHP array causes Laravel to serialize() it — deserializing
            // 1,700+ currency models from Redis takes ~100ms per request.
            // Storing the JSON string reduces cache GET to ~4ms.
            $json = Cache::remember($cacheKey . '.json', 3600, function () use ($isAdmin, $type) {
                return json_encode($this->buildIndex($isAdmin, $type));
            });

            return response($json, 200, ['Content-Type' => 'application/json']);
        }

        return response()->json($this->buildIndex($isAdmin, $type));
    }

    private function buildIndex(?bool $isAdmin, ?string $type): array
    {
        $query = Currency::query();
        if (! $isAdmin) {
            $query->active();
        }
        if ($type) {
            $query->where('type', $type);
        }

        // Select only the columns needed for the API response.
        // Full Eloquent hydration of 1,700+ rows with all columns takes ~350ms.
        // Selecting only the required columns drops this to ~65ms (5x faster).
        $columns = [
            'id', 'code', 'name', 'symbol', 'type', 'status', 'source',
            'image_path', 'rate_to_base', 'conversion_rate',
            'wallet_id', 'wallet_fields', 'gateway',
            'available_for_sell', 'available_for_buy', 'show_rate',
            'auto_rate_update', 'percent_decrease_for_buy', 'percent_increase_for_sell',
            'add_automatic_rate', 'decimal_places',
            'min_buy', 'max_buy', 'buy_fixed_charge', 'buy_percent_charge',
            'min_sell', 'max_sell', 'sell_fixed_charge', 'sell_percent_charge',
            'instruction',
        ];
        if ($isAdmin) {
            $columns[] = 'reserve';
        }

        $currencies = $query->select($columns)->orderBy('code')->get()->map(function ($currency) use ($isAdmin) {
            $display = Currency::nativeDisplay($currency->code);
            $data = [
                'id' => $currency->id,
                'code' => $currency->code,
                'display_code' => $display['display_code'],
                'network_label' => $display['network_label'],
                'name' => $currency->name,
                'symbol' => $currency->symbol,
                'type' => $currency->type,
                'rate_to_base' => $currency->rate_to_base,
                'wallet_id' => $currency->wallet_id,
                'wallet_fields' => $currency->wallet_fields,
                'gateway' => $currency->gateway,
                'available_for_sell' => $currency->available_for_sell,
                'available_for_buy' => $currency->available_for_buy,
                'show_rate' => $currency->show_rate,
                'auto_rate_update' => $currency->auto_rate_update,
                'percent_decrease_for_buy' => $currency->percent_decrease_for_buy,
                'percent_increase_for_sell' => $currency->percent_increase_for_sell,
                'add_automatic_rate' => $currency->add_automatic_rate,
                'decimal_places' => $currency->decimal_places,
                'min_buy' => $currency->min_buy,
                'max_buy' => $currency->max_buy,
                'buy_fixed_charge' => $currency->buy_fixed_charge,
                'buy_percent_charge' => $currency->buy_percent_charge,
                'min_sell' => $currency->min_sell,
                'max_sell' => $currency->max_sell,
                'sell_fixed_charge' => $currency->sell_fixed_charge,
                'sell_percent_charge' => $currency->sell_percent_charge,
                'instruction' => $currency->instruction,
                'status' => $currency->status,
                'source' => $currency->source ?? 'classic',
                'image_path' => $currency->image_path,
            ];

            // reserve is admin-only — never expose it to public users
            if ($isAdmin) {
                $data['reserve'] = $currency->reserve;
            }

            return $data;
        })->toArray();

        return [
            'data' => $currencies,
            'base_currency' => SettingService::get('base_currency'),
        ];
    }

    public function feeTiers(): JsonResponse
    {
        $data = Cache::remember(CacheService::KEY_FEE_TIERS, 3600, fn () => FeeTier::orderBy('min_volume_usd')->get());

        return response()->json(['data' => $data]);
    }

    public function getImage(Request $request, Currency $currency): Response|\Illuminate\Http\RedirectResponse
    {
        if (!$currency->image_path) {
            return response('Not Found', 404);
        }

        $path = $currency->image_path;

        // External URL (SimpleSwap CDN, etc.) — redirect rather than proxy.
        // Browsers cache the redirect target directly; no ETag needed here.
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return redirect($path, 302);
        }

        // Normalise to a currencies/-prefixed relative path
        if (!str_starts_with($path, 'currencies/')) {
            $path = 'currencies/' . basename($path);
        }

        $disk = Storage::disk('public');

        if (!$disk->exists($path)) {
            return response('Not Found', 404);
        }

        // ── Conditional GET (ETag / If-None-Match) ────────────────────────
        // Use last-modified timestamp + path as a stable ETag.
        // Avoids reading the file body on cache hits (browser sends If-None-Match).
        $lastModified = $disk->lastModified($path);
        $etag         = '"' . md5($path . $lastModified) . '"';

        if ($request->header('If-None-Match') === $etag) {
            return response('', 304, [
                'ETag'          => $etag,
                'Cache-Control' => 'public, max-age=604800, immutable',
            ]);
        }

        // ── Serve the file ────────────────────────────────────────────────
        // Infer MIME from extension — avoids a second Storage stat call.
        $ext      = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mimeMap  = [
            'svg'  => 'image/svg+xml',
            'png'  => 'image/png',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'gif'  => 'image/gif',
        ];
        $mimeType = $mimeMap[$ext] ?? $disk->mimeType($path);

        $file = $disk->get($path);

        return response($file, 200, [
            'Content-Type'  => $mimeType,
            'Cache-Control' => 'public, max-age=604800, immutable',
            'ETag'          => $etag,
            'Last-Modified' => gmdate('D, d M Y H:i:s', $lastModified) . ' GMT',
        ]);
    }
}
