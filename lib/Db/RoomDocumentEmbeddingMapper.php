<?php

declare(strict_types=1);

namespace OCA\EducAI\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<RoomDocumentEmbedding>
 */
class RoomDocumentEmbeddingMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, RoomDocumentTables::resolveEmbeddingsTable($db), RoomDocumentEmbedding::class);
	}

	/**
	 * @return array<int,RoomDocumentEmbedding>
	 */
	public function findBySource(int $sourceId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('source_id', $qb->createNamedParameter($sourceId, IQueryBuilder::PARAM_INT)));

		return $this->findEntities($qb);
	}

	/**
	 * The text of every chunk of a source in reading order, without loading the vectors.
	 *
	 * `offset` is the position of the chunk in the document, for chunks that recorded it.
	 *
	 * @return array<int,array{index:int,text:string,offset:?int}>
	 */
	public function findChunkTextsBySource(int $sourceId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('chunk_id', 'chunk_text', 'metadata')
			->from($this->getTableName())
			->where($qb->expr()->eq('source_id', $qb->createNamedParameter($sourceId, IQueryBuilder::PARAM_INT)));

		$result = $qb->executeQuery();
		$chunks = [];
		while (($row = $result->fetch()) !== false) {
			$metadata = json_decode((string)($row['metadata'] ?? ''), true);
			$metadata = is_array($metadata) ? $metadata : [];
			$chunkId = (string)($row['chunk_id'] ?? '');
			$separator = strrpos($chunkId, ':');
			$suffix = $separator === false ? '' : substr($chunkId, $separator + 1);
			if (ctype_digit($suffix)) {
				$index = (int)$suffix;
			} elseif (is_int($metadata['chunk_index'] ?? null) && $metadata['chunk_index'] >= 0) {
				$index = $metadata['chunk_index'];
			} else {
				continue;
			}
			$chunks[] = [
				'index' => $index,
				'text' => (string)($row['chunk_text'] ?? ''),
				'offset' => is_int($metadata['chunk_offset'] ?? null) && $metadata['chunk_offset'] >= 0 ? $metadata['chunk_offset'] : null,
			];
		}
		$result->closeCursor();
		usort($chunks, static fn (array $a, array $b): int => $a['index'] <=> $b['index']);

		return $chunks;
	}

	/**
	 * @return array<int,RoomDocumentEmbedding>
	 */
	public function findByBotRoomAndModel(int $botId, string $roomToken, string $embeddingModel): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('bot_id', $qb->createNamedParameter($botId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('room_token', $qb->createNamedParameter($roomToken, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('embedding_model', $qb->createNamedParameter($embeddingModel, IQueryBuilder::PARAM_STR)));

		return $this->findEntities($qb);
	}

	public function countByBotAndRoom(int $botId, string $roomToken): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->createFunction('COUNT(*)'))
			->from($this->getTableName())
			->where($qb->expr()->eq('bot_id', $qb->createNamedParameter($botId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('room_token', $qb->createNamedParameter($roomToken, IQueryBuilder::PARAM_STR)));

		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();

		return $count;
	}

	public function deleteBySource(int $sourceId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('source_id', $qb->createNamedParameter($sourceId, IQueryBuilder::PARAM_INT)));

		$qb->executeStatement();
	}

	public function deleteByBot(int $botId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('bot_id', $qb->createNamedParameter($botId, IQueryBuilder::PARAM_INT)));

		$qb->executeStatement();
	}

	public function deleteByBotAndRoom(int $botId, string $roomToken): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('bot_id', $qb->createNamedParameter($botId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('room_token', $qb->createNamedParameter($roomToken, IQueryBuilder::PARAM_STR)));

		$qb->executeStatement();
	}
}
