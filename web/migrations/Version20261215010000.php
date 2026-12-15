<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The last elevation check's answer per country, for the Countries desk (moderation-and-contribution.md §5.7).
 */
final class Version20261215010000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'country.elevation_checked_at and elevation_has_dem';
    }

    #[\Override]
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE country ADD elevation_checked_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE country ADD elevation_has_dem BOOLEAN DEFAULT NULL');
        $this->addSql("COMMENT ON COLUMN country.elevation_checked_at IS 'When app:country:check-elevation last recorded an answer for this country; null when none was recorded.'");
        $this->addSql("COMMENT ON COLUMN country.elevation_has_dem IS 'The last elevation check''s answer: true when the instance gave heights, false when it gave none; null when none was recorded.'");
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE country DROP elevation_checked_at');
        $this->addSql('ALTER TABLE country DROP elevation_has_dem');
    }
}
