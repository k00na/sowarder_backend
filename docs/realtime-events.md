# Realtime event schema (cashier / staff only)

**Status:** Implemented (Stage 4)  
**Transport:** Laravel Reverb, wired via queued `ShouldBroadcast` events (`App\Events\OrderReceived`, `OrderAcknowledged`, `SessionEnded`) — requires a running queue worker (`QUEUE_CONNECTION=database` outside tests).  
**Not part of OpenAPI** — HTTP clients regenerate from `docs/openapi.yaml`; this file is the event contract.

## Channel

| Channel | Who | Auth |
| --- | --- | --- |
| `private-restaurant.{restaurant_id}` | Cashier devices for that restaurant only | `POST /api/v1/cashier/broadcasting/auth` with Sanctum cashier token |

Guests never subscribe. Cross-restaurant channel auth must fail.

## Events

Payloads use ISO-8601 timestamps (UTC). Money fields use integer minor units + `currency`.

### `OrderReceived`

Emitted after a guest order commit (same transaction success).

```json
{
  "event": "OrderReceived",
  "restaurant_id": "…",
  "session_id": "…",
  "table_id": "…",
  "table_label": "T12",
  "order_id": "…",
  "order_reference": "…",
  "submitted_at": "2026-08-02T12:00:00Z",
  "currency": "MVR",
  "order_total_minor": 45000,
  "session_total_minor": 45000,
  "board_card_state": "occupied_unacknowledged"
}
```

### `OrderAcknowledged`

Emitted after cashier Accept Order (ack-all currently unacked on the session).

```json
{
  "event": "OrderAcknowledged",
  "restaurant_id": "…",
  "session_id": "…",
  "table_id": "…",
  "table_label": "T12",
  "acknowledged_order_ids": ["…"],
  "acknowledged_at": "2026-08-02T12:05:00Z",
  "currency": "MVR",
  "session_total_minor": 45000,
  "board_card_state": "occupied_acknowledged"
}
```

### `SessionEnded`

Emitted after cashier End Session.

```json
{
  "event": "SessionEnded",
  "restaurant_id": "…",
  "session_id": "…",
  "table_id": "…",
  "table_label": "T12",
  "ended_at": "2026-08-02T12:30:00Z",
  "ended_with_unacknowledged": false,
  "unacknowledged_count_at_end": 0,
  "board_card_state": "vacant"
}
```

## Client rules

- REST is the source of truth; events are hints to refresh.
- After reconnect or missed events, reconcile via `GET /cashier/board` (and session detail as needed).
- Polling fallback (~10s) must converge to the same board state without relying on websocket history.

## Out of MVP

- Order status transition events (`preparing` / `ready` / `completed`)
- Guest-facing live order channels
- AsyncAPI document (optional later)
