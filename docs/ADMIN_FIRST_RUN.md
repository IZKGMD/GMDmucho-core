# First-run administrator registration

On a **fresh interactive VPS installation**, the first screen collects
the owner login and password (plus confirmation) in the private server terminal.
After installation, sign in normally at `https://YOUR-DOMAIN/admin/`.
There is no extra setup key or browser activation link to copy.

A private bootstrap password is used internally only during initial deployment
and is rotated after the owner is securely created. Existing administrators
and interrupted legacy browser setup flows remain protected.

## Language

The administrator panel and first-run screens are **English-only**. Existing
`?lang=ru` bookmarks and `mucho_admin_language=ru` cookies are ignored;
server-generated labels and validation messages stay in English across tabs.
The original first-run browser activation UI remains available only to
already-pending legacy installations, not as the default fresh VPS flow.
This does not change languages supported on the public site or in the game.

## New VPS installation

1. Start the MuchoCore installer in your VPS terminal.
2. **Step 1:** enter the administrator username, password (12–256 bytes),
   and confirm the password. No extra key is requested.
3. Enter the GDPS name and domain. The installer configures Docker, MariaDB,
   HTTPS, applies migrations and creates the first owner automatically.
4. Open `https://YOUR-DOMAIN/admin/` and sign in. No second registration.

The first owner is created by the server-side CLI after migrations, not by an
anonymous first web visitor. Existing installations do not offer a second
first-owner flow, and repeat installs preserve the chosen login/password.

For unattended installs use `MUCHO_ADMIN_USER` and `MUCHO_ADMIN_PASSWORD`
through a **private environment** (not public logs, command arguments or
query strings). If an old installation was interrupted before the browser
setup was completed, run `sudo mucho admin create` in your VPS terminal.
For browser setup, `sudo mucho owner-link` displays the private activation
link. The installer completes this step automatically on fresh VPS installs.

Use `sudo mucho doctor` to check container health, DNS, public HTTPS,
database migrations and whether an active owner exists. Do not post
administrator passwords or private recovery links to public GitHub issues.

## New shared-hosting installation (PHP 8.2+)

1. Upload the official shared-hosting release and open `/shared-install.php`.
2. Enter MySQL details, your GDPS name, **administrator username, password and confirmation**.
3. The installer creates the owner immediately after applying migrations. Open `/admin/` and **sign in with that same password**. No extra activation or registration screen is needed.

The installer does not reset existing administrators when updating an already initialized database.

## 5v.pl / native PHP 7

The recommended 5v.pl package installer already collects the administrator credentials in its one-time setup. The native browser entry `/mc/admin.php` can also initialize a new empty database and create its first owner in one form; the database password is used only to verify installation ownership.

For the optional legacy `php7-setup.php` wizard, entering the private installer key, MySQL details and admin credentials on **one page** creates both the schema and owner together. After success, sign in through `/mc/admin.php` (or `/public/php7-admin.php` in an unpacked source checkout). First-owner creation is only stage 1 of 3: sign in once as owner. MuchoCore opens **Server** and automatically issues the existing authenticated, CSRF-protected migration POST, with checkpointed follow-up requests until activation. If the tab or connection is interrupted, sign in again to resume; the **Complete migration** button remains a manual fallback. On success, the owner is redirected to **Client patcher**. Verify the HTTPS origin and test the real GD client with disposable accounts before inviting players. **Install uploaded build** is a separate maintenance action, not a prerequisite for first run. Never initialize against a nonempty or unrelated database.

The PHP 7 runtime is a preview and does **not** have full PHP 8 feature parity.

## Upgrades and recovery

Existing administrators and login passwords are preserved. A database seal (`admin_initialization`) prevents reopening enrollment if accounts are later deleted. Routine deployment never resets the owner password.

Set up a verified recovery address in **Administrators** after signing in.
**Forgot your password?** sends a single-use reset link if email is configured.

From your VPS terminal, run `sudo mucho admin recover` to enter and confirm
a new owner password. Add the owner's username if more than one active owner
exists. The console reset invalidates browser sessions, API tokens and pending
recovery links. It preserves the verified email address and second factors.

If you also lost your second factors, use
`sudo mucho admin recover --reset-2fa [USERNAME]`. Set up your authenticator
and passkeys again after signing in. The existing `sudo mucho owner-recovery-link`
command is also available for a single active owner without an authenticator.

## Security boundaries

- A **new interactive VPS install** collects the owner credentials in a private terminal and creates the owner through the CLI after database migrations; anonymous HTTP requests cannot claim the owner.
- Unattended VPS installs create the first owner through a CLI-only, one-time database operation.
- Existing browser-activation flows also reject anonymous registration without their private activation credential.
- The private activation credential is validated against a server-side password hash by a CSRF-protected POST, not by a URL query parameter.
- The credential arrives as a browser-only URL fragment and is removed from history before submission. The registration form uses an authenticated, short-lived session (15 minutes) instead of another password field.
- HTTPS is required except localhost development.
- Invalid activation attempts are rate-limited.
- A database advisory lock plus permanent completion marker prevent concurrent or repeat first-owner enrollment.
- Never share the private activation URL. It stops working after a successful first-owner registration.

## Inviting additional administrators (PHP 8)

The owner opens **Admin → Administrators**, creates a new administrator and
copies the one-time setup URL. This URL is based only on a configured HTTPS
public origin; ensure `MUCHO_PUBLIC_URL` or `MUCHO_ACCOUNT_URL` points to
the admin domain. No untrusted request Host value is used.

An invited account is marked **Awaiting setup** until its owner chooses a
password (12–72 bytes). If the 24-hour link expires or is lost, the owner can
use **New setup link** next to that pending non-owner account. The previous
invitation immediately becomes invalid; established administrator passwords
cannot be reset through this option. Use verified-email recovery or the
explicit server-console recovery procedure for established accounts.

## Offline recovery file

The encrypted recovery file works on PHP 8 and PHP 7 shared hosting without email. Open the panel over HTTPS.

1. While signed in, open **Administrators → Create an encrypted recovery file**. Confirm your current password and, if enabled, your authenticator or 2FA backup code.
2. Choose a separate file passphrase of at least 14 characters. Download `muchocore-recovery.key` and store it offline. Keep the passphrase separately. Creating a new file replaces the old recovery key.
3. If you forget your password, select **Recover with a file** on the admin sign-in page. Choose the file, enter its passphrase and set a new password. The old file is consumed and existing admin sessions are invalidated. Sign in with your new password and 2FA, then create a fresh file.

The browser encrypts and opens the file locally using AES-GCM with a PBKDF2-SHA-256 key. The file and its passphrase stay in the browser. MuchoCore stores a hash of the recovery secret and checks the secret when resetting the password. The file is tied to the same HTTPS origin and needs the matching account and recovery record in the database. Back up the database separately. On PHP 7, resetting a linked GD administrator also changes that game account's password.
