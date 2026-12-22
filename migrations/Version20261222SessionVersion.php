<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222SessionVersion extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add a session version, raised to sign a user out everywhere';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users ADD session_version INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users DROP COLUMN session_version');
    }
}
