<?php

declare(strict_types=1);

namespace ADT\ApiLogger;

use ADT\LogSanitizer\SensitiveDataSanitizer;
use BackedEnum;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Logs calls to third-party APIs, where the application is the client.
 *
 * It opens its OWN CONNECTION instead of using the EntityManager's. Calls typically happen inside
 * an open ORM transaction, which may be rolled back because of what the other side answered - the
 * record would be lost in exactly the case it is written for. Writing through DBAL (not an entity)
 * also cannot touch a flush in progress or close the EntityManager.
 *
 * A failure to write is swallowed: logging must not break the operation it describes.
 */
final class ApiLogger
{
	/**
	 * Larger bodies are replaced by a description. They are not truncated: a truncated JSON is not
	 * a valid JSON and the sanitizer could no longer mask passwords and tokens by their keys.
	 */
	private const int MAX_BODY_SIZE = 1024 * 1024;

	/** Parameters masked on top of the keys the sanitizer knows - `key` as a JSON key is usually harmless. */
	private const array SENSITIVE_PARAMETERS = ['key', 'apikey', 'auth', 'signature', 'sig', 'hmac'];

	private const string FORM_CONTENT_TYPE = 'application/x-www-form-urlencoded';

	private ?Connection $connection = null;

	/**
	 * @param array<string, mixed> $dbParams e.g. @nettrine.dbal.connections.default.connection::getParams()
	 */
	public function __construct(
		private readonly array $dbParams,
		private readonly SensitiveDataSanitizer $sanitizer,
		private readonly string $table = 'api_log',
	) {
	}

	/**
	 * @param string|BackedEnum $type which API was called - the list belongs to the project
	 * @param array<string, mixed>|Closure(): array<string, mixed> $extraValues custom project columns, e.g. a reference to a document
	 * @param list<string|null> $secrets values masked wherever they appear, including their URL-encoded form
	 */
	public function log(
		string|BackedEnum $type,
		?string $environment,
		?string $endpointUrl,
		?string $request,
		?string $response,
		?int $httpStatusCode,
		?int $durationMs,
		?int $accountId = null,
		?string $errorMessage = null,
		array|Closure $extraValues = [],
		array $secrets = [],
	): void {
		try {
			$sanitizer = $this->createSanitizer($secrets);
			// The application composes the request itself, so a card number could only get into it by coming
			// in through some input first, and inputs are checked. Only the response raises the alert.
			$silentSanitizer = $sanitizer->withoutCardNumberAlert();

			// thanks to `+`, custom columns can only be added, never override the system ones
			$this->getConnection()->insert($this->table, [
				'type' => $type instanceof BackedEnum ? $type->value : $type,
				'environment' => $environment,
				'endpoint_url' => $endpointUrl === null ? null : $silentSanitizer->sanitize($this->maskUrl($endpointUrl)),
				'request' => $silentSanitizer->sanitizeJson($request),
				'response' => $sanitizer->sanitizeJson($response),
				'http_status_code' => $httpStatusCode,
				'error_message' => $errorMessage === null ? null : $sanitizer->sanitize($errorMessage),
				'duration_ms' => $durationMs,
				'account_id' => $accountId,
				// UTC, to match the other logs even after they are moved to a separate storage
				'created_at' => new DateTimeImmutable('now', new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
			] + ($extraValues instanceof Closure ? $extraValues() : $extraValues));
		} catch (Throwable) {
		}
	}

	/**
	 * Handler stack for a Guzzle client that logs every call:
	 *
	 *   new Client(['handler' => $apiLogger->createHandlerStack('partner')])
	 *
	 * @param array<string, mixed>|Closure(): array<string, mixed> $extraValues
	 * @param list<string|null> $secrets
	 * @return HandlerStack<mixed>
	 */
	public function createHandlerStack(
		string|BackedEnum $type,
		?string $environment = null,
		?int $accountId = null,
		array|Closure $extraValues = [],
		array $secrets = [],
	): HandlerStack {
		$stack = HandlerStack::create();
		$stack->push($this->createMiddleware($type, $environment, $accountId, $extraValues, $secrets), 'apiLog');

		return $stack;
	}

	/**
	 * Guzzle middleware. Add it with push(), which puts it next to the transport: it then sees an error
	 * response before http_errors turns it into an exception, and every redirect and retry separately.
	 *
	 * Headers are not logged - they carry credentials.
	 *
	 * @param array<string, mixed>|Closure(): array<string, mixed> $extraValues evaluated when the call is logged
	 * @param list<string|null> $secrets values the client sends in the URL or the body
	 * @return Closure(callable): Closure
	 */
	public function createMiddleware(
		string|BackedEnum $type,
		?string $environment = null,
		?int $accountId = null,
		array|Closure $extraValues = [],
		array $secrets = [],
	): Closure {
		return fn (callable $handler): Closure => function (RequestInterface $request, array $options) use ($handler, $type, $environment, $accountId, $extraValues, $secrets): PromiseInterface {
			$startedAt = hrtime(true);
			$url = (string) $request->getUri();
			// read before sending, the transport may consume the stream
			$requestBody = $this->readBody($request);

			$log = function (?ResponseInterface $response, ?string $error) use ($request, $url, $requestBody, $startedAt, $type, $environment, $accountId, $extraValues, $secrets): void {
				$this->log(
					type: $type,
					environment: $environment,
					endpointUrl: $request->getMethod() . ' ' . $url,
					request: $requestBody,
					response: $response === null ? null : $this->readBody($response),
					httpStatusCode: $response?->getStatusCode(),
					durationMs: self::getDurationMs($startedAt),
					accountId: $accountId,
					// Guzzle puts the whole URL into the message
					errorMessage: $error === null ? null : str_replace($url, $this->maskUrl($url), $error),
					extraValues: $extraValues,
					secrets: $secrets,
				);
			};

			return $handler($request, $options)->then(
				function (ResponseInterface $response) use ($log): ResponseInterface {
					$log($response, null);

					return $response;
				},
				function (mixed $reason) use ($log): PromiseInterface {
					$log(
						$reason instanceof RequestException ? $reason->getResponse() : null,
						$reason instanceof Throwable ? $reason->getMessage() : 'The call failed.',
					);

					return Create::rejectionFor($reason);
				},
			);
		};
	}

	/**
	 * Listener for clients that do not use Guzzle and report every call through an `$onCall` event:
	 *
	 *   $client->onCall[] = $apiLogger->createListener('partner');
	 *
	 * It receives the URL, HTTP status (null = the server did not answer), response body, connection error,
	 * start of the call from hrtime(true) and the request body. A client that has none may omit it.
	 *
	 * @param array<string, mixed>|Closure(): array<string, mixed> $extraValues evaluated when the call is logged
	 * @param list<string|null> $secrets
	 * @return Closure(string, ?int, ?string, ?string, int, ?string=): void
	 */
	public function createListener(
		string|BackedEnum $type,
		?string $environment = null,
		?int $accountId = null,
		array|Closure $extraValues = [],
		array $secrets = [],
	): Closure {
		return function (string $url, ?int $status, ?string $response, ?string $error, int $startedAt, ?string $request = null) use ($type, $environment, $accountId, $extraValues, $secrets): void {
			$this->log($type, $environment, $url, $request, $response, $status, self::getDurationMs($startedAt), $accountId, $error, $extraValues, $secrets);
		};
	}

	/** @param list<string|null> $secrets */
	private function createSanitizer(array $secrets): SensitiveDataSanitizer
	{
		// a copy - the secrets of one call must not be registered in the shared service
		$sanitizer = clone $this->sanitizer;
		foreach ($secrets as $secret) {
			if ($secret !== null) {
				foreach (array_unique([$secret, rawurlencode($secret), urlencode($secret)]) as $variant) {
					$sanitizer->hideValue($variant);
				}
			}
		}

		return $sanitizer;
	}

	/** Credentials (`user:password@`) and sensitive query parameters. */
	private function maskUrl(string $url): string
	{
		$url = preg_replace('~(?<=://)[^/?#@]+@~', SensitiveDataSanitizer::MASK . '@', $url) ?? $url;
		[$url, $fragment] = explode('#', $url, 2) + [1 => null];
		[$path, $query] = explode('?', $url, 2) + [1 => null];

		return $path
			. ($query === null ? '' : '?' . $this->maskParameters($query))
			. ($fragment === null ? '' : '#' . $fragment);
	}

	/** Parameters of a query string or a form body; the sanitizer masks by key only in JSON. */
	private function maskParameters(string $parameters): string
	{
		return implode('&', array_map(function (string $parameter): string {
			$name = explode('=', $parameter, 2)[0];
			if ($name === $parameter) {
				return $parameter;
			}

			$decodedName = urldecode($name);
			$isSensitive = $this->sanitizer->isSensitiveKey($decodedName) || in_array(strtolower($decodedName), self::SENSITIVE_PARAMETERS, true);

			return $isSensitive ? $name . '=' . SensitiveDataSanitizer::MASK : $parameter;
		}, explode('&', $parameters)));
	}

	/** Body as text; a binary, too large or non-rewindable one only as its type and size. */
	private function readBody(MessageInterface $message): ?string
	{
		try {
			$body = $message->getBody();
			$size = $body->getSize();
			$contentType = $message->getHeaderLine('Content-Type');
			$mediaType = strtolower(trim(explode(';', $contentType)[0]));

			if ($size === 0) {
				return null;
			}
			if ($size === null || $size > self::MAX_BODY_SIZE || !$body->isSeekable() || !self::isTextual($mediaType)) {
				return self::describeBody($contentType, $size);
			}

			$position = $body->tell();
			$body->rewind();
			$content = $body->getContents();
			$body->seek($position);

			if ($mediaType === '' && !mb_check_encoding($content, 'UTF-8')) {
				return self::describeBody($contentType, $size);
			}

			return $mediaType === self::FORM_CONTENT_TYPE ? $this->maskParameters($content) : $content;
		} catch (Throwable) {
			return null;
		}
	}

	private static function describeBody(string $contentType, ?int $size): string
	{
		return sprintf('[%s, %s B]', $contentType ?: 'unknown content type', $size ?? '?');
	}

	/** Without a type, the text is recognized by its encoding. */
	private static function isTextual(string $mediaType): bool
	{
		return $mediaType === ''
			|| $mediaType === self::FORM_CONTENT_TYPE
			|| str_starts_with($mediaType, 'text/')
			|| preg_match('~[/+](json|xml)$~', $mediaType) === 1;
	}

	private static function getDurationMs(int $startedAt): int
	{
		return (int) round((hrtime(true) - $startedAt) / 1_000_000);
	}

	private function getConnection(): Connection
	{
		return $this->connection ??= DriverManager::getConnection($this->dbParams);
	}
}
