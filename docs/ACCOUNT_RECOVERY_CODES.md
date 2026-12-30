# Player backup recovery codes

Players can reset their account password without an email provider by creating
backup codes in the public Account Management page while they still know the
current password.

The page creates eight random one-time codes. It displays the plaintext codes
only in the response that creates them; the database stores SHA-256 digests.
Generating another set replaces and disables every previous unused code. Each
successful reset consumes exactly one code and revokes legacy 1.9 upload
sessions. Password changes also clear pending email recovery tokens.

Players must save the codes somewhere private before closing the page. A code
cannot be retrieved later. If all codes are lost, the player must sign in and
create a new set or use configured email recovery.

The forgot-password page accepts a username, one code, and a new password.
Requests are rate-limited by IP and username. The codes are 128-bit random
values and are not tied to an email account. Keep the public account-management
page on HTTPS.

Database schema is installed by `018_account_recovery_codes.php` through the
normal migration process. Do not copy the displayed codes into support logs,
screenshots, tickets, or chat.
