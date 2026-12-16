<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Doctrine\SqliteMigrationIntrospection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A repair order keeps what it was taxed by, like paper: each service and each of its lines freezes the
 * taxes it carries (charges_gst / charges_pst) instead of reading its Tax Class live on every recalculation.
 * Existing rows take what their class says today (LineTax: a missing or unknown class is taxed both), which
 * is what every stored total was last calculated with.
 */
final class Version20261216090000 extends AbstractMigration
{
    use SqliteMigrationIntrospection;

    public function getDescription(): string
    {
        return 'Repair order services and lines: the taxes each carries, frozen';
    }

    public function up(Schema $schema): void
    {
        foreach (['maxeme_repair_order_job', 'maxeme_repair_order_job_line'] as $table) {
            foreach (['charges_gst', 'charges_pst'] as $column) {
                if (!$this->columnExists($table, $column)) {
                    $this->addSql(sprintf('ALTER TABLE %s ADD COLUMN %s BOOLEAN DEFAULT 1 NOT NULL', $table, $column));
                }
            }
        }

        // Services: their catalogue service's class (none: both).
        $this->backfill('maxeme_repair_order_job', 'j', '(SELECT s.tax_class_id FROM maxeme_service s WHERE s.id = j.service_id)');

        // Lines: labour / government fee by their class, a part by its product's sales tax code; sublet and discount lines take their service's.
        $this->backfill('maxeme_repair_order_job_line', 'j', "CASE j.type
            WHEN 'labour' THEN (SELECT x.tax_class_id FROM maxeme_labour x WHERE x.id = j.labour_id)
            WHEN 'govt_fee' THEN (SELECT x.tax_class_id FROM maxeme_govt_fee x WHERE x.id = j.govt_fee_id)
            WHEN 'part' THEN (SELECT c.id FROM maxeme_tax_class c WHERE c.code = (SELECT p.sales_tax_code FROM product_core p WHERE p.id = j.product_id))
            ELSE NULL END");
        $this->addSql("UPDATE maxeme_repair_order_job_line SET charges_gst = (SELECT sj.charges_gst FROM maxeme_repair_order_job sj WHERE sj.id = maxeme_repair_order_job_line.job_id), charges_pst = (SELECT sj.charges_pst FROM maxeme_repair_order_job sj WHERE sj.id = maxeme_repair_order_job_line.job_id) WHERE type IN ('sublet', 'discount')");
    }

    public function down(Schema $schema): void
    {
        foreach (['maxeme_repair_order_job_line', 'maxeme_repair_order_job'] as $table) {
            $this->addSql(sprintf('ALTER TABLE %s DROP COLUMN charges_pst', $table));
            $this->addSql(sprintf('ALTER TABLE %s DROP COLUMN charges_gst', $table));
        }
    }

    /** Sets $table's flags from the Tax Class id $classId evaluates to for each row (NULL: taxed both). */
    private function backfill(string $table, string $alias, string $classId): void
    {
        $has = static fn (string $code): string => sprintf("CASE WHEN (%s) IS NULL THEN 1 WHEN EXISTS (SELECT 1 FROM maxeme_tax_class_rate cr JOIN maxeme_tax_rate r ON r.id = cr.tax_rate_id WHERE cr.tax_class_id = (%s) AND UPPER(r.code) = '%s') THEN 1 ELSE 0 END", $classId, $classId, $code);
        $this->addSql(sprintf('UPDATE %s AS %s SET charges_gst = %s, charges_pst = %s', $table, $alias, $has('GST'), $has('PST')));
    }
}
