<?php

declare(strict_types=1);

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ReportBuilderBundle\Migrations;

use App\Doctrine\AbstractMigration;
use Doctrine\DBAL\Schema\Schema;

/**
 * Tables for saved report definitions and the teams they are shared with.
 */
final class Version20261231170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Creates the tables of the report builder';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE kimai2_report_builder_reports (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, name VARCHAR(100) NOT NULL, description LONGTEXT DEFAULT NULL, visibility VARCHAR(10) NOT NULL, settings JSON NOT NULL COMMENT \'(DC2Type:json)\', created_at DATETIME NOT NULL, modified_at DATETIME NOT NULL, INDEX IDX_B816FEB6A76ED395 (user_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE kimai2_report_builder_reports_teams (report_id INT NOT NULL, team_id INT NOT NULL, INDEX IDX_9952777B4BD2A4C0 (report_id), INDEX IDX_9952777B296CD8AE (team_id), PRIMARY KEY(report_id, team_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE kimai2_report_builder_reports ADD CONSTRAINT FK_RB_REPORT_USER FOREIGN KEY (user_id) REFERENCES kimai2_users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE kimai2_report_builder_reports_teams ADD CONSTRAINT FK_RB_TEAMS_REPORT FOREIGN KEY (report_id) REFERENCES kimai2_report_builder_reports (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE kimai2_report_builder_reports_teams ADD CONSTRAINT FK_RB_TEAMS_TEAM FOREIGN KEY (team_id) REFERENCES kimai2_teams (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE kimai2_report_builder_reports_teams');
        $this->addSql('DROP TABLE kimai2_report_builder_reports');
    }
}
