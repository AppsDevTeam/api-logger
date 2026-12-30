<?php

declare(strict_types=1);

namespace ADT\ApiLogger\Entities;

use ADT\DoctrineAnonymization\AnonymizationType;
use ADT\DoctrineAnonymization\Attributes\Anonymize;
use ADT\DoctrineAnonymization\Attributes\Description;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A call to a third-party API, where the application is the client - the opposite of a request log.
 *
 * `type` is not here: every application has its own list of APIs and wants it typed by its own enum.
 *
 * References are plain numbers without foreign keys: a log must not block deleting what it describes,
 * and it may be moved to a storage where the target table does not exist.
 *
 * Doctrine reads #[Index] only from the entity class; TraitIndexListener from adt/doctrine-components
 * adds these to the entity (see README).
 */
#[ORM\Index(fields: ['createdAt'])]
#[ORM\Index(fields: ['accountId'])]
trait ApiLogTrait
{
	#[ORM\Column]
	protected DateTimeImmutable $createdAt;

	#[ORM\Column(nullable: true)]
	protected ?int $accountId = null;

	/** production vs. a test environment of the other side - the record cannot be read without it */
	#[ORM\Column(nullable: true)]
	protected ?string $environment = null;

	#[ORM\Column(type: Types::TEXT, nullable: true)]
	#[Anonymize(AnonymizationType::FREE_TEXT)]
	#[Description('Called URL; its query string may carry personal data or tokens.')]
	protected ?string $endpointUrl = null;

	#[ORM\Column(type: Types::TEXT, nullable: true)]
	#[Anonymize(AnonymizationType::FREE_TEXT)]
	#[Description('Raw request body of the API call.')]
	protected ?string $request = null;

	#[ORM\Column(type: Types::TEXT, nullable: true)]
	#[Anonymize(AnonymizationType::FREE_TEXT)]
	#[Description('Raw response body of the API call.')]
	protected ?string $response = null;

	#[ORM\Column(nullable: true)]
	protected ?int $httpStatusCode = null;

	/** connection error (timeout, DNS), filled only when the other side did not answer */
	#[ORM\Column(type: Types::TEXT, nullable: true)]
	#[Anonymize(AnonymizationType::FREE_TEXT)]
	#[Description('Error message of a failed API call; may quote request data.')]
	protected ?string $errorMessage = null;

	#[ORM\Column(nullable: true)]
	protected ?int $durationMs = null;

	public function getCreatedAt(): DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function setCreatedAt(DateTimeImmutable $createdAt): static
	{
		$this->createdAt = $createdAt;
		return $this;
	}

	public function getAccountId(): ?int
	{
		return $this->accountId;
	}

	public function setAccountId(?int $accountId): static
	{
		$this->accountId = $accountId;
		return $this;
	}

	public function getEnvironment(): ?string
	{
		return $this->environment;
	}

	public function setEnvironment(?string $environment): static
	{
		$this->environment = $environment;
		return $this;
	}

	public function getEndpointUrl(): ?string
	{
		return $this->endpointUrl;
	}

	public function setEndpointUrl(?string $endpointUrl): static
	{
		$this->endpointUrl = $endpointUrl;
		return $this;
	}

	public function getRequest(): ?string
	{
		return $this->request;
	}

	public function setRequest(?string $request): static
	{
		$this->request = $request;
		return $this;
	}

	public function getResponse(): ?string
	{
		return $this->response;
	}

	public function setResponse(?string $response): static
	{
		$this->response = $response;
		return $this;
	}

	public function getHttpStatusCode(): ?int
	{
		return $this->httpStatusCode;
	}

	public function setHttpStatusCode(?int $httpStatusCode): static
	{
		$this->httpStatusCode = $httpStatusCode;
		return $this;
	}

	public function getErrorMessage(): ?string
	{
		return $this->errorMessage;
	}

	public function setErrorMessage(?string $errorMessage): static
	{
		$this->errorMessage = $errorMessage;
		return $this;
	}

	public function getDurationMs(): ?int
	{
		return $this->durationMs;
	}

	public function setDurationMs(?int $durationMs): static
	{
		$this->durationMs = $durationMs;
		return $this;
	}
}
