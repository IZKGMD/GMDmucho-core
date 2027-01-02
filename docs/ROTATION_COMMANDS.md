# In-game level rotation commands

Open the level's comments and submit one of these commands with an authenticated game owner or elder moderator account.

| Command | Behavior |
| --- | --- |
| `!daily` / `!da` | Append the public level to the daily queue, starting at the next available UTC midnight. |
| `!weekly` / `!w` | Append to the weekly queue, starting at the next available Monday at 00:00 UTC. |
| `!event 60` / `!ev 60` | Start a 60-minute event with the default rewards. |
| `!event 60 7 125 8 15` | Start a 60-minute event with explicit item-type/quantity pairs. |

Event durations range from 1 to 10080 minutes. This initial implementation supports the two previously validated reward types (7 and 8); each quantity is 1–100000. Duplicate rewards, overlapping events and unlisted/deleted levels are rejected. Existing rotations are not silently replaced or truncated.

Commands do not appear in public comments. The result is displayed in a temporary game message. Scheduling and moderation audit entries share one DB transaction; an advisory lock serializes writers from the comment command service. Apply the migration before exposing the new endpoint code. Existing event rotations retain the default rewards.

This is compatible command syntax, not a claim of identical event reward support or certified client behavior. Real-client command submission and reward display still require verification.
