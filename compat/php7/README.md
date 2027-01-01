# PHP 7 native compatibility

This directory is the separate experimental PHP 7 runtime. New servers should use the maintained PHP 8 version.

- The main application lives in [src/](../../src/README.md).
- `core/src/` contains the compiled compatibility application. It is not a second PHP 8 source tree.
- The remaining PHP files handle shared-hosting bootstrap, runtime and legacy compatibility.
- The public shared entry point is [public/php7.php](../../public/php7.php).

Install and update using the separate [PHP 7 native guide](../../docs/PHP7_NATIVE_PHASE1.md). See the [runtime support status](../../docs/PHP_RUNTIME_COMPATIBILITY.md).

When changing shared behavior, keep the compiled compatibility sources synchronized and run the [native regression tests](../../tests/compat/). Do not treat successful PHP 7 syntax checks as full game-client compatibility.
