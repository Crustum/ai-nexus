<?php
declare(strict_types=1);

namespace Crustum\AiNexus;

use Cake\Core\Configure;
use Composer\InstalledVersions;
use OutOfBoundsException;

/**
 * Static value surface for the AiNexus plugin.
 *
 * Holds no services and touches no container: version metadata, the streaming
 * capability rule shared with the chat emitter, and the frontend bootstrap
 * variables.
 *
 * Access control is deliberately not part of this surface. The host
 * application owns authentication and authorization (for example cakedc/users
 * on top of cakephp/authorization) and applies its own middleware to the
 * dashboard scope through the `AiNexus.ui.middleware` configuration key.
 */
class AiNexus
{
    /**
     * Fallback version, used only when Composer metadata is unavailable.
     */
    public const VERSION = '0.1.0';

    /**
     * The installed AiNexus version.
     *
     * @return string
     */
    public static function version(): string
    {
        if (!class_exists(InstalledVersions::class)) {
            return static::VERSION;
        }

        try {
            return ltrim(InstalledVersions::getPrettyVersion('crustum/ai-nexus') ?? static::VERSION, 'v');
        } catch (OutOfBoundsException) {
            return static::VERSION;
        }
    }

    /**
     * Whether this deployment can stream a response as it is produced.
     *
     * Swoole, FrankenPHP, and RoadRunner workers forward echoed chunks through
     * their own buffers; native flush support alone cannot determine whether
     * the response streams. Delegated to the capability rule so the answer
     * shown to the user and the behaviour on the wire come from one rule.
     *
     * @return bool
     */
    public static function streams(): bool
    {
        if (static::flushesUnder(PHP_SAPI)) {
            return true;
        }

        return static::streamsUnder(PHP_SAPI, static::workerClient());
    }

    /**
     * Whether a given SAPI can push bytes to a client as they are written.
     *
     * CLI adapters own their output buffers. They may stream through a worker
     * chunk producer, but must not receive native flush calls.
     *
     * @param string $sapi SAPI name.
     * @return bool
     */
    public static function flushesUnder(string $sapi): bool
    {
        return !in_array($sapi, ['cli', 'phpdbg', 'embed'], true);
    }

    /**
     * Whether a given SAPI and worker client stream a response as produced.
     *
     * Mirrors the emitter rule so the dashboard and the wire never disagree.
     * The client is the Stimulus bridge class forwarding the chunks; unknown
     * adapters stay buffered.
     *
     * @param string $sapi SAPI name.
     * @param ?string $workerClient Stimulus bridge client class, if any serves this request.
     * @return bool
     */
    public static function streamsUnder(string $sapi, ?string $workerClient = null): bool
    {
        return static::flushesUnder($sapi)
            || ($sapi === 'cli' && in_array($workerClient, static::streamingWorkerClients(), true));
    }

    /**
     * Whether this deployment runs inside a Stimulus worker request.
     *
     * True while a Stimulus worker handles a request, regardless of server.
     * False everywhere else, including the CLI test harness. Guarded by class
     * existence so this package never requires the Stimulus plugin.
     *
     * @return bool
     */
    public static function runsUnderWorker(): bool
    {
        $holder = 'Crustum\\Stimulus\\Http\\CurrentApplication';

        return class_exists($holder) && $holder::getRequest() !== null;
    }

    /**
     * Bridge clients that forward streamed chunks under workers.
     *
     * Swoole, FrankenPHP, and RoadRunner workers each drive the response chunk
     * producer from the worker envelope, so all three stream incrementally.
     * Unknown adapters stay buffered rather than claiming live updates.
     *
     * @return list<string>
     */
    protected static function streamingWorkerClients(): array
    {
        return [
            'Crustum\\Stimulus\\Bridge\\Swoole\\SwooleClient',
            'Crustum\\Stimulus\\Bridge\\FrankenPhp\\FrankenPhpClient',
            'Crustum\\Stimulus\\Bridge\\RoadRunner\\RoadRunnerClient',
        ];
    }

    /**
     * Worker client serving the current request, if any can be determined.
     *
     * Maps the Stimulus server configuration to the bridge client class the
     * worker forwards streamed chunks through. Returns null outside workers
     * and for unknown servers, which keeps unknown adapters buffered.
     *
     * @return ?string
     */
    protected static function workerClient(): ?string
    {
        if (!static::runsUnderWorker()) {
            return null;
        }

        return match (Configure::read('Stimulus.server')) {
            'swoole' => 'Crustum\\Stimulus\\Bridge\\Swoole\\SwooleClient',
            'frankenphp' => 'Crustum\\Stimulus\\Bridge\\FrankenPhp\\FrankenPhpClient',
            'roadrunner' => 'Crustum\\Stimulus\\Bridge\\RoadRunner\\RoadRunnerClient',
            default => null,
        };
    }

    /**
     * The variables exposed to the frontend via window.AiNexus.
     *
     * @return array<string, mixed>
     */
    public static function scriptVariables(): array
    {
        return [
            'path' => (string)Configure::read('AiNexus.ui.path', 'ai_nexus'),
            'version' => static::version(),
            'streaming' => static::streams(),
        ];
    }
}
