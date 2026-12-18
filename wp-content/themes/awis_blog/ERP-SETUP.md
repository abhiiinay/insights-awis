# ERP login kit (fake mode included)

Students activate their account once with register number + date of birth + a one-time code, choose their own password, and log in with register number + password from then on. Every login re-checks the ERP, so students who have left are blocked. The date of birth is never stored.

## What's in this folder

| File | What it does |
| --- | --- |
| `includes/erp.php` | The only file that talks to the ERP. Fake mode reads test data; live mode calls the ERP API. |
| `includes/student-store.php` | Saves student accounts, login limits and activity logs directly in MySQL database tables. |
| `includes/auth.php` | Handles student login, sessions, and re-verifications against ERP. |
| `activate.php` | First-time activation and password reset. |
| `login.php` | Register number and password login. |
| `mycorner.php` | Student portal, submission management and editor feedback. |

## Install (local)

1. Make a copy of your whole site folder as a backup.
2. Copy everything in this folder into your site folder (e.g. `htdocs/markazawisblog`), keeping the paths and replacing files when asked. Leave `includes/forms.php`, `includes/config.php`, `header.php` and `footer.php` as they are.
3. Add these lines to `includes/config.php`:

```php
// ERP connection
define('ERP_MODE', 'fake');   // 'fake' on your laptop, 'live' on staging and production
define('ERP_FAKE_DATA', __DIR__ . '/../data/fake-erp/students.json');
define('ERP_BASE_URL', '');   // live only, e.g. https://erp-test.example.edu/api/v1
define('ERP_API_KEY', '');    // live only, from the ERP team
define('ERP_OFFLINE_GRACE_HOURS', 24); // let students in for this long if the ERP is down
// define('ERP_FAKE_DOWN', true);  // uncomment to test "ERP is down" screens
```

4. Make sure the `data/` folder is writable by PHP.
5. Delete `data/students.json`. It holds the old demo accounts (ahmed.rashidi and the others), which no longer log in.
6. Open `activate.php` and activate `TEST001` with date of birth `2005-06-15`. In fake mode the code is shown on screen instead of being sent by SMS.

## Test accounts

| Register number | Date of birth | What it tests |
| --- | --- | --- |
| TEST001 | 2005-06-15 | Normal adult student |
| TEST002 | 2009-03-14 | Under 18, consent received: can submit |
| TEST003 | 2010-01-22 | Under 18, no consent: Submit is locked |
| TEST004 | 2003-11-20 | Passed out: activation and login blocked |
| TEST005 | 2006-08-30 | Diploma student |

Also try: a wrong date of birth five times (locks for 15 minutes), a wrong code, "Forgot password?" on an activated account, and `ERP_FAKE_DOWN`.

## Going live

1. Agree the API with the ERP team: `verify-student`, `get-student`, `send-otp`, `verify-otp` and `verify-staff`, each a JSON POST with an `X-Api-Key` header. The fields `includes/erp.php` reads are listed in `erp_public_student()`.
2. On the staging server, set `ERP_MODE` to `live` and fill in the test URL and key. Give the ERP team the server's IP.
3. Accounts, throttles, logs, comments, and form submissions are stored directly in MySQL database tables.

Coordinator login is ready in `erp_verify_staff()` but not connected to a page yet.
