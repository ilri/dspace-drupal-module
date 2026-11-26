<?php

declare(strict_types=1);

namespace Drupal\Tests\cgspace_importer\Kernel;

use Drupal\cgspace_importer\BatchNodeService;
use Drupal\cgspace_importer\ImportInventory;
use Drupal\cgspace_importer\InventoryBatch;
use Drupal\cgspace_importer\NodeImporter;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\Cache;
use Drupal\node\Entity\Node;

/**
 * @group cgspace_importer
 */
#[\PHPUnit\Framework\Attributes\Group('cgspace_importer')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(FALSE)]
final class BatchResultsTest extends ImporterKernelBase {

  /**
   * Drive the public batch callbacks against the same HTTP fixture as Drush.
   */
  private function import(array $item): array {
    $this->serve([self::A => $this->record($item)]);
    $batch = new BatchNodeService();
    $context = [];
    $batch->batchListProcess(self::FIRST, '', 0, $context);
    $batch->batchLoadProcess(0, 1, $context);
    $batch->batchUpdateProcess(0, 1, $context);
    $batch->batchUpdateFinished(TRUE, $context['results'], []);
    return $context['results']['total'];
  }

  public function testBatchCountsAndStoredEntities(): void {
    $item = $this->item();
    $totals = $this->import($item);
    $nodes = $this->publications(self::A);
    self::assertCount(1, $nodes);
    self::assertSame(1, $totals['created']);
    $nid = reset($nodes)->id();
    $item['name'] = 'Updated';
    $totals = $this->import($item);
    $nodes = $this->publications(self::A);
    self::assertCount(1, $nodes);
    self::assertSame('Updated', $nodes[$nid]->label());
    self::assertSame(1, $totals['updated']);
    $item['name'] = 'null';
    $totals = $this->import($item);
    self::assertSame('Updated', $this->publications(self::A)[$nid]->label());
    self::assertSame(1, $totals['skipped']);
    $this->serve();
    $batch = new BatchNodeService();
    $context = [];
    $batch->batchListFromSitemapProcess($context);
    $batch->batchDeleteProcess([self::A], 0, 1, $context);
    self::assertCount(0, $this->publications(self::A));
    self::assertSame(1, $context['results']['total']['deleted']);
  }

  public function testSerializedBatchDependencies(): void {
    $this->serve([self::A => $this->record($this->item())]);
    $batch = unserialize(serialize(new BatchNodeService()));
    $context = [];
    $batch->batchListProcess(self::FIRST, '', 0, $context);
    $batch->batchLoadProcess(0, 1, $context);
    $batch->batchUpdateProcess(0, 1, $context);
    self::assertSame(1, $context['results']['total']['created']);

    // Thumbnail errors belong to the block that registered the callback.
    $importer = unserialize(serialize(new NodeImporter(static function (): void {})));
    self::assertSame(self::A, $importer->get(self::A)->field_cg_uuid->value);
    self::assertFalse($importer->validateItemUuid([]));
  }

  public function testCheckpointStoresAfternoonTimeInUtc(): void {
    $time = $this->createStub(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn(strtotime('2024-06-15T16:30:00Z'));
    $this->container->set('datetime.time', $time);
    (new BatchNodeService())->batchUpdateFinished(TRUE, [], []);
    self::assertSame('2024-06-15T16:30:00Z', \Drupal::state()->get('cgspace_importer.last_run'));
  }

  public function testDeleteCountReflectsTwoRemovedNodes(): void {
    $importer = new NodeImporter();
    $importer->add($this->item(self::A));
    $importer->add($this->item(self::B));
    self::assertCount(1, $this->publications(self::A));
    self::assertCount(1, $this->publications(self::B));
    $batch = new BatchNodeService();
    $context = [];
    $batch->batchListFromSitemapProcess($context);
    $batch->batchDeleteProcess([self::A, self::B], 0, 1, $context);
    self::assertCount(0, $this->publications(self::A));
    self::assertCount(0, $this->publications(self::B));
    self::assertSame(2, $context['results']['total']['deleted'], 'Two nodes were removed by this chunk.');
  }

  public function testExpiredDeletionCannotRemoveNodesFromAnActiveImport(): void {
    $this->installSchema('cgspace_importer', ['cgspace_import_run', 'cgspace_import_row', 'cgspace_import_issue']);
    $importer = new NodeImporter();
    $importer->add($this->item(self::A));
    $importer->add($this->item(self::B));
    $first = array_keys($this->publications(self::A));
    $second = array_keys($this->publications(self::B));
    self::assertCount(1, $first);
    self::assertCount(1, $second);

    $now = strtotime('2025-01-01T00:00:00Z');
    $clock = $this->createStub(TimeInterface::class);
    $clock->method('getCurrentTime')->willReturnCallback(static function () use (&$now): int {
      return $now;
    });
    $this->container->set('datetime.time', $clock);
    $abandoned = ImportInventory::begin();
    ImportInventory::resume($abandoned)->append(self::FIRST, [self::A]);
    $now += 8 * 86400;
    $active = ImportInventory::begin();
    ImportInventory::resume($active)->append(self::FIRST, [self::B]);
    $this->container->get('module_handler')->invoke('cgspace_importer', 'cron');

    $context = [];
    InventoryBatch::candidates($abandoned, FALSE, $context);
    InventoryBatch::delete($abandoned, $context);
    self::assertSame($first, array_keys($this->publications(self::A)));
    self::assertSame($second, array_keys($this->publications(self::B)));

    $context = [];
    InventoryBatch::candidates($active, FALSE, $context);
    $context['sandbox'] = [];
    InventoryBatch::delete($active, $context);
    self::assertCount(0, $this->publications(self::A));
    self::assertSame($second, array_keys($this->publications(self::B)));
  }

  public function testUpdatedNodeInvalidatesNewCacheEntriesInEachBlock(): void {
    $this->installSchema('cgspace_importer', ['cgspace_import_run', 'cgspace_import_row', 'cgspace_import_issue']);
    $this->config('cgspace_importer.settings.general')->set('node_chunk_size', 1)->save();
    (new NodeImporter())->add($this->item(self::A));
    $nodes = $this->publications(self::A);
    self::assertCount(1, $nodes);
    $node = reset($nodes);
    $nid = $node->id();
    $cache = \Drupal::cache('data');
    $cache->set('cgspace_unrelated', 'keep', Cache::PERMANENT, ['cgspace_unrelated']);
    $run = ImportInventory::begin();
    ImportInventory::resume($run)->append(self::FIRST, [self::A, self::A]);
    $context = [];

    foreach (['First edit', 'Second edit'] as $title) {
      $cache->set('cgspace_publication_preview', 'cached', Cache::PERMANENT, $node->getCacheTags());
      self::assertSame('cached', $cache->get('cgspace_publication_preview')->data);
      $this->serve([self::A => $this->record($this->item(self::A, $title))]);
      InventoryBatch::import($run, FALSE, $context);
      self::assertFalse($cache->get('cgspace_publication_preview'));
      self::assertSame('keep', $cache->get('cgspace_unrelated')->data);
      $stored = $this->publications(self::A);
      self::assertCount(1, $stored);
      self::assertSame($title, $stored[$nid]->label());
    }
  }

  public static function writeOperations(): array {
    return ['create' => [FALSE], 'update' => [TRUE]];
  }

  /**
   * @dataProvider writeOperations
   */
  #[\PHPUnit\Framework\Attributes\DataProvider('writeOperations')]
  public function testFailedWriteIsNotReportedAsSuccessful(bool $existing): void {
    if ($existing) {
      (new NodeImporter())->add($this->item(self::A, 'Before failure'));
    }
    $before = $this->publications(self::A);
    $this->config('cgspace_importer.mappings')->set('mappings', [[
      'source' => 'name', 'target' => 'title', 'process' => ['plugin' => 'nonexistent_fixture_plugin'],
    ]])->save();
    $prior = '2024-01-01T12:00:00Z';
    \Drupal::state()->set('cgspace_importer.last_run', $prior);
    $totals = $this->import($this->item(self::A, 'Attempted write'));
    self::assertSame($prior, \Drupal::state()->get('cgspace_importer.last_run'));
    $nodes = $this->publications(self::A);
    self::assertSame(array_keys($before), array_keys($nodes));
    if ($existing) {
      self::assertSame('Before failure', reset($nodes)->label());
    }
    self::assertSame(0, $totals[$existing ? 'updated' : 'created']);
  }

  public function testDuplicateSitemapItemCount(): void {
    $importer = new NodeImporter();
    $importer->add($this->item(self::A));
    $before = $this->publications(self::A);
    $this->serve([self::A => $this->record($this->item(self::A, 'Different title')), self::B => $this->record($this->item(self::B))]);
    $context = [];
    (new BatchNodeService())->batchCreateFromSitemapProcess([self::A, self::B], 0, 1, $context);
    $after = $this->publications(self::A);
    self::assertSame(array_keys($before), array_keys($after));
    self::assertSame($this->item()['name'], reset($after)->label());
    self::assertCount(1, $this->publications(self::B));
    self::assertSame(1, $context['results']['total']['created']);
    self::assertSame(1, $context['results']['total']['skipped']);
  }

  public function testUnknownUuidAndEmptyChunk(): void {
    $importer = new NodeImporter();
    $importer->add($this->item());
    $before = $this->publications(self::A);
    self::assertTrue($importer->exists(self::A));
    self::assertFalse($importer->exists(self::D));
    self::assertSame(reset($before)->id(), $importer->get(self::A)->id());
    $context = [];
    (new BatchNodeService())->batchDeleteProcess([], 0, 1, $context);
    self::assertFalse($importer->delete([self::D], $context));
    self::assertSame(0, $context['results']['total']['deleted']);
    self::assertSame(array_keys($before), array_keys($this->publications(self::A)));
  }

  public static function missingDetailUuids(): array {
    return [
      'absent' => [[]],
      'null' => [['uuid' => NULL]],
      'empty string' => [['uuid' => '']],
      'whitespace' => [['uuid' => " \t\n"]],
      'non-breaking space' => [['uuid' => "\u{00A0}"]],
    ];
  }

  /**
   * @dataProvider missingDetailUuids
   */
  #[\PHPUnit\Framework\Attributes\DataProvider('missingDetailUuids')]
  public function testMissingDetailUuidCannotCreateAnUnidentifiableNode(array $identity): void {
    $item = $this->item();
    unset($item['uuid']);
    $checkpoint = '2024-01-01T00:00:00Z';
    \Drupal::state()->set('cgspace_importer.last_run', $checkpoint);
    $totals = $this->import($identity + $item);

    self::assertCount(0, Node::loadMultiple(), 'A lookup by UUID alone would miss an orphaned node.');
    self::assertSame(0, $totals['created']);
    self::assertSame(0, $totals['updated']);
    self::assertSame(1, $totals['skipped']);
    self::assertGreaterThan($checkpoint, \Drupal::state()->get('cgspace_importer.last_run'));
  }

  public static function mixedBatchSources(): array {
    return ['search' => [FALSE], 'sitemap' => [TRUE]];
  }

  /**
   * @dataProvider mixedBatchSources
   */
  #[\PHPUnit\Framework\Attributes\DataProvider('mixedBatchSources')]
  public function testMixedBatchCountsMissingDetailUuidOnce(bool $sitemap): void {
    $incomplete = $this->item();
    unset($incomplete['uuid']);
    $this->serve([
      self::A => $this->record($incomplete, [self::FIRST, self::SECOND]),
      self::B => $this->record($this->item(self::B)),
    ]);
    $batch = new BatchNodeService();
    $context = [];
    if ($sitemap) {
      $batch->batchCreateFromSitemapProcess([self::A, self::B], 0, 2, $context);
      $batch->batchCreateFromSitemapProcess([self::A], 1, 2, $context);
    }
    else {
      $batch->batchListProcess(self::FIRST, '', 0, $context);
      $batch->batchListProcess(self::SECOND, '', 0, $context);
      for ($index = 0; $index < 3; $index++) {
        $batch->batchLoadProcess($index, 3, $context);
        $batch->batchUpdateProcess($index, 3, $context);
      }
    }
    $nodes = Node::loadMultiple();
    self::assertCount(1, $nodes);
    self::assertSame(self::B, reset($nodes)->field_cg_uuid->value);
    $totals = $context['results']['total'];
    self::assertSame(1, $totals['created']);
    self::assertSame(0, $totals['updated']);
    self::assertSame(1, $totals['skipped']);
  }

  public function testDirectWritesRequireADetailUuid(): void {
    $importer = new NodeImporter();
    $original = $this->item(self::A, 'Original title');
    $original['metadata']['dcterms.publisher'] = [['value' => 'Original publisher']];
    $importer->add($original);
    $nodes = $this->publications(self::A);
    self::assertCount(1, $nodes);
    $node = reset($nodes);

    $incomplete = $this->item(self::A, 'Replacement title');
    unset($incomplete['uuid']);
    $incomplete['metadata']['dcterms.publisher'] = [['value' => 'Replacement publisher']];
    $importer->add($incomplete);
    $importer->update($node, $incomplete);

    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $saved = Node::loadMultiple();
    self::assertSame(array_keys($nodes), array_keys($saved));
    self::assertSame(self::A, $saved[$node->id()]->field_cg_uuid->value);
    self::assertSame('Original title', $saved[$node->id()]->label());
    self::assertSame('Original publisher', $saved[$node->id()]->field_cg_publisher->value);
  }

}
