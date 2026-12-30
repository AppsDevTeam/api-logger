# CLAUDE.md

Guidance for Claude Code (claude.ai/code) when working in this repository.

`adt/api-logger` is a PHP library (PHP >=8.4) that logs calls to third-party APIs into the `api_log` table.
User-facing documentation is in `README.md`.

## Conventions

- **Everything is in English** - code comments, README, test names and test data. Commit messages follow the
  ADT convention and are in Czech.
- **Tests use PHPUnit** and need no database - every test gets an SQLite file with the table created from
  `tests/Fixtures/TestApiLog`.

## Things that are easy to break

- **Logging never throws.** `log()` evaluates the `extraValues` closure inside its `try` for that reason.
- **Own connection.** Never write through the EntityManager's connection, a rollback would drop the record.
- **Do not truncate bodies.** An invalid JSON is sanitized as plain text and its passwords would stay readable.
- **Secrets of one call must not leak into the shared sanitizer** - `hideValue()` is called on a clone.
- **Guzzle is optional.** `ApiLogger` may use its classes only inside `createMiddleware()`, `createHandlerStack()`
  and what they call; `log()` and `createListener()` must work without it.
