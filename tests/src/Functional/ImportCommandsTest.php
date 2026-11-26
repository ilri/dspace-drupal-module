<?php

declare(strict_types=1);

namespace Drupal\Tests\cgspace_importer\Functional;

use Drupal\Core\Logger\RfcLogLevel;
use Drupal\dblog\Controller\DbLogController;
use Drupal\node\Entity\Node;

/**
 * @group cgspace_importer
 */
#[\PHPUnit\Framework\Attributes\Group('cgspace_importer')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(FALSE)]
final class ImportCommandsTest extends ImporterBrowserBase {

  public function testInventoryProgressFromDrushWorker(): void {
    $this->config('cgspace_importer.settings.collections')->set(self::COMMUNITY, [self::FIRST, self::SECOND])->save();
    $this->config('cgspace_importer.settings.general')->set('page_size', 1)->set('node_chunk_size', 1)->save();
    $this->serve([
      // This fixture holds the first detail response for two seconds.
      self::A => $this->record($this->item()) + ['concurrent_change' => ['uuid' => self::B, 'title' => 'Revised']],
      self::B => $this->record($this->item(self::B)),
    ]);
    $log = $this->runDrush('cgspace_importer:create', ['--no-ansi']);
    self::assertStringContainsString('Fetch page 1 · collection 1/2', $log);
    self::assertStringContainsString('Indexing page 1 · collection 1/2', $log);
    self::assertStringContainsString('Indexed · collection 1/2 · 2/2 items indexed', $log);
    self::assertStringContainsString('Indexed · collection 2/2 · 0/0 items indexed', $log);
    self::assertStringContainsString('0/2 publications processed', $log);
    self::assertSame(1, preg_match('/Fetch (\d+):(\d+):(\d+) · Processing \d+:\d+:\d+ · 2\/2 publications processed/', $log, $times), $log);
    self::assertGreaterThanOrEqual(2, (int) $times[1] * 3600 + (int) $times[2] * 60 + (int) $times[3]);
    self::assertStringNotContainsString('Processed 1 of 2 publications.', $log);
    self::assertStringNotContainsString("\033[", $log);

    $terminal = $this->runDrush('cgspace-create', ['--all', '--ansi']);
    self::assertStringContainsString('Fetch index · global sitemap', $terminal);
    self::assertStringContainsString('Indexing · global sitemap', $terminal);
    self::assertStringContainsString('100%', $terminal);
    self::assertStringContainsString("\033[", $terminal);
    self::assertMatchesRegularExpression('/100%\s+2\/2 publications processed\r?\n[^\n]*Fetch \d+:\d+:\d+ · Processing \d+:\d+:\d+/', $terminal);
    self::assertStringNotContainsString('Processed 2 of 2 publications.', $terminal);
    $quiet = $this->runDrush('cgspace-create', ['--all', '--quiet']);
    self::assertStringNotContainsString('Fetch index', $quiet);
    self::assertStringNotContainsString('publications processed', $quiet);
    self::assertStringNotContainsString('of 2 publications.', $quiet);
  }

  public function testCreateUpdateAndReplayPreserveNid(): void {
    $item = $this->item();
    $item['metadata']['dc.contributor.author'][] = ['value' => 'Second author'];
    $this->serve([self::A => $this->record($item)]);
    $this->runDrush('cgspace_importer:create');
    $nodes = $this->publications(self::A);
    self::assertCount(1, $nodes);
    $created = reset($nodes);
    self::assertSame($item['name'], $created->label());
    self::assertSame(['Autore di prova', 'Second author'], array_column($created->field_cg_authors->getValue(), 'value'));
    $nid = $created->id();

    $item['name'] = 'Revised publication';
    $item['metadata']['dc.contributor.author'] = [['value' => 'Second author'], ['value' => 'Third author']];
    $this->serve([self::A => $this->record($item)]);
    for ($attempt = 0; $attempt < 2; $attempt++) {
      $log = $this->runDrush('cgspace_importer:update', ['2020-01-01']);
      self::assertStringContainsString('1/1 publications processed', $log);
      $nodes = $this->publications(self::A);
      self::assertCount(1, $nodes);
      $updated = reset($nodes);
      self::assertSame($nid, $updated->id());
      self::assertSame($item['name'], $updated->label());
      self::assertSame(['Second author', 'Third author'], array_column($updated->field_cg_authors->getValue(), 'value'));
    }
    self::assertNotEmpty(\Drupal::state()->get('cgspace_importer.last_run'));
  }

  public function testSelectedCollectionsPaginationAndIncompleteItems(): void {
    $third = '10000000-0000-4000-8000-000000000003';
    $missing = '00000000-0000-4000-8000-000000000005';
    $literalNull = '00000000-0000-4000-8000-000000000006';
    $outside = '00000000-0000-4000-8000-000000000007';
    $unnamed = $this->item($missing);
    unset($unnamed['name']);
    $this->serve([
      self::A => $this->record($this->item(self::A), [self::FIRST, self::SECOND]),
      self::B => $this->record($this->item(self::B)), self::C => $this->record($this->item(self::C)),
      $missing => $this->record($unnamed), $literalNull => $this->record($this->item($literalNull, 'null')),
      self::D => $this->record($this->item(self::D), [self::SECOND]),
      $outside => $this->record($this->item($outside), [$third]),
    ]);
    $this->config('cgspace_importer.settings.collections')->set(self::COMMUNITY, [self::FIRST, self::SECOND])->save();
    $this->runDrush('cgspace-create', [], 1);
    foreach ([self::A, self::B, self::C, self::D] as $uuid) {
      self::assertCount(1, $this->publications($uuid), $uuid);
    }
    foreach ([$missing, $literalNull, $outside] as $uuid) {
      self::assertCount(0, $this->publications($uuid), $uuid);
    }
  }

  public function testDrushCreateAndUpdateRequireAllForGlobalScope(): void {
    $this->config('cgspace_importer.settings.collections')->setData([])->save();
    $this->serve([self::A => $this->record($this->item())]);
    $this->runDrush('cgspace-create');
    self::assertCount(0, $this->publications(self::A));
    $this->runDrush('cgspace-update', ['2020-01-01']);
    self::assertCount(0, $this->publications(self::A));
    $this->runDrush('cgspace-update', ['2020-01-01', '--all']);
    self::assertCount(1, $this->publications(self::A));
  }

  public function testSitemapCreateAndGlobalSearchUpdate(): void {
    \Drupal::state()->set('cgspace_importer.collections_added', [self::FIRST]);
    $a = $this->item(self::A, 'Original A');
    $items = [self::A => $this->record($a), self::B => $this->record($this->item(self::B), [self::SECOND])];
    $this->serve($items, [[self::A], [self::B, self::A]]);
    $this->runDrush('cgspace-create', ['--all']);
    $nodes = $this->publications(self::A);
    self::assertCount(1, $nodes);
    $nid = reset($nodes)->id();
    self::assertCount(1, $this->publications(self::B));
    self::assertNull(\Drupal::state()->get('cgspace_importer.full_imported'));
    self::assertSame([self::FIRST], \Drupal::state()->get('cgspace_importer.collections_added'));

    $items[self::A]['item']['name'] = 'Changed A';
    $items[self::C] = $this->record($this->item(self::C), [self::SECOND]);
    $checkpoint = '2024-01-01T00:00:00Z';
    \Drupal::state()->set('cgspace_importer.last_run', $checkpoint);
    $this->serve($items, [[self::A, self::B]]);
    $this->runDrush('cgspace-create', ['--all'], 1);
    self::assertSame('Original A', $this->publications(self::A)[$nid]->label());
    self::assertSame($checkpoint, \Drupal::state()->get('cgspace_importer.last_run'));
    self::assertCount(0, $this->publications(self::C));
    $this->runDrush('cgspace-update', ['2020-01-01', '--all']);
    self::assertSame('Changed A', $this->publications(self::A)[$nid]->label());
    self::assertCount(1, $this->publications(self::C));
  }

  public function testCreateCompletesAnEmptyPendingCollection(): void {
    \Drupal::state()->set('cgspace_importer.collections_added', [self::FIRST, self::SECOND]);
    $this->serve([]);
    $log = $this->runDrush('cgspace_importer:create');
    self::assertStringContainsString('0/0 publications processed', $log);
    self::assertSame([self::SECOND], \Drupal::state()->get('cgspace_importer.collections_added'));
    self::assertNotEmpty(\Drupal::state()->get('cgspace_importer.last_run'));
    self::assertCount(0, \Drupal::entityTypeManager()->getStorage('node')->loadByProperties(['type' => 'cgspace_publication']));
  }

  public function testLastRunAndNewCollectionBackfill(): void {
    $this->config('cgspace_importer.settings.collections')->set(self::COMMUNITY, [self::FIRST, self::SECOND])->save();
    \Drupal::state()->set('cgspace_importer.last_run', '2024-06-15T14:00:00Z');
    \Drupal::state()->set('cgspace_importer.collections_added', [self::SECOND]);
    $this->serve([
      self::A => $this->record($this->item(self::A), [self::FIRST], '2024-06-15T13:59:59Z'),
      self::B => $this->record($this->item(self::B), [self::FIRST], '2024-06-15T14:00:01Z'),
      self::C => $this->record($this->item(self::C), [self::SECOND], '2020-01-01T00:00:00Z'),
    ]);
    $this->runDrush('cgspace-update');
    self::assertCount(0, $this->publications(self::A));
    self::assertCount(1, $this->publications(self::B));
    self::assertCount(1, $this->publications(self::C));
    self::assertNotContains(self::SECOND, \Drupal::state()->get('cgspace_importer.collections_added'));
    self::assertNotSame('2024-06-15T14:00:00Z', \Drupal::state()->get('cgspace_importer.last_run'));
  }

  public function testIncrementalUpdateIncludesChangesMadeDuringThePreviousBatch(): void {
    $this->serve([
      self::A => $this->record($this->item(self::A, 'Read before the change')),
      self::B => $this->record($this->item(self::B)) + [
        'concurrent_change' => ['uuid' => self::A, 'title' => 'Changed during the import'],
      ],
    ]);
    $this->runDrush('cgspace-create', ['--all']);
    $initial = $this->publications(self::A);
    self::assertCount(1, $initial);
    $nid = array_key_first($initial);
    self::assertSame('Read before the change', $initial[$nid]->label());
    $this->runDrush('cgspace-update');
    $after = $this->publications(self::A);
    self::assertSame([$nid], array_keys($after));
    self::assertSame('Changed during the import', $after[$nid]->label());
    self::assertCount(1, $this->publications(self::B));
  }

  public function testExplicitDateIncludesTheMorning(): void {
    $this->serve([
      self::A => $this->record($this->item(self::A), [self::FIRST], '2024-06-14T23:59:59Z'),
      self::B => $this->record($this->item(self::B), [self::FIRST], '2024-06-15T00:00:01Z'),
      self::C => $this->record($this->item(self::C), [self::FIRST], '2024-06-15T15:30:00Z'),
    ]);
    $this->runDrush('cgspace-update', ['2024-06-15']);
    self::assertCount(0, $this->publications(self::A));
    self::assertCount(1, $this->publications(self::C));
    self::assertCount(1, $this->publications(self::B), 'The date argument includes 00:00:01 UTC.');
  }

  public function testInvalidDateLeavesDataAndCheckpointAlone(): void {
    $checkpoint = '2024-01-01T09:00:00Z';
    \Drupal::state()->set('cgspace_importer.last_run', $checkpoint);
    $this->serve([self::A => $this->record($this->item())]);
    $this->runDrush('cgspace-update', ['bad-date'], 1);
    self::assertCount(0, $this->publications(self::A));
    self::assertSame($checkpoint, \Drupal::state()->get('cgspace_importer.last_run'));
  }

  public static function mixedDetailImportModes(): array {
    return [
      'incremental search' => ['cgspace-update', [], [self::A, self::C]],
      'sitemap create' => ['cgspace-create', ['--all'], [self::A]],
    ];
  }

  /**
   * @dataProvider mixedDetailImportModes
   */
  #[\PHPUnit\Framework\Attributes\DataProvider('mixedDetailImportModes')]
  public function testMissingDetailUuidInMixedBatch(string $command, array $options, array $expectedErrors): void {
    $existing = Node::create([
      'type' => 'cgspace_publication', 'title' => 'Stored title',
      'field_cg_uuid' => self::C, 'field_cg_publisher' => 'Stored publisher',
    ]);
    $existing->save();
    $incomplete = $this->item(self::A, 'Replacement title');
    unset($incomplete['uuid']);
    $incomplete['metadata']['dcterms.publisher'] = [['value' => 'Replacement publisher']];
    $this->config('cgspace_importer.settings.collections')->set(self::COMMUNITY, [self::FIRST, self::SECOND])->save();
    $this->config('cgspace_importer.settings.general')->set('node_chunk_size', 2)->save();
    $this->serve([
      self::A => $this->record($incomplete, [self::FIRST, self::SECOND]),
      self::C => $this->record($incomplete),
      self::B => $this->record($this->item(self::B, 'Valid publication')),
    ], [[self::A, self::C], [self::B, self::A]]);
    $checkpoint = '2024-01-01T00:00:00Z';
    \Drupal::state()->set('cgspace_importer.last_run', $checkpoint);
    $this->runDrush($command, $options, 1);

    $valid = $this->publications(self::B);
    self::assertCount(1, $valid);
    $publication = reset($valid);
    self::assertSame('Valid publication', $publication->label());
    $nodes = \Drupal::entityTypeManager()->getStorage('node')->loadByProperties(['type' => 'cgspace_publication']);
    self::assertEqualsCanonicalizing([$existing->id(), $publication->id()], array_keys($nodes));
    self::assertSame(self::C, $nodes[$existing->id()]->field_cg_uuid->value);
    self::assertSame('Stored title', $nodes[$existing->id()]->label());
    self::assertSame('Stored publisher', $nodes[$existing->id()]->field_cg_publisher->value);
    $saved = \Drupal::state()->get('cgspace_importer.last_run');
    if ($command === 'cgspace-create') {
      self::assertSame($checkpoint, $saved);
    }
    else {
      self::assertGreaterThan($checkpoint, $saved);
    }

    $rows = \Drupal::database()->select('watchdog', 'w')
      ->fields('w', ['message', 'variables'])
      ->condition('type', 'cgspace_importer')
      ->condition('severity', RfcLogLevel::ERROR)
      ->execute()->fetchAll();
    self::assertCount(count($expectedErrors), $rows);
    $formatter = DbLogController::create($this->container);
    $messages = [];
    foreach ($rows as $row) {
      $message = (string) $formatter->formatMessage($row);
      self::assertStringContainsStringIgnoringCase('UUID', $message);
      self::assertMatchesRegularExpression('/missing|absent|empty|no UUID/i', $message);
      $messages[] = $message;
    }
    foreach ($expectedErrors as $uuid) {
      self::assertCount(1, array_filter($messages, static fn ($message) => str_contains($message, $uuid)));
    }
  }

  public function testUnavailableThumbnailsDoNotBlockPublicationsOrCheckpoint(): void {
    $items = [];
    $errors = [];
    $cases = [self::A => 401, self::B => 503];
    $embeds = json_decode(file_get_contents(__DIR__ . '/../../fixtures/embeds.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    foreach ($cases as $uuid => $status) {
      $route = "/content/cover-$status.png";
      $item = $this->item($uuid, "Publication with HTTP $status cover") + $embeds;
      $bundle = &$item['_embedded']['bundles']['_embedded']['bundles'][0];
      $bundle['_embedded']['bitstreams']['_embedded']['bitstreams'][0]['_links']['content']['href'] = '{endpoint}' . $route;
      unset($bundle);
      $items[$uuid] = $this->record($item);
      $errors[$route] = ['status' => $status, 'body' => 'Cover unavailable'];
    }
    $prior = '2020-01-01T00:00:00Z';
    \Drupal::state()->set('cgspace_importer.last_run', $prior);
    $this->serve($items, NULL, $errors);
    $this->runDrush('cgspace-create', ['--all']);
    foreach ($cases as $uuid => $status) {
      $this->assertFixtureErrorServed("/content/cover-$status.png");
      $nodes = $this->publications($uuid);
      self::assertCount(1, $nodes);
      $node = reset($nodes);
      self::assertSame("Publication with HTTP $status cover", $node->label());
      self::assertTrue($node->get('field_cg_image')->isEmpty());
    }
    self::assertGreaterThan($prior, \Drupal::state()->get('cgspace_importer.last_run'));
    $rows = \Drupal::database()->select('watchdog', 'w')->fields('w', ['message', 'variables'])
      ->condition('type', 'cgspace_importer')->condition('severity', RfcLogLevel::WARNING)->execute();
    $formatter = DbLogController::create($this->container);
    $messages = [];
    foreach ($rows as $row) {
      $messages[] = (string) $formatter->formatMessage($row);
    }
    foreach ($cases as $status) {
      self::assertStringContainsString("/content/cover-$status.png", implode(' ', $messages));
    }
  }

  public static function detailFailures(): array {
    return [
      'malformed detail' => [['status' => 200, 'body' => '{']],
      'retry beyond the deadline' => [['status' => 503, 'retry_after' => '121', 'body' => 'Busy']],
    ];
  }

  /**
   * @dataProvider detailFailures
   */
  #[\PHPUnit\Framework\Attributes\DataProvider('detailFailures')]
  public function testDetailFailurePreservesExistingPublication(array $error): void {
    $this->serve([self::A => $this->record($this->item())]);
    $this->runDrush('cgspace-create');
    $before = $this->publications(self::A);
    self::assertCount(1, $before);
    $node = reset($before);
    $checkpoint = '2024-01-01T09:00:00Z';
    \Drupal::state()->set('cgspace_importer.last_run', $checkpoint);
    \Drupal::state()->set('cgspace_importer.collections_added', [self::FIRST]);
    $route = '/server/api/core/items/' . self::A;
    $items = [self::A => $this->record($this->item()), self::B => $this->record($this->item(self::B))];
    $this->serve($items, NULL, [$route => $error]);
    $this->runDrush('cgspace-update', ['2020-01-01'], 1);
    $this->assertFixtureErrorServed($route);
    self::assertCount(1, $this->publications(self::B), 'The next publication is saved even when the first detail fails.');
    $after = $this->publications(self::A);
    self::assertSame(array_keys($before), array_keys($after));
    self::assertSame($node->label(), $after[$node->id()]->label());
    self::assertGreaterThan($checkpoint, \Drupal::state()->get('cgspace_importer.last_run'));
    self::assertSame([self::FIRST], \Drupal::state()->get('cgspace_importer.collections_added'));

    $this->serve([self::A => $this->record($this->item(self::A, 'Recovered title'))]);
    $this->runDrush('cgspace-update');
    $retried = $this->publications(self::A);
    self::assertSame(array_keys($before), array_keys($retried));
    self::assertSame('Recovered title', $retried[$node->id()]->label());
    self::assertSame([], \Drupal::state()->get('cgspace_importer.collections_added'));
    self::assertNotSame($checkpoint, \Drupal::state()->get('cgspace_importer.last_run'));
  }

  public function testRepeatedSearchPageCanBeRetried(): void {
    $this->config('cgspace_importer.settings.general')->set('page_size', 1)->save();
    $checkpoint = '2024-01-01T09:00:00Z';
    \Drupal::state()->set('cgspace_importer.last_run', $checkpoint);
    $items = [self::A => $this->record($this->item()), self::B => $this->record($this->item(self::B))];
    $repeated = $items;
    $repeated[self::B]['indexable'] = ['uuid' => self::A];
    $this->serve($repeated);
    $this->runDrush('cgspace-update', [], 1);
    self::assertCount(0, $this->publications(self::B));
    self::assertGreaterThan($checkpoint, \Drupal::state()->get('cgspace_importer.last_run'));

    $this->serve($items);
    $this->runDrush('cgspace-update', ['2024-01-01']);
    self::assertCount(1, $this->publications(self::A));
    self::assertCount(1, $this->publications(self::B));
    self::assertNotSame($checkpoint, \Drupal::state()->get('cgspace_importer.last_run'));
  }

  public function testInterruptionOnLaterPageAndRetryPreservesNodeId(): void {
    $this->config('cgspace_importer.settings.general')->set('page_size', 1)->save();
    $this->serve([self::A => $this->record($this->item())]);
    $this->runDrush('cgspace-create');
    $existing = $this->publications(self::A);
    $nid = array_key_first($existing);
    $checkpoint = '2024-01-01T09:00:00Z';
    \Drupal::state()->set('cgspace_importer.last_run', $checkpoint);
    $items = [
      self::A => $this->record($this->item(self::A, 'Updated A')),
      self::B => $this->record($this->item(self::B, 'New B')),
    ];
    $route = '/server/api/discover/search/objects?page=1';
    $this->serve($items, NULL, [$route => ['status' => 503, 'body' => 'Unavailable']]);
    $this->runDrush('cgspace-update', [], 1);
    $this->assertFixtureErrorServed($route);
    self::assertGreaterThan($checkpoint, \Drupal::state()->get('cgspace_importer.last_run'));
    self::assertSame([$nid], array_keys($this->publications(self::A)));
    self::assertCount(0, $this->publications(self::B));
    $this->serve($items);
    $this->runDrush('cgspace-update', ['2024-01-01']);
    $after = $this->publications(self::A);
    self::assertSame([$nid], array_keys($after));
    self::assertSame('Updated A', $after[$nid]->label());
    self::assertCount(1, $this->publications(self::B));
    self::assertNotSame($checkpoint, \Drupal::state()->get('cgspace_importer.last_run'));
  }

  public function testPartialDiscoverAcrossThreeCollectionsAndManualRecovery(): void {
    $third = '10000000-0000-4000-8000-000000000003';
    $last = '00000000-0000-4000-8000-000000000005';
    $this->config('cgspace_importer.settings.collections')->setData([self::COMMUNITY => [self::FIRST, self::SECOND, $third]])->save();
    $this->config('cgspace_importer.settings.general')->set('page_size', 1)->save();
    $checkpoint = '2024-01-01T12:00:00Z';
    \Drupal::state()->set('cgspace_importer.last_run', $checkpoint);
    $items = [];
    foreach ([self::A => self::FIRST, self::B => self::SECOND, self::C => self::SECOND, self::D => self::SECOND, $last => $third] as $uuid => $scope) {
      $items[$uuid] = $this->record($this->item($uuid), [$scope]);
    }
    $route = '/server/api/discover/search/objects?scope=' . self::SECOND . '&page=1';
    $this->serve($items, NULL, [$route => ['status' => 503, 'body' => 'Unavailable']]);
    $output = $this->runDrush('cgspace-update', [], 1);
    $this->assertFixtureErrorServed($route);
    foreach ([self::A, self::B, self::D, $last] as $uuid) {
      self::assertCount(1, $this->publications($uuid));
    }
    self::assertCount(0, $this->publications(self::C));
    self::assertGreaterThan($checkpoint, \Drupal::state()->get('cgspace_importer.last_run'));
    self::assertStringContainsString('Retry: drush cgspace_importer:update 2024-01-01', $output);
    $details = \Drupal::database()->select('watchdog', 'w')->fields('w', ['variables'])
      ->condition('type', 'cgspace_importer')->condition('message', 'CGSpace report @run: @detail')->execute()->fetchCol();
    self::assertCount(2, $details, 'The final report contains the issue and the summary.');
    $lines = array_map(static fn ($detail) => unserialize($detail, ['allowed_classes' => FALSE]), $details);
    $line = array_values(array_filter($lines, static fn ($line) => str_contains($line['@detail'], 'HTTP 503')))[0];
    self::assertStringContainsString('CGSpace report ' . $line['@run'] . ': ' . $line['@detail'], $output);
    self::assertStringContainsString(self::SECOND, $line['@detail']);
    self::assertStringContainsString('Discover page 2 (page=1)', $line['@detail']);
    self::assertStringContainsString('HTTP 503', $line['@detail']);
    self::assertSame(0, (int) \Drupal::database()->select('cgspace_import_issue')->countQuery()->execute()->fetchField());

    $this->serve($items);
    $this->runDrush('cgspace-update', ['2024-01-01']);
    self::assertCount(1, $this->publications(self::C));
  }

  public function testRecoversPageCountAndContinuesPastUnavailableSitemap(): void {
    $items = [self::A => $this->record($this->item()), self::B => $this->record($this->item(self::B))];
    $this->config('cgspace_importer.settings.general')->set('page_size', 1)->save();
    $this->serve($items, NULL, ['/server/api/discover/search/objects?page=0' => ['status' => 503, 'body' => 'Busy']]);
    $this->runDrush('cgspace-update', ['2020-01-01', '--all'], 1);
    self::assertCount(0, $this->publications(self::A));
    self::assertCount(1, $this->publications(self::B));
    $this->serve($items, [[self::B], [self::A]], ['/sitemap-0.xml' => ['status' => 503, 'body' => 'Busy']]);
    $output = $this->runDrush('cgspace-create', ['--all'], 1);
    self::assertStringContainsString('/sitemap-0.xml', $output);
    self::assertCount(1, $this->publications(self::A));
  }

  public function testFailedSearchPreservesCheckpoint(): void {
    $checkpoint = '2024-01-01T09:00:00Z';
    \Drupal::state()->set('cgspace_importer.last_run', $checkpoint);
    $route = '/server/api/discover/search/objects';
    $this->serve([], NULL, [$route => ['status' => 503, 'body' => 'Unavailable']]);
    $this->runDrush('cgspace-update', [], 1);
    $this->assertFixtureErrorServed($route);
    self::assertCount(0, $this->publications(self::A));
    self::assertSame($checkpoint, \Drupal::state()->get('cgspace_importer.last_run'), 'A failed search must be retried from the same checkpoint.');
  }

  public function testFailedNewCollectionCanBeRetried(): void {
    $prior = '2024-06-01T00:00:00Z';
    $this->config('cgspace_importer.settings.collections')->set(self::COMMUNITY, [self::SECOND])->save();
    \Drupal::state()->set('cgspace_importer.last_run', $prior);
    \Drupal::state()->set('cgspace_importer.collections_added', [self::FIRST, self::SECOND]);
    $items = [self::A => $this->record($this->item(), [self::SECOND], '2020-01-01T00:00:00Z')];
    $route = '/server/api/discover/search/objects';
    $this->serve($items, NULL, [$route => ['status' => 503, 'body' => 'Unavailable']]);
    $this->runDrush('cgspace-update', [], 1);
    $this->assertFixtureErrorServed($route);
    self::assertCount(0, $this->publications(self::A));
    self::assertSame($prior, \Drupal::state()->get('cgspace_importer.last_run'));
    self::assertSame([self::FIRST, self::SECOND], \Drupal::state()->get('cgspace_importer.collections_added'));
    $this->serve($items);
    $this->runDrush('cgspace-update');
    self::assertCount(1, $this->publications(self::A), 'The older item in the newly added collection must be recoverable on retry.');
    self::assertSame([self::FIRST], \Drupal::state()->get('cgspace_importer.collections_added'));
    self::assertNotSame($prior, \Drupal::state()->get('cgspace_importer.last_run'));
  }
}
