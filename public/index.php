<?php

declare(strict_types=1);

use Talyvane\Core\Http\Request;
use Talyvane\Core\Http\Response;
use Talyvane\Core\Http\Router;
use Talyvane\Core\Security\SecurityHeaders;
use Talyvane\Presentation\ViewRenderer;

require dirname(__DIR__) . '/app/Core/Autoload.php';

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
SecurityHeaders::apply();

try {
    $request = Request::fromGlobals();
    $views = new ViewRenderer();
    $router = new Router();
    $router->get('/', static function (Request $request) use ($views): Response {
        return Response::html($views->render('home'));
    });
    $router->get('/services', static function (Request $request) use ($views): Response {
        return Response::html($views->render('services'));
    });

    $response = $router->dispatch($request);
    if ($response->status() === 404) {
        $notFound = Response::html($views->render('not-found'), 404);
        $response = $request->method() === 'HEAD'
            ? new Response('', 404, $notFound->headers())
            : $notFound;
    }
    $response->send();
} catch (Throwable $exception) {
    error_log('Unhandled request exception: ' . $exception::class);
    Response::text('The service is temporarily unavailable.', 500)->send();
}
