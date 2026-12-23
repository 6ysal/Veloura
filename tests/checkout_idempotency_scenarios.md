# Checkout idempotency regression scenarios (prepared, not yet run)

These cases are for a disposable MySQL fixture in `veloura_integration_test` only. The suite must first assert `SELECT DATABASE()` equals that exact database. Use a unique customer, cart, products and optional coupon; snapshot the customer's balance, product stock and coupon counters. Cleanup only fixture-owned rows by captured IDs in dependency order. Do not use or mutate demo orders 94–97 or persistent demo coupons.

1. **Lost response retry:** submit one purchase, simulate losing the 303 response, retry the identical attempt; expect one order and an owner-only confirmation for the same order.
2. **Concurrent identical attempt:** use two independent PHP workers/connections with real overlap and the same owner, attempt key and normalized intent; expect one order, one expected Store Credit debit or no debit for COD, one coupon redemption, one stock decrement and an owner-only result for both requests.
3. **Different keys, same cart version:** race two attempts with different keys against the same cart; expect at most one purchase and no duplicate financial, stock or coupon effects.
4. **Changed intent, reused key:** change quantity, coupon, payment or delivery input while reusing the attempt key; expect a safe conflict and zero additional effects.
5. **Different owner:** try to read or replay another customer's attempt; expect denial with no order or data disclosure.
6. **Rollback then retry:** force a controlled transaction failure after the order insert; expect no persistent order, debit, redemption or stock change, then allow a valid retry.
7. **Legitimate later purchase:** after successful checkout, create a new cart version/intent with the same products and submit a fresh attempt; expect a distinct order and exactly one new set of effects.
8. **Payment paths:** repeat applicable cases for Store Credit and COD; validate server-computed totals, insufficient balance, stale stock, coupon limits and 303/GET confirmation behavior.

Do not treat serialized repeated HTTP requests as proof of concurrency. Confirm independent DB connections overlap and use SELECT assertions for every effect. These scenarios are a preparation checklist only; they were not executed because isolated DB credentials and a verified test-only backup are unavailable.
