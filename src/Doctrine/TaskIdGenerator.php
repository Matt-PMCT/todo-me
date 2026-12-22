<?php

declare(strict_types=1);

namespace App\Doctrine;

use App\Entity\Task;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Id\AbstractIdGenerator;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Uid\Factory\UuidFactory;

/**
 * Generates task IDs, but keeps the ID of a task that is being restored by an undo.
 */
#[AutoconfigureTag('doctrine.id_generator')]
final class TaskIdGenerator extends AbstractIdGenerator
{
    public function __construct(
        private readonly UuidFactory $uuidFactory,
    ) {
    }

    /**
     * @param Task $entity
     */
    public function generateId(EntityManagerInterface $em, $entity): string
    {
        return $entity->getId() ?? $this->uuidFactory->create()->toRfc4122();
    }
}
