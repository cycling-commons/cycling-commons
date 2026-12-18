<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A season vote counts from the moment it is cast; the rider can reorder or
 * remove it until voting closes. The ballot has no draft and no submit, so
 * `season_vote.submitted_at` goes. Votes cast and not yet submitted in the
 * open round count from now on.
 *
 * @see docs/specs/route-domain.md §8c, §8d
 */
final class Version20261218010000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'season_vote: drop submitted_at, every vote counts once cast';
    }

    #[\Override]
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE season_vote DROP submitted_at');
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE season_vote ADD submitted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('UPDATE season_vote SET submitted_at = created_at');
    }
}
