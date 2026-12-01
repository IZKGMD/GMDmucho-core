# MuchoProtect concurrency baseline — 2026-12-01

Measured commit: `251829be3414d0d7d3a6e3ea7233301f6f7d4246`. These are actual GitHub Actions results, not estimates.

Evidence:
- [Validate workflow](https://github.com/IZKGMD/GMDmucho-core/actions/runs/46592923932)
- [Native PHP7 integration](https://github.com/IZKGMD/GMDmucho-core/actions/runs/46592948413)

## Method

The bounded CLI test `tests/security/muchoprotect-concurrency.php` starts four independent PHP processes with a start barrier. Each process runs 100 pairs of rate-limit operations: one shared bucket and one private bucket. The shared bucket allows exactly 137 of 400 attempts; all 400 private attempts must succeed. All four workers also activate a single penalty concurrently. The final counter must equal 400 and the penalty must remain at one strike. Temporary files and the optional dedicated loopback MariaDB fixture are removed after the test.

## Measured results

| Runtime / CI job | Backend | Operations/s | P95 pair (ms) | Elapsed (s) | Peak worker PHP allocation |
|---|---|---:|---:|---:|---:|
| PHP 8.3, Validate, original | File | 4372.3 | 1.659 | 0.1830 | 2 MiB |
| PHP 8.3, Validate, compiled | File | 3771.4 | 1.562 | 0.2121 | 2 MiB |
| PHP 8.2, MariaDB integration, original | MariaDB | 2138.7 | 4.112 | 0.3741 | 2 MiB |
| PHP 8.3, MariaDB integration, original | MariaDB | 4171.5 | 2.074 | 0.1918 | 2 MiB |
| PHP 8.3, native integration, compiled | File | 583.5 | 29.272 | 1.3709 | 2 MiB |
| PHP 8.3, native integration, compiled | MariaDB | 492.9 | 30.972 | 1.6230 | 2 MiB |
| PHP 7.0, native integration, compiled | File | 11324.1 | 0.645 | 0.0706 | 2 MiB |
| PHP 7.0, native integration, compiled | MariaDB | 4660.5 | 1.988 | 0.1717 | 2 MiB |

All eight runs printed `MUCHOPROTECT_CONCURRENCY_OK`. Each reported 137 shared admissions, 263 shared denials, 400 independent admissions, a persisted shared count of 400 and one penalty strike. Across all runs, 6400 rate-limit operations were executed.

At the time of review, all five workflows reported for the measured commit were completed successfully (Validate, native PHP7 integration, PHP8 HTTP acceptance, Composer vendor archive and Release stable).

## Interpretation and limitations

- These measurements are storage operations, not HTTP requests per second, player capacity or total application throughput.
- P95 is the latency of a pair of operations, not an individual request. Peak memory is PHP's allocated memory per worker, not process RSS or total server memory.
- CI jobs ran on different runners under different conditions. The observed performance spread does not establish a PHP-version or backend speed ranking.
- A single bounded run per configuration verifies these specific concurrency invariants; it is not a DDoS-resistance claim, sustained-load certification, security audit or native Geometry Dash client acceptance test.
- The shared NAT and profile observation options remain opt-in. No production host was stressed.

The next acceptance phase should use the existing isolated HTTP baseline and real client protocol verification, without weakening protection or using production accounts.
