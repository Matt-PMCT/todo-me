<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api;

use App\Entity\Task;
use App\Entity\User;
use App\Service\TaskService;
use App\Tests\Functional\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Completing a repeating task creates the next one exactly once, whichever way it is completed.
 */
final class RecurringCompletionTest extends ApiTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->createUser('recurring-completion@example.com', 'Password123');
    }

    #[DataProvider('completionProvider')]
    public function testEveryWayOfCompletingCreatesTheNextTask(string $method, string $uri, string $body): void
    {
        $task = $this->createRecurringTask();

        $this->request($method, str_replace('ID', $task, $uri), json_decode(str_replace('ID', $task, $body), true));

        $this->assertSame(['2026-01-02'], $this->openDueDates());
    }

    public static function completionProvider(): array
    {
        return [
            'general update' => ['PATCH', '/api/v1/tasks/ID', '{"status":"completed"}'],
            'status endpoint' => ['PATCH', '/api/v1/tasks/ID/status', '{"status":"completed"}'],
            'batch complete' => ['POST', '/api/v1/tasks/batch', '{"operations":[{"action":"complete","taskId":"ID"}]}'],
            'batch update' => ['POST', '/api/v1/tasks/batch', '{"operations":[{"action":"update","taskId":"ID","data":{"status":"completed"}}]}'],
        ];
    }

    public function testNextTaskCopiesEditsMadeWhileCompleting(): void
    {
        $id = $this->createRecurringTask();

        $data = $this->request('PATCH', '/api/v1/tasks/'.$id, ['status' => 'completed', 'title' => 'New title', 'dueDate' => '2026-02-01']);

        $this->assertSame('New title', $data['nextTask']['title']);
        $this->assertSame('2026-02-02', $data['nextTask']['dueDate']);
    }

    public function testStoppingTheSeriesWhileCompletingCreatesNoNextTask(): void
    {
        $id = $this->createRecurringTask();

        $this->request('PATCH', '/api/v1/tasks/'.$id, ['status' => 'completed', 'clearRecurrence' => true]);

        $this->assertSame([], $this->openDueDates());
    }

    public function testReopeningRemovesAnUntouchedNextTaskAndUndoBringsItBack(): void
    {
        $id = $this->createRecurringTask();
        $nextId = $this->complete($id)['nextTask']['id'];

        $reopened = $this->request('PATCH', '/api/v1/tasks/'.$id, ['status' => 'in_progress']);
        $this->assertSame($nextId, $reopened['removedNextTaskId']);
        $this->assertSame(['2026-01-01'], $this->openDueDates());

        $this->request('POST', '/api/v1/undo', ['token' => $reopened['undoToken']]);
        $this->assertSame(['2026-01-02'], $this->openDueDates());
        $this->assertNotNull($this->reload($nextId));

        // It is linked again: no second copy, and still removable
        $this->request('PATCH', '/api/v1/tasks/'.$id, ['status' => 'pending']);
        $this->complete($id);
        $this->assertSame(['2026-01-02'], $this->openDueDates());
    }

    public function testAnEditedNextTaskIsKeptAndNotDuplicated(): void
    {
        $id = $this->createRecurringTask();
        $completed = $this->complete($id);
        $nextId = $completed['nextTask']['id'];
        $this->markEdited($nextId);

        $this->request('PATCH', '/api/v1/tasks/'.$id, ['status' => 'pending']);
        $this->assertNotNull($this->reload($nextId));

        $this->assertArrayNotHasKey('nextTask', $this->complete($id));
        $this->assertSame(['2026-01-02'], $this->openDueDates());
    }

    public function testUndoingACompletionKeepsAnEditedNextTask(): void
    {
        $completed = $this->complete($this->createRecurringTask());
        $this->markEdited($completed['nextTask']['id']);

        $this->request('POST', '/api/v1/undo', ['token' => $completed['undoToken']]);

        $this->assertNotNull($this->reload($completed['nextTask']['id']));
    }

    #[DataProvider('batchOperationProvider')]
    public function testBatchUndoRemovesTheNextTask(array $operation): void
    {
        $id = $this->createRecurringTask();
        $batch = $this->request('POST', '/api/v1/tasks/batch', ['operations' => [['taskId' => $id] + $operation]]);

        $this->request('POST', '/api/v1/tasks/batch/undo/'.$batch['undoToken']);

        $this->assertSame(['2026-01-01'], $this->openDueDates());
    }

    public static function batchOperationProvider(): array
    {
        return [
            'complete' => [['action' => 'complete']],
            'update' => [['action' => 'update', 'data' => ['status' => 'completed']]],
        ];
    }

    public function testASecondDeviceWithOldDataCreatesNoSecondCopy(): void
    {
        $id = $this->createRecurringTask();
        $stale = $this->reload($id);

        // Another device completes it after this one has loaded it
        $this->entityManager->getConnection()->update('tasks', ['status' => Task::STATUS_COMPLETED], ['id' => $id]);
        $result = static::getContainer()->get(TaskService::class)->changeStatus($stale, Task::STATUS_COMPLETED);

        $this->assertNull($result->nextTask);
    }

    public function testDeletedNextTaskCanBeRestoredAfterAnotherTookItsPlace(): void
    {
        $id = $this->createRecurringTask();
        $nextId = $this->complete($id)['nextTask']['id'];
        $token = $this->request('DELETE', '/api/v1/tasks/'.$nextId)['undoToken'];
        $this->request('PATCH', '/api/v1/tasks/'.$id, ['status' => 'pending']);
        $this->complete($id);

        $this->request('POST', '/api/v1/undo', ['token' => $token]);

        $this->assertNotNull($this->reload($nextId));
    }

    public function testDeletingAndRestoringACompletedTaskKeepsItsLinkToTheNext(): void
    {
        $id = $this->createRecurringTask();
        $this->complete($id);
        $token = $this->request('DELETE', '/api/v1/tasks/'.$id)['undoToken'];
        $this->request('POST', '/api/v1/undo', ['token' => $token]);

        $this->request('PATCH', '/api/v1/tasks/'.$id, ['status' => 'pending']);
        $this->complete($id);

        $this->assertSame(['2026-01-02'], $this->openDueDates());
    }

    public function testRepeatingSubtaskStaysUnderItsParent(): void
    {
        $parentId = $this->createTask($this->user, 'Parent', status: Task::STATUS_COMPLETED)->getId();
        $id = $this->createRecurringTask($parentId);

        $next = $this->complete($id)['nextTask'];

        $this->assertSame($parentId, $this->reload($next['id'])?->getParentTask()?->getId());
    }

    private function createRecurringTask(?string $parentId = null): string
    {
        return $this->request('POST', '/api/v1/tasks', array_filter([
            'title' => 'Daily',
            'dueDate' => '2026-01-01',
            'isRecurring' => true,
            'recurrenceRule' => 'every day',
            'parentTaskId' => $parentId,
        ]))['id'];
    }

    /**
     * @return array<string, mixed>
     */
    private function complete(string $id): array
    {
        return $this->request('PATCH', '/api/v1/tasks/'.$id, ['status' => 'completed']);
    }

    /**
     * Edits a task as if some time had passed since it was created.
     */
    private function markEdited(string $id): void
    {
        $this->request('PATCH', '/api/v1/tasks/'.$id, ['description' => 'Edited']);
        $this->entityManager->getConnection()->executeStatement("UPDATE tasks SET updated_at = updated_at + INTERVAL '1 minute' WHERE id = ?", [$id]);
    }

    /**
     * @return string[]
     */
    private function openDueDates(): array
    {
        return $this->entityManager->getConnection()->fetchFirstColumn(
            "SELECT due_date FROM tasks WHERE owner_id = ? AND status <> 'completed' ORDER BY due_date",
            [$this->user->getId()],
        );
    }

    /**
     * Sends a request the way a real client does: with nothing loaded from earlier requests.
     *
     * @param array<string, mixed>|null $data
     *
     * @return array<string, mixed>
     */
    private function request(string $method, string $uri, ?array $data = null): array
    {
        $token = $this->getUserApiToken($this->user);
        $this->entityManager->clear();
        $response = $this->apiRequest($method, $uri, $data, ['Authorization' => 'Bearer '.$token]);
        $this->assertTrue($response->isSuccessful(), (string) $response->getContent());

        return $this->getResponseData($response);
    }

    private function reload(string $id): ?Task
    {
        $this->entityManager->clear();

        return $this->entityManager->find(Task::class, $id);
    }
}
