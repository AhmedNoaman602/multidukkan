<?php

namespace App\Services;

use App\Models\IdempotencyKey;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class IdempotencyService
{
    /**
     * Call it inside the caller's transaction, so the key rolls back if the payment fails.
     * A retry with the same details gets the stored row back; different details get a 409.
     */
    public function reserve(User $user, ?string $key, string $operation, array $details): ?IdempotencyKey
    {
        if ($key === null) {
            return null;
        }

        $requestHash = hash('sha256', json_encode(['operation' => $operation] + $details));

        try {
            return IdempotencyKey::create([
                'tenant_id'       => $user->tenant_id,
                'idempotency_key' => $key,
                'operation'       => $operation,
                'request_hash'    => $requestHash,
            ]);
        } catch (UniqueConstraintViolationException) {
            $existing = IdempotencyKey::where('tenant_id', $user->tenant_id)
                ->where('idempotency_key', $key)
                ->sharedLock()
                ->firstOrFail();

            if ($existing->operation !== $operation || $existing->request_hash !== $requestHash) {
                throw new ConflictHttpException(__('messages.idempotency_key_reused'));
            }

            return $existing;
        }
    }
}
