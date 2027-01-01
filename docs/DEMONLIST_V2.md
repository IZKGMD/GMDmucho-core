# Demonlist v2 (PHP 8 development)

The existing level and record tables remain intact. Apply all database migrations before using this branch. Existing approved 100% records contribute to the new ranking automatically.

- Main: positions 1–75. Extended: 76–150. Legacy: 151–500.
- Points: 151 minus the current rank for ranks 1–150; zero otherwise. The public ranking includes up to 100 active, non-banned accounts with approved records on currently public ranked levels.
- The admin Demonlist page supports editing metadata after adding a level. Co-creators and verifier refer to existing account IDs. Verification links are optional.
- Position changes made through the admin page are logged transactionally. Older placements are not fabricated; the public history only shows events for currently public levels.
- The existing unique-position constraint remains: occupied slots must be freed before reassignment.
- Existing submission and moderation semantics are unchanged (100% only, one record per account and level).
- The PHP 7 compiled distribution is not updated by this PHP 8 development commit.

Focused check: `php tests/application/demonlist-catalog.php`. Database and browser integration tests remain required before merging.

## Use the Demonlist

In the admin panel, open **More tools > Content & moderation > Demonlist** and assign public Demon levels to numbered positions. Players can open Demonlist from the dashboard and submit a YouTube recording of a 100% run. Moderators review submissions before they appear publicly, and can revoke an existing approval. A rejection or revocation can include a note visible to the submitting player.
