<?php

declare(strict_types=1);

namespace Clientlix\Doctrine;

use Clientlix\IpLogging;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;

/**
 * Clientlix (Phase 8, #254): a person's IP address on a Doctrine entity (a client, a ticket message) is saved by the
 * IP setting: whole, masked or not at all (Clientlix\IpLogging).
 */
final class IpMask
{
    public function __construct(private readonly \Pimple\Container $di)
    {
    }

    public function prePersist(PrePersistEventArgs $args): void
    {
        $entity = $args->getObject();
        $metadata = $args->getObjectManager()->getClassMetadata($entity::class);
        if (!$this->person($metadata->getTableName()) || !$metadata->hasField('ip')) {
            return;
        }
        $metadata->setFieldValue($entity, 'ip', IpLogging::store($this->di, $metadata->getFieldValue($entity, 'ip')));
    }

    public function preUpdate(PreUpdateEventArgs $args): void
    {
        $entity = $args->getObject();
        $table = $args->getObjectManager()->getClassMetadata($entity::class)->getTableName();
        if ($this->person($table) && $args->hasChangedField('ip')) {
            $args->setNewValue('ip', IpLogging::store($this->di, $args->getNewValue('ip')));
        }
    }

    private function person(string $table): bool
    {
        return in_array(trim($table, '`'), IpLogging::PERSON_TABLES, true);
    }
}
