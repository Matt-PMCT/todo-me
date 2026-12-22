<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222LoginProtection extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Count failed logins from the first failure, and mark existing accounts as verified';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users RENAME COLUMN last_failed_login_at TO first_failed_login_at');
        // Unverified accounts no longer get reminders, and verification emails were never sent before
        $this->addSql('UPDATE users SET email_verified = true');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users RENAME COLUMN first_failed_login_at TO last_failed_login_at');
    }
}
