# TripNest API

For the frontend developers. Base address: `http://localhost/TripNest/api/`

## Setup

1. Start Apache and MySQL in XAMPP.
2. In phpMyAdmin create a database called `tripnest` (collation `utf8mb4_unicode_ci`).
3. Import `database/schema.sql`, then `database/seed.sql`.
4. Copy `config/config.example.php` to `config/config.php` and enter your MySQL details.

Demo accounts: `traveller@tripnest.gh`, `provider@tripnest.gh`, `admin@tripnest.gh`. Password: `tripnest123`.
They are for local use only. To make a new admin, register normally, then change `role` in the `users` table with phpMyAdmin.

## Rules for every request

- **Reading** uses GET. **Changing** uses POST with a JSON body and `Content-Type: application/json`. Send `{}` if there is nothing to say.
- Success: `{"ok": true, ...}`. Failure: `{"ok": false, "error": "Message you can show"}`.
- Sign-in is remembered by a cookie. `fetch` sends it automatically when the page is on the same address. Pages opened as `file://` or through Live Server will not work; use `http://localhost/TripNest`.
- Yes/no values in answers are `1` or `0`. Money is in cedis.
- Always escape text from the API before putting it in HTML (`UI.esc`).

| Code | Meaning |
| --- | --- |
| 400 | Broken JSON |
| 401 | Not signed in (also has `authRequired: true`), or wrong email or password |
| 403 | Signed in without permission, or account blocked |
| 404 | Not found, or it belongs to someone else |
| 405 / 415 | Wrong method / body not sent as JSON |
| 409 | Conflict, such as an email already registered |
| 422 | A field is missing or invalid |
| 429 | Too many failed sign-ins; wait 15 minutes |
| 500 | Server error; see `C:\xampp\apache\logs\error.log` |

```js
async function api(path, data) {
  const options = data
    ? { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(data) }
    : {};
  const res = await fetch("api/" + path, options);
  return res.json();
}
const result = await api("auth.php?action=login", { email, password });
if (!result.ok) showError(result.error);
```

Unlike the functions in `store.js`, these calls take time, so use `await`.

## Accounts: `auth.php`

| Request | Send | Answer |
| --- | --- | --- |
| GET `?action=me` | | `user` (`id, name, email, role`) or `null` |
| POST `?action=register` | `name, email, password, role` | `user`, already signed in |
| POST `?action=login` | `email, password` | `user` |
| POST `?action=logout` | `{}` | |
| POST `?action=update_profile` | `name` | `user` (signed in) |
| POST `?action=change_password` | `currentPassword, newPassword` | signs out other devices (signed in) |

`role` is `TRAVELLER` (default) or `PROVIDER`. `ADMIN` is refused. Passwords need **8 or more characters** (72 bytes at most).

## Public information (GET, no sign-in)

| Request | Optional filters | Answer |
| --- | --- | --- |
| `destinations.php` | `q, country, region, category, month` (1-12)`, featured=1, sort` (`featured`, `az`, `region`) | `destinations` |
| `destinations.php?slug=accra` | | `destination` |
| `attractions.php` | `q, destinationId, region, category, hidden=1, featured=1` | `attractions` |
| `attractions.php?slug=...` | | `attraction` |
| `accommodations.php` | `q, destinationId, type, minPrice, maxPrice, sort` (`price_asc`, `price_desc`) | `accommodations` |
| `accommodations.php?slug=...` | | `accommodation`, with `phone, whatsapp, email` |
| `lookups.php` | | `categories, amenities, countries, regions, attractionRegions, stats` |
| `search.php?q=cape` | | `suggestions` (`slug, name, region, kind, href`) |
| `guide.php` | | `tips, checklist` (`id, title, body`) |
| `budget.php` | `destinationId, nights` (1-90)`, travellers` (1-20)`, type, style` | `estimate` |

- `category` is a slug such as `beaches`. `type` is `HOTEL`, `HOSTEL` or `APARTMENT`.
- Fields have the same names as in `js/data.js`. Destinations also have `country` and `best_months`, for example `[1, 2, 11, 12]`.
- `style` is `BUDGET`, `STANDARD` (default) or `COMFORT`, using the lowest, average or highest listed price. Two people share a room, and days are nights + 1.
- `estimate` has `costs` (`accommodation, food, transport, activities`), `total`, `per_person`, `rooms`, `days`, `price_per_night` and `price_source`. When `price_source` is `all_listings`, there was no matching stay at the destination.

## Saved places: `saved.php` (signed in)

| Request | Send | Answer |
| --- | --- | --- |
| GET | | `destinations, attractions` |
| POST | `kind` (`destination` or `attraction`)`, id` | `saved`: `true` if added, `false` if removed |

## Trip planner: `trips.php` (signed in, own trips only)

| Request | Send | Answer |
| --- | --- | --- |
| GET | | `trips`, with `entry_count, itinerary_total, budget_total` |
| GET `?id=1` | | `trip`, with `entries`, `budgets` and totals |
| POST `?action=create` | `name, destinationId, startDate, endDate, travellers, notes` | `trip` |
| POST `?action=update` | `id` and **all** the fields above | `trip` |
| POST `?action=delete` | `id` | |
| POST `?action=add_stop` | `tripId, title, entryDate, startTime, attractionId, notes, estimatedCost` | `entryId, trip` |
| POST `?action=delete_stop` | `id` | |
| POST `?action=add_budget` | `tripId, label, category, amount, notes` | `entryId, trip` |
| POST `?action=delete_budget` | `id` | |

Only `name`, `title`, `label` and the ids are required. Dates look like `2027-01-31`, times like `14:30`.
`category` is `ACCOMMODATION`, `FOOD`, `TRANSPORT`, `ACTIVITIES` or `OTHER`. `budget_total` includes the cost of the stops.

## Provider listings: `provider.php` (provider or admin)

| Request | Send | Answer |
| --- | --- | --- |
| GET | | `listings` (own, any status) |
| POST `?action=save` | `name, destinationId, type, pricePerNight, description, address, area, phone, whatsapp, email, amenities`; add `editId` to edit | `listing` |
| POST `?action=delete` | `id` | |

Send all fields when editing. `amenities` is a list of names from `lookups.php`. New and edited listings are `PENDING` until an admin approves them.

## Administration: `admin.php` (admin only)

| Request | Send | Answer |
| --- | --- | --- |
| GET `?action=stats` | | `stats` |
| GET `?action=users` | | `users` |
| GET `?action=destinations` | | `destinations`, including hidden |
| GET `?action=attractions` | | `attractions`, including hidden |
| GET `?action=accommodations` | optional `&status=PENDING` | `accommodations` |
| POST `?action=save_destination` | `name, region, summary, description` required; also `country, tagline, hero_image, hero_credit, lat, lng, geo_precision, best_time, getting_there, getting_around, categories, best_months, gallery, tips, checklist, featured, published, sort` | `destination` |
| POST `?action=save_attraction` | `name, region, summary, description` required; also `destination_id, nearest_town, image, lat, lng, geo_precision, categories, hidden_gem, featured, published` | `attraction` |
| POST `?action=toggle_destination` | `id, field` (`published`, `featured`, `verified`) | |
| POST `?action=toggle_attraction` | `id, field` (as above, or `hidden_gem`) | |
| POST `?action=delete_destination` | `id` | 409 if it still has stays |
| POST `?action=delete_attraction` | `id` | |
| POST `?action=set_stay_status` | `id, status` (`APPROVED`, `REJECTED`, `PENDING`, `TOGGLE_PUBLISH`) | `accommodation` |
| POST `?action=set_user_active` | `id, active` (`1` or `0`) | |
| POST `?action=save_guide_item` | `kind` (`TIP` or `CHECKLIST`)`, title, body, sort` | `item` |
| POST `?action=delete_guide_item` | `id` | |

To edit with a `save_` action, add `id` and send only the fields that change.
Admins can also edit or delete any listing through `provider.php`.
List items look like: gallery `{url, alt, caption, credit}`, tips `{title, body}`, checklist `{label}`.
