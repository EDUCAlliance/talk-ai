<?php

declare(strict_types=1);

namespace OCA\EducAI\Tests\Unit\Db;

use OCA\EducAI\Db\RoomDocumentEmbeddingMapper;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

class RoomDocumentEmbeddingMapperTest extends TestCase {
	public function testChunkTextsOfASourceComeInReadingOrderWithoutTheirVectors(): void {
		$rows = [
			['chunk_id' => '11:10', 'chunk_text' => 'ten', 'metadata' => '{"chunk_index":10,"chunk_offset":7000}'],
			['chunk_id' => '11:2', 'chunk_text' => 'two', 'metadata' => '{"chunk_index":2}'],
			['chunk_id' => '11:0', 'chunk_text' => ' zero ', 'metadata' => null],
			['chunk_id' => 'legacy', 'chunk_text' => 'one', 'metadata' => '{"chunk_index":1,"chunk_offset":-5}'],
			['chunk_id' => 'unknown', 'chunk_text' => 'lost', 'metadata' => 'not json'],
		];
		$queryBuilder = new class($rows) {
			/** @var array<int,string> */
			public array $columns = [];
			/** @var array<int,mixed> */
			public array $conditions = [];
			public bool $closed = false;

			/** @param array<int,array<string,?string>> $rows */
			public function __construct(
				private array $rows,
			) {
			}

			public function select(string ...$columns): self {
				$this->columns = $columns;
				return $this;
			}

			public function from(string $table): self {
				return $this;
			}

			public function where(mixed $expression): self {
				$this->conditions[] = $expression;
				return $this;
			}

			public function expr(): object {
				return new class {
					public function eq(string $column, mixed $value): array {
						return [$column, $value];
					}
				};
			}

			public function createNamedParameter(mixed $value, int $type): mixed {
				return $value;
			}

			public function executeQuery(): object {
				return new class($this->rows, $this) {
					/** @param array<int,array<string,?string>> $rows */
					public function __construct(
						private array $rows,
						private object $queryBuilder,
					) {
					}

					public function fetch(): array|false {
						return array_shift($this->rows) ?? false;
					}

					public function closeCursor(): void {
						$this->queryBuilder->closed = true;
					}
				};
			}
		};
		$db = new class($queryBuilder) implements IDBConnection {
			public function __construct(
				private object $queryBuilder,
			) {
			}

			public function getQueryBuilder(): object {
				return $this->queryBuilder;
			}

			public function tableExists(string $table): bool {
				return true;
			}
		};

		$chunks = (new RoomDocumentEmbeddingMapper($db))->findChunkTextsBySource(11);

		$this->assertSame(['chunk_id', 'chunk_text', 'metadata'], $queryBuilder->columns, 'The vectors stay in the database');
		$this->assertSame([['source_id', 11]], $queryBuilder->conditions);
		$this->assertTrue($queryBuilder->closed);
		$this->assertSame([
			['index' => 0, 'text' => ' zero ', 'offset' => null],
			['index' => 1, 'text' => 'one', 'offset' => null],
			['index' => 2, 'text' => 'two', 'offset' => null],
			['index' => 10, 'text' => 'ten', 'offset' => 7000],
		], $chunks);
	}
}
