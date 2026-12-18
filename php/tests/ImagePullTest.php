<?php
declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use AIO\Container\Container;
use AIO\ContainerDefinitionFetcher;
use AIO\Controller\DockerController;
use AIO\Data\ConfigurationManager;
use AIO\DependencyInjection;
use AIO\Docker\DockerActionManager;
use AIO\Docker\DockerHubManager;
use AIO\Docker\GitHubContainerRegistryManager;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class ImagePullTest extends TestCase {
    private Container $redis;
    private DockerActionManager $docker;

    protected function setUp(): void {
        $services = DependencyInjection::GetContainer();
        $definitions = $services->get(ContainerDefinitionFetcher::class);
        $this->redis = $definitions->GetContainerById('nextcloud-aio-redis');
        $this->docker = $this->getMockBuilder(DockerActionManager::class)
            ->setConstructorArgs([
                $services->get(ConfigurationManager::class),
                $definitions,
                $services->get(DockerHubManager::class),
                $services->get(GitHubContainerRegistryManager::class),
            ])
            ->onlyMethods(['sendHttpRequest', 'GetCurrentChannel', 'GetDatabasecontainerExitCode', 'isRegistryReachable'])
            ->getMock();
        $this->docker->method('GetCurrentChannel')->willReturn('test');
        $this->docker->expects(self::never())->method('isRegistryReachable');
    }

    public function testCachedImageReportsFailureAfterThreeAttempts(): void {
        $this->docker->expects(self::exactly(4))->method('sendHttpRequest')
            ->willReturnCallback(static function (string $method): Response {
                return $method === 'GET' ? new Response() : new Response(200, [], '{"error":"layer download failed"}');
            });

        $message = $this->docker->PullImage($this->redis);
        self::assertStringContainsString($this->redis->containerName . ':test', $message);
        self::assertStringContainsString('layer download failed', $message);
    }

    public function testSuccessfulRetryClearsFailure(): void {
        $this->docker->expects(self::exactly(3))->method('sendHttpRequest')
            ->willReturn(new Response(), new Response(200, [], '{"error":"retry"}'), new Response());
        self::assertNull($this->docker->PullImage($this->redis));
    }

    public function testMissingLocalImagePreservesDockerError(): void {
        $this->docker->method('sendHttpRequest')->willThrowException(
            new RequestException('HTTP 503', new Request('POST', '/images/create'), new Response(503, [], '{"message":"registry unavailable"}'))
        );
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('registry unavailable');
        $this->docker->PullImage($this->redis);
    }

    public function testSkippedPullsAreNotFailures(): void {
        $database = DependencyInjection::GetContainer()->get(ContainerDefinitionFetcher::class)->GetContainerById('nextcloud-aio-database');
        $this->docker->method('GetDatabasecontainerExitCode')->willReturn(1);
        $this->docker->expects(self::never())->method('sendHttpRequest');
        self::assertNull($this->docker->PullImage($this->redis, false));
        self::assertNull($this->docker->PullImage($database));
    }

    public function testNightlyPullContinuesAfterFailures(): void {
        $services = DependencyInjection::GetContainer();
        $docker = $this->createMock(DockerActionManager::class);
        $docker->method('PullImage')->willReturnCallback(static fn (Container $container) => match ($container->identifier) {
            'nextcloud-aio-redis' => throw new RuntimeException('No local image'),
            'nextcloud-aio-apache' => 'Using cached image',
            default => null,
        });
        $services->set(DockerActionManager::class, $docker);
        self::assertSame([
            'nextcloud-aio-redis' => 'No local image',
            'nextcloud-aio-apache' => 'Using cached image',
        ], $services->get(DockerController::class)->PullAllContainerImages());
    }
}
