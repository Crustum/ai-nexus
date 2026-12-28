<?php
declare(strict_types=1);

namespace Crustum\AiNexus;

use Cake\Console\CommandCollection;
use Cake\Container\ContainerInterface;
use Cake\Core\BasePlugin;
use Cake\Core\Configure;
use Cake\Core\PluginApplicationInterface;
use Cake\Http\MiddlewareQueue;
use Cake\Routing\RouteBuilder;
use Override;

/**
 * Plugin for Crustum/AiNexus
 */
class AiNexusPlugin extends BasePlugin
{
    /**
     * Load plugin configuration.
     *
     * @inheritDoc
     */
    #[Override]
    public function bootstrap(PluginApplicationInterface $app): void
    {
        parent::bootstrap($app);

        if (!Configure::check('AiNexus')) {
            if (file_exists(CONFIG . 'ai_nexus.php')) {
                Configure::load('ai_nexus', 'default');
            } elseif (file_exists($this->getConfigPath() . 'ai_nexus.php')) {
                Configure::load('Crustum/AiNexus.ai_nexus', 'default', false);
            }
        }
    }

    /**
     * Register dashboard routes.
     *
     * @inheritDoc
     */
    #[Override]
    public function routes(RouteBuilder $routes): void
    {
        parent::routes($routes);
    }

    /**
     * Register dashboard middleware.
     *
     * @inheritDoc
     */
    #[Override]
    public function middleware(MiddlewareQueue $middlewareQueue): MiddlewareQueue
    {
        return $middlewareQueue;
    }

    /**
     * Register dashboard commands.
     *
     * @inheritDoc
     */
    #[Override]
    public function console(CommandCollection $commands): CommandCollection
    {
        return parent::console($commands);
    }

    /**
     * Register dashboard services.
     *
     * @inheritDoc
     */
    #[Override]
    public function services(ContainerInterface $container): void
    {
    }
}
