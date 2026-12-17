<?php

namespace App\Services;

use App\Models\IdempotencyKey;
use Closure;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class IdempotencyService
{
    /**
     * Jalankan callback di dalam DB transaction dengan perlindungan idempotency_key.
     *
     * @template T
     *
     * @param  Closure(): array{result: T, response_status: int, response_body: array<string, mixed>}  $callback
     * @param  Closure(IdempotencyKey): T  $replayResolver
     * @return T
     */
    public function run(
        ?string $idempotencyKey,
        string $endpoint,
        Closure $callback,
        Closure $replayResolver,
    ): mixed {
        if ($idempotencyKey === null || $idempotencyKey === '') {
            return DB::transaction(fn () => $callback()['result']);
        }

        try {
            return DB::transaction(function () use ($idempotencyKey, $endpoint, $callback, $replayResolver) {
                $existing = IdempotencyKey::where('key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    if ($existing->endpoint !== $endpoint) {
                        throw new DomainException('Idempotency key sudah digunakan pada endpoint lain.');
                    }

                    return $replayResolver($existing);
                }

                $outcome = $callback();

                IdempotencyKey::create([
                    'key' => $idempotencyKey,
                    'endpoint' => $endpoint,
                    'response_status' => $outcome['response_status'],
                    'response_body' => $outcome['response_body'],
                    'created_at' => now(),
                ]);

                return $outcome['result'];
            });
        } catch (UniqueConstraintViolationException) {
            $existing = IdempotencyKey::where('key', $idempotencyKey)->firstOrFail();

            if ($existing->endpoint !== $endpoint) {
                throw new DomainException('Idempotency key sudah digunakan pada endpoint lain.');
            }

            return $replayResolver($existing);
        }
    }
}
