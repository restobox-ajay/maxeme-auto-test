<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Doctrine\SqliteMigrationIntrospection;
use App\Entity\AppSetting;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Site-wide JS widgets move from maxeme.page_scripts (config/packages/maxeme.yaml) to the Tech Support
 * setting page_scripts, so tech support can swap the embed code in Settings without a deploy. Seeded
 * with the widget the YAML list loaded.
 */
final class Version20261203120000 extends AbstractMigration
{
    use SqliteMigrationIntrospection;

    private const SEED = '<script src="https://sites.delivery.ideatest.ca/embed.js" data-site="b95bc68f-f047-4559-9bf7-db7c1744b978" async></script>';

    public function getDescription(): string
    {
        return 'Seed the page_scripts app setting (site-wide JS widgets, Tech Support only).';
    }

    public function up(Schema $schema): void
    {
        if (!$this->tableExists('app_setting')) {
            return;
        }

        $this->addSql(
            "INSERT INTO app_setting (setting_key, name, setting_value, description, visibility, created_at, updated_at)
             SELECT 'page_scripts', 'Page Scripts', :value, :description, :visibility, CURRENT_TIMESTAMP, NULL
             WHERE NOT EXISTS (SELECT 1 FROM app_setting WHERE setting_key = 'page_scripts')",
            [
                'value' => self::SEED,
                'description' => 'HTML pasted at the end of every page (not PDFs or emails) — the embed code of '
                    . 'third-party JS widgets, e.g. <script src="…" async></script>. Printed as is, so only '
                    . 'paste code from a widget provider you trust. Blank = no widgets.',
                'visibility' => AppSetting::VISIBILITY_TECH_SUPPORT,
            ],
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM app_setting WHERE setting_key = 'page_scripts'");
    }
}
