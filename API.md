# ArenaOS JSON API

Base path for Laragon is `/arenaos/api/`. Responses have `{"ok":true,"data":...}` or `{"ok":false,"error":"..."}`. Sign in through login.php and retain the PHP session cookie. Authenticated GET responses include a session `csrf_token`. For writes, send that token as `X-CSRF-Token` with `Content-Type: application/json`.

| Method and file | Access | Parameters and result |
|---|---|---|
| GET sports.php | Public | Active sport IDs and names |
| GET facilities.php | Public | Optional positive `sport` ID. Lists active facilities and hours/rates. Use availability for a specific time. |
| GET availability.php | Public | `sport,date,start,end,spots`, optional `budget,facility,type`. For `type=community`, include matching `format`. Returns available courts, breakdown, cost, share and AutoFlex flag. Signed-in customers also receive a quote per court. |
| GET community.php | Public | Up to 100 future joinable games ordered by start time |
| GET bookings.php | Customer | Own initiated bookings and participations, most recent 100 |
| POST bookings.php | Customer | JSON `{"quote":"Q-…"}` from availability. Returns booking ID. |
| GET join-session.php | Customer | `id` (booking ID), `spots`. Returns fee and join quote. |
| POST join-session.php | Customer | JSON join quote. Returns booking ID. |
| GET notifications.php | Signed in | Own unread count and latest 100 notifications |
| GET reports.php | Admin | Date range, KPIs and chart series. Defaults to All time. Optional `period=all|today|week|month30|month|year|custom`, ISO `from,to` dates, numeric `sport,facility` and booking `status`. |

### Try a booking

In a signed-in customer tab at `http://localhost/arenaos/`, run the example in the browser console. Set a date within the private advance window and choose a returned facility. The POST performs a simulated charge.

```js
const params = new URLSearchParams({
  sport: '1', date: prompt('Future date (YYYY-MM-DD)'), start: '17:00', end: '19:00', spots: '2'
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

## Phase 4 integration notes

- Availability returns up to 30 sorted offers with format name, target and minimum. A preferred facility must be active and match the sport. The budget covers the whole rental. Review the exact share before posting. Community join quotes reject duplicate active or pending participation with 409.
- A POST contains exactly one string field, `quote`, in a JSON body up to 4 KiB. Extra fields return 400 and oversized bodies return 413. Submit only after the customer confirms. The server checks session, operation and expiry. The session retains the most recent 90 quotes across operations.
- Customer bookings omit the initiating customer's name. `status` describes the reservation. `participation_status` and `my_spots` describe the signed-in user's community record, including historical records. A cancelled spot count is historical.
- A conflict returns 409. Recheck the ledger before retrying an uncertain payment. If the terms changed, retrieve and review a fresh quote. The browser cancellation and recovery actions remain POST forms.
