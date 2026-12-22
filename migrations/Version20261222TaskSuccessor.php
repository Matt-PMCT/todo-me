<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222TaskSuccessor extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Link each repeating task to the one that created it, so completing twice makes no second copy';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tasks ADD previous_task_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE tasks ADD CONSTRAINT fk_tasks_previous FOREIGN KEY (previous_task_id) REFERENCES tasks (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_50586597BC2D6B55 ON tasks (previous_task_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tasks DROP COLUMN previous_task_id');
    }
}
