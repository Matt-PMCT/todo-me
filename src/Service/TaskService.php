<?php

declare(strict_types=1);

namespace App\Service;

use App\DTO\CreateTaskRequest;
use App\DTO\NaturalLanguageTaskRequest;
use App\DTO\TaskCreationResult;
use App\DTO\TaskStatusResult;
use App\DTO\UpdateTaskRequest;
use App\Entity\Project;
use App\Entity\Tag;
use App\Entity\Task;
use App\Entity\User;
use App\Exception\EntityNotFoundException;
use App\Exception\ForbiddenException;
use App\Exception\InvalidRecurrenceException;
use App\Exception\ValidationException;
use App\Interface\ActivityLogServiceInterface;
use App\Interface\OwnershipCheckerInterface;
use App\Interface\SyncServiceInterface;
use App\Interface\TaskStateServiceInterface;
use App\Interface\TaskUndoServiceInterface;
use App\Repository\ProjectRepository;
use App\Repository\TagRepository;
use App\Repository\TaskRepository;
use App\Service\Parser\NaturalLanguageParserService;
use App\Service\Recurrence\NextDateCalculator;
use App\Service\Recurrence\RecurrenceRuleParser;
use App\ValueObject\RecurrenceRule;
use App\ValueObject\UndoToken;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Service for task-related operations.
 *
 * Handles core CRUD operations for tasks. Undo operations are delegated to
 * TaskUndoService, and state serialization is handled by TaskStateService.
 */
final class TaskService
{
    public function __construct(
        private readonly TaskRepository $taskRepository,
        private readonly ProjectRepository $projectRepository,
        private readonly TagRepository $tagRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidationHelper $validationHelper,
        private readonly OwnershipCheckerInterface $ownershipChecker,
        private readonly NaturalLanguageParserService $naturalLanguageParser,
        private readonly TaskStateServiceInterface $taskStateService,
        private readonly TaskUndoServiceInterface $taskUndoService,
        private readonly RecurrenceRuleParser $recurrenceRuleParser,
        private readonly NextDateCalculator $nextDateCalculator,
        private readonly ActivityLogServiceInterface $activityLogService,
        private readonly SyncServiceInterface $syncService,
        private readonly RequestStack $requestStack,
    ) {
    }

    private function getOriginTabId(): ?string
    {
        $tabId = $this->requestStack->getCurrentRequest()?->headers->get('X-Tab-Id');
        if ($tabId !== null && strlen($tabId) > 64) {
            $tabId = substr($tabId, 0, 64);
        }

        return $tabId;
    }

    /**
     * Creates a new task.
     *
     * @param User              $user The task owner
     * @param CreateTaskRequest $dto  The task creation data
     *
     * @return Task The created task
     *
     * @throws ValidationException     If validation fails
     * @throws EntityNotFoundException If project or tags are not found
     * @throws ForbiddenException      If user doesn't own the project
     */
    public function create(User $user, CreateTaskRequest $dto): Task
    {
        // Validate the DTO
        $this->validationHelper->validate($dto);

        // Validate status and priority
        $this->validationHelper->validateTaskStatus($dto->status);
        $this->validationHelper->validateTaskPriority($dto->priority);

        // Create the task
        $task = new Task();
        $task->setOwner($user);
        $task->setTitle($dto->title);
        $task->setDescription($dto->description);
        $task->setStatus($dto->status);
        $task->setPriority($dto->priority);

        // Handle due date
        if ($dto->dueDate !== null) {
            $dueDate = $this->parseDueDate($dto->dueDate);
            $task->setDueDate($dueDate);
        }

        // Handle due time
        if ($dto->dueTime !== null) {
            $dueTime = $this->parseDueTime($dto->dueTime);
            $task->setDueTime($dueTime);
        }

        // Handle project association
        $project = null;
        if ($dto->projectId !== null) {
            $project = $this->findOwnedProject($dto->projectId);
            $task->setProject($project);
        }

        // Handle parent task association (subtasks)
        if ($dto->parentTaskId !== null) {
            $parentTask = $this->taskRepository->find($dto->parentTaskId);

            if ($parentTask === null) {
                throw EntityNotFoundException::task($dto->parentTaskId);
            }

            // Verify ownership
            if (!$this->ownershipChecker->isOwner($parentTask, $user)) {
                throw ForbiddenException::notOwner('Task');
            }

            // Prevent deep nesting (max 1 level)
            if ($parentTask->getParentTask() !== null) {
                throw ValidationException::forField('parentTaskId', 'Cannot create subtasks of subtasks (max 1 level of nesting)');
            }

            $task->setParentTask($parentTask);

            // Inherit parent's project if subtask has no explicit project
            if ($project === null && $parentTask->getProject() !== null) {
                $task->setProject($parentTask->getProject());
                $project = $parentTask->getProject();
            }
        }

        // Set position to max + 1
        $maxPosition = $this->taskRepository->getMaxPosition($user, $project);
        $task->setPosition($maxPosition + 1);

        // Handle tags
        foreach ($this->findOwnedTags($user, $dto->tagIds ?? []) as $tag) {
            $task->addTag($tag);
        }

        // Handle recurrence
        if ($dto->isRecurring && $dto->recurrenceRule !== null) {
            $this->applyRecurrence($task, $this->parseRecurrence($dto->recurrenceRule, $user));
        }

        $this->entityManager->persist($task);

        // Log the task creation
        $this->activityLogService->logTaskCreated($task);

        $this->entityManager->flush();

        $this->syncService->recordChange($user, 'task', 'created', $task->getId(), $this->getOriginTabId());

        return $task;
    }

    /**
     * Creates a task from natural language input.
     *
     * @param User                       $user The task owner
     * @param NaturalLanguageTaskRequest $dto  The natural language input
     *
     * @return TaskCreationResult The created task with parse result
     *
     * @throws ValidationException If the title is empty after parsing
     */
    public function createFromNaturalLanguage(User $user, NaturalLanguageTaskRequest $dto): TaskCreationResult
    {
        // Parse input using NaturalLanguageParserService
        $parseResult = $this->naturalLanguageParser
            ->configure($user)
            ->parse($dto->inputText, $user);

        // Validate that we have a title
        if (trim($parseResult->title) === '') {
            throw ValidationException::forField('input_text', 'Task title cannot be empty');
        }

        // Create task using parsed data
        $task = new Task();
        $task->setOwner($user);
        $task->setTitle($parseResult->title);

        if ($parseResult->dueDate !== null) {
            $task->setDueDate($parseResult->dueDate);
        }

        if ($parseResult->dueTime !== null) {
            $task->setDueTime(new \DateTimeImmutable($parseResult->dueTime));
        }

        // Handle project (only if found and owned by user)
        $project = null;
        if ($parseResult->project !== null) {
            if ($this->ownershipChecker->isOwner($parseResult->project, $user)) {
                $project = $parseResult->project;
                $task->setProject($project);
            }
        }

        // Handle tags (all tags from parse result are already owned by user)
        foreach ($parseResult->tags as $tag) {
            $task->addTag($tag);
        }

        // Handle priority
        if ($parseResult->priority !== null) {
            $task->setPriority($parseResult->priority);
        } else {
            $task->setPriority(Task::PRIORITY_DEFAULT);
        }

        // Handle recurrence
        if ($dto->isRecurring && $dto->recurrenceRule !== null) {
            $this->applyRecurrence($task, $this->parseRecurrence($dto->recurrenceRule, $user));
        }

        // Set position
        $maxPosition = $this->taskRepository->getMaxPosition($user, $project);
        $task->setPosition($maxPosition + 1);

        $this->entityManager->persist($task);

        // Log the task creation
        $this->activityLogService->logTaskCreated($task);

        $this->entityManager->flush();

        $this->syncService->recordChange($user, 'task', 'created', $task->getId(), $this->getOriginTabId());

        return new TaskCreationResult(
            task: $task,
            parseResult: $parseResult,
            undoToken: null, // No undo for creates
        );
    }

    /**
     * Reschedule a task using natural language or ISO date.
     *
     * @param Task   $task      The task to reschedule
     * @param string $dateInput The date input (natural language or ISO format)
     * @param User   $user      The user context for date parsing
     *
     * @return array{task: Task, undoToken: string|null}
     *
     * @throws ValidationException If the date cannot be parsed
     */
    public function reschedule(Task $task, string $dateInput, User $user): array
    {
        // Store previous state for undo
        $previousState = $this->taskStateService->serializeTaskState($task);

        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $dateInput) === 1) {
            $date = $this->parseDueDate($dateInput);
        } else {
            $this->naturalLanguageParser->configure($user);
            $parseResult = $this->naturalLanguageParser->parse($dateInput, $user);

            if ($parseResult->dueDate !== null) {
                $date = $parseResult->dueDate;
            } else {
                throw ValidationException::forField('due_date', 'Could not parse date: '.$dateInput);
            }
        }

        $task->setDueDate($date);
        $this->entityManager->flush();

        $this->syncService->recordChange($user, 'task', 'updated', $task->getId(), $this->getOriginTabId());

        // Create undo token
        $undoToken = $this->taskUndoService->createUpdateUndoToken($task, $previousState);

        return [
            'task' => $task,
            'undoToken' => $undoToken,
        ];
    }

    /**
     * Updates an existing task.
     *
     * @param Task              $task The task to update
     * @param UpdateTaskRequest $dto  The update data
     *
     * @return array{task: Task, undoToken: string|null}
     *
     * @throws ValidationException     If validation fails
     * @throws EntityNotFoundException If project or tags are not found
     * @throws ForbiddenException      If user doesn't own the project
     */
    public function update(Task $task, UpdateTaskRequest $dto): array
    {
        // Validate the DTO
        $this->validationHelper->validate($dto);

        // Look up and check everything before changing the task: a later flush would save a half-applied update
        if ($dto->status !== null) {
            $this->validationHelper->validateTaskStatus($dto->status);
        }
        if ($dto->priority !== null) {
            $this->validationHelper->validateTaskPriority($dto->priority);
        }
        $dueDate = $dto->dueDate !== null ? $this->parseDueDate($dto->dueDate) : null;
        $dueTime = $dto->dueTime !== null ? $this->parseDueTime($dto->dueTime) : null;
        $project = $dto->projectId !== null ? $this->findOwnedProject($dto->projectId) : null;
        $tags = $dto->tagIds !== null ? $this->findOwnedTags($task->getOwner(), $dto->tagIds) : null;
        $recurrenceRule = $dto->recurrenceRule !== null && !$dto->clearRecurrence
            ? $this->parseRecurrence($dto->recurrenceRule, $task->getOwner())
            : null;

        // Store previous state for undo
        $previousState = $this->taskStateService->serializeTaskState($task);

        // Track changes for activity log
        $changes = [];
        $oldTitle = $task->getTitle();
        $oldDescription = $task->getDescription();
        $oldStatus = $task->getStatus();
        $oldPriority = $task->getPriority();
        $oldDueDate = $task->getDueDate()?->format('Y-m-d');
        $oldProjectId = $task->getProject()?->getId();

        // Update title
        if ($dto->title !== null) {
            $task->setTitle($dto->title);
        }

        // Update description
        if ($dto->description !== null) {
            $task->setDescription($dto->description);
        } elseif ($dto->clearDescription) {
            $task->setDescription(null);
        }

        // Update status
        if ($dto->status !== null) {
            $task->setStatus($dto->status);
        }

        // Update priority
        if ($dto->priority !== null) {
            $task->setPriority($dto->priority);
        }

        // Update due date
        if ($dueDate !== null) {
            $task->setDueDate($dueDate);
        } elseif ($dto->clearDueDate) {
            $task->setDueDate(null);
        }

        // Update due time
        if ($dueTime !== null) {
            $task->setDueTime($dueTime);
        } elseif ($dto->clearDueTime) {
            $task->setDueTime(null);
        }

        // Update project
        if ($project !== null) {
            $task->setProject($project);
        } elseif ($dto->clearProject) {
            $task->setProject(null);
        }

        // Cascade project changes to subtasks (only from parent tasks)
        if (($dto->projectId !== null || $dto->clearProject) && $task->getParentTask() === null) {
            foreach ($task->getSubtasks() as $subtask) {
                if ($subtask->getProject() !== $task->getProject()) {
                    $subtask->setProject($task->getProject());
                    $this->syncService->recordChange($task->getOwner(), 'task', 'updated', $subtask->getId(), $this->getOriginTabId());
                }
            }
        }

        // Update tags
        if ($tags !== null) {
            foreach ($task->getTags()->toArray() as $tag) {
                $task->removeTag($tag);
            }
            foreach ($tags as $tag) {
                $task->addTag($tag);
            }
        }

        // Update recurrence
        if ($dto->clearRecurrence) {
            $task->setIsRecurring(false);
            $task->setRecurrenceRule(null);
            $task->setRecurrenceType(null);
            $task->setRecurrenceEndDate(null);
        } elseif ($recurrenceRule !== null) {
            $this->applyRecurrence($task, $recurrenceRule);
        } elseif ($dto->isRecurring !== null) {
            $task->setIsRecurring($dto->isRecurring);
            if (!$dto->isRecurring) {
                $task->setRecurrenceRule(null);
                $task->setRecurrenceType(null);
                $task->setRecurrenceEndDate(null);
            }
        }

        // Build changes array for activity log
        if ($dto->title !== null && $task->getTitle() !== $oldTitle) {
            $changes['title'] = ['old' => $oldTitle, 'new' => $task->getTitle()];
        }
        if (($dto->description !== null || $dto->clearDescription) && $task->getDescription() !== $oldDescription) {
            $changes['description'] = ['old' => $oldDescription, 'new' => $task->getDescription()];
        }
        if ($dto->status !== null && $task->getStatus() !== $oldStatus) {
            $changes['status'] = ['old' => $oldStatus, 'new' => $task->getStatus()];
        }
        if ($dto->priority !== null && $task->getPriority() !== $oldPriority) {
            $changes['priority'] = ['old' => $oldPriority, 'new' => $task->getPriority()];
        }
        $newDueDate = $task->getDueDate()?->format('Y-m-d');
        if (($dto->dueDate !== null || $dto->clearDueDate) && $newDueDate !== $oldDueDate) {
            $changes['dueDate'] = ['old' => $oldDueDate, 'new' => $newDueDate];
        }
        $newProjectId = $task->getProject()?->getId();
        if (($dto->projectId !== null || $dto->clearProject) && $newProjectId !== $oldProjectId) {
            $changes['projectId'] = ['old' => $oldProjectId, 'new' => $newProjectId];
        }

        // Log the update if there were changes
        if (!empty($changes)) {
            $this->activityLogService->logTaskUpdated($task, $changes);
        }

        $this->entityManager->flush();

        $this->syncService->recordChange($task->getOwner(), 'task', 'updated', $task->getId(), $this->getOriginTabId());

        // Create undo token
        $undoToken = $this->taskUndoService->createUpdateUndoToken($task, $previousState);

        return [
            'task' => $task,
            'undoToken' => $undoToken,
        ];
    }

    /**
     * Deletes a task and returns an undo token.
     *
     * @param Task $task The task to delete
     *
     * @return UndoToken|null The undo token for restoring the task
     */
    public function delete(Task $task): ?UndoToken
    {
        // Capture info for activity log before deletion
        $owner = $task->getOwner();
        $taskId = $task->getId();
        $taskTitle = $task->getTitle();

        // Create undo token before deleting
        $undoToken = $this->taskUndoService->createDeleteUndoToken($task);

        // Log the deletion
        $this->activityLogService->logTaskDeleted($owner, $taskId, $taskTitle);

        // The database would delete subtasks and clear series links by itself, but Doctrine wouldn't
        // notice, and its stale copies would break later changes in the same batch
        $followerIds = $this->taskRepository->findIdsByOriginalTask($task);
        $deletedIds = [$taskId];
        foreach ($this->taskRepository->findSubtasksByParent($task) as $subtask) {
            $deletedIds[] = $subtask->getId();
            $followerIds = [...$followerIds, ...$this->taskRepository->findIdsByOriginalTask($subtask)];
            $this->entityManager->remove($subtask);
        }
        $this->entityManager->remove($task);
        $this->entityManager->flush();

        foreach (array_diff($followerIds, $deletedIds) as $followerId) {
            $follower = $this->entityManager->getUnitOfWork()->tryGetById($followerId, Task::class);
            if ($follower instanceof Task) {
                $this->entityManager->refresh($follower);
            }
        }

        foreach ($deletedIds as $deletedId) {
            $this->syncService->recordChange($owner, 'task', 'deleted', $deletedId, $this->getOriginTabId());
        }

        return $undoToken;
    }

    /**
     * Changes the status of a task.
     * For recurring tasks that are completed, creates the next instance.
     *
     * @param Task   $task      The task to update
     * @param string $newStatus The new status
     *
     * @return TaskStatusResult The result including the task, optional next task, and undo token
     */
    public function changeStatus(Task $task, string $newStatus): TaskStatusResult
    {
        // Validate status
        $this->validationHelper->validateTaskStatus($newStatus);

        // Store previous state for undo
        $previousState = $this->taskStateService->serializeStatusState($task);

        $previousStatus = $task->getStatus();

        // Update status
        $task->setStatus($newStatus);

        // Log completion or status change
        if ($newStatus === Task::STATUS_COMPLETED && $previousStatus !== Task::STATUS_COMPLETED) {
            $this->activityLogService->logTaskCompleted($task);
        } elseif ($newStatus !== $previousStatus) {
            $this->activityLogService->logTaskUpdated($task, [
                'status' => ['old' => $previousStatus, 'new' => $newStatus],
            ]);
        }

        $this->entityManager->flush();

        $this->syncService->recordChange($task->getOwner(), 'task', 'updated', $task->getId(), $this->getOriginTabId());

        // Handle recurring task completion
        $nextTask = null;
        if ($newStatus === Task::STATUS_COMPLETED
            && $previousStatus !== Task::STATUS_COMPLETED
            && $task->isRecurring()
        ) {
            $nextTask = $this->createNextRecurringInstance($task);

            // Store the generated next task ID for undo
            if ($nextTask !== null) {
                $previousState['_generatedNextTaskId'] = $nextTask->getId();
            }
        }

        // Create undo token
        $undoToken = $this->taskUndoService->createStatusChangeUndoToken($task, $previousState);

        return new TaskStatusResult($task, $nextTask, $undoToken);
    }

    /**
     * Completes a recurring task permanently (stops recurrence).
     *
     * @param Task $task The recurring task to complete forever
     *
     * @return TaskStatusResult The result with no next task
     */
    public function completeForever(Task $task): TaskStatusResult
    {
        if (!$task->isRecurring()) {
            throw InvalidRecurrenceException::taskNotRecurring();
        }

        // Store previous state for undo
        $previousState = $this->taskStateService->serializeTaskState($task);

        // Complete the task and disable recurrence
        $task->setStatus(Task::STATUS_COMPLETED);
        $task->setIsRecurring(false);

        $this->entityManager->flush();

        $this->syncService->recordChange($task->getOwner(), 'task', 'updated', $task->getId(), $this->getOriginTabId());

        // Create undo token
        $undoToken = $this->taskUndoService->createUpdateUndoToken($task, $previousState);

        return new TaskStatusResult($task, null, $undoToken);
    }

    /**
     * Creates the next instance of a recurring task.
     *
     * @param Task $completedTask The task that was just completed
     *
     * @return Task|null The next instance, or null if recurrence has ended
     */
    public function createNextRecurringInstance(Task $completedTask): ?Task
    {
        if (!$completedTask->isRecurring() || $completedTask->getRecurrenceRule() === null) {
            return null;
        }

        // Parse the recurrence rule
        $timezone = $completedTask->getOwner()?->getTimezone() ?? 'UTC';
        $rule = $this->recurrenceRuleParser->parse($completedTask->getRecurrenceRule(), $timezone);

        // Determine the reference date based on recurrence type
        // Issue #125: "completed on" is a date in the owner's timezone
        $completedAt = ($completedTask->getCompletedAt() ?? new \DateTimeImmutable())->setTimezone(new \DateTimeZone($timezone));
        $referenceDate = $rule->isRelative()
            ? $completedAt
            : $completedTask->getDueDate() ?? $completedAt;

        // Calculate next date
        $nextDueDate = $this->nextDateCalculator->calculate($rule, $referenceDate);

        // Use the stored end date: parsing "until March 1" again after March 1 would give next year
        if (!$this->nextDateCalculator->shouldCreateNextInstance($completedTask->getRecurrenceEndDate(), $nextDueDate)) {
            return null;
        }

        // Create the next instance
        $nextTask = new Task();
        $nextTask->setOwner($completedTask->getOwner());
        $nextTask->setTitle($completedTask->getTitle());
        $nextTask->setDescription($completedTask->getDescription());
        $nextTask->setStatus(Task::STATUS_PENDING);
        $nextTask->setPriority($completedTask->getPriority());
        $nextTask->setDueDate($nextDueDate->setTime(0, 0, 0));
        $nextTask->setDueTime($completedTask->getDueTime());
        $nextTask->setProject($completedTask->getProject());

        // Copy tags
        foreach ($completedTask->getTags() as $tag) {
            $nextTask->addTag($tag);
        }

        // Copy recurrence settings
        $nextTask->setIsRecurring(true);
        $nextTask->setRecurrenceRule($completedTask->getRecurrenceRule());
        $nextTask->setRecurrenceType($completedTask->getRecurrenceType());
        $nextTask->setRecurrenceEndDate($completedTask->getRecurrenceEndDate());

        // Set original task for chain tracking
        // If this is the first task (no original), it becomes the original for the chain
        $originalTask = $completedTask->getOriginalTask() ?? $completedTask;
        $nextTask->setOriginalTask($originalTask);

        // Set position
        $maxPosition = $this->taskRepository->getMaxPosition($completedTask->getOwner(), $completedTask->getProject());
        $nextTask->setPosition($maxPosition + 1);

        $this->entityManager->persist($nextTask);
        $this->entityManager->flush();

        $this->syncService->recordChange($completedTask->getOwner(), 'task', 'created', $nextTask->getId(), $this->getOriginTabId());

        return $nextTask;
    }

    /**
     * Reorders tasks.
     *
     * @param User     $user    The task owner
     * @param string[] $taskIds The task IDs in the desired order
     */
    public function reorder(User $user, array $taskIds): void
    {
        $this->taskRepository->reorderTasks($user, $taskIds);
        if (count($taskIds) > 0) {
            $this->syncService->recordChange($user, 'task', 'updated', $taskIds[0], $this->getOriginTabId());
        }
    }

    /**
     * Undoes a task operation (generic handler for all undo types).
     *
     * @param User   $user  The user performing the undo
     * @param string $token The undo token
     *
     * @return Task The restored/updated task
     *
     * @throws ValidationException     If the token is invalid or expired
     * @throws EntityNotFoundException If the task no longer exists (for update operations)
     */
    public function undo(User $user, string $token): Task
    {
        $task = $this->taskUndoService->undo($user, $token);
        $this->syncService->recordChange($user, 'task', 'updated', $task->getId(), $this->getOriginTabId());

        return $task;
    }

    /**
     * Undoes a delete operation.
     *
     * @param User   $user  The user performing the undo
     * @param string $token The undo token
     *
     * @return Task The restored task
     *
     * @throws ValidationException If the token is invalid or expired
     */
    public function undoDelete(User $user, string $token): Task
    {
        $task = $this->taskUndoService->undoDelete($user, $token);
        $this->syncService->recordChange($user, 'task', 'created', $task->getId(), $this->getOriginTabId());

        return $task;
    }

    /**
     * Undoes an update operation.
     *
     * @param User   $user  The user performing the undo
     * @param string $token The undo token
     *
     * @return Task The restored task
     *
     * @throws ValidationException     If the token is invalid or expired
     * @throws EntityNotFoundException If the task no longer exists
     */
    public function undoUpdate(User $user, string $token): Task
    {
        $task = $this->taskUndoService->undoUpdate($user, $token);
        $this->syncService->recordChange($user, 'task', 'updated', $task->getId(), $this->getOriginTabId());

        return $task;
    }

    /**
     * Finds a task by ID and verifies ownership.
     *
     * @param string $id   The task ID
     * @param User   $user The expected owner
     *
     * @return Task The task
     *
     * @throws EntityNotFoundException If the task is not found
     * @throws ForbiddenException      If the user doesn't own the task
     */
    public function findByIdOrFail(string $id, User $user): Task
    {
        $task = $this->taskRepository->find($id);

        if ($task === null) {
            throw EntityNotFoundException::task($id);
        }

        if (!$this->ownershipChecker->isOwner($task, $user)) {
            throw ForbiddenException::notOwner('Task');
        }

        return $task;
    }

    /**
     * Parses a due date string into a DateTimeImmutable.
     *
     * @param string $dateString ISO 8601 date string
     *
     * @throws ValidationException If the date format is invalid
     */
    private function parseDueDate(string $dateString): \DateTimeImmutable
    {
        if (!$this->validationHelper->validateDateFormat($dateString)) {
            throw ValidationException::forField('dueDate', 'Invalid date. Use a real date in ISO 8601 format (e.g., 2024-01-15)');
        }

        return new \DateTimeImmutable(substr($dateString, 0, 10));
    }

    /**
     * Parses a due time string into a DateTimeImmutable.
     *
     * @param string $timeString Time string in HH:MM format
     *
     * @throws ValidationException If the time format is invalid
     */
    private function parseDueTime(string $timeString): \DateTimeImmutable
    {
        $time = \DateTimeImmutable::createFromFormat('H:i', $timeString);

        if ($time === false) {
            throw ValidationException::forField('dueTime', 'Invalid time format. Use HH:MM format (e.g., 14:30)');
        }

        return $time;
    }

    /**
     * @throws EntityNotFoundException If the project is not found
     * @throws ForbiddenException      If the current user doesn't own the project
     */
    private function findOwnedProject(string $projectId): Project
    {
        $project = $this->projectRepository->find($projectId);

        if ($project === null) {
            throw EntityNotFoundException::project($projectId);
        }

        $this->ownershipChecker->checkOwnership($project);

        return $project;
    }

    /**
     * @param string[] $tagIds
     *
     * @return Tag[]
     *
     * @throws EntityNotFoundException If a tag is not found
     * @throws ForbiddenException      If the user doesn't own a tag
     */
    private function findOwnedTags(User $user, array $tagIds): array
    {
        return array_map(function (string $tagId) use ($user): Tag {
            $tag = $this->tagRepository->find($tagId);

            if ($tag === null) {
                throw EntityNotFoundException::tag($tagId);
            }

            if (!$this->ownershipChecker->isOwner($tag, $user)) {
                throw ForbiddenException::notOwner('Tag');
            }

            return $tag;
        }, $tagIds);
    }

    /**
     * Parses a natural language recurrence rule in the user's timezone.
     *
     * @throws InvalidRecurrenceException If the rule cannot be parsed
     */
    private function parseRecurrence(string $recurrenceRule, User $user): RecurrenceRule
    {
        return $this->recurrenceRuleParser->parse($recurrenceRule, $user->getTimezone());
    }

    private function applyRecurrence(Task $task, RecurrenceRule $rule): void
    {
        $task->setIsRecurring(true);
        $task->setRecurrenceRule($rule->originalText);
        $task->setRecurrenceType($rule->type->value);
        $task->setRecurrenceEndDate($rule->endDate);
    }
}
