# TripNest API

For the frontend developers. Base address: `http://localhost/TripNest/api/`

## Setup

1. Start Apache and MySQL in XAMPP.
2. In phpMyAdmin create a database called `tripnest` (collation `utf8mb4_unicode_ci`).
3. Import `database/schema.sql`, then `database/seed.sql`.
4. Copy `config/config.example.php` to `config/config.php` and enter your MySQL details.

Demo accounts: `traveller@tripnest.gh`, `provider@tripnest.gh`, `admin@tripnest.gh`. Password: `tripnest123`.
They are for local use only. To make a new admin, register normally, then have an existing admin use `set_user_role`.

**On a real website** the demo passwords are public, so never import `seed.sql` there:

1. Import `database/schema.sql`, then `database/seed-production.sql`. It has the same places, but no demo accounts. Its stays are samples, owned by a blocked account.
2. Create the first admin on the server: `php database/create-admin.php "Full Name" name@example.com`. It asks for a password of 12 or more characters, or reads it from `TRIPNEST_ADMIN_PASSWORD`. It only works from the command line.
3. Give the database details in `TRIPNEST_DB_HOST`, `_PORT`, `_NAME`, `_USER` and `_PASS`, or in `config/config.php`.
4. If the host puts an HTTPS proxy in front of PHP, set `TRIPNEST_TRUST_PROXY` to the number of proxies (usually `1`). The session cookie is then marked Secure and the sign-in limit sees each visitor's own address. Leave it unset without a proxy: visitors could fake those headers.

Already had a `tripnest` database before 26 December 2026? Import `database/update-2026-12-26.sql` once. It keeps your data.

## Rules for every request

- **Reading** uses GET. **Changing** uses POST with a JSON body and `Content-Type: application/json`. Send `{}` if there is nothing to say.
- **Every POST** also needs the header `X-CSRF-Token`. Get the token from `auth.php?action=me` (guests have one too). `login`, `register`, `change_password` and `logout` answer with a new `csrfToken`; use that one from then on. A missing or old token gives 403 with `csrf: true`: call `me` again and retry once.
- Success: `{"ok": true, ...}`. Failure: `{"ok": false, "error": "Message you can show"}`.
- Sign-in is remembered by a cookie. `fetch` sends it automatically when the page is on the same address. Pages opened as `file://` or through Live Server will not work; use `http://localhost/TripNest`.
- Yes/no values in answers are `1` or `0`. Money is in cedis.
- Always escape text from the API before putting it in HTML (`UI.esc`).

| Code | Meaning |
| --- | --- |
| 400 | Broken JSON |
| 401 | Not signed in (also has `authRequired: true`), or wrong email or password |
| 403 | Signed in without permission, or account blocked, or a wrong CSRF token (also has `csrf: true`) |
| 404 | Not found, or it belongs to someone else |
| 405 / 415 | Wrong method / body not sent as JSON |
| 409 | Conflict, such as an email already registered |
| 422 | A field is missing or invalid |
| 429 | Too many failed sign-ins; wait 15 minutes |
| 500 | Server error; see `C:\xampp\apache\logs\error.log` |

```js
let csrfToken = "";
async function api(path, data) {
  const options = data
    ? { method: "POST", headers: { "Content-Type": "application/json", "X-CSRF-Token": csrfToken }, body: JSON.stringify(data) }
    : {};
  const res = await fetch("api/" + path, options);
  const answer = await res.json();
  if (answer.csrfToken) csrfToken = answer.csrfToken;
  return answer;
}
await api("auth.php?action=me"); // gets the first token
const result = await api("auth.php?action=login", { email, password });
if (!result.ok) showError(result.error);
```

The website itself does this in `js/api.js`.

## Accounts: `auth.php`

| Request | Send | Answer |
| --- | --- | --- |
| GET `?action=me` | | `user` (`id, name, email, role`) or `null`, and `csrfToken` |
| POST `?action=register` | `name, email, password, role` | `user`, already signed in, and `csrfToken` |
| POST `?action=login` | `email, password` | `user, csrfToken` |
| POST `?action=logout` | `{}` | `csrfToken` |
| POST `?action=update_profile` | `name` | `user` (signed in) |
| POST `?action=change_password` | `currentPassword, newPassword` | `csrfToken`; signs out other devices (signed in) |

`role` is `TRAVELLER` (default) or `PROVIDER`. `ADMIN` is refused. Passwords need **8 or more characters** (72 bytes at most).

## Public information (GET, no sign-in)

| Request | Optional filters | Answer |
| --- | --- | --- |
| `destinations.php` | `q, country, region, category, month` (1-12)`, featured=1, sort` (`featured`, `az`, `region`) | `destinations` |
| `destinations.php?slug=accra` | | `destination` |
| `attractions.php` | `q, destinationId, region, category, hidden=1, featured=1` | `attractions` |
| `attractions.php?slug=...` | | `attraction` |
| `accommodations.php` | `q, destinationId, region, type, minPrice, maxPrice, sort` (`price_asc`, `price_desc`) | `accommodations` |
| `accommodations.php?slug=...` | | `accommodation`, with `phone, whatsapp, email` |
| `lookups.php` | | `categories, amenities, countries, regions, attractionRegions, stats` |
| `search.php?q=cape` | | `suggestions` (`slug, name, region, kind, href`) |
| `guide.php` | | `tips, checklist` (`id, title, body`) |
| `budget.php` | `destinationId, nights` (1-90)`, travellers` (1-20)`, type, style` | `estimate` |

- `category` is a slug such as `beaches`. `type` is `HOTEL`, `HOSTEL` or `APARTMENT`.
- Fields have the same names as the columns in `database/schema.sql`. Destinations also have `categories` (slugs), `country` and `best_months`, for example `[1, 2, 11, 12]`.
- `style` is `BUDGET`, `STANDARD` (default) or `COMFORT`, using the lowest, average or highest listed price. Two people share a room, and days are nights + 1.
- `estimate` has `costs` (`accommodation, food, transport, activities`), `total`, `per_person`, `rooms`, `days`, `price_per_night` and `price_source`. When `price_source` is `all_listings`, there was no matching stay at the destination.

- Stays also have `amenities`, `region`, `destination_name`, `destination_slug` and `is_area_photo`: `1` when the picture shows the area, `0` when it shows the property itself.

### Pages

`destinations.php`, `attractions.php`, `accommodations.php` and the admin lists `users`, `destinations`, `attractions` and `accommodations` take `page` (from 1) and `perPage` (1 to 50, normally 12), together with any filters. The answer then also has:

```json
"pagination": { "page": 2, "perPage": 12, "total": 28, "pages": 3 }
```

Without `page` you get the whole list and no `pagination`. A page past the end is an empty list, not an error. With no matches, `total` and `pages` are 0.

## Saved places: `saved.php` (signed in)

| Request | Send | Answer |
| --- | --- | --- |
| GET | | `destinations, attractions, stays` |
| POST | `kind` (`destination`, `attraction` or `stay`)`, id` | `saved`: `true` if added, `false` if removed |

## Trip planner: `trips.php` (signed in, own trips only)

| Request | Send | Answer |
| --- | --- | --- |
| GET | | `trips`, with `entry_count, itinerary_total, budget_total` |
| GET `?id=1` | | `trip`, with `entries`, `budgets`, `category_totals`, `itinerary_total` and `budget_total` |
| POST `?action=create` | `name, destinationId, startDate, endDate, travellers, notes` | `trip` |
| POST `?action=update` | `id` and **all** the fields above | `trip` |
| POST `?action=delete` | `id` | |
| POST `?action=add_stop` | `tripId, title, category, entryDate, startTime, attractionId, notes, estimatedCost` | `entryId, trip` |
| POST `?action=update_stop` | `id` and **all** the `add_stop` fields except `tripId` | `trip` |
| POST `?action=delete_stop` | `id` | |
| POST `?action=add_budget` | `tripId, label, category, amount, notes` | `entryId, trip` |
| POST `?action=update_budget` | `id` and **all** the `add_budget` fields except `tripId` | `trip` |
| POST `?action=delete_budget` | `id` | |

Only `name`, `title`, `label` and the ids are required. Dates look like `2027-01-31`, times like `14:30`.
When updating, a field you leave out is emptied or set to its default; only `entryDate` keeps its old value.
`entryDate` must be within the trip's dates, if it has any (422 otherwise). A new stop without a date gets the first day of the trip. Changing the trip's dates does not move its stops, so some may end up outside them until you edit them.
`category` is `ACCOMMODATION`, `FOOD`, `TRANSPORT`, `ACTIVITIES` or `OTHER` (default), for both stops and budget items. `budget_total` includes the cost of the stops.
`category_totals` has one amount for each category, such as `{"ACCOMMODATION": 1020, "FOOD": 600, ...}`. Stops and budget items are both counted, so the five amounts add up to `budget_total`.

## Provider listings: `provider.php` (provider or admin)

| Request | Send | Answer |
| --- | --- | --- |
| GET | | `listings` (own, any status) |
| POST `?action=save` | `name, destinationId, type, pricePerNight, description, address, area, phone, whatsapp, email, amenities, image, isAreaPhoto`; add `editId` to edit | `listing` |
| POST `?action=delete` | `id` | |

Send all fields when editing. `amenities` is a list of names from `lookups.php`. New and edited listings are `PENDING` until an admin approves them. Approving also sets `content_status` to `VERIFIED`; the starter stays are `SEED`, which the website shows as "Sample listing".
`image` starts with `assets/` or `https://`. Leave it empty to show the destination's photo. `isAreaPhoto` is `1` (default) when the picture shows the area and `0` when it shows the property; without an `image` it is always `1`. When a form opens a listing with `is_area_photo` 1, do not send its `image` back unless the provider typed one, or it will not follow a change of destination.
A `REJECTED` listing has the admin's feedback in `reviewer_note`. Editing it clears the note and sends it back for review.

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
| POST `?action=set_stay_status` | `id, status` (`APPROVED`, `REJECTED`, `PENDING`, `TOGGLE_PUBLISH`)`, note` (required for `REJECTED`, 500 characters at most) | `accommodation` |
| POST `?action=set_user_active` | `id, active` (`1` or `0`) | |
| POST `?action=set_user_role` | `id, role` (`TRAVELLER`, `PROVIDER`, `ADMIN`); not your own account | `user` |
| POST `?action=save_guide_item` | `kind` (`TIP` or `CHECKLIST`)`, title, body, sort` | `item` |
| POST `?action=delete_guide_item` | `id` | |

To edit with a `save_` action, add `id` and send only the fields that change. Lists can have at most 100 items.
Admins can also edit or delete any listing through `provider.php`.
List items look like: gallery `{url, alt, caption, credit}`, tips `{title, body}`, checklist `{label}`.
