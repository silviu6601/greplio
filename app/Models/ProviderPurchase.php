<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProviderPurchase extends Model
{
    protected $guarded = [];

    protected $casts = ['params' => 'array', 'history' => 'array', 'fetched_at' => 'datetime', 'valid_until' => 'datetime'];

    protected static function booted(): void
    {
        // Every change of state stays on the row, so retries can be read back.
        static::saving(function (self $row): void {
            if ($row->isDirty('status')) {
                $row->history = [...array_slice((array) $row->history, -19), ['at' => now()->toIso8601String(), 'status' => $row->status] + ($row->error ? ['error' => $row->error] : [])];
            }
        });
    }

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
