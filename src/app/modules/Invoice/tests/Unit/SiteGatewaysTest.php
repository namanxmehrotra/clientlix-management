<?php

declare(strict_types=1);

/**
 * Clientlix: a new payment starts only with a gateway the site offers (Clientlix\Site::visible()): the invoice's
 * site for paying an invoice, the site the payer is on for the gateway list.
 */

use Clientlix\Mod\Invoice\Service;
use Clientlix\Mod\Invoice\ServicePayGateway;

use function Tests\Helpers\container;
use function Tests\Helpers\offeringSite;

function siteGateway(int $id, string $name): Model_PayGateway
{
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    $gateway->id = $id;
    $gateway->name = $name;
    $gateway->enabled = 1;

    return $gateway;
}

test('paying an invoice with an enabled gateway its site does not offer is refused before the gateway is asked', function (): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = 5;
    $db = Mockery::mock(Clientlix\Database::class);
    $db->allows('findOne')->andReturn($invoice);
    $db->allows('load')->andReturn(siteGateway(2, 'Stripe'));
    $di = container();
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = ''): object => $sub === 'PayGateway' || $sub === 'Subscription'
        ? throw new LogicException('the gateway was asked')
        : Mockery::mock()->shouldIgnoreMissing());
    offeringSite($di, ['gateway' => [3]]);
    $service = new Service();
    $service->setDi($di);

    expect(fn (): array => $service->processInvoice(['hash' => 'abc', 'gateway_id' => 2]))
        ->toThrow(Clientlix\InformationException::class, 'Payment method not found');
});

test('the gateway list shows the gateways the site offers; without a site module all of them', function (?array $offered, array $pairs): void {
    $db = Mockery::mock(Clientlix\Database::class);
    $db->allows('find')->andReturn([siteGateway(2, 'Stripe'), siteGateway(3, 'Bank transfer')]);
    $di = container();
    $di['db'] = $db;
    if ($offered !== null) {
        offeringSite($di, ['gateway' => $offered]);
    }
    $service = new ServicePayGateway();
    $service->setDi($di);

    expect($service->getActive(['format' => 'pairs']))->toBe($pairs);
})->with([
    'no site module' => [null, [2 => 'Stripe', 3 => 'Bank transfer']],
    'site B offers the bank transfer' => [[3], [3 => 'Bank transfer']],
]);
