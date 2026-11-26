<?php

declare(strict_types=1);

namespace Drupal\Tests\cgspace_importer\Functional;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;

/**
 * @group cgspace_importer
 */
#[\PHPUnit\Framework\Attributes\Group('cgspace_importer')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(FALSE)]
final class DeleteCommandsTest extends ImporterBrowserBase {

  private function seed(string $uuid, bool $published = TRUE, string $type = 'cgspace_publication'): int {
    $node = Node::create(['type' => $type, 'title' => $uuid, 'status' => $published, 'field_cg_uuid' => $uuid]);
    $node->save();
    return (int) $node->id();
  }

  private function assertSurvivors(array $expected): void {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $storage->resetCache();
    $ids = $storage->getQuery()->accessCheck(FALSE)->execute();
    self::assertEqualsCanonicalizing($expected, array_map('intval', array_values($ids)), 'Surviving node IDs after the batch.');
  }

  public static function commandModes(): array {
    return ['collections' => [[]], 'sitemap' => [['--all']]];
  }

  /**
   * @dataProvider commandModes
   */
  #[\PHPUnit\Framework\Attributes\DataProvider('commandModes')]
  public function testMixedChunkAndProtectedNodes(array $options): void {
    NodeType::create(['type' => 'other', 'name' => 'Other'])->save();
    FieldConfig::create(['field_storage' => FieldStorageConfig::loadByName('node', 'field_cg_uuid'), 'bundle' => 'other', 'label' => 'CGSpace UUID'])->save();
    $localUuid = 'abcdef00-0000-4000-8000-000000000001';
    $a = $this->seed($localUuid);
    $b = $this->seed(self::B);
    $draft = $this->seed(self::B, FALSE);
    $other = $this->seed(self::B, TRUE, 'other');
    $this->assertSurvivors([$a, $b, $draft, $other]);
    $this->serve([strtoupper($localUuid) => $this->record($this->item(strtoupper($localUuid)))]);
    $this->runDrush('cgspace-delete', $options);
    $this->assertSurvivors([$a, $draft, $other]);
    $this->runDrush('cgspace-delete', $options);
    $this->assertSurvivors([$a, $draft, $other]);
  }

  /**
   * @dataProvider commandModes
   */
  #[\PHPUnit\Framework\Attributes\DataProvider('commandModes')]
  public function testValidEmptyListAndNoLocalCandidates(array $options): void {
    $this->seed(self::A);
    $this->seed(self::B);
    $draft = $this->seed(self::B, FALSE);
    $this->serve();
    $this->runDrush('cgspace_importer:delete', $options);
    $this->assertSurvivors([$draft]);
    $this->runDrush('cgspace_importer:delete', $options);
    $this->assertSurvivors([$draft]);
  }

  public function testNoSelectedCollectionsClearsPublishedImports(): void {
    $this->config('cgspace_importer.settings.collections')->setData([])->save();
    $this->seed(self::A);
    $draft = $this->seed(self::B, FALSE);
    $this->serve([self::A => $this->record($this->item())]);
    $this->runDrush('cgspace-delete');
    $this->assertSurvivors([$draft]);
  }

  public function testContinuesCheckingCollectionsAndPreservesEveryCandidate(): void {
    $nids = [$this->seed(self::A), $this->seed(self::B), $this->seed(self::C)];
    $third = '10000000-0000-4000-8000-000000000003';
    $this->config('cgspace_importer.settings.collections')->set(self::COMMUNITY, [self::FIRST, self::SECOND, $third])->save();
    $route = '/server/api/discover/search/objects?scope=' . self::SECOND;
    $thirdRoute = '/server/api/discover/search/objects?scope=' . $third;
    $this->serve([
      self::A => $this->record($this->item(self::A)),
      self::B => $this->record($this->item(self::B), [self::SECOND]),
    ], NULL, [
      $route => ['status' => 503, 'body' => 'Unavailable'],
      $thirdRoute => ['status' => 429, 'body' => 'Busy'],
    ]);
    $log = $this->runDrush('cgspace-delete', ['--no-ansi'], 1);
    self::assertStringContainsString('Fetch page 1 · collection 2/3', $log);
    self::assertStringNotContainsString('Indexed · collection 2/3', $log);
    $this->assertFixtureErrorServed($route);
    $this->assertFixtureErrorServed($thirdRoute);
    self::assertStringContainsString('HTTP 503', $log);
    self::assertStringContainsString('HTTP 429', $log);
    self::assertStringContainsString('Deletion suspended', $log);
    $this->assertSurvivors($nids);
  }

  public function testGlobalCountsMustAgreeBeforeAnyDeletion(): void {
    $nids = [$this->seed(self::A), $this->seed(self::C)];
    $checkpoint = '2024-01-01T00:00:00Z';
    \Drupal::state()->set('cgspace_importer.last_run', $checkpoint);
    $this->serve([self::A => $this->record($this->item())], [[]]);
    $log = $this->runDrush('cgspace-delete', ['--all', '--no-ansi'], 1);
    self::assertStringContainsString('Verifying inventory · global sitemap', $log);
    self::assertStringNotContainsString('Indexed · global sitemap', $log);
    $this->assertSurvivors($nids);
    self::assertSame($checkpoint, \Drupal::state()->get('cgspace_importer.last_run'));
  }

  public function testEqualTotalsWithDifferentIdentitiesPreserveEarlierCandidates(): void {
    // C is genuinely gone. A is missing from the sitemap but still searchable.
    $nids = [$this->seed(self::C), $this->seed(self::A)];
    $this->config('cgspace_importer.settings.general')->set('node_chunk_size', 1)->save();
    $this->serve([self::A => $this->record($this->item())], [[self::B]]);
    $this->runDrush('cgspace-delete', ['--all'], 1);
    $this->assertSurvivors($nids);
  }

  public function testOnePresentUuidProtectsAMultivaluePublication(): void {
    $node = Node::create([
      'type' => 'cgspace_publication', 'title' => 'Multiple identifiers',
      'status' => TRUE, 'field_cg_uuid' => [self::C, self::A],
    ]);
    $node->save();
    $this->serve([self::A => $this->record($this->item())]);
    $this->runDrush('cgspace-delete', ['--all']);
    $this->assertSurvivors([(int) $node->id()]);
  }

  public static function incompleteLists(): array {
    $search = '/server/api/discover/search/objects';
    return [
      'collection count unavailable' => [[], $search, 503, 'Unavailable'],
      'invalid count JSON' => [[], $search, 200, '{'],
      'missing count in valid JSON' => [[], $search, 200, '{"_embedded":{"searchResult":{"page":{}}}}'],
      'invalid list with a zero count' => [[], $search, 200, '{"_embedded":{"searchResult":{"page":{"totalElements":0},"_embedded":{"objects":null}}}}'],
      'zero count with a remaining page' => [[], $search, 200, '{"_embedded":{"searchResult":{"page":{"totalElements":0,"totalPages":2}}}}'],
      'incomplete second page' => [[], $search . '?page=1', 200, '{"_embedded":{"searchResult":{"page":{"totalElements":2}}}}'],
      'duplicate row instead of second item' => [[], $search . '?page=1', 200, json_encode([
        '_embedded' => ['searchResult' => [
          'page' => ['totalElements' => 2, 'number' => 1],
          '_embedded' => ['objects' => [['_embedded' => ['indexableObject' => ['uuid' => self::A]]]]],
        ]],
      ], JSON_THROW_ON_ERROR)],
      'second search page throttled' => [[], $search . '?page=1', 429, 'Too many requests'],
      'second search page unavailable' => [[], $search . '?page=1', 503, 'Unavailable'],
      'sitemap index unavailable' => [['--all'], '/sitemap_index.xml', 503, 'Unavailable'],
      'second sitemap unavailable' => [['--all'], '/sitemap-1.xml', 503, 'Unavailable'],
      'second sitemap malformed' => [['--all'], '/sitemap-1.xml', 200, '<invalid'],
      'wrong sitemap root' => [['--all'], '/sitemap-1.xml', 200, '<html/>'],
      'sitemap item URL without an identifier' => [['--all'], '/sitemap-1.xml', 200, '<urlset><url><loc>http://fixture.invalid/items/</loc></url></urlset>'],
      'sitemap entry without location' => [['--all'], '/sitemap-1.xml', 200, '<urlset><url/></urlset>'],
    ];
  }

  /**
   * @dataProvider incompleteLists
   */
  #[\PHPUnit\Framework\Attributes\DataProvider('incompleteLists')]
  public function testIncompleteRemoteListPreservesLocalNodes(array $options, string $resource, int $status, string $body): void {
    $nids = [$this->seed(self::A), $this->seed(self::B)];
    $this->config('cgspace_importer.settings.general')->set('page_size', 1)->save();
    $this->serve([
      self::A => $this->record($this->item(self::A)),
      self::B => $this->record($this->item(self::B)),
    ], [[self::A], [self::B]], [$resource => ['status' => $status, 'body' => $body]]);
    $this->runDrush('cgspace-delete', $options, 1);
    $this->assertFixtureErrorServed($resource);
    $this->assertSurvivors($nids);
  }

}
