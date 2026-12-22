<?php

declare(strict_types=1);

namespace App\DTO;

use App\Entity\Task;

/**
 * Result DTO for task status changes, particularly for recurring tasks.
 */
final class TaskStatusResult
{
    /**
     * @param array<string, mixed> $previousState What an undo needs
     */
    public function __construct(
        public readonly Task $task,
        public readonly ?Task $nextTask = null,
        public readonly ?string $undoToken = null,
        public readonly array $previousState = [],
    ) {
    }

    /**
     * Check if a next task was created (for recurring tasks).
     */
    public function hasNextTask(): bool
    {
        return $this->nextTask !== null;
    }

    /**
     * Converts the result to an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = TaskResponse::fromTask($this->task, $this->undoToken)->toArray();

        if ($this->nextTask !== null) {
            $data['nextTask'] = TaskResponse::fromTask($this->nextTask)->toArray();
        }

        if (isset($this->previousState['_removedNextTask'])) {
            $data['removedNextTaskId'] = $this->previousState['_removedNextTask']['id'];
        }

        return $data;
    }
}
