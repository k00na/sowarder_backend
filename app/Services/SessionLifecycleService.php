<?php

namespace App\Services;

use App\Enums\SessionStatus;
use App\Events\OrderAcknowledged;
use App\Events\SessionEnded;
use App\Exceptions\SessionAlreadyEndedException;
use App\Exceptions\UnacknowledgedOrdersRemainException;
use App\Models\Order;
use App\Models\TableSession;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

class SessionLifecycleService
{
    /**
     * Accept Order: acknowledge every currently-unacknowledged order on the
     * session in one action.
     *
     * @throws SessionAlreadyEndedException
     */
    public function acceptOrders(TableSession $session): TableSession
    {
        $acknowledgedAt = Date::now();

        $acknowledgedOrderIds = DB::transaction(function () use ($session, $acknowledgedAt): array {
            if (! $this->lock($session)->isOpen()) {
                throw new SessionAlreadyEndedException;
            }

            $unacknowledged = Order::query()
                ->where('table_session_id', $session->id)
                ->whereNull('acknowledged_at')
                ->lockForUpdate()
                ->get();

            if ($unacknowledged->isEmpty()) {
                return [];
            }

            Order::query()
                ->whereIn('id', $unacknowledged->pluck('id'))
                ->update(['acknowledged_at' => $acknowledgedAt]);

            return $unacknowledged->pluck('id')->all();
        });

        if ($acknowledgedOrderIds !== []) {
            OrderAcknowledged::dispatch($session, $acknowledgedOrderIds, $acknowledgedAt);
        }

        return $session->fresh(['diningTable', 'orders.lines']);
    }

    /**
     * End Session: always allowed on an open session. Idempotent when the
     * session is already ended (safe for polling/reconnect retries). Never
     * fakes `acknowledged_at` on orders left unacknowledged.
     *
     * @throws UnacknowledgedOrdersRemainException
     */
    public function endSession(TableSession $session, bool $confirmUnacknowledged): TableSession
    {
        $endedSession = DB::transaction(function () use ($session, $confirmUnacknowledged): ?TableSession {
            $lockedSession = $this->lock($session);

            if (! $lockedSession->isOpen()) {
                return null;
            }

            $unacknowledgedCount = Order::query()
                ->where('table_session_id', $session->id)
                ->whereNull('acknowledged_at')
                ->count();

            if ($unacknowledgedCount > 0 && ! $confirmUnacknowledged) {
                throw new UnacknowledgedOrdersRemainException;
            }

            $lockedSession->forceFill([
                'status' => SessionStatus::Ended,
                'ended_at' => Date::now(),
                'ended_with_unacknowledged' => $unacknowledgedCount > 0,
                'unacknowledged_count_at_end' => $unacknowledgedCount,
            ])->save();

            return $lockedSession;
        });

        if ($endedSession !== null) {
            SessionEnded::dispatch($endedSession);
        }

        return $session->fresh(['diningTable', 'orders.lines']);
    }

    /**
     * Submitting an order holds this lock until the order is saved. Waiting
     * for it first means the checks that follow see that order.
     */
    private function lock(TableSession $session): TableSession
    {
        return TableSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
    }
}
