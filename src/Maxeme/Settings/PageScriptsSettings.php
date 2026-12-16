<?php

declare(strict_types=1);

namespace App\Maxeme\Settings;

use App\Entity\AppSetting;
use App\Maxeme\Audit\ActivityRecorder;
use App\Service\AppSettings;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Tech Support › Page Scripts: the embed code of third-party JS widgets, printed as is at the end of
 * every page (templates/base.html.twig; not PDFs or emails). A Tech Support setting: raw HTML on every
 * page, the login screen included, is the operator's to change, not the store's. Blank = no widgets.
 */
final class PageScriptsSettings
{
    public const KEY = 'page_scripts';
    private const MAX_LENGTH = 20000;

    public function __construct(
        private readonly AppSettings $appSettings,
        private readonly EntityManagerInterface $entityManager,
        private readonly ActivityRecorder $activity,
    ) {
    }

    public function pageScripts(): string
    {
        $setting = $this->entityManager->getRepository(AppSetting::class)->findOneBy(['settingKey' => self::KEY]);

        return (string) $setting?->getSettingValue();
    }

    /** @return ?string the error, or null once saved */
    public function save(string $value): ?string
    {
        $value = trim(str_replace("\r\n", "\n", $value));
        // Characters, as the message says (#852): strlen() counted bytes and refused multibyte content early.
        if (mb_strlen($value) > self::MAX_LENGTH) {
            return sprintf('Page scripts can be at most %d characters.', self::MAX_LENGTH);
        }

        $before = $this->pageScripts();
        $setting = $this->entityManager->getRepository(AppSetting::class)->findOneBy(['settingKey' => self::KEY])
            ?? (new AppSetting())->setSettingKey(self::KEY);
        $setting->setName('Page Scripts')
            ->setSettingValue($value !== '' ? $value : null)
            ->setDescription('HTML pasted at the end of every page (not PDFs or emails) — the embed code of third-party JS widgets. Blank = no widgets.')
            ->setVisibility(AppSetting::VISIBILITY_TECH_SUPPORT)
            ->touch();
        $this->entityManager->persist($setting);
        $this->entityManager->flush();
        $this->appSettings->clearCache();
        $this->activity->settingsChanged('page scripts', ['page scripts' => $before], ['page scripts' => $value]);

        return null;
    }
}
