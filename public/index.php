<?php

declare(strict_types=1);

use Talyvane\\Core\\Http\\Request;
use Talyvane\\Core\\Http\\Response;
use Talyvane\\Core\\Http\\Router;
use Talyvane\\Core\\Security\\SecurityHeaders;

require dirname(__DIR__) . '/app/Core/Autoload.php';

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
SecurityHeaders::apply();

$router = new Router();
$router->get('/', static fn (Request $request): Response => Response::html(<<<'HTML'
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex,nofollow">
  <title>Talyvane Pro — Engineering Foundation</title>
</head>
<body>
  <main>
    <h1>Talyvane Pro</h1>
    <p>The independent engineering foundation is being built.</p>
  </main>
</body>
</html>
HTML));

try {
    $router->dispatch(Request::fromGlobals())->send();
} catch (Throwable $exception) {
    $reference = bin2hex(random_bytes(8));
    error_log(sprintf('Unhandled application exception [%s] (%s)', $reference, $exception::class));
    Response::text('Internal Server Error. Reference: ' . $reference, 500)->send();
}
