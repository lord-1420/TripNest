# Testing TripNest

## Automatic tests

| What | How |
| --- | --- |
| Whole API: accounts, roles, CSRF, trips, listings, admin | `php tests/run.php` (makes and deletes its own database) |
| Syntax of PHP and JavaScript, and the API tests on MySQL 8 and MariaDB 10.4 | GitHub runs `.github/workflows/tests.yml` at every push |

The GitHub workflow has not run yet. On 26 December 2026 the API tests passed on a Windows computer with PHP 8.2, on MySQL 8.0 and on MariaDB 10.4, which XAMPP uses.

## Test cases from the design document

Start with a new database (`schema.sql` + `seed.sql`) and the demo accounts from the [README](../README.md). For the mobile steps, open the browser's developer tools and set the width to 390px.

### TC-01 Discovery and filters

1. Open *Destinations*. Go to page 2, and check that other destinations appear.
2. Choose the region *Volta*, then the interest *Waterfalls*. Only matching destinations stay.
3. Open *Stays*. Enter 100 as the lowest price and go to page 2.
4. Choose *Hotel*, with prices from 300 to 500.

Expected: only matching records load, page 2 keeps the filters, and pictures of the area have the "Area photo" tag.

### TC-02 Guide and checklist

1. Open the guide of Accra. Look at the map.
2. Tick two items of the packing checklist and reload the page.

Expected: the map is centred on the pin of Accra, and the two ticks are still there.

### TC-03 Bookmarks and budget

1. Sign in as traveller. Open the guide of Accra and double-click *Save*. Reload.
2. Open *Saved places* in the dashboard.
3. Create a trip. Add one stop in each of the five categories, with costs such as 45.25.
4. Edit a stop and a budget item, then delete one of each.

Expected: Accra is saved at most once. Every category shows its subtotal with two decimals, and together they are exactly the total, also after editing and deleting.

### TC-04 Moderation and security

1. Sign in as provider and add a property. It shows *Pending*, and is not on the *Stays* page.
2. In another browser, sign in as administrator. Under *Stay approvals*, try to reject it without a note, then reject it with one.
3. As provider, read the note, correct the listing and send it again.
4. As administrator, approve it. It is now on the *Stays* page.
5. As traveller, open `dashboard.html?tab=admin-users`.
6. In the browser's console, send a change without a CSRF token:

   ```js
   fetch("api/trips.php?action=create", { method: "POST", headers: { "Content-Type": "application/json" }, body: '{"name":"Test"}' }).then((r) => console.log(r.status));
   ```

7. Look at the pages at 390px wide.

Expected: the listing is public only after approval, and a rejection needs a note. The traveller sees their own dashboard, the request answers 403, and the mobile pages have one column without sideways scrolling.

## Results so far

These were run by a script that used the pages in headless Chrome 159, on 26 December 2026. They are development checks and do **not** replace peer testing by people. Setup: Windows 11, Apache 2.4 with PHP 8.2 as a module (as in XAMPP) and MySQL 8.0, website in the subfolder `/TripNest/` and at the root.

| Test case | Result |
| --- | --- |
| TC-01 | Passed |
| TC-02 | Passed |
| TC-03 | Passed |
| TC-04 | Passed |

Not tested: Firefox, Safari, real phones, screen readers, Docker. MariaDB was only used for the API tests.

## Peer testing

To be filled in by the testers. Leave a row empty until someone has really done it.

| Date | Tester | Test case | Browser and device | Result |
| --- | --- | --- | --- | --- |
| | | | | |

## Issue log

| Issue ID | Test / page | Problem | Assigned to | Fix and retest date | Status |
| --- | --- | --- | --- | --- | --- |
| | | | | | |
