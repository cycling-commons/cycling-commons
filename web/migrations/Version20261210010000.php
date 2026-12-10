<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The camera direction the Scout app sends with a photo (docs/specs/scout-app-link.md §4.1).
 */
final class Version20261210010000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'media_upload.bearing_deg';
    }

    #[\Override]
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE media_upload ADD bearing_deg SMALLINT DEFAULT NULL');
        $this->addSql('ALTER TABLE media_upload ADD CONSTRAINT media_upload_bearing_deg_range CHECK (bearing_deg BETWEEN 0 AND 359)');
        $this->addSql("COMMENT ON COLUMN media_upload.bearing_deg IS 'Camera direction in whole degrees from north, as the Scout app sent it; null when not sent.'");
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE media_upload DROP bearing_deg');
    }
}
