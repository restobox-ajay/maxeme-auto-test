<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** QA #40: services saved before the Tax Class existed showed a blank class. A blank already meant GST + PST, so they are set to class S explicitly. */
final class Version20261217110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Services with no tax class get class S (GST+PST), what a blank already meant';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE maxeme_service SET tax_class_id = (SELECT id FROM maxeme_tax_class WHERE code = 'S' LIMIT 1) WHERE tax_class_id IS NULL AND EXISTS (SELECT 1 FROM maxeme_tax_class WHERE code = 'S')");
    }

    public function down(Schema $schema): void
    {
        // Not reversible: which services were blank before is not kept, and a blank meant the same as S.
    }
}
