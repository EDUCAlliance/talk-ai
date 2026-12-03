<?php

declare(strict_types=1);

namespace OCA\EducAI\Tests\Unit\Service;

use OCA\EducAI\Service\RoomDocumentIngestionService;
use OCA\EducAI\Service\RoomDocumentTextAssembler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RoomDocumentTextAssemblerTest extends TestCase {
	#[DataProvider('documents')]
	public function testRecordedOffsetsRebuildTheTextExactly(string $text, int $size, int $overlap): void {
		$chunks = $this->chunks($text, $size, $overlap, true);

		$this->assertSame($text, RoomDocumentTextAssembler::assemble($chunks, 4000, 17), 'Recorded offsets do not depend on the settings');
	}

	#[DataProvider('documents')]
	public function testOlderChunksAreJoinedAtTheStepOfTheSettings(string $text, int $size, int $overlap): void {
		$chunks = $this->chunks($text, $size, $overlap, false);

		$this->assertSame($text, RoomDocumentTextAssembler::assemble($chunks, $size, $overlap));
	}

	#[DataProvider('documents')]
	public function testOlderChunksAreJoinedCorrectlyAfterTheSettingsChanged(string $text, int $size, int $overlap): void {
		$chunks = $this->chunks($text, $size, $overlap, false);

		// Larger or smaller chunks, or another overlap at the same size.
		foreach ([[$size + 250, $overlap], [$size + 250, 0], [$size - 60, $overlap], [$size, $overlap + 20], [$size, 1]] as [$otherSize, $otherOverlap]) {
			if ($otherOverlap === $overlap && $otherSize === $size) {
				continue;
			}
			$this->assertSame($text, RoomDocumentTextAssembler::assemble($chunks, $otherSize, $otherOverlap), "settings $otherSize/$otherOverlap");
		}
	}

	/** @return array<string,array{string,int,int}> */
	public static function documents(): array {
		$words = implode(' ', array_map(static fn (int $i): string => 'Wort' . $i . ($i % 7 === 0 ? ".\n" : ''), range(1, 900)));
		$html = str_repeat("    <li class=\"tab-panel__list-item\">Größe: 16 px — „Zitat“ 🐈</li>\n", 40)
			. "<section id=\"panel\">\n" . $words . "\n</section>\n";
		return [
			'default settings' => [$words, 750, 50],
			'markup with indentation and multibyte characters' => [$html, 750, 50],
			'large overlap' => [$words, 300, 250],
			'no overlap' => [$words, 500, 0],
			'short last chunk inside the overlap' => [mb_substr($words, 0, 740), 750, 50],
			'two chunks' => [mb_substr($words, 0, 900), 750, 50],
			'single chunk' => [mb_substr($words, 0, 200), 750, 50],
			'emoji at every chunk border' => [str_repeat('ä🐈', 1500) . $words, 101, 13],
		];
	}

	public function testChunksAreOrderedByTheirIndex(): void {
		$text = self::documents()['default settings'][0];
		$chunks = $this->chunks($text, 750, 50, false);
		shuffle($chunks);

		$this->assertSame($text, RoomDocumentTextAssembler::assemble($chunks, 750, 50));
	}

	public function testRepeatedTextKeepsItsLengthAtTheConfiguredStep(): void {
		$text = str_repeat("0,0,0,0,0\n", 500);

		$this->assertSame($text, RoomDocumentTextAssembler::assemble($this->chunks($text, 750, 50, false), 750, 50));
	}

	public function testAMissingChunkLosesNoStoredCharacter(): void {
		$text = self::documents()['default settings'][0];
		$chunks = $this->chunks($text, 750, 50, false);
		unset($chunks[2]);

		$assembled = RoomDocumentTextAssembler::assemble(array_values($chunks), 750, 50);

		$this->assertSame(implode('', array_column($chunks, 'text')), $assembled);
	}

	public function testOffsetsThatLeaveAGapFallBackToTheOverlaps(): void {
		$text = self::documents()['default settings'][0];
		$chunks = $this->chunks($text, 750, 50, true);
		$chunks[3]['offset'] += 5000;

		$this->assertSame($text, RoomDocumentTextAssembler::assemble($chunks, 750, 50));
	}

	public function testNoChunksGiveAnEmptyText(): void {
		$this->assertSame('', RoomDocumentTextAssembler::assemble([], 750, 50));
	}

	/**
	 * The chunks RoomDocumentIngestionService stores for a text.
	 *
	 * @return array<int,array{index:int,text:string,offset:?int}>
	 */
	private function chunks(string $text, int $size, int $overlap, bool $withOffsets): array {
		$service = (new \ReflectionClass(RoomDocumentIngestionService::class))->newInstanceWithoutConstructor();
		$texts = (new \ReflectionMethod($service, 'chunkText'))->invoke($service, $text, $size, $overlap);
		$step = RoomDocumentIngestionService::chunkStep($size, $overlap);
		$chunks = [];
		foreach ($texts as $index => $chunk) {
			$chunks[] = ['index' => $index, 'text' => $chunk, 'offset' => $withOffsets ? $index * $step : null];
		}

		return $chunks;
	}
}
