<?php

declare(strict_types=1);

namespace Talyvane\\Core\\Database;

/**
 * Explicit opt-in for migrations whose up() is safe to replay after partial DDL.
 * The runner may replay these migrations when their checksum changes.
 */
interface ResumableMigration extends Migration
{
}
