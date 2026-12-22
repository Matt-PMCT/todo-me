<?php

declare(strict_types=1);

namespace App\Repository;

use App\DTO\TaskFilterRequest;
use App\DTO\TaskSortRequest;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Task>
 *
 * @method Task|null find($id, $lockMode = null, $lockVersion = null)
 * @method Task|null findOneBy(array $criteria, array $orderBy = null)
 * @method Task[]    findAll()
 * @method Task[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class TaskRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly string $searchLocale = 'english',
    ) {
        parent::__construct($registry, Task::class);
    }

    /**
     * @return Task[]
     */
    public function findByOwner(User $owner, ?string $status = null): array
    {
        $qb = $this->createQueryBuilder('t')
            ->select('t', 'p', 'tags')
            ->leftJoin('t.project', 'p')
            ->leftJoin('t.tags', 'tags')
            ->where('t.owner = :owner')
            ->setParameter('owner', $owner)
            ->orderBy('t.position', 'ASC')
            ->addOrderBy('t.priority', 'DESC')
            ->addOrderBy('t.createdAt', 'DESC');

        if ($status !== null) {
            $qb->andWhere('t.status = :status')
                ->setParameter('status', $status);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Creates a QueryBuilder for paginated task queries with filters.
     *
     * @param User $owner The task owner
     * @param array{
     *     status?: string,
     *     priority?: int,
     *     projectId?: string,
     *     search?: string,
     *     dueBefore?: string,
     *     dueAfter?: string,
     *     tagIds?: string[],
     *     isRecurring?: bool|null
     * } $filters
     */
    public function createFilteredQueryBuilder(User $owner, array $filters = [], ?TaskSortRequest $sortRequest = null): QueryBuilder
    {
        $qb = $this->createQueryBuilder('t')
            ->select('t', 'p', 'tag')
            ->leftJoin('t.project', 'p')
            ->leftJoin('t.tags', 'tag')
            ->where('t.owner = :owner')
            ->setParameter('owner', $owner);

        // Apply sorting: use provided sort request, or system default (due_date + priority)
        $this->applySorting($qb, $sortRequest ?? TaskSortRequest::fromPreset(TaskSortRequest::DEFAULT_PRESET));

        // Apply status filter
        if (isset($filters['status']) && $filters['status'] !== '') {
            $qb->andWhere('t.status = :status')
                ->setParameter('status', $filters['status']);
        }

        // Apply priority filter
        if (isset($filters['priority']) && $filters['priority'] !== null) {
            $qb->andWhere('t.priority = :priority')
                ->setParameter('priority', $filters['priority']);
        }

        // Apply project filter
        if (isset($filters['projectId']) && $filters['projectId'] !== '') {
            $qb->andWhere('t.project = :projectId')
                ->setParameter('projectId', $filters['projectId']);
        }

        // Apply due date filters
        if (isset($filters['dueBefore']) && $filters['dueBefore'] !== '') {
            $dueBefore = new \DateTimeImmutable($filters['dueBefore']);
            $qb->andWhere('t.dueDate <= :dueBefore')
                ->setParameter('dueBefore', $dueBefore);
        }

        if (isset($filters['dueAfter']) && $filters['dueAfter'] !== '') {
            $dueAfter = new \DateTimeImmutable($filters['dueAfter']);
            $qb->andWhere('t.dueDate >= :dueAfter')
                ->setParameter('dueAfter', $dueAfter);
        }

        // Apply tag filter
        if (isset($filters['tagIds']) && !empty($filters['tagIds'])) {
            $this->whereHasAnyTag($qb, $filters['tagIds']);
        }

        // Apply recurring filter
        if (isset($filters['isRecurring'])) {
            $qb->andWhere('t.isRecurring = :isRecurring')
                ->setParameter('isRecurring', $filters['isRecurring']);
        }

        // Apply search filter (simple LIKE search on title and description)
        if (isset($filters['search']) && $filters['search'] !== '') {
            $searchTerm = '%'.$filters['search'].'%';
            $qb->andWhere($qb->expr()->orX(
                $qb->expr()->like('LOWER(t.title)', 'LOWER(:search)'),
                $qb->expr()->like('LOWER(t.description)', 'LOWER(:search)')
            ))
                ->setParameter('search', $searchTerm);
        }

        // Exclude subtasks from top-level views
        $qb->andWhere('t.parentTask IS NULL');

        // Make sure we get distinct results when joining tags
        $qb->distinct();

        return $qb;
    }

    /**
     * Find tasks by owner with pagination and filters.
     *
     * @param User $owner The task owner
     * @param array{
     *     status?: string,
     *     priority?: int,
     *     projectId?: string,
     *     search?: string,
     *     dueBefore?: string,
     *     dueAfter?: string,
     *     tagIds?: string[],
     *     isRecurring?: bool|null
     * } $filters
     */
    public function findByOwnerPaginatedQueryBuilder(User $owner, array $filters = [], ?TaskSortRequest $sortRequest = null): QueryBuilder
    {
        return $this->createFilteredQueryBuilder($owner, $filters, $sortRequest);
    }

    /**
     * Creates a QueryBuilder for paginated project task queries.
     *
     * @param Project $project The project
     */
    public function findByProjectPaginatedQueryBuilder(Project $project): QueryBuilder
    {
        return $this->createQueryBuilder('t')
            ->select('t', 'tag')
            ->leftJoin('t.tags', 'tag')
            ->where('t.project = :project')
            ->setParameter('project', $project)
            ->orderBy('t.position', 'ASC')
            ->addOrderBy('t.priority', 'DESC');
    }

    /**
     * @return Task[]
     */
    public function findByProject(Project $project, ?string $status = null): array
    {
        $qb = $this->createQueryBuilder('t')
            ->select('t', 'tags')
            ->leftJoin('t.tags', 'tags')
            ->where('t.project = :project')
            ->setParameter('project', $project)
            ->orderBy('t.position', 'ASC')
            ->addOrderBy('t.priority', 'DESC');

        if ($status !== null) {
            $qb->andWhere('t.status = :status')
                ->setParameter('status', $status);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * @return Task[]
     */
    public function findPendingByOwner(User $owner): array
    {
        return $this->findByOwner($owner, Task::STATUS_PENDING);
    }

    /**
     * @return Task[]
     */
    public function findInProgressByOwner(User $owner): array
    {
        return $this->findByOwner($owner, Task::STATUS_IN_PROGRESS);
    }

    /**
     * @return Task[]
     */
    public function findCompletedByOwner(User $owner): array
    {
        return $this->findByOwner($owner, Task::STATUS_COMPLETED);
    }

    /**
     * Creates a QueryBuilder for overdue tasks (excludes completed).
     */
    public function createOverdueQueryBuilder(User $owner, ?TaskSortRequest $sortRequest = null): QueryBuilder
    {
        // Issue #123: Use owner's timezone for date boundary
        $timezone = new \DateTimeZone($owner->getTimezone());

        $qb = $this->createQueryBuilder('t')
            ->where('t.owner = :owner')
            ->andWhere('t.dueDate < :today')
            ->andWhere('t.status != :completed')
            ->setParameter('owner', $owner)
            ->setParameter('today', new \DateTimeImmutable('today', $timezone))
            ->setParameter('completed', Task::STATUS_COMPLETED);

        $qb->andWhere('t.parentTask IS NULL');

        if ($sortRequest !== null) {
            $this->applySorting($qb, $sortRequest);
        } else {
            $qb->orderBy('t.dueDate', 'ASC');
        }

        return $qb;
    }

    /**
     * @return Task[]
     */
    public function findOverdueByOwner(User $owner): array
    {
        return $this->createOverdueQueryBuilder($owner)->getQuery()->getResult();
    }

    /**
     * @return Task[]
     */
    public function findDueSoonByOwner(User $owner, int $days = 7): array
    {
        // Issue #123: Use owner's timezone for date boundary
        $timezone = new \DateTimeZone($owner->getTimezone());
        $today = new \DateTimeImmutable('today', $timezone);
        $endDate = $today->modify("+{$days} days");

        return $this->createQueryBuilder('t')
            ->where('t.owner = :owner')
            ->andWhere('t.dueDate >= :today')
            ->andWhere('t.dueDate <= :endDate')
            ->andWhere('t.status != :completed')
            ->andWhere('t.parentTask IS NULL')
            ->setParameter('owner', $owner)
            ->setParameter('today', $today)
            ->setParameter('endDate', $endDate)
            ->setParameter('completed', Task::STATUS_COMPLETED)
            ->orderBy('t.dueDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Count full-text search results.
     */
    public function searchCount(User $owner, string $query): int
    {
        $conn = $this->getEntityManager()->getConnection();

        $sql = '
            SELECT COUNT(*)
            FROM tasks t
            WHERE t.owner_id = :owner_id
            AND t.search_vector @@ plainto_tsquery(:locale, :query)
        ';

        return (int) $conn->executeQuery($sql, [
            'owner_id' => $owner->getId(),
            'query' => $query,
            'locale' => $this->searchLocale,
        ])->fetchOne();
    }

    /**
     * Full-text search using PostgreSQL tsvector
     *
     * @return Task[]
     */
    public function search(User $owner, string $query, int $limit = 20, int $offset = 0): array
    {
        $conn = $this->getEntityManager()->getConnection();

        $sql = '
            SELECT t.id
            FROM tasks t
            WHERE t.owner_id = :owner_id
            AND t.search_vector @@ plainto_tsquery(:locale, :query)
            ORDER BY ts_rank(t.search_vector, plainto_tsquery(:locale, :query)) DESC
            LIMIT :limit OFFSET :offset
        ';

        $result = $conn->executeQuery($sql, [
            'owner_id' => $owner->getId(),
            'query' => $query,
            'locale' => $this->searchLocale,
            'limit' => $limit,
            'offset' => $offset,
        ]);

        $ids = array_column($result->fetchAllAssociative(), 'id');

        if (empty($ids)) {
            return [];
        }

        $tasks = $this->createQueryBuilder('t')
            ->select('t', 'p', 'tags')
            ->leftJoin('t.project', 'p')
            ->leftJoin('t.tags', 'tags')
            ->where('t.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        // Reorder to match rank ordering from native query
        $tasksById = [];
        foreach ($tasks as $task) {
            $tasksById[$task->getId()] = $task;
        }
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($tasksById[$id])) {
                $ordered[] = $tasksById[$id];
            }
        }

        return $ordered;
    }

    /**
     * Full-text search with highlighted results and rank scores.
     *
     * @return array<array{task: Task, rank: float, titleHighlight: string|null, descriptionHighlight: string|null}>
     */
    public function searchWithHighlights(User $owner, string $query, int $limit = 20, int $offset = 0): array
    {
        $conn = $this->getEntityManager()->getConnection();

        $sql = "
            SELECT
                t.id,
                ts_rank(t.search_vector, plainto_tsquery(:locale, :query)) AS rank,
                ts_headline(:locale, t.title, plainto_tsquery(:locale, :query), 'StartSel=<mark>, StopSel=</mark>') AS title_highlight,
                ts_headline(:locale, COALESCE(t.description, ''), plainto_tsquery(:locale, :query), 'StartSel=<mark>, StopSel=</mark>') AS description_highlight
            FROM tasks t
            WHERE t.owner_id = :owner_id
            AND t.search_vector @@ plainto_tsquery(:locale, :query)
            ORDER BY rank DESC
            LIMIT :limit OFFSET :offset
        ";

        $result = $conn->executeQuery($sql, [
            'owner_id' => $owner->getId(),
            'query' => $query,
            'locale' => $this->searchLocale,
            'limit' => $limit,
            'offset' => $offset,
        ]);

        $rows = $result->fetchAllAssociative();

        if (empty($rows)) {
            return [];
        }

        // Fetch Task entities by ID with eager loading
        $ids = array_column($rows, 'id');
        $tasks = $this->createQueryBuilder('t')
            ->select('t', 'p', 'tags')
            ->leftJoin('t.project', 'p')
            ->leftJoin('t.tags', 'tags')
            ->where('t.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        // Index tasks by ID for O(1) lookup
        $taskMap = [];
        foreach ($tasks as $task) {
            $taskMap[$task->getId()] = $task;
        }

        // Build result array preserving rank order
        $results = [];
        foreach ($rows as $row) {
            if (isset($taskMap[$row['id']])) {
                $results[] = [
                    'task' => $taskMap[$row['id']],
                    'rank' => (float) $row['rank'],
                    'titleHighlight' => strip_tags($row['title_highlight'], '<mark>'),
                    'descriptionHighlight' => strip_tags($row['description_highlight'], '<mark>'),
                ];
            }
        }

        return $results;
    }

    /**
     * Prefix search for autocomplete functionality.
     *
     * @return Task[]
     */
    public function prefixSearch(User $owner, string $prefix, int $limit = 10): array
    {
        return $this->createQueryBuilder('t')
            ->where('t.owner = :owner')
            ->andWhere('t.title LIKE :prefix')
            ->setParameter('owner', $owner)
            ->setParameter('prefix', $prefix.'%')
            ->orderBy('t.title', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function findOneByOwnerAndId(User $owner, string $id): ?Task
    {
        return $this->findOneBy(['owner' => $owner, 'id' => $id]);
    }

    /**
     * Gets the maximum position for tasks of a given owner and optionally project.
     *
     * @param User         $owner   The task owner
     * @param Project|null $project Optional project filter
     *
     * @return int The maximum position (or -1 if no tasks exist)
     */
    public function getMaxPosition(User $owner, ?Project $project = null): int
    {
        $qb = $this->createQueryBuilder('t')
            ->select('MAX(t.position)')
            ->where('t.owner = :owner')
            ->setParameter('owner', $owner);

        if ($project !== null) {
            $qb->andWhere('t.project = :project')
                ->setParameter('project', $project);
        }

        $result = $qb->getQuery()->getSingleScalarResult();

        return $result !== null ? (int) $result : -1;
    }

    public function getNextPosition(User $owner, ?Project $project = null): int
    {
        $qb = $this->createQueryBuilder('t')
            ->select('MAX(t.position)')
            ->where('t.owner = :owner')
            ->setParameter('owner', $owner);

        if ($project !== null) {
            $qb->andWhere('t.project = :project')
                ->setParameter('project', $project);
        } else {
            $qb->andWhere('t.project IS NULL');
        }

        $result = $qb->getQuery()->getSingleScalarResult();

        return $result !== null ? ((int) $result) + 1 : 0;
    }

    /**
     * Reorders tasks by updating their positions based on the provided task IDs.
     *
     * @param User     $owner   The task owner
     * @param string[] $taskIds The task IDs in the desired order
     */
    public function reorderTasks(User $owner, array $taskIds): void
    {
        if (empty($taskIds)) {
            return;
        }

        $em = $this->getEntityManager();

        // Single batch query to fetch all tasks
        $tasks = $this->findByOwnerAndIds($owner, $taskIds);

        // Index tasks by ID for O(1) lookup
        $taskMap = [];
        foreach ($tasks as $task) {
            $taskMap[$task->getId()] = $task;
        }

        // Update positions based on the provided order
        foreach ($taskIds as $position => $taskId) {
            if (isset($taskMap[$taskId])) {
                $taskMap[$taskId]->setPosition($position);
            }
        }

        $em->flush();
    }

    /**
     * Finds tasks by their IDs that belong to a specific owner.
     *
     * @param User     $owner The task owner
     * @param string[] $ids   The task IDs
     *
     * @return Task[]
     */
    public function findByOwnerAndIds(User $owner, array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        return $this->createQueryBuilder('t')
            ->where('t.owner = :owner')
            ->andWhere('t.id IN (:ids)')
            ->setParameter('owner', $owner)
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }

    public function save(Task $task, bool $flush = false): void
    {
        $this->getEntityManager()->persist($task);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(Task $task, bool $flush = false): void
    {
        $this->getEntityManager()->remove($task);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Creates a QueryBuilder for advanced task filtering with DTO-based parameters.
     */
    public function createAdvancedFilteredQueryBuilder(
        User $owner,
        TaskFilterRequest $filterRequest,
        TaskSortRequest $sortRequest
    ): QueryBuilder {
        $qb = $this->createQueryBuilder('t')
            ->select('t', 'p', 'tag')
            ->leftJoin('t.project', 'p')
            ->leftJoin('t.tags', 'tag')
            ->where('t.owner = :owner')
            ->setParameter('owner', $owner);

        // Apply status filter
        if ($filterRequest->statuses !== null && count($filterRequest->statuses) > 0) {
            $qb->andWhere('t.status IN (:statuses)')
                ->setParameter('statuses', $filterRequest->statuses);
        }

        // Apply priority range filter
        if ($filterRequest->priorityMin !== null) {
            $qb->andWhere('t.priority >= :priorityMin')
                ->setParameter('priorityMin', $filterRequest->priorityMin);
        }

        if ($filterRequest->priorityMax !== null) {
            $qb->andWhere('t.priority <= :priorityMax')
                ->setParameter('priorityMax', $filterRequest->priorityMax);
        }

        // Apply project filter
        $this->applyProjectFilter($qb, $filterRequest);

        // Apply tag filter
        $this->applyTagFilter($qb, $filterRequest);

        // Apply due date filters
        if ($filterRequest->dueBefore !== null) {
            $dueBefore = new \DateTimeImmutable($filterRequest->dueBefore);
            $qb->andWhere('t.dueDate <= :dueBefore')
                ->setParameter('dueBefore', $dueBefore);
        }

        if ($filterRequest->dueAfter !== null) {
            $dueAfter = new \DateTimeImmutable($filterRequest->dueAfter);
            $qb->andWhere('t.dueDate >= :dueAfter')
                ->setParameter('dueAfter', $dueAfter);
        }

        // Apply has no due date filter
        if ($filterRequest->hasNoDueDate === true) {
            $qb->andWhere('t.dueDate IS NULL');
        } elseif ($filterRequest->hasNoDueDate === false) {
            $qb->andWhere('t.dueDate IS NOT NULL');
        }

        // Apply search filter using PostgreSQL full-text search
        if ($filterRequest->search !== null && $filterRequest->search !== '') {
            $conn = $this->getEntityManager()->getConnection();
            $ftsSql = '
                SELECT t.id
                FROM tasks t
                WHERE t.owner_id = :owner_id
                AND t.search_vector @@ plainto_tsquery(:locale, :query)
            ';

            $ftsResult = $conn->executeQuery($ftsSql, [
                'owner_id' => $owner->getId(),
                'query' => $filterRequest->search,
                'locale' => $this->searchLocale,
            ]);

            $ftsIds = array_column($ftsResult->fetchAllAssociative(), 'id');

            if (empty($ftsIds)) {
                // No FTS matches - add impossible condition to return empty result
                $qb->andWhere('1 = 0');
            } else {
                $qb->andWhere('t.id IN (:ftsIds)')
                    ->setParameter('ftsIds', $ftsIds);
            }
        }

        // Apply includeCompleted filter
        if (!$filterRequest->includeCompleted) {
            $qb->andWhere('t.status != :completedStatus')
                ->setParameter('completedStatus', Task::STATUS_COMPLETED);
        }

        // Apply isRecurring filter
        if ($filterRequest->isRecurring !== null) {
            $qb->andWhere('t.isRecurring = :isRecurring')
                ->setParameter('isRecurring', $filterRequest->isRecurring);
        }

        // Apply originalTaskId filter (for recurring task chains)
        if ($filterRequest->originalTaskId !== null) {
            $qb->andWhere(
                $qb->expr()->orX(
                    $qb->expr()->eq('t.id', ':originalTaskId'),
                    $qb->expr()->eq('t.originalTask', ':originalTaskId')
                )
            )
                ->setParameter('originalTaskId', $filterRequest->originalTaskId);
        }

        // Apply sorting
        $this->applySorting($qb, $sortRequest);

        // Ensure distinct results when joining tags
        $qb->distinct();

        return $qb;
    }

    /**
     * Applies project filtering, optionally including child projects.
     */
    private function applyProjectFilter(QueryBuilder $qb, TaskFilterRequest $filterRequest): void
    {
        if ($filterRequest->projectIds === null || count($filterRequest->projectIds) === 0) {
            return;
        }

        if ($filterRequest->includeChildProjects) {
            // Get all descendant project IDs for each project
            /** @var ProjectRepository $projectRepository */
            $projectRepository = $this->getEntityManager()->getRepository(Project::class);

            $allProjectIds = $filterRequest->projectIds;
            foreach ($filterRequest->projectIds as $projectId) {
                $project = $projectRepository->find($projectId);
                if ($project !== null) {
                    $descendantIds = $projectRepository->getDescendantIds($project);
                    $allProjectIds = array_merge($allProjectIds, $descendantIds);
                }
            }

            $qb->andWhere('t.project IN (:projectIds)')
                ->setParameter('projectIds', array_unique($allProjectIds));
        } else {
            $qb->andWhere('t.project IN (:projectIds)')
                ->setParameter('projectIds', $filterRequest->projectIds);
        }
    }

    /**
     * Applies tag filtering with support for AND/OR modes.
     */
    private function applyTagFilter(QueryBuilder $qb, TaskFilterRequest $filterRequest): void
    {
        if ($filterRequest->tagIds === null || count($filterRequest->tagIds) === 0) {
            return;
        }

        if ($filterRequest->tagMode === 'OR') {
            // OR mode: any tag matches
            $this->whereHasAnyTag($qb, $filterRequest->tagIds);
        } else {
            // AND mode: all tags must match
            // Use subquery to count matching tags
            $tagCount = count($filterRequest->tagIds);
            $subQuery = $this->getEntityManager()->createQueryBuilder()
                ->select('COUNT(DISTINCT tt.id)')
                ->from('App\Entity\Tag', 'tt')
                ->join('tt.tasks', 'ttask')
                ->where('ttask.id = t.id')
                ->andWhere('tt.id IN (:tagIds)')
                ->getDQL();

            $qb->andWhere("($subQuery) = :tagCount")
                ->setParameter('tagIds', $filterRequest->tagIds)
                ->setParameter('tagCount', $tagCount);
        }
    }

    /**
     * Finds the later tasks of the repeating series that a task started.
     *
     * @return string[]
     */
    public function findIdsByOriginalTask(Task $task): array
    {
        return $this->createQueryBuilder('t')
            ->select('t.id')
            ->where('t.originalTask = :task')
            ->setParameter('task', $task)
            ->getQuery()
            ->getSingleColumnResult();
    }

    /**
     * Finds the tasks that refer to a task as part of its repeating series.
     *
     * @return string[]
     */
    public function findIdsLinkedTo(Task $task): array
    {
        return $this->createQueryBuilder('t')
            ->select('t.id')
            ->where('t.originalTask = :task OR t.previousTask = :task')
            ->setParameter('task', $task)
            ->getQuery()
            ->getSingleColumnResult();
    }

    /**
     * Reconnects a task to the one before it in its series, unless something took that place.
     */
    public function setPreviousTask(Task $previousTask, string $taskId): void
    {
        $this->createQueryBuilder('t')
            ->update()
            ->set('t.previousTask', ':previous')
            ->where('t.id = :id')
            ->andWhere('t.owner = :owner')
            ->andWhere('t.previousTask IS NULL')
            ->setParameter('previous', $previousTask)
            ->setParameter('id', $taskId)
            ->setParameter('owner', $previousTask->getOwner())
            ->getQuery()
            ->execute();
    }

    /**
     * Reconnects later tasks to the first task of their series, without marking them as edited.
     *
     * @param string[] $taskIds
     */
    public function setOriginalTask(Task $originalTask, array $taskIds): void
    {
        $this->createQueryBuilder('t')
            ->update()
            ->set('t.originalTask', ':original')
            ->where('t.id IN (:ids)')
            ->andWhere('t.owner = :owner')
            ->setParameter('original', $originalTask)
            ->setParameter('ids', $taskIds)
            ->setParameter('owner', $originalTask->getOwner())
            ->getQuery()
            ->execute();
    }

    /**
     * Uses a subquery: filtering the joined tags would load tasks without their other tags.
     *
     * @param string[] $tagIds
     */
    private function whereHasAnyTag(QueryBuilder $qb, array $tagIds): void
    {
        $qb->andWhere('EXISTS (SELECT 1 FROM '.Task::class.' taggedTask JOIN taggedTask.tags anyTag WHERE taggedTask.id = t.id AND anyTag.id IN (:tagIds))')
            ->setParameter('tagIds', $tagIds);
    }

    /**
     * Applies sorting to the query builder, including compound sorts from presets.
     */
    private function applySorting(QueryBuilder $qb, TaskSortRequest $sortRequest): void
    {
        // Track nulls-last counter for unique aliases
        $nullsLastIndex = 0;

        // Apply primary sort
        $this->applySortField($qb, $sortRequest->field, $sortRequest->direction, $nullsLastIndex);

        // Apply secondary sorts from preset
        if ($sortRequest->secondarySorts !== null) {
            foreach ($sortRequest->secondarySorts as [$field, $direction]) {
                $this->applySortField($qb, $field, $direction, $nullsLastIndex);
            }
        }
    }

    /**
     * Applies a single sort field to the query builder with nulls-last handling.
     */
    private function applySortField(QueryBuilder $qb, string $field, string $direction, int &$nullsLastIndex): void
    {
        $dqlField = TaskSortRequest::fieldToDql($field);

        if (TaskSortRequest::isFieldNullsLast($field)) {
            $alias = 'nulls_last_'.$nullsLastIndex;
            $qb->addSelect("CASE WHEN {$dqlField} IS NULL THEN 1 ELSE 0 END AS HIDDEN {$alias}")
                ->addOrderBy($alias, 'ASC')
                ->addOrderBy($dqlField, $direction);
            ++$nullsLastIndex;
        } else {
            $qb->addOrderBy($dqlField, $direction);
        }
    }

    /**
     * Loads the tags of these tasks in one query, instead of one query per task when they are shown.
     *
     * @param Task[] $tasks
     *
     * @return Task[] The same tasks
     */
    public function withTags(array $tasks): array
    {
        $this->createQueryBuilder('t')
            ->select('t', 'tag')
            ->leftJoin('t.tags', 'tag')
            ->where('t IN (:tasks)')
            ->setParameter('tasks', $tasks)
            ->getQuery()
            ->getResult();

        return $tasks;
    }

    /**
     * Creates a QueryBuilder for tasks due today or overdue (excludes completed).
     */
    public function createTodayTasksQueryBuilder(User $owner, ?TaskSortRequest $sortRequest = null): QueryBuilder
    {
        // Issue #123: Use owner's timezone for date boundary
        $timezone = new \DateTimeZone($owner->getTimezone());
        $endOfToday = new \DateTimeImmutable('today 23:59:59', $timezone);

        $qb = $this->createQueryBuilder('t')
            ->where('t.owner = :owner')
            ->andWhere('t.dueDate <= :endOfToday')
            ->andWhere('t.status != :completed')
            ->andWhere('t.parentTask IS NULL')
            ->setParameter('owner', $owner)
            ->setParameter('endOfToday', $endOfToday)
            ->setParameter('completed', Task::STATUS_COMPLETED);

        if ($sortRequest !== null) {
            $this->applySorting($qb, $sortRequest);
        } else {
            $qb->orderBy('t.dueDate', 'ASC')
                ->addOrderBy('t.priority', 'DESC');
        }

        return $qb;
    }

    /**
     * Finds tasks due today or overdue (excludes completed).
     *
     * @return Task[]
     */
    public function findTodayTasks(User $owner): array
    {
        return $this->createTodayTasksQueryBuilder($owner)->getQuery()->getResult();
    }

    /**
     * Creates a QueryBuilder for tasks due after today within N days (excludes completed).
     */
    public function createUpcomingTasksQueryBuilder(User $owner, int $days = 7, ?TaskSortRequest $sortRequest = null): QueryBuilder
    {
        // Issue #123: Use owner's timezone for date boundary
        $timezone = new \DateTimeZone($owner->getTimezone());
        $tomorrow = new \DateTimeImmutable('tomorrow', $timezone);
        $endDate = (new \DateTimeImmutable('today', $timezone))->modify("+{$days} days")->setTime(23, 59, 59);

        $qb = $this->createQueryBuilder('t')
            ->where('t.owner = :owner')
            ->andWhere('t.dueDate >= :tomorrow')
            ->andWhere('t.dueDate <= :endDate')
            ->andWhere('t.status != :completed')
            ->andWhere('t.parentTask IS NULL')
            ->setParameter('owner', $owner)
            ->setParameter('tomorrow', $tomorrow)
            ->setParameter('endDate', $endDate)
            ->setParameter('completed', Task::STATUS_COMPLETED);

        if ($sortRequest !== null) {
            $this->applySorting($qb, $sortRequest);
        } else {
            $qb->orderBy('t.dueDate', 'ASC');
        }

        return $qb;
    }

    /**
     * Finds tasks due after today within N days (excludes completed).
     *
     * @return Task[]
     */
    public function findUpcomingTasks(User $owner, int $days = 7): array
    {
        return $this->createUpcomingTasksQueryBuilder($owner, $days)->getQuery()->getResult();
    }

    /**
     * Creates a QueryBuilder for tasks with no due date (excludes completed).
     */
    public function createNoDueDateQueryBuilder(User $owner, ?TaskSortRequest $sortRequest = null): QueryBuilder
    {
        $qb = $this->createQueryBuilder('t')
            ->where('t.owner = :owner')
            ->andWhere('t.dueDate IS NULL')
            ->andWhere('t.status != :completed')
            ->andWhere('t.parentTask IS NULL')
            ->setParameter('owner', $owner)
            ->setParameter('completed', Task::STATUS_COMPLETED);

        if ($sortRequest !== null) {
            $this->applySorting($qb, $sortRequest);
        } else {
            $qb->orderBy('t.position', 'ASC')
                ->addOrderBy('t.createdAt', 'DESC');
        }

        return $qb;
    }

    /**
     * Finds tasks with no due date (excludes completed).
     *
     * @return Task[]
     */
    public function findTasksWithNoDueDate(User $owner): array
    {
        return $this->createNoDueDateQueryBuilder($owner)->getQuery()->getResult();
    }

    /**
     * Creates a QueryBuilder for completed tasks.
     */
    public function createCompletedTasksQueryBuilder(User $owner, ?TaskSortRequest $sortRequest = null): QueryBuilder
    {
        $qb = $this->createQueryBuilder('t')
            ->where('t.owner = :owner')
            ->andWhere('t.status = :completed')
            ->andWhere('t.parentTask IS NULL')
            ->setParameter('owner', $owner)
            ->setParameter('completed', Task::STATUS_COMPLETED);

        if ($sortRequest !== null) {
            $this->applySorting($qb, $sortRequest);
        } else {
            $qb->orderBy('t.completedAt', 'DESC');
        }

        return $qb;
    }

    /**
     * Finds recently completed tasks, ordered by completion date.
     *
     * @return Task[]
     */
    public function findCompletedTasksRecent(User $owner, int $limit = 50): array
    {
        return $this->createCompletedTasksQueryBuilder($owner)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Find all tasks in a recurring chain (original + all instances).
     *
     * @param User   $owner          The task owner
     * @param string $originalTaskId The ID of the first task in the chain
     *
     * @return Task[] All tasks in the chain, ordered by created date
     */
    public function findRecurringChain(User $owner, string $originalTaskId): array
    {
        return $this->createQueryBuilder('t')
            ->where('t.owner = :owner')
            ->andWhere('t.id = :originalId OR t.originalTask = :originalId')
            ->setParameter('owner', $owner)
            ->setParameter('originalId', $originalTaskId)
            ->orderBy('t.createdAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Count completed tasks in a recurring chain.
     *
     * @param User   $owner          The task owner
     * @param string $originalTaskId The ID of the first task in the chain
     *
     * @return int Number of completed tasks
     */
    public function countCompletedInChain(User $owner, string $originalTaskId): int
    {
        $result = $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->where('t.owner = :owner')
            ->andWhere('t.id = :originalId OR t.originalTask = :originalId')
            ->andWhere('t.status = :completed')
            ->setParameter('owner', $owner)
            ->setParameter('originalId', $originalTaskId)
            ->setParameter('completed', Task::STATUS_COMPLETED)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $result;
    }

    /**
     * Count all tasks in a recurring chain.
     *
     * @param User   $owner          The task owner
     * @param string $originalTaskId The ID of the first task in the chain
     *
     * @return int Total number of tasks
     */
    public function countInChain(User $owner, string $originalTaskId): int
    {
        $result = $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->where('t.owner = :owner')
            ->andWhere('t.id = :originalId OR t.originalTask = :originalId')
            ->setParameter('owner', $owner)
            ->setParameter('originalId', $originalTaskId)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $result;
    }

    /**
     * Find all subtasks of a parent task.
     *
     * @param Task $parent The parent task
     *
     * @return Task[]
     */
    public function findSubtasksByParent(Task $parent): array
    {
        return $this->createQueryBuilder('t')
            ->select('t', 'p', 'tags')
            ->leftJoin('t.project', 'p')
            ->leftJoin('t.tags', 'tags')
            ->where('t.parentTask = :parent')
            ->setParameter('parent', $parent)
            ->orderBy('t.position', 'ASC')
            ->addOrderBy('t.createdAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Get the count of subtasks for a task (total and completed).
     *
     * @param Task $task The parent task
     *
     * @return array{total: int, completed: int}
     */
    public function getSubtaskCounts(Task $task): array
    {
        $result = $this->createQueryBuilder('t')
            ->select('COUNT(t.id) as total')
            ->addSelect('SUM(CASE WHEN t.status = :completed THEN 1 ELSE 0 END) as completedCount')
            ->where('t.parentTask = :parent')
            ->setParameter('parent', $task)
            ->setParameter('completed', Task::STATUS_COMPLETED)
            ->getQuery()
            ->getSingleResult();

        return [
            'total' => (int) $result['total'],
            'completed' => (int) ($result['completedCount'] ?? 0),
        ];
    }

    /**
     * Find top-level tasks (tasks without a parent) for an owner with filters.
     *
     * @param User $owner The task owner
     * @param array{
     *     status?: string,
     *     priority?: int,
     *     projectId?: string,
     *     search?: string,
     *     dueBefore?: string,
     *     dueAfter?: string,
     *     tagIds?: string[],
     *     isRecurring?: bool|null
     * } $filters
     *
     * @return Task[]
     */
    public function findTopLevelTasks(User $owner, array $filters = []): array
    {
        $qb = $this->createFilteredQueryBuilder($owner, $filters);
        $qb->andWhere('t.parentTask IS NULL');

        return $qb->getQuery()->getResult();
    }

    /**
     * Creates a QueryBuilder for top-level tasks (no parent) with advanced filtering.
     */
    public function createTopLevelFilteredQueryBuilder(
        User $owner,
        TaskFilterRequest $filterRequest,
        TaskSortRequest $sortRequest
    ): QueryBuilder {
        $qb = $this->createAdvancedFilteredQueryBuilder($owner, $filterRequest, $sortRequest);
        $qb->andWhere('t.parentTask IS NULL');

        return $qb;
    }

    /**
     * Find tasks by project, optionally including tasks from child projects.
     *
     * @param Project     $project                 The parent project
     * @param bool        $includeChildren         Whether to include tasks from child projects
     * @param bool        $includeArchivedProjects Whether to include tasks from archived child projects
     * @param string|null $status                  Optional status filter
     *
     * @return Task[]
     */
    public function findByProjectWithChildren(
        Project $project,
        bool $includeChildren = false,
        bool $includeArchivedProjects = false,
        ?string $status = null
    ): array {
        if (!$includeChildren) {
            return $this->findByProject($project, $status);
        }

        // Get descendant project IDs using the ProjectRepository
        /** @var ProjectRepository $projectRepository */
        $projectRepository = $this->getEntityManager()->getRepository(Project::class);
        $descendantIds = $projectRepository->getDescendantIds($project);

        // Include the parent project itself
        $projectIds = array_merge([$project->getId()], $descendantIds);

        // Build query with eager loading
        $qb = $this->createQueryBuilder('t')
            ->select('t', 'p', 'tags')
            ->leftJoin('t.project', 'p')
            ->leftJoin('t.tags', 'tags')
            ->where('t.project IN (:projectIds)')
            ->setParameter('projectIds', $projectIds)
            ->orderBy('t.position', 'ASC')
            ->addOrderBy('t.priority', 'DESC');

        if ($status !== null) {
            $qb->andWhere('t.status = :status')
                ->setParameter('status', $status);
        }

        if (!$includeArchivedProjects) {
            $qb->andWhere('p.isArchived = :archived')
                ->setParameter('archived', false);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Find tasks by owner with subtask counts using a subquery approach.
     * Returns an array of arrays with 'task' and 'subtaskCount' keys.
     * This avoids N+1 queries when displaying task lists with subtask counts.
     *
     * @param User        $owner  The task owner
     * @param string|null $status Optional status filter
     *
     * @return array<array{task: Task, subtaskCount: int}>
     */
    public function findByOwnerWithSubtaskCounts(User $owner, ?string $status = null): array
    {
        $qb = $this->createQueryBuilder('t')
            ->select('t', 'p', 'tags')
            ->addSelect('(SELECT COUNT(st.id) FROM App\Entity\Task st WHERE st.parentTask = t) as subtaskCount')
            ->leftJoin('t.project', 'p')
            ->leftJoin('t.tags', 'tags')
            ->where('t.owner = :owner')
            ->andWhere('t.parentTask IS NULL')
            ->setParameter('owner', $owner)
            ->orderBy('t.position', 'ASC')
            ->addOrderBy('t.priority', 'DESC')
            ->addOrderBy('t.createdAt', 'DESC');

        if ($status !== null) {
            $qb->andWhere('t.status = :status')
                ->setParameter('status', $status);
        }

        $results = $qb->getQuery()->getResult();

        // Convert to structured array
        $output = [];
        foreach ($results as $row) {
            $output[] = [
                'task' => $row[0],
                'subtaskCount' => (int) $row['subtaskCount'],
            ];
        }

        return $output;
    }
}
