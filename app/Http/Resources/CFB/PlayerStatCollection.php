<?php

namespace App\Http\Resources\CFB;

use App\Services\CFB\Data\CfbPlayerCreditConsumer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;

class PlayerStatCollection extends ResourceCollection
{
    public $collects = PlayerStatResource::class;

    public function toArray(Request $request): array
    {
        $rows = $this->collection->map(fn ($resource) => $resource->resource);
        $proofs = app(CfbPlayerCreditConsumer::class)->proofs($rows);

        return $this->collection->map(fn (PlayerStatResource $resource) => $resource->withCreditBatch($proofs)->toArray($request))->all();
    }
}
