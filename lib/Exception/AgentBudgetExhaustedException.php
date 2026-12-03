<?php

declare(strict_types=1);

namespace OCA\EducAI\Exception;

use RuntimeException;

/** An agent run that stopped at one of its limits before it produced an answer. */
final class AgentBudgetExhaustedException extends RuntimeException {
	public function __construct(
		private string $reason,
	) {
		parent::__construct('Agent execution terminated: ' . $reason);
	}

	/** The terminal reason of the run, for example max_turns or wall_clock. */
	public function getReason(): string {
		return $this->reason;
	}
}
