<?php

declare(strict_types=1);

namespace App\Http\Resources\PrivateSend;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Whitelist of what the client may know about an enabled asset. The address regex stays on the server. */
class AssetResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $row = (array) $this->resource;

        return [
            'asset' => (string) $row['code'],
            'network' => (string) $row['network'],
            'display_name' => (string) $row['display_name'],
            'min_receive' => (string) $row['min_receive'],
            'max_receive' => (string) $row['max_receive'],
            'memo' => (string) $row['memo'],
            'image_url' => isset($row['image_url']) ? (string) $row['image_url'] : null,
        ];
    }
}
