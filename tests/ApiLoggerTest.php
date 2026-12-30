<?php

declare(strict_types=1);

namespace ADT\ApiLogger\Tests;

use ADT\ApiLogger\Tests\Fixtures\TestApiType;
use ADT\LogSanitizer\SensitiveDataSanitizer;
use DateTimeImmutable;
use DateTimeZone;

final class ApiLoggerTest extends TestCase
{
	public function testRecordCarriesTheCallAndItsResult(): void
	{
		$this->createLogger()->log(TestApiType::PARTNER, 'test', 'https://api.example.com/orders', '<Order/>', '<Ok/>', 200, 42, 7);

		$record = $this->fetchRecord();
		self::assertSame('partner', $record['type']);
		self::assertSame('test', $record['environment']);
		self::assertSame('https://api.example.com/orders', $record['endpoint_url']);
		self::assertSame('<Order/>', $record['request']);
		self::assertSame('<Ok/>', $record['response']);
		self::assertSame(200, $record['http_status_code']);
		self::assertSame(42, $record['duration_ms']);
		self::assertSame(7, $record['account_id']);
		self::assertNull($record['error_message']);
	}

	public function testTimeIsStoredInUtc(): void
	{
		$timezone = date_default_timezone_get();
		date_default_timezone_set('Asia/Tokyo');
		try {
			$this->log();
		} finally {
			date_default_timezone_set($timezone);
		}

		$createdAt = new DateTimeImmutable($this->fetchRecord()['created_at'], new DateTimeZone('UTC'));
		self::assertEqualsWithDelta(time(), $createdAt->getTimestamp(), 60);
	}

	public function testRecordSurvivesRollbackOfTheApplication(): void
	{
		$logger = $this->createLogger();
		$this->connection->beginTransaction();
		$logger->log('partner', null, null, null, null, 200, 1);
		$this->connection->rollBack();

		self::assertCount(1, $this->fetchRecords());
	}

	public function testCardNumbersAreMasked(): void
	{
		$pan = '4111111111111111';
		$this->createLogger()->log('partner', null, 'https://example.com/' . $pan, "<Card>$pan</Card>", "<Card>$pan</Card>", null, null, errorMessage: "failed for $pan");

		self::assertStringNotContainsString($pan, implode(' ', array_map(strval(...), $this->fetchRecord())));
	}

	/** Only what came back raises the alert, the application composes the rest itself. */
	public function testCardNumberAlertIsRaisedByTheResponseOnly(): void
	{
		$alerts = [];
		$sanitizer = new SensitiveDataSanitizer()->onCardNumberDetected(function (string $scheme) use (&$alerts): void {
			$alerts[] = $scheme;
		});

		$this->createLogger($sanitizer)->log('partner', null, null, '<Order ean="30569309025904"/>', '<Card>4111111111111111</Card>', null, null);

		self::assertSame(['Visa'], $alerts);
		self::assertStringNotContainsString('30569309025904', $this->fetchRecord()['request']);
	}

	public function testJsonIsMaskedByKeys(): void
	{
		// composed at runtime, secret scanners would take a literal for a real password
		$value = str_repeat('x', 8);
		$request = json_encode(['username' => 'shop', 'password' => $value]);
		$response = json_encode(['access_token' => $value, 'expires_in' => 3600]);

		$this->createLogger()->log('partner', null, null, $request, $response, null, null);

		$record = $this->fetchRecord();
		self::assertSame('{"username":"shop","password":"***"}', $record['request']);
		self::assertSame('{"access_token":"***","expires_in":3600}', $record['response']);
	}

	public function testCredentialsInUrlAreMasked(): void
	{
		$this->createLogger()->log('partner', null, 'GET https://user:pass@example.com/v1/items?page=2&access_token=abc&KEY=def&keyword=tea&flag#part', null, null, null, null);

		self::assertSame('GET https://***@example.com/v1/items?page=2&access_token=***&KEY=***&keyword=tea&flag#part', $this->fetchRecord()['endpoint_url']);
	}

	public function testSecretsAreMaskedEverywhereIncludingTheirEncodedForm(): void
	{
		$secret = 'se/cret +value';
		$sanitizer = new SensitiveDataSanitizer();
		$this->createLogger($sanitizer)->log(
			'partner',
			null,
			'https://example.com/' . rawurlencode($secret) . '/list',
			'a=' . urlencode($secret),
			"<Echo>$secret</Echo>",
			null,
			null,
			errorMessage: "invalid $secret",
			secrets: [$secret, null],
		);

		$record = $this->fetchRecord();
		self::assertSame('https://example.com/***/list', $record['endpoint_url']);
		self::assertSame('a=***', $record['request']);
		self::assertSame('<Echo>***</Echo>', $record['response']);
		self::assertSame('invalid ***', $record['error_message']);
		self::assertSame($secret, $sanitizer->sanitize($secret), 'The shared sanitizer must not remember it');
	}

	public function testCustomColumnsAreAddedButDoNotOverrideSystemOnes(): void
	{
		$this->createLogger()->log('partner', null, null, null, null, null, null, extraValues: ['document_id' => 15, 'type' => 'forged']);

		$record = $this->fetchRecord();
		self::assertSame(15, $record['document_id']);
		self::assertSame('partner', $record['type']);
	}

	public function testFailureToWriteDoesNotBreakTheCall(): void
	{
		$this->createLogger()->log('partner', null, null, null, null, null, null, extraValues: ['missing_column' => 1]);
		$this->createLogger()->log('partner', null, null, null, null, null, null, extraValues: fn () => throw new \RuntimeException('broken'));

		self::assertSame([], $this->fetchRecords());
	}

	public function testListenerLogsTheReportedCall(): void
	{
		$documentId = null;
		$listener = $this->createLogger()->createListener(TestApiType::PARTNER, 'test', 7, function () use (&$documentId): array {
			return ['document_id' => $documentId];
		});
		// the document gets its id only after the listener is created
		$documentId = 15;

		$listener('https://example.com', 200, '<Ok/>', null, hrtime(true) - 50_000_000, '<Order/>');

		$record = $this->fetchRecord();
		self::assertSame('partner', $record['type']);
		self::assertSame('test', $record['environment']);
		self::assertSame('<Order/>', $record['request']);
		self::assertSame('<Ok/>', $record['response']);
		self::assertSame(200, $record['http_status_code']);
		self::assertSame(7, $record['account_id']);
		self::assertSame(15, $record['document_id']);
		self::assertGreaterThanOrEqual(50, $record['duration_ms']);
		self::assertLessThan(5000, $record['duration_ms']);
	}

	public function testListenerLogsConnectionFailureOfClientWithoutRequest(): void
	{
		$this->createLogger()->createListener('partner')('https://example.com', null, null, 'Timeout', hrtime(true));

		$record = $this->fetchRecord();
		self::assertNull($record['http_status_code']);
		self::assertNull($record['request']);
		self::assertSame('Timeout', $record['error_message']);
	}

	private function log(): void
	{
		$this->createLogger()->log('partner', null, null, null, null, null, null);
	}
}
