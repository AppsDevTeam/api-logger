# ADT API Logger

Logs calls to third-party APIs - what the application sent, what came back, the HTTP status, how long
it took and the connection error - into the `api_log` table.

```
composer require adt/api-logger
```

It is the opposite of [adt/request-logger](https://github.com/AppsDevTeam/request-logger), which logs
the requests the application receives.

## Why

- **The record survives a rollback.** Calls typically happen inside an open transaction, which may be
  rolled back because of what the other side answered. The logger writes through its own connection,
  outside the Doctrine EntityManager.
- **Logging never breaks the call.** A failure to write is swallowed.
- **Secrets stay out.** Passwords, tokens and card numbers are masked by
  [adt/log-sanitizer](https://github.com/AppsDevTeam/log-sanitizer), including those in the URL and in
  a form body. Headers are not logged at all.
- **Guzzle clients need one line**, other clients one listener.

## Setup

The entity is declared by the project. `type` is not in the trait: every application calls different
APIs and wants the list typed by its own enum.

```php
#[ORM\Entity]
#[ORM\Index(fields: ['type'])]
class ApiLog implements \ADT\ApiLogger\Entities\ApiLog
{
	use Identifier;
	use \ADT\ApiLogger\Entities\ApiLogTrait;

	#[ORM\Column(enumType: ApiLogTypeEnum::class)]
	protected ApiLogTypeEnum $type;

	// custom columns, e.g. a reference to the document the call was made for
	#[ORM\Column(nullable: true)]
	protected ?int $documentId = null;
}
```

The trait declares indexes on `createdAt` and `accountId`. Doctrine ignores `#[Index]` on traits; they
are added by `TraitIndexListener` from `adt/doctrine-components`, which the project registers via
its extension:

```neon
extensions:
	doctrineComponents: ADT\DoctrineComponents\DI\DoctrineComponentsExtension
```

The logger opens its own connection, so it takes connection parameters, not a `Connection`:

```neon
services:
	- ADT\ApiLogger\ApiLogger(@nettrine.dbal.connections.default.connection::getParams())
```

## Guzzle clients

```php
$client = new Client([
	'handler' => $apiLogger->createHandlerStack(ApiLogTypeEnum::PARTNER, environment: 'test'),
]);
```

or `createMiddleware()` with the same arguments for a stack of your own:

```php
$stack->push($apiLogger->createMiddleware(ApiLogTypeEnum::PARTNER));
```

Use `push()`, not `unshift()`: it puts the middleware next to the transport, so it sees an error
response before `http_errors` turns it into an exception, and every redirect and retry is logged
separately. The URL is logged with the method (`POST https://…`).

Binary bodies, bodies over 1 MB and streams that cannot be rewound are stored only as their type and size
(`[image/png, 51200 B]`). Large bodies are not truncated on purpose: a truncated JSON can no longer be
masked by its keys.

## Other clients

A client that does not use Guzzle reports its calls through an `$onCall` event, and `createListener()`
returns a listener for it:

```php
$client->onCall[] = $apiLogger->createListener(ApiLogTypeEnum::PARTNER, environment: 'test');
```

The event passes `(string $url, ?int $status, ?string $response, ?string $error, int $startedAt, ?string $request)`:
`$status` is `null` and `$error` filled when the server did not answer, `$startedAt` comes from
`hrtime(true)` before the call, and a client that sends no body may omit `$request`. A library does not
need to depend on this package to support it.

## Direct use

```php
$apiLogger->log(
	type: ApiLogTypeEnum::PARTNER,
	environment: 'test',
	endpointUrl: $url,
	request: $xml,
	response: $body,
	httpStatusCode: $status,
	durationMs: $durationMs,
	accountId: $account->getId(),
	errorMessage: $error,
	extraValues: ['document_id' => $document->getId()],
);
```

## Custom columns

`extraValues` are column names and values. They can only add columns, never override the system ones.
For a value that is not known yet when the client is created - typically the id of an entity flushed
just before the call - pass a closure, it is evaluated when the call is logged:

```php
$apiLogger->createListener(ApiLogTypeEnum::PARTNER, extraValues: fn () => ['document_id' => $document->getId()]);
```

## Secrets

Masked automatically: values under sensitive keys in JSON, in the query string and in a form body,
credentials in the URL (`user:password@`) and card numbers anywhere. A card number raises the alert of
the sanitizer (`onCardNumberDetected()`) only when it came in the response - the application composes the
request itself.

What cannot be recognized by a key, e.g. a token in the path or in an XML, is passed in `secrets`. It is masked
wherever it appears, including its URL-encoded form (values shorter than 8 characters are ignored):

```php
$apiLogger->createHandlerStack(ApiLogTypeEnum::BANK, secrets: [$token]);
```

Personal data stays readable. To shorten it, pass the logger a sanitizer with `withPersonalDataMasking()`.

## Retention

The package does not delete old records. Use [adt/log-mover](https://github.com/AppsDevTeam/log-mover), or
delete by `created_at` (UTC).

## Tests

```
composer test
```
