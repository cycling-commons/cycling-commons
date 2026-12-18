<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A rider who voted gets one email per round, three days before voting
 * closes, unless they turned it off (`users.vote_reminders`). One row per
 * account and round (`season_vote_reminder`) makes a daily run mail nobody
 * twice; the rows go with the account.
 *
 * @see docs/specs/route-domain.md §8d
 */
final class Version20261218020000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'users.vote_reminders; season_vote_reminder';
    }

    #[\Override]
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users ADD vote_reminders BOOLEAN DEFAULT true NOT NULL');
        $this->addSql('CREATE TABLE season_vote_reminder (user_id INT NOT NULL, round_start DATE NOT NULL, sent_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (user_id, round_start))');
        $this->addSql('ALTER TABLE season_vote_reminder ADD CONSTRAINT fk_season_vote_reminder_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE season_vote_reminder');
        $this->addSql('ALTER TABLE users DROP vote_reminders');
    }
}
