<?php

declare(strict_types=1);

/**
 * Clientlix: the store's queries keep only the products a site offers (visible_ids, Clientlix\Site::visible()),
 * before paginating; null keeps every product, an empty list none.
 */

use Clientlix\Mod\Product\Entity\Product;
use Clientlix\Mod\Product\Entity\ProductCategory;
use Clientlix\Mod\Product\Repository\ProductCategoryRepository;
use Clientlix\Mod\Product\Repository\ProductRepository;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;

/** A store with category "Hosting" (products 1 and 2) and category "Mail" (product 3), in SQLite. */
function siteProductsStore(): EntityManager
{
    $config = ORMSetup::createAttributeMetadataConfig(paths: [dirname(__DIR__, 3) . '/Entity'], isDevMode: true);
    $config->setProxyDir(sys_get_temp_dir());
    $config->setProxyNamespace('ClientlixTestProxies');
    $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);
    (new SchemaTool($em))->createSchema([$em->getClassMetadata(Product::class), $em->getClassMetadata(ProductCategory::class)]);
    foreach (['Hosting', 'Mail'] as $title) {
        $em->persist((new ProductCategory())->setTitle($title));
    }
    $em->flush();
    foreach ([['Small', 1], ['Large', 1], ['Mailbox', 2]] as $i => [$title, $category]) {
        $em->persist((new Product())->setTitle($title)->setProductCategoryId($category)->setPriority($i)->setType('custom'));
    }
    $em->flush();

    return $em;
}

test('the store list and pairs keep only the products the site offers; without a limit every product', function (?array $offered, array $titles): void {
    $em = siteProductsStore();
    $products = new ProductRepository($em, $em->getClassMetadata(Product::class));
    $filters = ['status' => 'enabled', 'show_hidden' => false, 'visible_ids' => $offered];

    $listed = array_map(fn (Product $p): string => (string) $p->getTitle(), $products->getSearchQueryBuilder($filters)->getQuery()->getResult());

    expect($listed)->toBe($titles)
        ->and(array_values($products->getPairs($filters + ['products_only' => true, 'active_only' => true])))->toBe($titles);
})->with([
    'no site module' => [null, ['Small', 'Large', 'Mailbox']],
    'site B offers 2 and 3' => [[2, 3], ['Large', 'Mailbox']],
    'a site that offers none' => [[], []],
]);

test('the store categories are those with a product the site offers', function (?array $offered, array $titles): void {
    $em = siteProductsStore();
    $categories = new ProductCategoryRepository($em, $em->getClassMetadata(ProductCategory::class));

    $listed = array_map(fn (ProductCategory $c): string => (string) $c->getTitle(), $categories->getEnabledVisibleSearchQueryBuilder($offered)->getQuery()->getResult());

    expect($listed)->toBe($titles);
})->with([
    'no site module' => [null, ['Hosting', 'Mail']],
    'site B offers only the mailbox' => [[3], ['Mail']],
    'a site that offers none' => [[], []],
]);
