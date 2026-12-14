<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Clientlix\Api;

use Clientlix\Exception;
use Clientlix\InformationException;
use Clientlix\InjectionAwareInterface;
use Clientlix\Validation\Api\RequiredParams;
use Pimple\Container;

final class Dispatcher implements InjectionAwareInterface
{
    protected ?Container $di = null;

    public function setDi(Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Container
    {
        return $this->di;
    }

    public function dispatch(object $identity, string $method, array $data = []): mixed
    {
        return $this->dispatchWithArguments($identity, $method, [$data]);
    }

    public function dispatchWithArguments(object $identity, string $method, array $arguments = []): mixed
    {
        if (!str_contains($method, '_')) {
            throw new Exception('Method :method must contain underscore', [':method' => $method], 710);
        }

        $role = Identity::typeFromObject($identity);
        $parts = explode('_', $method);
        $mod = strtolower($parts[0]);
        unset($parts[0]);
        $methodName = implode('_', $parts);

        if (empty($mod)) {
            throw new Exception('Invalid module name', null, 714);
        }

        // Clientlix core patch: methods starting with "_" are helpers of the API class (such as _getService), not calls.
        if (str_starts_with($methodName, '_')) {
            throw new Exception(':type API call :method does not exist in module :module', [':type' => ucfirst($role), ':method' => $methodName, ':module' => $mod], 740);
        }

        $extensionService = $this->getDi()['mod']('extension')->getService();
        if (!$extensionService->isExtensionActive('mod', $mod)) {
            throw new Exception('Clientlix module :mod is not installed/activated', [':mod' => $mod], 715);
        }

        /*
         * Disable permission checks when an update is pending finalization.
         *
         * This is to make sure update finalization still works when there are changes to the
         * permission system and patches need to be applied before everything starts working again.
         */
        // Clientlix core patch: the admin layout builds its menu with extension_get_navigation and asks
        // system_is_allowed before showing links. Both answer only for the caller, so every staff
        // member may call them; without this only Super Administrators could open the admin area.
        $clientlixArgs = isset($arguments[0]) && is_array($arguments[0]) ? $arguments[0] : [];
        // system_template_exists only says whether an admin template file exists (order and product pages ask it).
        // Clientlix core patch: extension_config_get/config_save check the module's own "Manage settings" permission (hasManagePermission()):
        // without this, that permission did nothing for staff without Extensions access.
        // Clientlix core patch: product_translations_get checks the permission of each kind's own module (help desks:
        // Support, order form questions: Form Builder), so their pages work for staff without Products access.
        $clientlixOpenCall = in_array(strtolower($method), ['extension_get_navigation', 'system_template_exists', 'extension_config_get', 'extension_config_save', 'product_translations_get'], true)
            || (strtolower($method) === 'system_is_allowed' && is_string($clientlixArgs['mod'] ?? null)
                && preg_match('/^[a-z][a-z0-9_]*$/', $clientlixArgs['mod']) === 1);
        if ($role === 'admin' && !$clientlixOpenCall && !$this->isAllowedAdminFinalizationCall($mod, $method)) {
            $staffService = $this->getDi()['mod_service']('Staff');
            if (!$staffService->hasPermission($identity, $mod)) {
                throw new Exception('You do not have access to the :mod module', [':mod' => $mod], 725);
            }
        }

        // Clientlix core patch: class_exists() loads the module's code; a module that cannot run here answers why (Module::cannotRun()).
        if (($reason = $this->getDi()['mod']($mod)->cannotRun()) !== null) {
            throw new \Clientlix\InformationException(...$reason);
        }
        $apiClass = '\Clientlix\Mod\\' . ucfirst($mod) . '\Api\\' . ucfirst($role);
        if (!class_exists($apiClass)) {
            throw new Exception(':type API call :method does not exist in module :module', [':type' => ucfirst($role), ':method' => $methodName, ':module' => $mod], 740);
        }

        $api = new $apiClass();
        if (!$api instanceof AbstractApi) {
            throw new Exception('Api class must be an instance of Clientlix\Api\AbstractApi', null, 730);
        }

        $module = $this->getDi()['mod']($mod);
        $api->setDi($this->di);
        $api->setMod($module);
        $api->setIdentity($identity);
        $api->setIp($this->getDi()['request']->getClientIp());
        if ($module->hasService()) {
            $api->setService($this->getDi()['mod_service']($mod));
        }

        if (!method_exists($api, $methodName) || !is_callable([$api, $methodName])) {
            $reflector = new \ReflectionClass($api);
            if (!$reflector->hasMethod('__call')) {
                throw new Exception(':type API call :method does not exist in module :module', [':type' => ucfirst($role), ':method' => $methodName, ':module' => $mod], 740);
            }
        }

        // Clientlix core patch: authorized users. A signed-in authorized user makes only the client
        // calls the user's permissions allow, and gets the profile and dashboard trimmed to them
        // (modules/Client/Users.php CALLS).
        $clientlixUsers = $role === 'client';
        if ($clientlixUsers) {
            \Clientlix\Mod\Client\Users::checkCall($this->getDi(), $identity, $mod, $methodName, isset($arguments[0]) && is_array($arguments[0]) ? $arguments[0] : []);
        }

        $data = isset($arguments[0]) && is_array($arguments[0]) ? $arguments[0] : [];

        // Clientlix core patch: staff work only on the sites a site module opens to them (Clientlix\Site::staffSites()).
        if ($role === 'admin' && !($identity instanceof \Model_Admin && $identity->isCron())) {
            // Clientlix core patch (Phase 10): an authenticator app or passkey required of staff, set up first.
            \Clientlix\Mod\Clientlix\StaffMfa::checkCall($this->getDi(), $identity, $mod, $methodName);
            // Phase 10 (#68): risky actions need a recent confirmation (Clientlix/StepUp.php).
            \Clientlix\Mod\Clientlix\StepUp::checkCall($this->getDi(), $identity, $mod, $methodName);
            StaffSiteCheck::check($this->getDi(), $mod, $methodName, $data);
        }

        // Clientlix core patch: a site that keeps its records apart (Clientlix\Site::recordScope()) serves client calls on
        // its own services and tickets only: every client call names a service by `order_id`, a support call a ticket by `ticket_id`.
        if ($role === 'client' && ((isset($data['order_id']) && is_scalar($data['order_id']) && !\Clientlix\Site::recordInScope($this->getDi(), 'order', (int) $data['order_id']))
            || ($mod === 'support' && isset($data['ticket_id']) && is_scalar($data['ticket_id']) && !\Clientlix\Site::recordInScope($this->getDi(), 'ticket', (int) $data['ticket_id'])))) {
            throw new \Clientlix\InformationException(isset($data['order_id']) ? 'Order not found' : 'Ticket not found', [], 404);
        }

        // Clientlix core patch: store gate. Guest and client calls that show or fill the store
        // (products, cart, checkout, domain search) run only when the Clientlix module opens the
        // store to the caller (modules/Clientlix/Service.php "Store gate").
        if ($role !== 'admin') {
            $gate = \Clientlix\Mod\Clientlix\Service::storeGate($this->getDi(), $role, $mod, $methodName, $identity, $data);
            if ($gate !== null) {
                return $gate['result'];
            }
        }

        $this->validateRequiredParams($api, $methodName, $data);

        $result = $api->{$methodName}(...$this->normalizeArguments($api, $methodName, $arguments));

        // Clientlix core patch: authorized users (see above): what the call returns, trimmed.
        // Clientlix core patch: authorized users. Staff see which user wrote a ticket message.
        if ($role === 'admin') {
            $result = \Clientlix\Mod\Client\Users::filterAdminResult($this->getDi(), $mod, $methodName, $result);
        }

        return $clientlixUsers ? \Clientlix\Mod\Client\Users::filterResult($this->getDi(), $identity, $mod, $methodName, $result) : $result;
    }

    private function isAllowedAdminFinalizationCall(string $class, string $method): bool
    {
        $finalization = $this->di['update_finalization'];

        return $finalization->isRequired() && $finalization->isAdminApiCallAllowed($class, $method);
    }

    /**
     * Validate required parameters for an API method using attributes.
     *
     * @param AbstractApi $api        The API instance
     * @param string      $methodName The method name
     * @param array       $data       The data array passed to the method
     *
     * @throws InformationException If required parameters are missing
     */
    public function validateRequiredParams(AbstractApi $api, string $methodName, array $data): void
    {
        try {
            $reflection = new \ReflectionMethod($api, $methodName);
        } catch (\ReflectionException) {
            return;
        }

        $attributes = $reflection->getAttributes(RequiredParams::class);

        foreach ($attributes as $attribute) {
            $instance = $attribute->newInstance();

            foreach ($instance->params as $paramName => $errorMessage) {
                if (!isset($data[$paramName])) {
                    throw new InformationException($errorMessage);
                }

                if (is_string($data[$paramName]) && strlen(trim($data[$paramName])) === 0) {
                    throw new InformationException($errorMessage);
                }

                if (!is_numeric($data[$paramName]) && empty($data[$paramName])) {
                    throw new InformationException($errorMessage);
                }
            }
        }
    }

    private function normalizeArguments(AbstractApi $api, string $methodName, array $arguments): array
    {
        try {
            $reflection = new \ReflectionMethod($api, $methodName);
        } catch (\ReflectionException) {
            return $arguments;
        }

        if (!empty($arguments) && $arguments !== [[]]) {
            return $arguments;
        }

        $parameters = $reflection->getParameters();
        if (empty($parameters)) {
            return [];
        }

        $firstParameter = $parameters[0];
        if ($firstParameter->isOptional()) {
            if ($arguments === [[]] && $firstParameter->isDefaultValueAvailable() && is_array($firstParameter->getDefaultValue())) {
                return $arguments;
            }

            return [];
        }

        return [[]];
    }
}
