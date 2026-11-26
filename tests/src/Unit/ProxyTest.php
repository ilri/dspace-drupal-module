<?php

declare(strict_types=1);

namespace Drupal\Tests\cgspace_importer\Unit;

use Drupal\cgspace_importer\CGSpaceProxy;
use Drupal\cgspace_importer\CGSpaceRequest;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/**
 * @group cgspace_importer
 */
#[\PHPUnit\Framework\Attributes\Group('cgspace_importer')]
final class ProxyTest extends UnitTestCase {

  private array $requests = [];

  private function proxy(Response ...$responses): CGSpaceProxy {
    require_once $this->root . '/core/includes/bootstrap.inc';
    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);
    $configs = $this->getConfigFactoryStub(['cgspace_importer.settings.general' => ['importer' => 'Test']]);
    $loggers = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggers->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $handler = HandlerStack::create(new MockHandler($responses));
    $handler->push(Middleware::history($this->requests));
    $client = new Client(['handler' => $handler]);
    return new CGSpaceProxy('http://fixture.invalid', $configs, $client, $loggers);
  }

  public function testItemEmbeds(): void {
    $item = json_decode(file_get_contents(__DIR__ . '/../../fixtures/embeds.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $result = $this->proxy(new Response(200, [], json_encode($item)))->getItem('A');
    self::assertSame(['First collection', 'Second collection'], $result['collections']);
    self::assertSame(['Parent community', 'Child community'], $result['communities']);
    self::assertSame(['name' => 'cover.png', 'uri' => '{endpoint}/content/cover.png'], $result['picture']);
    self::assertSame(['name' => 'paper.pdf', 'uri' => '{endpoint}/content/paper.pdf'], $result['attachment']);
  }

  public function testIdentifiesTheConfiguredImporterToDSpace(): void {
    $result = $this->proxy(new Response(200, [], '{"uuid":"A","name":"Paper"}'))->getItem('A');
    self::assertSame('A', $result['uuid']);
    self::assertSame('Test Publications Importer BOT', $this->requests[0]['request']->getHeaderLine('User-Agent'));
    self::assertLessThanOrEqual(120, $this->requests[0]['options']['timeout']);
    self::assertGreaterThan(119, $this->requests[0]['options']['timeout']);
  }

  /**
   * @dataProvider unreadableItems
   */
  #[\PHPUnit\Framework\Attributes\DataProvider('unreadableItems')]
  public function testUnreadableItemHasNoImportableIdentity(int $status, string $body): void {
    $item = $this->proxy(new Response($status, [], $body))->getItem('A');
    self::assertEmpty($item['uuid'] ?? NULL);
    self::assertEmpty($item['name'] ?? NULL);
  }

  public static function unreadableItems(): array {
    return ['HTTP error' => [503, 'Unavailable'], 'malformed JSON' => [200, '{'], 'empty JSON' => [200, '{}']];
  }

  public function testRateLimitedDetailCanRecover(): void {
    $proxy = $this->proxy(new Response(429, ['Retry-After' => '1']), new Response(200, [], '{"uuid":"A","name":"Recovered paper"}'));
    $before = hrtime(TRUE);
    self::assertSame('Recovered paper', $proxy->getItem('A')['name']);
    self::assertGreaterThanOrEqual(1_000_000_000, hrtime(TRUE) - $before);
    self::assertLessThanOrEqual(119, $this->requests[1]['options']['timeout']);
  }

  public function testRedirectUsesRemainingRequestTime(): void {
    $initialTimeout = NULL;
    $redirect = static function ($request, array $options) use (&$initialTimeout): Response {
      $initialTimeout = $options['timeout'];
      usleep(50_000);
      return new Response(302, ['Location' => '/next']);
    };
    $handler = new MockHandler([$redirect, new Response(200)]);
    $stack = HandlerStack::create($handler);
    $middleware = new CGSpaceRequest();
    $stack->push($middleware());
    $client = new Client(['handler' => $stack]);
    $response = CGSpaceRequest::get($client, 'http://fixture.invalid/start', ['timeout' => 5]);
    self::assertSame(200, $response->getStatusCode());
    self::assertLessThanOrEqual(5, $initialTimeout);
    self::assertLessThanOrEqual($initialTimeout - 0.049, $handler->getLastOptions()['timeout']);
  }

  public function testLateSuccessfulResponseIsDiscarded(): void {
    $handler = new MockHandler([static function (): Response {
      usleep(50_000);
      return new Response(200);
    }]);
    $client = new Client(['handler' => HandlerStack::create($handler)]);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('CGSpace HTTP request timed out');
    CGSpaceRequest::get($client, 'http://fixture.invalid/item', ['timeout' => 0.02]);
  }

  public function testPersistentServiceUnavailableHasNoImportableItem(): void {
    $unavailable = new Response(503, ['Retry-After' => '0']);
    self::assertSame([], $this->proxy($unavailable, $unavailable, $unavailable)->getItem('A'));
  }

  public function testSitemapCollectsItemsAcrossPages(): void {
    $index = '<sitemapindex><sitemap><loc>http://fixture.invalid/first</loc></sitemap><sitemap><loc>http://fixture.invalid/second</loc></sitemap></sitemapindex>';
    $page = static fn($ends) => '<urlset>' . implode('', array_map(static fn($end) => '<url><loc>http://fixture.invalid/' . $end . '</loc></url>', $ends)) . '</urlset>';
    $first = '00000000-0000-4000-8000-000000000001';
    $second = '00000000-0000-4000-8000-000000000002';
    $proxy = $this->proxy(new Response(200, [], $index), new Response(200, [], $page(['items/' . $first, 'collections/' . $second])), new Response(200, [], $page(['items/' . $second])));
    self::assertEqualsCanonicalizing([$first, $second], $proxy->getItemsFromSitemap());
  }

}
