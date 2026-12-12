<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Clientlix\Mod\News\Controller;

class Admin implements \Clientlix\InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function fetchNavigation(): array
    {
        return [
            'subpages' => [
                [
                    'location' => 'support',
                    'index' => 900,
                    'label' => __trans('Announcements'),
                    'uri' => $this->di['url']->adminLink('news'),
                    'class' => '',
                ],
            ],
        ];
    }

    public function register(\Clientlix\App &$app): void
    {
        $app->get('/news', 'get_index', [], static::class);
        $app->get('/news/', 'get_index', [], static::class);
        $app->get('/news/index', 'get_index', [], static::class);
        $app->get('/news/index/', 'get_index', [], static::class);
        $app->get('/news/new', 'get_new', [], static::class);
        $app->get('/news/post/:id', 'get_post', ['id' => '[0-9]+'], static::class);
    }

    public function get_index(\Clientlix\App $app): string
    {
        $this->di['is_admin_logged'];

        return $app->render('mod_news_index');
    }

    public function get_new(\Clientlix\App $app): string
    {
        $this->di['is_admin_logged'];

        return $app->render('mod_news_post', ['post' => null]);
    }

    public function get_post(\Clientlix\App $app, $id): string
    {
        $api = $this->di['api_admin'];
        $post = $api->news_get(['id' => $id]);

        return $app->render('mod_news_post', ['post' => $post]);
    }
}
