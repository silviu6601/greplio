<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProviderPurchase extends Model
{
    protected $guarded = [];

    protected $casts = ['params' => 'array', 'fetched_at' => 'datetime'];

    /** @return array<int, mixed> */
    public function items(): array
    {
        return $this->result === null ? [] : (array) json_decode((string) gzuncompress(base64_decode($this->result)), true);
    }

    /** @param  array<int, mixed>  $items */
    public static function pack(array $items): string
    {
        return base64_encode((string) gzcompress((string) json_encode($items)));
    }
}
