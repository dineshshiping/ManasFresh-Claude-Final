<?php

declare(strict_types=1);

namespace ManasFresh\Install;

/** A migration/installation failure whose message is safe and actionable for the operator. */
final class MigrationException extends \RuntimeException
{
}
