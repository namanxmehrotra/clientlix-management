<?php

declare(strict_types=1);
/**
 * FOSSBilling.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license   Apache-2.0
 *
 * Copyright FOSSBilling 2022
 *
 * This source file is subject to the Apache-2.0 License that is bundled
 * with this source code in the file LICENSE
 */

namespace Clientlix\Mod\Seo\Api;

class Admin extends \Clientlix\Api\AbstractApi
{
    /**
     * Returns the IndexNow key, the last submit and the verification codes.
     */
    public function info($data): array
    {
        $this->checkPermissions('seo', 'view');

        return $this->getService()->getInfo();
    }

    /**
     * Submits the sitemap's addresses to IndexNow now.
     */
    public function submit($data = []): array
    {
        $this->checkPermissions('seo', 'manage');
        // Clientlix (Phase 7, #64): one engine (Service::ENGINES), the IndexNow hub by default.
        $engine = is_string($data['engine'] ?? null) ? $data['engine'] : 'indexnow';

        return $this->getService()->submit(true, $engine) ?? throw new \Clientlix\InformationException('Save the settings first to create the IndexNow key.');
    }

    /**
     * Saves the verification codes.
     *
     * @param array $data google_verification, bing_verification: the content value only, or empty
     */
    public function save_settings($data): bool
    {
        $this->checkPermissions('seo', 'manage_settings');
        $this->getService()->saveVerification($data);

        return true;
    }
}
