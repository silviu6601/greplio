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
        $stored = $this->stored();

        return isset($stored['tasks']) ? array_values((array) data_get($stored, 'tasks.0.result', [])) : $stored;
    }

    /** The provider's complete answer, for the purchases that keep it. */
    public function envelope(): ?array
    {
        $stored = $this->stored();

        return isset($stored['tasks']) ? $stored : null;
    }

    /** Public business content is not kept indefinitely: the full answer shrinks back to its results. */
    public static function expireEnvelopes(): int
    {
        $expired = 0;
        static::query()->whereNotNull('result')->where('endpoint', 'like', '%business_data/google/%')
            ->where('fetched_at', '<', now()->subDays(max(1, (int) config('services.business_twin.raw_retention_days', 30))))
            ->chunkById(100, function ($rows) use (&$expired): void {
                foreach ($rows as $row) {
                    if ($row->envelope() !== null) {
                        $row->update(['result' => self::pack($row->items())]);
                        $expired++;
                    }
                }
            });

        return $expired;
    }

    /** @return array<array-key, mixed> */
    private function stored(): array
    {
        return $this->result === null ? [] : (array) json_decode((string) gzuncompress(base64_decode($this->result)), true);
    }

    /** @param  array<int, mixed>  $items */
    public static function pack(array $items): string
    {
        return base64_encode((string) gzcompress((string) json_encode($items)));
    }
}
