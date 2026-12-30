<?php

declare(strict_types=1);

namespace ADT\ApiLogger\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;

final class GuzzleMiddlewareTest extends TestCase
{
	public function testCallIsLoggedAndTheResponseStaysReadable(): void
	{
		$response = $this->createClient([new Response(201, ['Content-Type' => 'application/json; charset=utf-8'], '{"id":1}')])
			->post('https://example.com/orders', ['json' => ['name' => 'tea', 'password' => 'hidden']]);

		self::assertSame('{"id":1}', $response->getBody()->getContents());
		$record = $this->fetchRecord();
		self::assertSame('partner', $record['type']);
		self::assertSame('test', $record['environment']);
		self::assertSame(7, $record['account_id']);
		self::assertSame(15, $record['document_id']);
		self::assertSame('POST https://example.com/orders', $record['endpoint_url']);
		self::assertSame('{"name":"tea","password":"***"}', $record['request']);
		self::assertSame('{"id":1}', $record['response']);
		self::assertSame(201, $record['http_status_code']);
		self::assertNull($record['error_message']);
		self::assertNotNull($record['duration_ms']);
	}

	public function testErrorResponseIsLoggedWithItsBody(): void
	{
		try {
			$this->createClient([new Response(422, [], '{"error":"invalid"}')])->get('https://example.com');
			self::fail('http_errors must still throw');
		} catch (ClientException) {
		}

		$record = $this->fetchRecord();
		self::assertSame(422, $record['http_status_code']);
		self::assertSame('{"error":"invalid"}', $record['response']);
		self::assertNull($record['request']);
		self::assertNull($record['error_message'], 'The server answered, it is not a connection error');
	}

	public function testConnectionFailureIsLoggedAndRethrown(): void
	{
		$url = 'https://example.com/?token=hidden';
		try {
			$this->createClient([new ConnectException("cURL error 28: Timeout for $url", new Request('GET', $url))])->get($url);
			self::fail('The exception must reach the caller');
		} catch (ConnectException) {
		}

		$record = $this->fetchRecord();
		self::assertNull($record['http_status_code']);
		self::assertNull($record['response']);
		self::assertSame('cURL error 28: Timeout for https://example.com/?token=***', $record['error_message']);
	}

	public function testEveryRedirectIsLogged(): void
	{
		$this->createClient([new Response(302, ['Location' => 'https://example.com/b']), new Response(200, [], 'ok')])->get('https://example.com/a');

		self::assertSame(['GET https://example.com/a', 'GET https://example.com/b'], array_column($this->fetchRecords(), 'endpoint_url'));
	}

	public function testFormIsMaskedByKeys(): void
	{
		$this->createClient([new Response()])->post('https://example.com', ['form_params' => ['name' => 'tea', 'api_token' => 'hidden']]);

		self::assertSame('name=tea&api_token=***', $this->fetchRecord()['request']);
	}

	public function testBinaryLargeAndStreamedBodiesAreOnlyDescribed(): void
	{
		$client = $this->createClient([
			new Response(200, ['Content-Type' => 'image/png'], 'png'),
			new Response(200, [], "\xff\xfe"),
			new Response(200, ['Content-Type' => 'application/json'], '"' . str_repeat('a', 1024 * 1024) . '"'),
			new Response(200, ['Content-Type' => 'text/plain'], new NoSeekStream(Utils::streamFor('streamed'))),
		]);
		for ($i = 0; $i < 4; $i++) {
			$response = $client->get('https://example.com');
		}

		self::assertSame('streamed', $response->getBody()->getContents(), 'The stream is left to the caller');
		self::assertSame(
			['[image/png, 3 B]', '[unknown content type, 2 B]', '[application/json, 1048578 B]', '[text/plain, 8 B]'],
			array_column($this->fetchRecords(), 'response'),
		);
	}

	public function testFailureToWriteDoesNotBreakTheCall(): void
	{
		$this->connection->executeStatement('DROP TABLE api_log');

		self::assertSame(200, $this->createClient([new Response()])->get('https://example.com')->getStatusCode());
	}

	public function testHandlerStackKeepsDefaultMiddlewares(): void
	{
		$stack = $this->createLogger()->createHandlerStack('partner');
		$stack->setHandler(new MockHandler([new Response(500, [], 'down')]));

		try {
			new Client(['handler' => $stack])->get('https://example.com');
			self::fail('http_errors must still throw');
		} catch (\GuzzleHttp\Exception\ServerException) {
		}

		self::assertSame(500, $this->fetchRecord()['http_status_code']);
	}

	/** @param list<Response|ConnectException> $queue */
	private function createClient(array $queue): Client
	{
		$stack = HandlerStack::create(new MockHandler($queue));
		$stack->push($this->createLogger()->createMiddleware('partner', 'test', 7, ['document_id' => 15]));

		return new Client(['handler' => $stack]);
	}
}
