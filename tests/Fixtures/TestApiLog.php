<?php

declare(strict_types=1);

namespace ADT\ApiLogger\Tests\Fixtures;

use ADT\ApiLogger\Entities\ApiLog;
use ADT\ApiLogger\Entities\ApiLogTrait;
use ADT\DoctrineComponents\Entities\Traits\Identifier;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'api_log')]
class TestApiLog implements ApiLog
{
	use Identifier;
	use ApiLogTrait;

	#[ORM\Column(enumType: TestApiType::class)]
	protected TestApiType $type;

	#[ORM\Column(nullable: true)]
	protected ?int $documentId = null;
}
