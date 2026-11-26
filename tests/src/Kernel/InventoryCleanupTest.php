<?php

declare(strict_types=1);

namespace Drupal\Tests\cgspace_importer\Kernel;

use Drupal\cgspace_importer\BatchNodeService;
use Drupal\cgspace_importer\ImportInventory;
use Drupal\cgspace_importer\InventoryBatch;
use Drupal\cgspace_importer\InventoryCleanup;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Queue\Batch;
use Drupal\node\Entity\Node;

/**
 * @group cgspace_importer
 */
#[\PHPUnit\Framework\Attributes\Group('cgspace_importer')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(FALSE)]
final class InventoryCleanupTest extends ImporterKernelBase {

  private int $now = 1700000000;
  private float $tick = 0;
  private float $step = 0;

  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('cgspace_importer', ['cgspace_import_run', 'cgspace_import_row', 'cgspace_import_issue']);
    $clock = $this->createStub(TimeInterface::class);
    $clock->method('getRequestTime')->willReturn($this->now);
    $clock->method('getCurrentTime')->willReturnCallback(fn() => $this->now);
    $clock->method('getCurrentMicroTime')->willReturnCallback(fn() => $this->tick += $this->step);
    $this->container->set('datetime.time', $clock);
  }

  private function cron(): void {
    $this->container->get('module_handler')->invoke('cgspace_importer', 'cron');
  }

  private function rows(string $table, string $key, string|int $value): int {
    return (int) \Drupal::database()->select($table, 't')->condition($key, $value)->countQuery()->execute()->fetchField();
  }

  /**
   * Seed the same persisted callback and queue descriptors used by Drush.
   */
  private function batch(string $run, bool $marked = FALSE, bool $mixed = FALSE): int {
    $storage = $this->container->get('batch.storage');
    $id = (int) $storage->getId();
    $name = "drupal_batch:$id:0";
    $queue = new Batch($name, \Drupal::database());
    $queue->createItem([[InventoryBatch::class, 'delete'], [$run]]);
    $set = [
      'finished' => [new BatchNodeService(), 'batchFinished'],
      'queue' => ['class' => Batch::class, 'name' => $name],
    ];
    if ($marked) {
      $set['cgspace_import_run'] = $run;
    }
    if ($mixed) {
      $queue->createItem(['another_module_callback', []]);
    }
    $storage->update(['id' => $id, 'sets' => [$set]]);
    return $id;
  }

  public function testBudgetFencesLateWorkersAndFinishesOnLaterPass(): void {
    $run = ImportInventory::begin();
    $bid = $this->batch($run, TRUE);
    $inventory = ImportInventory::resume($run, $bid);
    $inventory->append('', array_fill(0, 10000, self::A));
    $node = Node::create(['type' => 'cgspace_publication', 'title' => 'Local', 'status' => 1, 'field_cg_uuid' => self::B]);
    $node->save();
    $context = [];
    InventoryBatch::candidates($run, FALSE, $context);
    $this->now += 86400;
    $this->step = 10;
    $this->cron();
    self::assertSame(5001, $this->rows('cgspace_import_row', 'run_id', $run));
    $context = [];
    InventoryBatch::delete($run, $context);
    self::assertTrue($context['results']['failed']);
    self::assertSame(1, $this->rows('node', 'nid', $node->id()));

    // A worker already holding the inventory cannot append or revive it.
    try {
      $inventory->append('', [self::B]);
      self::fail('A late worker wrote to an expired inventory.');
    }
    catch (\RuntimeException $error) {
      self::assertStringContainsString('expired', $error->getMessage());
    }
    $checkpoint = '2023-01-01T00:00:00Z';
    \Drupal::state()->set('cgspace_importer.last_run', $checkpoint);
    (new BatchNodeService())->batchUpdateFinished(TRUE, ['inventory' => $run], []);
    self::assertSame($checkpoint, \Drupal::state()->get('cgspace_importer.last_run'));
    self::assertSame(5001, $this->rows('cgspace_import_row', 'run_id', $run));
    $this->cron();
    self::assertSame(1, $this->rows('cgspace_import_row', 'run_id', $run));
    $cleanup = $this->container->get(InventoryCleanup::class);
    $preview = $cleanup->preview()['totals'];
    self::assertSame(1, $preview['rows']);
    self::assertSame($preview, $cleanup->purge(), 'Manual cleanup resumes a partially committed cron run.');
    self::assertSame(0, $this->rows('cgspace_import_run', 'run_id', $run));
    self::assertSame(0, $this->rows('batch', 'bid', $bid));
    self::assertSame(0, $this->rows('queue', 'name', "drupal_batch:$bid:0"));
  }

  public function testPurgeMeasuresOwnedDataAndRechecksActivity(): void {
    $cleanup = $this->container->get(InventoryCleanup::class);
    $db = \Drupal::database();
    $legacy = ImportInventory::begin();
    $legacyBid = $this->batch($legacy);
    ImportInventory::resume($legacy)->append(self::FIRST, array_fill(0, 5001, self::A));
    $message = 'Discover page 2 HTTP 503';
    $db->insert('cgspace_import_issue')->fields(['run_id' => $legacy, 'message' => $message, 'bytes' => strlen($message)])->execute();
    $mixed = ImportInventory::begin();
    $mixedBid = $this->batch($mixed, TRUE, TRUE);
    ImportInventory::resume($mixed, $mixedBid)->append('', [self::B]);
    $active = ImportInventory::begin();
    $activeBid = $this->batch($active, TRUE);
    $worker = ImportInventory::resume($active, $activeBid);
    $this->now += 86399;
    $zero = ['batches' => 0, 'inventories' => 0, 'rows' => 0, 'jobs' => 0, 'bytes' => 0];
    self::assertSame($zero, $cleanup->purge());
    self::assertSame($zero, $cleanup->preview()['totals']);
    $this->now++;
    self::assertSame(3, $cleanup->preview()['totals']['inventories']);
    // The worker renews its heartbeat after the first preview.
    $worker->append('', [self::C]);
    $this->now += 5;

    $batchPayload = $db->select('batch', 'b')->fields('b', ['batch'])
      ->condition('bid', $legacyBid)->execute()->fetchField();
    $operation = serialize([[InventoryBatch::class, 'delete'], [$legacy]]);
    // Each scoped UUID row has four 36-byte identifiers. The global row has three.
    $bytes = 5001 * 144 + 108 + 36 + strlen($message) + strlen($batchPayload) + strlen($operation);
    $expected = ['batches' => 1, 'inventories' => 2, 'rows' => 5003, 'jobs' => 1, 'bytes' => $bytes];
    $preview = $cleanup->preview();
    $runs = array_column($preview['inventories'], NULL, 'id');
    self::assertSame($legacyBid, $runs[$legacy]['bid']);
    self::assertSame(0, $runs[$mixed]['batches']);
    self::assertFalse($runs[$active]['eligible']);
    self::assertSame($expected, $preview['totals']);
    $before = $db->select('cgspace_import_run', 'r')->fields('r')->condition('run_id', $legacy)->execute()->fetchObject();
    self::assertSame(0, (int) $before->expired);
    self::assertSame(0, (int) $before->scan_after);
    self::assertSame($expected, $cleanup->purge());
    self::assertSame($zero, $cleanup->purge());
    self::assertSame(0, $this->rows('cgspace_import_issue', 'run_id', $legacy));
    self::assertSame(0, $this->rows('batch', 'bid', $legacyBid));
    self::assertSame(0, $this->rows('queue', 'name', "drupal_batch:$legacyBid:0"));
    self::assertSame(1, $this->rows('batch', 'bid', $mixedBid));
    self::assertSame(2, $this->rows('queue', 'name', "drupal_batch:$mixedBid:0"));
    self::assertSame(1, $this->rows('batch', 'bid', $activeBid));
    self::assertSame(1, $this->rows('cgspace_import_row', 'run_id', $active));
  }

  public function testLegacyQueuesAndLongRunningInventory(): void {
    $legacy = ImportInventory::begin();
    $mixed = ImportInventory::begin();
    $active = ImportInventory::begin();
    $mixedBid = $this->batch($mixed, FALSE, TRUE);
    $activeBid = $this->batch($active, TRUE);
    $legacyBid = $this->batch($legacy);
    $inventory = ImportInventory::resume($active, $activeBid);
    $this->now += 86399;
    $this->cron();
    self::assertSame(1, $this->rows('batch', 'bid', $legacyBid));
    // Still producing a sitemap after the first day without a new callback.
    $inventory->append('', (function () {
      yield self::A;
      $this->now += 120;
      $this->cron();
      yield self::B;
    })());
    $this->cron();
    self::assertSame(0, $this->rows('batch', 'bid', $legacyBid));
    self::assertSame(0, $this->rows('queue', 'name', "drupal_batch:$legacyBid:0"));
    self::assertSame(2, $this->rows('queue', 'name', "drupal_batch:$mixedBid:0"));
    self::assertSame(1, $this->rows('batch', 'bid', $mixedBid));
    self::assertSame(0, $this->rows('cgspace_import_run', 'run_id', $mixed));
    self::assertSame(1, $this->rows('batch', 'bid', $activeBid));
    self::assertSame(2, $this->rows('cgspace_import_row', 'run_id', $active));
  }

  public function testUpgradePreservesExistingRuns(): void {
    $id = ImportInventory::begin();
    $db = \Drupal::database();
    foreach (['batch_id', 'expired', 'scan_after'] as $field) {
      $db->schema()->dropField('cgspace_import_run', $field);
    }
    $this->container->get('module_handler')->loadInclude('cgspace_importer', 'install');
    cgspace_importer_update_800106();
    cgspace_importer_update_800106();
    $db->schema()->dropTable('cgspace_import_issue');
    cgspace_importer_update_800107();
    cgspace_importer_update_800107();
    self::assertTrue($db->schema()->tableExists('cgspace_import_issue'));
    self::assertSame(1, $this->rows('cgspace_import_run', 'run_id', $id));
    ImportInventory::resume($id)->append('', [self::A]);
    self::assertSame(1, $this->rows('cgspace_import_row', 'run_id', $id));
  }

}
