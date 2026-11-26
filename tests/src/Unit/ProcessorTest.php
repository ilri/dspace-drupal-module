<?php

declare(strict_types=1);

namespace Drupal\Tests\cgspace_importer\Unit;

use Drupal\cgspace_importer\Plugin\NodeImporterProcessors\AuthoredOnProcessor;
use Drupal\cgspace_importer\Plugin\NodeImporterProcessors\CountryProcessor;
use Drupal\cgspace_importer\Plugin\NodeImporterProcessors\DefaultProcessor;
use Drupal\cgspace_importer\Plugin\NodeImporterProcessors\DoiProcessor;
use Drupal\cgspace_importer\Plugin\NodeImporterProcessors\LinkProcessor;
use Drupal\cgspace_importer\Plugin\NodeImporterProcessors\MetadataValuesProcessor;
use Drupal\cgspace_importer\Plugin\NodeImporterProcessors\TruncateProcessor;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Tests\UnitTestCase;

/**
 * @group cgspace_importer
 */
#[\PHPUnit\Framework\Attributes\Group('cgspace_importer')]
final class ProcessorTest extends UnitTestCase {

  protected function setUp(): void {
    parent::setUp();
    $factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $container = new ContainerBuilder();
    $container->set('logger.factory', $factory);
    \Drupal::setContainer($container);
  }

  /**
   * @dataProvider transformations
   */
  #[\PHPUnit\Framework\Attributes\DataProvider('transformations')]
  public function testProcess(string $class, array $configuration, array $item, array $expected): void {
    $processor = new $class($configuration, 'fixture', []);
    self::assertSame($expected, $processor->process('source', 'field', $item));
  }

  public static function transformations(): array {
    $metadata = static fn(...$values) => ['metadata' => ['source' => array_map(static fn($value) => ['value' => $value], $values)]];
    return [
      'root value' => [DefaultProcessor::class, [], ['source' => 'Handle'], ['field' => 'Handle']],
      'metadata value' => [DefaultProcessor::class, [], $metadata('Autore'), ['field' => 'Autore']],
      'missing metadata' => [DefaultProcessor::class, [], [], []],
      'empty string' => [DefaultProcessor::class, [], $metadata(''), ['field' => '']],
      'zero is data' => [DefaultProcessor::class, [], $metadata('0'), ['field' => '0']],
      'empty metadata list' => [DefaultProcessor::class, [], $metadata(), []],
      'ordered author names' => [MetadataValuesProcessor::class, [], $metadata('李明', 'Rossi, Mario', '李明'), ['field' => ['李明', 'Rossi, Mario', '李明']]],
      'missing author metadata' => [MetadataValuesProcessor::class, [], [], []],
      'malformed author list' => [MetadataValuesProcessor::class, [], ['metadata' => ['source' => 'unexpected scalar']], []],
      'multibyte length' => [TruncateProcessor::class, ['length' => 3], $metadata('È漢🌱abc'), ['field' => 'È漢🌱']],
      'missing title' => [TruncateProcessor::class, ['length' => 255], [], []],
      'year' => [AuthoredOnProcessor::class, [], $metadata('2024'), ['field' => '2024-01-01']],
      'year and month' => [AuthoredOnProcessor::class, [], $metadata('2024-05'), ['field' => '2024-05-01']],
      'leap day' => [AuthoredOnProcessor::class, [], $metadata('2024-02-29'), ['field' => '2024-02-29']],
      'unparseable date' => [AuthoredOnProcessor::class, [], $metadata('unknown'), []],
      'missing date' => [AuthoredOnProcessor::class, [], [], []],
      'bare DOI' => [DoiProcessor::class, [], $metadata('10.1234/abc'), ['field' => '10.1234/abc']],
      'HTTP DOI resolver' => [DoiProcessor::class, [], $metadata('http://dx.doi.org/10.1234/abc'), ['field' => '10.1234/abc']],
      'HTTPS DOI resolver' => [DoiProcessor::class, [], $metadata('https://dx.doi.org/10.1234/abc'), ['field' => '10.1234/abc']],
      'link without title' => [LinkProcessor::class, [], $metadata('https://example.org'), ['field' => ['uri' => 'https://example.org']]],
      'link with root title' => [LinkProcessor::class, ['title' => 'caption'], ['source' => 'https://example.org', 'caption' => 'Article'], ['field' => ['uri' => 'https://example.org', 'title' => 'Article']]],
      'link with metadata title' => [LinkProcessor::class, ['title' => 'caption'], ['source' => 'https://example.org', 'metadata' => ['caption' => [['value' => 'Paper']]]], ['field' => ['uri' => 'https://example.org', 'title' => 'Paper']]],
      'optional link title omitted' => [LinkProcessor::class, ['title' => 'caption'], $metadata('https://example.org'), ['field' => ['uri' => 'https://example.org']]],
      'one country' => [CountryProcessor::class, [], $metadata('Kenya'), ['field' => ['KE']]],
      'multiple countries' => [CountryProcessor::class, [], $metadata('Kenya', 'Italy'), ['field' => ['KE', 'IT']]],
      'absent country' => [CountryProcessor::class, [], [], []],
      'empty country list' => [CountryProcessor::class, [], $metadata(), ['field' => []]],
    ];
  }

  public function testTruncationRequiresALength(): void {
    $this->expectException(\Exception::class);
    (new TruncateProcessor([], 'fixture', []))->process('name', 'title', ['name' => 'Title']);
  }

}
