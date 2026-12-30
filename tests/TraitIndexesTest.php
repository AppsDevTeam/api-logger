<?php

declare(strict_types=1);

namespace ADT\ApiLogger\Tests;

final class TraitIndexesTest extends TestCase
{
	public function testIndexesOfTheTraitReachTheSchema(): void
	{
		$columns = [];
		foreach (self::createSchema()->getTable('api_log')->getIndexes() as $index) {
			if (!$index->isPrimary()) {
				$columns[] = $index->getColumns();
			}
		}

		self::assertSame([['created_at'], ['account_id']], $columns);
	}
}
