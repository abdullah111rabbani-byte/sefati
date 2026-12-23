# ApexScale Analytics Setup

## 1. Host requirements

- PHP 8.1 or newer with SQLite 3 and PDO SQLite enabled.
- HTTPS for the public website and dashboard.
- The `api/analytics.php`, `admin-analytics.html`, `assets`, and `data` paths on the same origin.
- A reverse proxy or web server that sets `REMOTE_ADDR` to the real client address. Do not expose this endpoint through a proxy that always forwards one shared address.

## 2. Configure environment variables

Set these outside the repository and outside public document storage:

```text
APP_ORIGIN=https://your-domain.example
APP_ENV=production
ADMIN_USERNAME=your-admin-name
ADMIN_PASSWORD_HASH=<bcrypt hash>
ANALYTICS_HASH_SALT=<random secret, at least 32 characters>
ANALYTICS_DB=/private/path/analytics.sqlite
```

Generate the password hash with PHP:

```text
php -r "echo password_hash('choose-a-long-random-password', PASSWORD_DEFAULT), PHP_EOL;"
```

Generate the hash salt with PHP:

```text
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

Do not commit secrets or the SQLite database. Restrict `ANALYTICS_DB` to server-only storage. The application creates the default `data/analytics.sqlite` when possible, but that is suitable only for initial testing.

## 3. Serve the site

The dashboard is available at:

```text
https://your-domain.example/admin-analytics.html
```

No static file check proves authorization. The dashboard is fail-closed; every metrics request must have a valid server-side authenticated session. The public tracker, lead endpoint, and login endpoint must never share admin credentials with browser JavaScript.

Use PHP's development server locally only as a temporary test:

```text
APP_ORIGIN=http://localhost:8080 APP_ENV=development ADMIN_USERNAME=admin ADMIN_PASSWORD_HASH='$2y...' ANALYTICS_HASH_SALT='...' php -S localhost:8080
```

Open `http://localhost:8080/admin-analytics.html` and sign in with the password used to make the hash.

## 4. Privacy and consent behavior

Every public page loads the consent choice already used by the site. Until a visitor selects **Allow analytics**, no tracking request is sent. **Reject** records only the local choice and leaves tracking disabled. The server hashes client IP, user agent, a period identifier, and the secret salt; it does not store raw IP addresses or user agents. Raw form details are stored only after a valid submitted inquiry and explicit analytics consent.

Visitor-hash behavior is day-bucketed in the included API. Adjust `visitorHash()` to use a stable rolling retention window of one to thirty days if the hosting privacy policy requires it. Do not reuse a permanent identifier; a permanent hash would make privacy claims inaccurate.

## 5. Real analytics contract

- `POST api/analytics.php?action=track`: privacy-consent visitor event.
- `POST api/analytics.php?action=lead`: validated inquiry submission.
- `POST api/analytics.php?action=login`: server-side admin authentication.
- `GET api/analytics.php?action=session`: authenticated dashboard session.
- `GET api/analytics.php?action=dashboard&from=YYYY-MM-DD&to=YYYY-MM-DD`: server-only metrics, leads, period totals, and chart series.
- `POST api/analytics.php?action=logout`: session invalidation.

Data is calculated by SQLite queries. The dashboard does not infer, estimate, or invent metrics. Conversion rate is successful leads divided by unique visitors for the selected date range. A lead's status is server controlled.

## 6. Security checklist

- Replace the default credentials and rotate the password salt when access staff changes.
- Keep SQLite and backups outside public document root.
- Use HTTPS and enable HSTS at the host.
- Limit dashboard access through your hosting provider or VPN for defense in depth.
- Configure backups and a deletion workflow for raw lead data.
- Review application logs for failed login alerts.
- Run database integrity checks and retention deletion on a scheduled task.
- Set a Content-Security-Policy that permits only this origin if the host dashboard is deployed to a restrictive shared hosting setup.

## 7. Test coverage

Run these checks after deployment:

1. Open the dashboard in a private browser: login must be visible and metrics must not load.
2. Submit an invalid login five times: verify HTTP 429 after the configured attempts.
3. Submit a valid login: verify `Set-Cookie` is `HttpOnly`, `SameSite=Strict`, and `Secure` on HTTPS.
4. Reject analytics: verify no tracking request is sent.
5. Allow analytics: verify one `track` event is recorded.
6. Submit a lead: verify a successful server record and dashboard row.
7. Change date ranges: verify chart and all totals match the SQLite rows.
8. Log out: verify the dashboard immediately returns to login and dashboard API requests return 401.
9. Call the API with a foreign `Origin`: verify HTTP 403.
10. Resize to a 360 px viewport and verify the metrics and table remain usable.

The dashboard is ready for production only after the host environment variables and HTTPS deployment are completed.
