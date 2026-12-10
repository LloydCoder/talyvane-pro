<?php
declare(strict_types=1);
namespace Talyvane\Core\Database;
use RuntimeException;
final class DatabaseConnectionException extends RuntimeException { public function __construct(){parent::__construct('Database connection failed. Check server availability and private database configuration.');} }
