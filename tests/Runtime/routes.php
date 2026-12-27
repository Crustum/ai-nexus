<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Cake\Http\Response;
use Crustum\AiNexus\AiNexus;

/*
 * Runtime qualification route for the disposable qualification application.
 *
 * Reports the worker identity and the dashboard streaming flag so check.py can
 * compare observed delivery against the advertised capability. Test-only;
 * do not install in a real application's deployed routes.
 *
 * @var \Cake\Routing\RouteBuilder $routes
 */
$routes->get('/runtime-info', function (): Response {
    $info = [
        'sapi' => PHP_SAPI,
        'php' => PHP_VERSION,
        'pid' => getmypid(),
        'streaming' => AiNexus::streams(),
        'buffering' => ini_get('output_buffering'),
        'framework' => Configure::version(),
    ];

    return new Response(['body' => (string)json_encode($info), 'type' => 'json']);
});
