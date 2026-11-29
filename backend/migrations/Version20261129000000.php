<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add reopen_reason and created_by_id to compliance_activity';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE compliance_activity
            ADD reopen_reason LONGTEXT DEFAULT NULL,
            ADD created_by_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE compliance_activity
            ADD CONSTRAINT FK_CA_CREATED_BY FOREIGN KEY (created_by_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_CA_CREATED_BY ON compliance_activity (created_by_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE compliance_activity DROP FOREIGN KEY FK_CA_CREATED_BY');
        $this->addSql('DROP INDEX IDX_CA_CREATED_BY ON compliance_activity');
        $this->addSql('ALTER TABLE compliance_activity DROP reopen_reason, DROP created_by_id');
    }
}
