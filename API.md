# ArenaOS JSON API

Base path for Laragon is `/arenaos/api/`. Responses have `{"ok":true,"data":...}` or `{"ok":false,"error":"..."}`. Sign in through login.php and retain the PHP session cookie. Authenticated GET responses include a session `csrf_token`. For writes, send that token as `X-CSRF-Token` with `Content-Type: application/json`.

| Method and file | Access | Parameters and result |
|---|---|---|
| GET sports.php | Public | Active sport IDs and names |
| GET facilities.php | Public | Optional positive `sport` ID. Lists active facilities and hours/rates. Use availability for a specific time. |
| GET formats.php | Public | Required `sport`. One entry per eligible format and court. `minimum_limit` and `maximum_spots` include the host. A court fitting exactly the minimum has equal bounds. |
| GET availability.php | Public | `sport,date,start,end`, optional `budget,facility,type`. Private bookings ignore attendance. For `type=community` send `format,spots,limit`. Defaults are one spot and the largest eligible limit. `amount` is full rental, `share` is due now. Only signed-in customers receive a quote. |
| GET community.php | Public | Optional `sport,date`. Up to 100 eligible games by start time. Includes paid and remaining spots, minimum, limit, deadline, upfront amount and lowest possible per-spot price. |
| GET bookings.php | Customer | Own reservations or participations. Optional `status=upcoming` or `status=history`. Up to 100 records. Includes settlement state, deadline, paid spots and own active contribution. |
| POST bookings.php | Customer | JSON `{"quote":"Q-…"}` from availability. Returns booking ID. |
| GET join-session.php | Customer | `id` (booking ID), `spots`. Returns fee and join quote. |
| POST join-session.php | Customer | JSON join quote. Returns booking ID. |
| GET cancellations.php | Customer | `id` and optional `spots` (default one). For private courts use one reservation. Returns the consequence, refund and short-lived quote. |
| POST cancellations.php | Customer | JSON cancellation quote. Returns booking ID and simulated refund. |
| POST notifications.php | Signed in | JSON object with one positive integer `id` belonging to the session user. Returns `{"ok":true}`. |
| GET notifications.php | Signed in | Own unread count and latest 100 notifications |
| GET reports.php | Admin | Date range, KPIs and chart series. Defaults to All time. Optional `period=all|today|week|month30|month|year|custom`, ISO `from,to` dates, numeric `sport,facility` and booking `status`. |

### Try a booking

In a signed-in customer tab at `http://localhost/arenaos/`, run the example in the browser console. Set a date within the private advance window and choose a returned facility. The POST performs a simulated charge.

```js
const params = new URLSearchParams({
  sport: '1', date: prompt('Future date (YYYY-MM-DD)'), start: '17:00', end: '19:00'
});
const offers = await (await fetch('api/availability.php?' + params)).json();
console.table(offers.data);
```

After reviewing the fee, use the selected quote (index 0 below).

```js
const result = await fetch('api/bookings.php', {
  method: 'POST',
  headers: {'Content-Type':'application/json','X-CSRF-Token':offers.csrf_token},
  body: JSON.stringify({quote: offers.data[0].quote})
});
console.log(await result.json());
```

Example response: `{"ok":true,"data":{"booking_id":123}}`. Quotes expire after five minutes and are bound to the session. Retry the same quote for an uncertain outcome. MySQL rechecks the terms and uses the quote reference to prevent duplicate settlement. After expiry check booking/payment history before starting again. HTTP statuses include 400 for invalid parameters or quote, 401 for missing login, 403 for role/CSRF denial, 405 for method, 409 for a business conflict and 415 for unsupported media type.

## Phase 05 integration notes

- Availability returns up to 30 sorted offers with format name, target and minimum. A preferred facility must be active and match the sport. The budget covers the whole rental. Review the exact share before posting. Community join quotes reject duplicate active or pending participation with 409.
- Except for marking notifications read, a POST contains exactly one string field, `quote`, in a JSON body up to 4 KiB. Extra fields return 400 and oversized bodies return 413. Submit only after the customer confirms. The server checks session, operation and expiry. The session retains the most recent 90 quotes across operations.
- Customer bookings omit the initiating customer's name. `status` describes the reservation. `participation_status` and `my_spots` describe the signed-in user's community record, including historical records. A cancelled spot count is historical.
- A conflict returns 409. Recheck the ledger before retrying an uncertain payment. If the terms changed, retrieve and review a fresh quote. Browser and API cancellation use the same review and procedure. Legacy recovery actions are retired.

- Dates use `YYYY-MM-DD`, times use 24-hour `HH:MM` in Malaysia. Send the end time on the same day. Private starts are 15 minutes to 14 days ahead and community creation is 3 hours to 3 days ahead. Money is in RM. The reported final per-spot price is an average rounded to sen. Use the individual payment and refund records for exact amounts.
- Example for a seeded futsal court, replacing DATE with tomorrow in Malaysia: `availability.php?type=community&sport=2&format=3&date=DATE&start=18:00&end=19:00&spots=2&limit=20`. Only an eligible 20-person court will be offered. The minimum and price come from the server.
- The community report appends minimum and settlement status. The seventh report retains its `recovery` query key for existing bookmarks and groups games by settlement state. Old recovery records have a legacy prefix.
