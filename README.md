# TripNest

A website for discovering Ghana and planning a trip there. Visitors browse destinations, experiences and places to stay. Signed-in travellers save places and build a day-by-day itinerary with a budget in Ghana cedis. Accommodation providers submit their listings, and an administrator approves them before they appear. There are no bookings or payments: travellers contact providers directly.

CSM399 capstone project, Group 24. Built with HTML5, CSS3, plain JavaScript, PHP 8 and MySQL 8. No frameworks and no build step.

## Run it with XAMPP

You need XAMPP with **PHP 8.1 or newer** (PHP 8.2 is what we test with).

1. Put the project in `C:\xampp\htdocs\TripNest`.
2. Start **Apache** and **MySQL** in the XAMPP control panel.
3. Open `http://localhost/phpmyadmin`, create a database called `tripnest` with the collation `utf8mb4_unicode_ci`.
4. Select it and import `database/schema.sql`, then `database/seed.sql`.
5. Copy `config/config.example.php` to `config/config.php`. A new XAMPP needs no changes in it (user `root`, no password).
6. Open `http://localhost/TripNest/`.

Opening the HTML files directly, or with Live Server, does not work: the pages need PHP.

Already had a `tripnest` database from before 26 December 2026? Import `database/update-2026-12-26.sql` once instead of step 4.

### Demo accounts

Only for your own computer. The password of each is `tripnest123`.

| Role | Email |
| --- | --- |
| Traveller | traveller@tripnest.gh |
| Provider | provider@tripnest.gh |
| Administrator | admin@tripnest.gh |

On `localhost` the sign-in page offers to fill these in. A real website must not have them: see [docs/deployment.md](docs/deployment.md).

## What each role can do

| Role | Can |
| --- | --- |
| Visitor | Search and filter destinations, experiences and stays, read guides, use the maps and packing checklist, see contact details |
| Traveller | All that, plus save places and plan trips with stops and a budget |
| Provider | All that, plus add, edit and delete their own listings, see their status and the reviewer's note |
| Administrator | Everything: approve or reject listings, edit destinations, experiences and the travel guide, change roles and block accounts |

## Structure

```text
*.html            The pages. Each one loads its data from the API with JavaScript
css/              styles.css (whole site), dashboard.css (dashboard, sign-in, sign-up)
js/api.js         Sends requests to the API, with the CSRF token
js/store.js       One function for each thing the pages can ask or change
js/ui.js          Header, footer, cards, messages and other shared pieces
js/auth.js        Sign-in and sign-up
js/dashboard.js   Dashboard of all three roles
js/*.js           The other files belong to the public pages
api/              PHP files that answer with JSON
includes/         PHP shared by the API: database, sessions, checks
config/           Database settings. config.php is yours and is never uploaded to Git
database/         Tables, demo data, live-site data and the first-admin script
tests/run.php     Tests of the whole API
assets/           Photos, videos, fonts and the map libraries. images/small/ has 800px copies
                  of the photos for cards; a photo without a copy still works
.htaccess         Apache settings: private folders, 404 page, security headers
Dockerfile, docker-compose.yml, .env.example    Running it with Docker
```

## Documents

- [docs/api.md](docs/api.md): every API request
- [docs/deployment.md](docs/deployment.md): putting it on a real website
- [docs/testing.md](docs/testing.md): automatic tests and test cases TC-01 to TC-04

## Run the API tests

With MySQL running (this uses its own temporary database, not yours):

```bash
C:\xampp\php\php.exe tests\run.php
```

## Security

- Passwords are stored with `password_hash()`. The session id changes at every sign-in.
- Every change needs a CSRF token, and the API checks the role each time.
- All SQL uses PDO prepared statements, and all text is escaped before it is shown.
- Five wrong passwords lock that email for 15 minutes for the same visitor.
- Content-Security-Policy blocks scripts from other websites.

## Credits

Photos are from Wikimedia Commons under open licences; `credits.html` names every photographer. The background videos are from Pexels. Map data is by OpenStreetMap contributors, satellite pictures by Esri, terrain heights by Mapzen Terrain Tiles (NASA SRTM), country outlines by Natural Earth. The map libraries are Leaflet and MapLibre GL.
