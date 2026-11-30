<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Add an opaque revision marker without rewriting existing settings or secrets. */
final class Version20261129114401 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $schema->getTable('symsvel_settings')->addColumn('value_revision', 'string', ['length' => 32, 'notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        // Reusing a pre-migration marker would revive external proofs after a downgrade.
        $this->throwIrreversibleMigrationException('Setting revision history cannot be removed safely.');
    }
}
