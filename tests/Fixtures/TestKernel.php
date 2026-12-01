<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Fixtures;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Psr\Log\NullLogger;
use Switchyard\Kit\SwitchyardKitBundle;
use Switchyard\Ui\SwitchyardUiBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Tollbooth\Inbound\Mail\MailboxConnectorInterface;
use Tollbooth\Tests\Fixtures\Correlation\FakeWorkflows;
use Tollbooth\Tests\Fixtures\Inbound\AckReader;
use Tollbooth\Tests\Fixtures\Inbound\FakeMailboxConnector;
use Tollbooth\Tests\Fixtures\Inbound\FakeWorkflowTargets;
use Tollbooth\Tests\Fixtures\Inbound\RecordingHandler;
use Tollbooth\Tests\Fixtures\Inbound\RecordingOutcomes;
use Tollbooth\Tests\Fixtures\Inbound\RefundEventsHandler;
use Tollbooth\TollboothBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

final class TestKernel extends Kernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    public const string NOW = '2026-11-25 14:02:05';

    private mixed $exceptionHandlerBeforeBoot = null;

    private bool $restoresExceptionHandler = false;

    public function boot(): void
    {
        if (!$this->booted) {
            $this->exceptionHandlerBeforeBoot = self::currentExceptionHandler();
            $this->restoresExceptionHandler = true;
        }

        parent::boot();
    }

    public function shutdown(): void
    {
        parent::shutdown();

        if (!$this->restoresExceptionHandler) {
            return;
        }

        $this->restoresExceptionHandler = false;
        for ($i = 0; $i < 5 && self::currentExceptionHandler() !== $this->exceptionHandlerBeforeBoot; ++$i) {
            restore_exception_handler();
        }
    }

    private static function currentExceptionHandler(): mixed
    {
        $handler = set_exception_handler(null);
        restore_exception_handler();

        return $handler;
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        if (\in_array($this->environment, ['auth', 'roles'], true)) {
            yield new SecurityBundle();
        }
        if (\in_array($this->environment, ['test', 'monitoring', 'roles', 'inbound'], true)) {
            yield new TwigBundle();
            yield new SwitchyardUiBundle();
            yield new SwitchyardKitBundle();
        }
        yield new TollboothBundle();
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/tollbooth-tests/cache/'.$this->environment.($this->debug ? '_debug' : '');
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir().'/tollbooth-tests/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'test' => true,
            'secret' => 'test',
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
            'serializer' => ['enabled' => true],
            'validation' => ['enabled' => true],
            'property_info' => ['enabled' => true],
            'router' => ['utf8' => true],
            'cache' => ['pools' => ['tollbooth.test_limits' => ['adapter' => 'cache.adapter.filesystem']]],
        ]);

        $open = ['default' => ['anonymous']];
        $limited = [
            'path_prefix' => '/api',
            'auth' => ['default' => ['api_key'], 'api_keys' => TestKeys::config()],
            'rate_limit' => [
                'plans' => [
                    'pro' => ['burst' => '3/10 seconds', 'minute' => '5/minute'],
                    'open' => ['2/minute'],
                ],
                'default_plan' => 'pro',
                'anonymous_plan' => 'open',
                'cache_pool' => 'tollbooth.test_limits',
                'legacy_headers' => true,
            ],
        ];
        $container->extension('tollbooth', match ($this->environment) {
            'json_api' => ['path_prefix' => '/api', 'auth' => $open, 'output' => ['envelope' => 'json_api', 'case' => 'snake_case']],
            'groups' => [
                'path_prefix' => '/api',
                'auth' => $open,
                'groups' => [
                    'partner' => [
                        'namespace' => 'Tollbooth\\Tests\\Fixtures\\Partner',
                        'prefix' => '/partner',
                        'output' => ['envelope' => 'json_api', 'case' => 'snake_case'],
                    ],
                ],
            ],
            'auth' => [
                'path_prefix' => '/api',
                'auth' => ['default' => ['anonymous'], 'api_keys' => TestKeys::config('secured')],
                'groups' => [
                    'secured' => [
                        'namespace' => 'Tollbooth\\Tests\\Fixtures\\Secured',
                        'prefix' => '/secure',
                        'auth' => ['api_key'],
                        'scopes' => 'auto',
                    ],
                ],
            ],
            'rate_limit' => $limited,
            'rate_limit_redis' => array_replace_recursive($limited, ['rate_limit' => ['redis' => getenv('TOLLBOOTH_TEST_REDIS_URL') ?: 'redis://redis:6379']]),
            'monitoring' => [
                'path_prefix' => '/api',
                'auth' => [...$open, 'doctrine_keys' => ['enabled' => true, 'connection' => 'tollbooth.test_connection']],
                'monitoring' => ['enabled' => true, 'connection' => 'tollbooth.test_connection', 'cache_pool' => 'tollbooth.test_limits'],
                'rate_limit' => ['doctrine_plans' => ['enabled' => true, 'connection' => 'tollbooth.test_connection'], 'cache_pool' => 'tollbooth.test_limits'],
                'health' => ['token' => 'probe-secret'],
            ],
            'roles' => ['path_prefix' => '/api', 'auth' => $open, 'dashboard' => ['access' => 'roles']],
            'inbound' => [
                'path_prefix' => '/api',
                'auth' => $open,
                // The calls of webhooks are counted like API calls.
                'monitoring' => ['enabled' => true, 'connection' => 'tollbooth.test_connection', 'auto_maintenance' => false],
                'inbound' => [
                    'enabled' => true,
                    'connection' => 'tollbooth.test_connection',
                    'local_directory' => self::inboundDirectory(),
                    'sources' => [
                        'carrier' => [
                            'channel' => 'webhook',
                            'path' => '/hooks/carrier',
                            'verify' => ['type' => 'hmac', 'header' => 'X-Signature', 'secret' => 'carrier-secret', 'prefix' => 'sha256='],
                            'event_id' => 'id',
                            'expect' => ['every' => '6 hours'],
                            'handler' => RecordingHandler::class,
                        ],
                        'payments' => [
                            'channel' => 'webhook',
                            'partner' => 'bank',
                            'path' => '/hooks/payments',
                            'verify' => ['type' => 'hmac', 'header' => 'Pay-Signature', 'secret' => 'pay-secret', 'scheme' => 'timestamped', 'tolerance' => 300, 'allowed_ips' => ['127.0.0.0/8']],
                            'event_id' => 'header:X-Event-Id',
                            'max_body_size' => 64,
                            'handler' => RecordingHandler::class,
                            'retention' => ['content' => '1 day'],
                        ],
                        // Read in batches by a workflow step instead of handled one by one.
                        'events' => [
                            'channel' => 'webhook',
                            'partner' => 'bank',
                            'path' => '/hooks/events',
                            'event_id' => 'id',
                            'pull' => true,
                        ],
                        'warehouse' => [
                            'channel' => 'files',
                            'storage' => 'tollbooth.test_partner_storage',
                            'path' => '/out',
                            'pattern' => 'orders_*.csv',
                            'after' => ['move_to' => '/archive'],
                            'expect' => ['schedule' => '0 8 * * 1-5', 'grace' => '30 minutes', 'timezone' => 'Europe/Paris'],
                            'credentials_expire_at' => '2026-12-05',
                            'handler' => RecordingHandler::class,
                        ],
                        'catalog' => [
                            'channel' => 'files',
                            'storage' => 'tollbooth.test_partner_storage',
                            'path' => '/catalog',
                            'stable_for' => '5 minutes',
                            'handler' => RecordingHandler::class,
                        ],
                        'prices' => [
                            'channel' => 'mailbox',
                            'partner' => 'supplier',
                            'mailbox' => 'imaps://prices%40us.test:secret@imap.test',
                            'from' => ['*@supplier.example'],
                            'subject' => '/price list/i',
                            'attachments' => '*.csv',
                            'after' => ['move_to' => 'Processed'],
                            'handler' => RecordingHandler::class,
                        ],
                        // Its contents in the database, not in the inbound folder.
                        'stored' => [
                            'channel' => 'webhook',
                            'path' => '/hooks/stored',
                            'contents' => 'database',
                            'handler' => RecordingHandler::class,
                            'retention' => ['content' => '1 day'],
                        ],
                        // Every reception is handled, and one told to try again later waits up to 10 minutes.
                        'notify' => [
                            'channel' => 'webhook',
                            'path' => '/hooks/notify',
                            'deduplicate' => ['by' => 'none'],
                            'max_hold' => '10 minutes',
                            'handler' => RecordingHandler::class,
                        ],
                        'carrier_by_id' => [
                            'channel' => 'webhook',
                            'path' => '/hooks/carrier-by-id',
                            'event_id' => 'id',
                            'deduplicate' => ['by' => 'external_id'],
                            'handler' => RecordingHandler::class,
                        ],
                        'carrier_window' => [
                            'channel' => 'webhook',
                            'path' => '/hooks/carrier-window',
                            'event_id' => 'id',
                            'deduplicate' => ['within' => '10 minutes'],
                            'handler' => RecordingHandler::class,
                        ],
                        // The same content within 10 minutes is a duplicate, not after.
                        'recent' => [
                            'channel' => 'webhook',
                            'path' => '/hooks/recent',
                            'deduplicate' => ['by' => 'content', 'within' => '10 minutes'],
                            'handler' => RecordingHandler::class,
                        ],
                        'orders' => [
                            'channel' => 'webhook',
                            'path' => '/hooks/orders',
                            'workflow' => 'orders_import',
                        ],
                        'unknown_workflow' => [
                            'channel' => 'webhook',
                            'path' => '/hooks/nowhere',
                            'workflow' => 'not_installed',
                        ],
                        'acks' => [
                            'channel' => 'files',
                            'partner' => 'warehouse',
                            'storage' => 'tollbooth.test_partner_storage',
                            'path' => '/acks',
                            'pattern' => 'ack-*.csv',
                            'stable_for' => '1 second',
                            'outcomes' => ['reference' => '/^ack-(?<reference>.+)$/', 'reader' => AckReader::class],
                        ],
                        'deliveries' => [
                            'channel' => 'webhook',
                            'partner' => 'mailer',
                            'path' => '/hooks/deliveries',
                            'outcomes' => ['kind' => 'message', 'reference' => 'json:message_id'],
                        ],
                        'support' => [
                            'channel' => 'mailbox',
                            'mailbox' => ['dsn' => 'imaps://support:secret@imap.test', 'folder' => 'Support'],
                            'after' => 'flag',
                            'handler' => RecordingHandler::class,
                        ],
                    ],
                ],
            ],
            default => ['path_prefix' => '/api', 'auth' => $open, 'changes' => ['directory' => self::contractDirectory()]],
        });

        if ('roles' === $this->environment) {
            $container->extension('security', [
                'password_hashers' => ['Symfony\\Component\\Security\\Core\\User\\InMemoryUser' => 'plaintext'],
                'providers' => ['memory' => ['memory' => ['users' => [
                    'viewer' => ['password' => 'secret', 'roles' => ['ROLE_TOLLBOOTH_VIEWER']],
                    'operator' => ['password' => 'secret', 'roles' => ['ROLE_TOLLBOOTH_VIEWER', 'ROLE_TOLLBOOTH_OPERATOR']],
                    'admin' => ['password' => 'secret', 'roles' => ['ROLE_SWITCHYARD_ADMIN']],
                    'stranger' => ['password' => 'secret', 'roles' => ['ROLE_FLUXX_VIEWER']],
                ]]]],
                'firewalls' => ['main' => ['pattern' => '^/switchyard', 'stateless' => true, 'http_basic' => null, 'provider' => 'memory']],
            ]);
        }

        if ('auth' === $this->environment) {
            $container->extension('security', [
                'password_hashers' => ['Symfony\\Component\\Security\\Core\\User\\InMemoryUser' => 'plaintext'],
                'providers' => ['memory' => ['memory' => ['users' => ['alice' => ['password' => 'secret', 'roles' => ['ROLE_USER']]]]]],
                'firewalls' => ['api' => ['pattern' => '^/api', 'stateless' => true, 'http_basic' => null, 'provider' => 'memory']],
            ]);
        }

        $services = $container->services();
        $services->set('logger', NullLogger::class);
        $services = $services->defaults()->autowire()->autoconfigure();
        $services->load('Tollbooth\\Tests\\Fixtures\\Endpoint\\', __DIR__.'/Endpoint/');
        if ('groups' === $this->environment) {
            $services->load('Tollbooth\\Tests\\Fixtures\\Partner\\', __DIR__.'/Partner/');
        }
        if ('auth' === $this->environment) {
            $services->load('Tollbooth\\Tests\\Fixtures\\Secured\\', __DIR__.'/Secured/');
        }
        if (\in_array($this->environment, ['rate_limit', 'rate_limit_redis'], true)) {
            $services->load('Tollbooth\\Tests\\Fixtures\\Limited\\', __DIR__.'/Limited/');
            $services->set('clock', MockClock::class)->args([self::NOW, 'UTC'])->public();
        }
        if ('inbound' === $this->environment) {
            $services->set(RecordingHandler::class)->public();
            $container->parameters()->set('tollbooth_test.refund_secret', 'refund-secret');
            $services->set(RefundEventsHandler::class);
            $services->set(AckReader::class);
            $services->set(RecordingOutcomes::class)->tag('kernel.event_listener');
            $services->set(FakeWorkflowTargets::class)->tag('switchyard.schedulable_target_provider');
            $services->set('tollbooth.test_partner_storage', Filesystem::class)
                ->args([inline_service(LocalFilesystemAdapter::class)->args([self::partnerDirectory()])])
                ->public();
            $services->set('clock', MockClock::class)->args([self::NOW, 'UTC'])->public();
            $services->set('tollbooth.test_connection', Connection::class)
                ->factory([DriverManager::class, 'getConnection'])
                ->args([['driver' => 'pdo_sqlite', 'path' => self::inboundDatabase()]])
                ->public();
        }
        if ('monitoring' === $this->environment) {
            $services->load('Tollbooth\\Tests\\Fixtures\\Health\\', __DIR__.'/Health/');
            $services->set(FakeWorkflows::class)
                ->args([tagged_iterator('switchyard.cause_provider')])
                ->tag('kernel.event_listener', ['event' => 'kernel.controller', 'method' => 'onController'])
                ->tag('switchyard.caused_objects_provider')
                ->tag('switchyard.reference_resolver');
            $services->set('clock', MockClock::class)->args([self::NOW, 'UTC'])->public();
            $services->set('tollbooth.test_connection', Connection::class)
                ->factory([DriverManager::class, 'getConnection'])
                ->args([['driver' => 'pdo_sqlite', 'path' => self::monitoringDatabase()]])
                ->public();
        }
    }

    public static function partnerDirectory(): string
    {
        return sys_get_temp_dir().'/tollbooth-tests/partner';
    }

    public static function inboundDirectory(): string
    {
        return sys_get_temp_dir().'/tollbooth-tests/inbound';
    }

    public static function contractDirectory(): string
    {
        return sys_get_temp_dir().'/tollbooth-tests/contract';
    }

    public static function inboundDatabase(): string
    {
        return sys_get_temp_dir().'/tollbooth-tests/inbound.sqlite';
    }

    public static function monitoringDatabase(): string
    {
        return sys_get_temp_dir().'/tollbooth-tests/monitoring.sqlite';
    }

    public function process(ContainerBuilder $container): void
    {
        if ('inbound' === $this->environment) {
            $container->register(FakeMailboxConnector::class, FakeMailboxConnector::class);
            $container->setAlias(MailboxConnectorInterface::class, FakeMailboxConnector::class);
        }
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('.', 'tollbooth');
        if (\in_array($this->environment, ['test', 'monitoring', 'roles', 'inbound'], true)) {
            $routes->import('.', 'switchyard');
        }
    }
}
