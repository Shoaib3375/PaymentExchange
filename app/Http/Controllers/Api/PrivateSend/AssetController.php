<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PrivateSend;

use App\Domain\PrivateSend\PrivateSendAssetCatalog;
use App\Domain\PrivateSend\PrivateSendAssetImages;
use App\Domain\PrivateSend\PrivateSendCopy;
use App\Domain\PrivateSend\PrivateSendFlags;
use App\Http\Resources\PrivateSend\AssetResource;
use Illuminate\Http\JsonResponse;

class AssetController extends PrivateSendController
{
    public function __construct(
        private readonly PrivateSendAssetCatalog $catalog,
        private readonly PrivateSendAssetImages $images,
    ) {}

    public function index(): JsonResponse
    {
        $rows = $this->catalog->enabled();
        $images = $this->images->forAssets($rows);
        foreach ($rows as $i => $row) {
            $rows[$i]['image_url'] = $images[$this->images->key((string) $row['code'], (string) $row['network'])] ?? null;
        }

        $validity = (int) config('private_send.quote.provider_validity_seconds', 120);
        $margin = (int) config('private_send.quote.safety_margin_seconds', 20);

        return response()->json([
            'data' => AssetResource::collection($rows)->resolve(),
            'meta' => [
                'mode' => PrivateSendFlags::mode(),
                'create_enabled' => PrivateSendFlags::createEnabled(),
                'guests_enabled' => PrivateSendFlags::guestsEnabled(),
                'fee_warn_percent' => (string) config('private_send.quote.fee_warn_percent', '5'),
                'fee_block_percent' => (string) config('private_send.quote.fee_block_percent', '15'),
                'quote_ttl_seconds' => max(1, $validity - $margin),
                'notice' => PrivateSendCopy::NOTICE,
            ],
        ]);
    }
}
