<?php

namespace Tests\Unit;

use Illuminate\Log\LogManager;
use Monolog\Handler\NullHandler;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class LoggingConfigurationTest extends TestCase
{
    public static function channels(): array
    {
        return [
            'unquoted null' => ['null', 'daily', [NullHandler::class]],
            'parenthesized null' => ['(null)', 'daily', [NullHandler::class]],
            'quoted channel name' => ['"null"', 'daily', [NullHandler::class]],
            'null stack member' => ['stack', 'null', [NullHandler::class]],
            'explicit stack' => ['stack', 'daily,single', [RotatingFileHandler::class, StreamHandler::class]],
        ];
    }

    #[DataProvider('channels')]
    public function test_channels_resolve_without_the_testing_environment_fallback(
        string $channel, string $stack, array $expectedHandlers
    ): void {
        $server = $_SERVER;
        try {
            $_SERVER['LOG_CHANNEL'] = $channel;
            $_SERVER['LOG_STACK'] = $stack;
            $logging = require config_path('logging.php');
        } finally {
            $_SERVER = $server;
        }

        // A regression must fail the assertion without writing to the application log.
        $logging['channels']['emergency']['path'] = 'php://memory';
        config(['logging' => $logging]);
        $this->app->instance('env', 'local');
        $logger = (new LogManager($this->app))->driver();

        $this->assertSame($expectedHandlers, array_map('get_class', $logger->getHandlers()));
    }
}
