<?php

declare(strict_types=1);

namespace OCA\EducAI\Service;

/**
 * Puts the stored chunks of a room document back together as the text they were cut from.
 *
 * Chunks are cut at a fixed step and overlap their neighbour (RoomDocumentIngestionService::chunkText()).
 * Newer chunks record where they start. Older ones are joined with the chunk settings of today unless the
 * chunks contradict them; then the largest overlap all neighbouring chunks agree on is the one they were cut
 * with. An overlap of zero cannot be checked that way: after a change from an overlap to none at the same
 * chunk size, a document indexed before keeps its repeated passages until it is uploaded again.
 */
final class RoomDocumentTextAssembler {
	/**
	 * @param array<int,array{index:int,text:string,offset:?int}> $chunks
	 * @param int $chunkSize Chunk size of the current settings, in characters
	 * @param int $chunkOverlap Chunk overlap of the current settings, in characters
	 */
	public static function assemble(array $chunks, int $chunkSize, int $chunkOverlap): string {
		usort($chunks, static fn (array $a, array $b): int => $a['index'] <=> $b['index']);
		$texts = array_map(static fn (array $chunk): string => $chunk['text'], $chunks);
		$count = count($texts);
		if ($count === 0) {
			return '';
		}
		if ($count === 1) {
			return $texts[0];
		}

		$offsets = array_map(static fn (array $chunk): ?int => $chunk['offset'], $chunks);
		if (!in_array(null, $offsets, true)) {
			$text = self::joinAtOffsets($texts, $offsets);
			if ($text !== null) {
				return $text;
			}
		}

		foreach ($chunks as $position => $chunk) {
			if ($chunk['index'] !== $position) {
				// A missing chunk leaves the positions of the later ones unknown. Keep every character.
				return implode('', $texts);
			}
		}

		$firstLength = mb_strlen($texts[0], 'UTF-8');
		if ($firstLength <= $chunkSize) {
			$text = self::joinAtStep($texts, RoomDocumentIngestionService::chunkStep($chunkSize, $chunkOverlap));
			if ($text !== null) {
				return $text;
			}
		}

		// The settings changed since this document was indexed. A wrong step only fits where the text
		// repeats itself, so the largest overlap that fits every pair of neighbours is the one that was used.
		$boundaries = self::characterBoundaries($texts[0]);
		for ($step = 1; $step < $firstLength; $step++) {
			if (!self::overlapFits(substr($texts[0], $boundaries[$step]), $texts[1])) {
				continue;
			}
			$text = self::joinAtStep($texts, $step);
			if ($text !== null) {
				return $text;
			}
		}

		return implode('', $texts);
	}

	/**
	 * @param array<int,string> $texts
	 * @param array<int,int> $offsets
	 */
	private static function joinAtOffsets(array $texts, array $offsets): ?string {
		$text = '';
		$length = 0;
		foreach ($texts as $position => $chunk) {
			$skip = $length - $offsets[$position];
			if ($skip < 0) {
				return null;
			}
			$chunkLength = mb_strlen($chunk, 'UTF-8');
			if ($skip >= $chunkLength) {
				continue;
			}
			$text .= $skip === 0 ? $chunk : mb_substr($chunk, $skip, null, 'UTF-8');
			$length += $chunkLength - $skip;
		}

		return $text;
	}

	/**
	 * The text, if every chunk starts $step characters after its predecessor and repeats its tail.
	 *
	 * @param array<int,string> $texts
	 */
	private static function joinAtStep(array $texts, int $step): ?string {
		$text = $texts[0];
		$count = count($texts);
		for ($position = 1; $position < $count; $position++) {
			$previous = $texts[$position - 1];
			if (mb_strlen($previous, 'UTF-8') < $step) {
				return null;
			}
			$tail = mb_substr($previous, $step, null, 'UTF-8');
			$chunk = $texts[$position];
			if (!self::overlapFits($tail, $chunk)) {
				return null;
			}
			if (strlen($chunk) > strlen($tail)) {
				$text .= substr($chunk, strlen($tail));
			}
		}

		return $text;
	}

	/** Whether $chunk continues a predecessor that ends with $tail: one of the two starts with the other. */
	private static function overlapFits(string $tail, string $chunk): bool {
		return strlen($tail) <= strlen($chunk) ? str_starts_with($chunk, $tail) : str_starts_with($tail, $chunk);
	}

	/**
	 * Byte position of every character of a UTF-8 string, and of its end.
	 *
	 * @return array<int,int>
	 */
	private static function characterBoundaries(string $text): array {
		$boundaries = [];
		$position = 0;
		foreach (mb_str_split($text, 1, 'UTF-8') as $character) {
			$boundaries[] = $position;
			$position += strlen($character);
		}
		$boundaries[] = $position;

		return $boundaries;
	}
}
