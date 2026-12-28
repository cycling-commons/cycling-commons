<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Catalog\RegionDerivations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Every region has a drawn shape (map-and-search.md §4.6): a country with land
 * on both sides of the date line is measured across it, and a region's largest
 * part stays however small. Defines the pipeline's refresh function again with
 * the same SQL and draws every region again.
 */
final class Version20261228010000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'region.silhouette: every region keeps a shape, also over the date line; region_silhouettes_refresh() again';
    }

    #[\Override]
    public function up(Schema $schema): void
    {
        $this->addSql(Version20261025010000::refreshFunction());
        $this->addSql(RegionDerivations::silhouetteSql());
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        // The shapes stay: an older app draws them too.
    }
}
