<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api;

use App\Entity\Task;
use App\Entity\User;
use App\Tests\Functional\ApiTestCase;

/**
 * Undoing a delete must bring back everything the delete removed.
 */
final class UndoDeleteTest extends ApiTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->createUser('undo-delete@example.com', 'Password123');
    }

    public function testUndoRestoresSubtasksAndIds(): void
    {
        $parent = $this->createTask($this->user, 'Parent');
        $subtask = $this->createSubtask($parent, 'Subtask');
        $subtask->addTag($this->createTag($this->user, 'Tagged'));
        $this->entityManager->flush();
        [$parentId, $subtaskId] = [$parent->getId(), $subtask->getId()];

        $token = $this->request('DELETE', '/api/v1/tasks/'.$parentId)['undoToken'];
        $this->assertNull($this->reload($subtaskId));

        $this->request('POST', '/api/v1/undo', ['token' => $token]);

        $this->assertSame('Parent', $this->reload($parentId)?->getTitle());
        $restored = $this->reload($subtaskId);
        $this->assertSame('Subtask', $restored?->getTitle());
        $this->assertSame($parentId, $restored->getParentTask()?->getId());
        $this->assertCount(1, $restored->getTags());
    }

    public function testUndoKeepsADeletedSubtaskUnderItsParent(): void
    {
        $parent = $this->createTask($this->user, 'Parent');
        $subtaskId = $this->createSubtask($parent, 'Subtask')->getId();

        $token = $this->request('DELETE', '/api/v1/tasks/'.$subtaskId)['undoToken'];
        $this->request('POST', '/api/v1/undo', ['token' => $token]);

        $this->assertSame($parent->getId(), $this->reload($subtaskId)?->getParentTask()?->getId());
    }

    public function testUndoReconnectsARepeatingSeries(): void
    {
        $first = $this->createTask($this->user, 'First');
        $second = $this->createTask($this->user, 'Second');
        $third = $this->createTask($this->user, 'Third');
        $second->setOriginalTask($first);
        $third->setOriginalTask($first);
        $this->entityManager->flush();
        [$firstId, $secondId, $thirdId] = [$first->getId(), $second->getId(), $third->getId()];

        foreach ([$firstId, $secondId] as $id) {
            $token = $this->request('DELETE', '/api/v1/tasks/'.$id)['undoToken'];
            $this->request('POST', '/api/v1/undo', ['token' => $token]);
        }

        $this->assertSame($firstId, $this->reload($secondId)?->getOriginalTask()?->getId());
        $this->assertSame($firstId, $this->reload($thirdId)?->getOriginalTask()?->getId());
    }

    public function testBatchUndoRestoresSubtasksDeletedBeforeAndWithTheirParent(): void
    {
        $parent = $this->createTask($this->user, 'Parent');
        $oneId = $this->createSubtask($parent, 'One')->getId();
        $twoId = $this->createSubtask($parent, 'Two')->getId();
        $other = $this->createTask($this->user, 'Other');
        $parentId = $parent->getId();

        $batch = $this->request('POST', '/api/v1/tasks/batch', ['operations' => [
            ['action' => 'delete', 'taskId' => $oneId],
            ['action' => 'delete', 'taskId' => $parentId],
            ['action' => 'delete', 'taskId' => $twoId],
            ['action' => 'update', 'taskId' => $other->getId(), 'data' => ['title' => 'Changed']],
        ]]);
        $this->assertSame([true, true, false, true], array_column($batch['results'], 'success'));

        $this->request('POST', '/api/v1/tasks/batch/undo/'.$batch['undoToken']);

        $this->assertNotNull($this->reload($parentId));
        $this->assertSame($parentId, $this->reload($oneId)?->getParentTask()?->getId());
        $this->assertSame($parentId, $this->reload($twoId)?->getParentTask()?->getId());
        $this->assertSame('Other', $this->reload($other->getId())?->getTitle());
    }

    public function testBatchCanContinueAfterDeletingTheFirstTaskOfASeries(): void
    {
        $first = $this->createTask($this->user, 'First');
        $second = $this->createTask($this->user, 'Second');
        $second->setOriginalTask($first);
        $this->entityManager->flush();
        $secondId = $second->getId();

        $batch = $this->request('POST', '/api/v1/tasks/batch', ['operations' => [
            ['action' => 'update', 'taskId' => $secondId, 'data' => ['title' => 'Loaded']],
            ['action' => 'delete', 'taskId' => $first->getId()],
            ['action' => 'update', 'taskId' => $secondId, 'data' => ['title' => 'Changed']],
        ]]);

        $this->assertSame([true, true, true], array_column($batch['results'], 'success'));
        $this->assertSame('Changed', $this->reload($secondId)?->getTitle());
    }

    public function testDeletingOnTheWebsiteOffersUndo(): void
    {
        $task = $this->createTask($this->user, 'Web task');
        $taskId = $task->getId();
        $this->client->loginUser($this->user, 'main');
        $crawler = $this->client->request('GET', '/tasks');
        $form = $crawler->filter('form[action$="/tasks/'.$taskId.'/delete"]')->form();

        $this->client->submit($form);
        $this->client->followRedirect();
        $this->assertNull($this->reload($taskId));

        $html = (string) $this->client->getResponse()->getContent();
        $this->assertSame(1, preg_match('/showToastWithUndo\(.*Web task.*, "success", "([^"]+)"/', $html, $match));

        $this->request('POST', '/api/v1/undo', ['token' => $match[1]]);
        $this->assertNotNull($this->reload($taskId));
    }

    private function createSubtask(Task $parent, string $title): Task
    {
        $subtask = $this->createTask($this->user, $title);
        $subtask->setParentTask($parent);
        $this->entityManager->flush();

        return $subtask;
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
