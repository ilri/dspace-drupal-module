<?php

declare(strict_types=1);

namespace Drupal\Tests\cgspace_importer;

/**
 * Builds independent DSpace datasets, shared with child processes over HTTP.
 */
trait FixtureTrait {

  protected const A = '00000000-0000-4000-8000-000000000001';
  protected const B = '00000000-0000-4000-8000-000000000002';
  protected const C = '00000000-0000-4000-8000-000000000003';
  protected const D = '00000000-0000-4000-8000-000000000004';
  protected const FIRST = '10000000-0000-4000-8000-000000000001';
  protected const SECOND = '10000000-0000-4000-8000-000000000002';
  protected const COMMUNITY = '20000000-0000-4000-8000-000000000001';
  protected const CHILD = '20000000-0000-4000-8000-000000000002';

  protected string $scenario;

  protected function requireIsolatedSite(): void {
    $run = getenv('CGSPACE_TEST_ROOT');
    $core = realpath(\Composer\InstalledVersions::getInstallPath('drupal/core'));
    if (!$run || !preg_match('~^/tmp/cgspace-importer-tests\.[A-Za-z0-9]+$~D', $run)
      || !str_starts_with($core . '/', $run . '/')
      || getenv('SIMPLETEST_DB') !== 'sqlite://localhost/' . $run . '/tests.sqlite'
      || !preg_match('~^http://127\.0\.0\.1:\d+$~D', (string) getenv('CGSPACE_TEST_API'))
      || !preg_match('~^http://127\.0\.0\.1:\d+$~D', (string) getenv('SIMPLETEST_BASE_URL'))) {
      throw new \RuntimeException('Start the isolated site with tests/run.sh from the Composer project root.');
    }
    $this->scenario = bin2hex(random_bytes(12));
  }

  protected function item(string $uuid = self::A, ?string $title = NULL): array {
    $item = json_decode(file_get_contents(__DIR__ . '/../fixtures/item.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $item['uuid'] = $uuid;
    $item['name'] = $title ?? $item['name'];
    return $item;
  }

  protected function record(array $item, array $collections = [self::FIRST], string $modified = '2024-06-15T15:00:00Z'): array {
    return ['item' => $item, 'collections' => $collections, 'modified' => $modified];
  }

  protected function endpoint(): string {
    return getenv('CGSPACE_TEST_API') . '/' . $this->scenario;
  }

  protected function fixtureRequests(): array {
    $log = getenv('CGSPACE_TEST_ROOT') . '/fixtures/' . $this->scenario . '.json.requests';
    return is_file($log) ? file($log, FILE_IGNORE_NEW_LINES) : [];
  }

  protected function serve(array $items = [], ?array $sitemaps = NULL, array $errors = []): void {
    $entry = static fn(string $uuid, string $name) => ['uuid' => $uuid, 'name' => $name, 'archivedItemsCount' => 2];
    $fixture = [
      'items' => $items,
      'sitemaps' => $sitemaps,
      'errors' => $errors,
      'top' => [$entry(self::COMMUNITY, 'Parent community')],
      'subcommunities' => [self::COMMUNITY => [$entry(self::CHILD, 'Child community')]],
      'collections' => [self::COMMUNITY => [
        $entry(self::FIRST, 'First collection'),
        $entry(self::SECOND, 'Second collection'),
      ]],
    ];
    $path = getenv('CGSPACE_TEST_ROOT') . '/fixtures/' . $this->scenario . '.json';
    file_put_contents($path . '.tmp', json_encode($fixture, JSON_THROW_ON_ERROR));
    rename($path . '.tmp', $path);
  }

  protected function configureImporter(): void {
    $this->serve();
    $factory = \Drupal::configFactory();
    $factory->getEditable('cgspace_importer.settings.general')->setData([
      'endpoint' => $this->endpoint(), 'page_size' => 2, 'node_chunk_size' => 5,
      'importer' => 'Regression suite', 'debug' => FALSE,
    ])->save();
    $factory->getEditable('cgspace_importer.settings.collections')
      ->setData([self::COMMUNITY => [self::FIRST]])->save();
  }

  /**
   * Read all matching nodes afresh so duplicates and changed NIDs are visible.
   */
  protected function publications(string $uuid, string $type = 'cgspace_publication'): array {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $storage->resetCache();
    return $storage->loadByProperties(['type' => $type, 'field_cg_uuid' => $uuid]);
  }

}
