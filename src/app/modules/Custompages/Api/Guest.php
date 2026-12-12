<?php

declare(strict_types=1);

namespace Clientlix\Mod\Custompages\Api;

/**
 * Clientlix: the published custom pages the viewer may open that show in the client-area menu or
 * footer (the Palisade theme's partial_menu and partials/footer).
 */
class Guest extends \Clientlix\Api\AbstractApi
{
    public function links(): array
    {
        return $this->getService()->getLinks();
    }

    /**
     * Clientlix (Phase 7, #396): staff's own links for a place of the client area (side or top), for this visitor.
     */
    public function menu_links($data = []): array
    {
        $place = in_array($data['place'] ?? 'side', \Clientlix\Mod\Custompages\MenuLinks::PLACES, true) ? (string) ($data['place'] ?? 'side') : 'side';

        return \Clientlix\Mod\Custompages\MenuLinks::forViewer($this->getDi(), $place, $this->di['auth']->isClientLoggedIn());
    }
}
