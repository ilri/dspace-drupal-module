<?php

namespace Drupal\cgspace_importer;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Queue\Batch;

/**
 * Reclaims abandoned inventories and the Drupal batches that own them.
 */
final class InventoryCleanup {

  private const ROWS_PER_TRANSACTION = 5000;
  private const CRON_SECONDS = 10;
  private const INACTIVE_SECONDS = 86400;
  private const ZERO = ['batches' => 0, 'inventories' => 0, 'rows' => 0, 'jobs' => 0, 'bytes' => 0];

  public function __construct(
    private readonly Connection $db,
    private readonly TimeInterface $time,
  ) {}

  public function expire(): void {
    $this->clean($this->time->getCurrentMicroTime() + self::CRON_SECONDS);
  }

  /**
   * Drains the inventories already stale when the command started.
   */
  public function purge(): array {
    return $this->clean(NULL);
  }

  /**
   * Estimates the remaining payload of eligible runs without claiming them.
   */
  public function preview(): array {
    $now = $this->time->getCurrentTime();
    $totals = self::ZERO;
    $inventories = [];
    $runs = $this->db->select('cgspace_import_run', 'r')->fields('r')
      ->orderBy('changed')->orderBy('run_id')->execute();
    foreach ($runs as $run) {
      $counts = self::ZERO;
      $counts['inventories'] = 1;
      foreach (['cgspace_import_row', 'cgspace_import_issue'] as $table) {
        $size = $this->workSize($table, $run->run_id);
        $counts['rows'] += (int) $size->rows_count;
        $counts['bytes'] += (int) $size->payload_bytes;
      }

      $bid = (int) $run->batch_id;
      while ($record = $this->nextBatch($run, FALSE)) {
        $queue = $this->ownedQueue($record, $run->run_id, FALSE);
        if ($queue !== NULL) {
          $bid = (int) $record->bid;
          $counts['batches'] = 1;
          $counts['jobs'] = $queue['jobs'];
          $counts['bytes'] += $queue['bytes'];
          break;
        }
        if ($bid) {
          break;
        }
        // Keep the legacy scan cursor in memory during a preview.
        $run->scan_after = $record->bid;
      }
      $eligibleAt = (int) $run->changed + self::INACTIVE_SECONDS;
      $inventories[] = [
        'id' => $run->run_id, 'bid' => $bid, 'changed' => (int) $run->changed,
        'eligible_at' => $eligibleAt, 'eligible' => $eligibleAt <= $now,
      ] + $counts;
      if ($eligibleAt <= $now) {
        self::addCounts($totals, $counts);
      }
    }
    return ['inventories' => $inventories, 'totals' => $totals];
  }

  private static function addCounts(array &$totals, array $counts): void {
    foreach ($counts as $key => $count) {
      $totals[$key] += $count;
    }
  }

  private function clean(?float $deadline): array {
    $totals = self::ZERO;
    $cutoff = $this->time->getCurrentTime() - self::INACTIVE_SECONDS;
    do {
      $id = $this->db->select('cgspace_import_run', 'r')->fields('r', ['run_id'])
        ->condition('changed', $cutoff, '<=')->orderBy('changed')->orderBy('run_id')
        ->range(0, 1)->execute()->fetchField();
      if ($id === FALSE) {
        break;
      }
      // The block's transaction commits before its counts enter the report.
      self::addCounts($totals, $this->cleanBlock($id, $cutoff, $deadline === NULL));
    } while ($deadline === NULL || $this->time->getCurrentMicroTime() < $deadline);
    return $totals;
  }

  private function cleanBlock(string $id, int $cutoff, bool $measureBytes): array {
    $counts = self::ZERO;
    $transaction = $this->db->startTransaction();
    try {
      // Competes with the worker's conditional heartbeat on the same row.
      $this->db->update('cgspace_import_run')->fields(['expired' => 1])
        ->condition('run_id', $id)->condition('changed', $cutoff, '<=')->execute();
      $run = $this->db->select('cgspace_import_run', 'r')->fields('r')
        ->condition('run_id', $id)->condition('changed', $cutoff, '<=')
        ->condition('expired', 1)->forUpdate()->execute()->fetchObject();
      if (!$run) {
        return $counts;
      }
      // Bound the delete by the indexed sequence, including on SQLite.
      foreach (['cgspace_import_row', 'cgspace_import_issue'] as $table) {
        $remaining = self::ROWS_PER_TRANSACTION - $counts['rows'];
        $last = $this->db->select($table, 'w')->fields('w', ['seq'])
          ->condition('run_id', $id)->orderBy('seq')
          ->range($remaining - 1, 1)->execute()->fetchField();
        $delete = $this->db->delete($table)->condition('run_id', $id);
        if ($measureBytes) {
          $counts['bytes'] += (int) $this->workSize($table, $id, $last === FALSE ? NULL : (int) $last)->payload_bytes;
        }
        if ($last !== FALSE) {
          $counts['rows'] += $delete->condition('seq', $last, '<=')->execute();
          return $counts;
        }
        $counts['rows'] += $delete->execute();
      }
      if ($this->cleanBatch($run, $counts)) {
        $counts['inventories'] = $this->db->delete('cgspace_import_run')->condition('run_id', $id)->execute();
      }
      return $counts;
    }
    catch (\Throwable $error) {
      $transaction->rollBack();
      throw $error;
    }
  }

  private function workSize(string $table, string $id, ?int $last = NULL): object {
    $query = $this->db->select($table, 'w')->condition('run_id', $id);
    if ($last !== NULL) {
      $query->condition('seq', $last, '<=');
    }
    // All four columns contain ASCII identifiers. LENGTH is portable here.
    $query->addExpression('COUNT(*)', 'rows_count');
    $payload = $table === 'cgspace_import_issue' ? 'LENGTH(w.run_id) + w.bytes' : 'LENGTH(w.run_id) + LENGTH(w.scope) + LENGTH(w.uuid) + LENGTH(w.identity)';
    $query->addExpression("COALESCE(SUM($payload), 0)", 'payload_bytes');
    return $query->execute()->fetchObject();
  }

  /**
   * Handles one batch per transaction, keeping a cursor for unlinked runs.
   */
  private function cleanBatch(object $run, array &$counts): bool {
    $record = $this->nextBatch($run, TRUE);
    if (!$record) {
      return TRUE;
    }
    $queue = $this->ownedQueue($record, $run->run_id, TRUE);
    if ($queue !== NULL) {
      if ($queue['jobs']) {
        $counts['jobs'] = $this->db->delete('queue')->condition('name', $queue['name'])->execute();
        if ($counts['jobs'] !== $queue['jobs']) {
          throw new \RuntimeException('The batch queue changed during cleanup.');
        }
      }
      \Drupal::service('batch.storage')->delete($record->bid);
      $counts['batches'] = 1;
      $counts['bytes'] += $queue['bytes'];
      return TRUE;
    }
    if ($run->batch_id) {
      // A mixed batch can contain independent work from another module.
      return TRUE;
    }
    $this->db->update('cgspace_import_run')->fields(['scan_after' => $record->bid])
      ->condition('run_id', $run->run_id)->execute();
    return FALSE;
  }

  private function nextBatch(object $run, bool $lock): object|false {
    // Core creates its batch table lazily, after it allocates the first ID.
    if (!$this->db->schema()->tableExists('batch')) {
      return FALSE;
    }
    $query = $this->db->select('batch', 'b')->fields('b', ['bid', 'batch']);
    if ($run->batch_id) {
      $query->condition('bid', $run->batch_id);
    }
    else {
      // Covers older installations and interruptions before the first callback.
      $query->condition('bid', $run->scan_after, '>')->orderBy('bid')->range(0, 1);
    }
    return $query->forUpdate($lock)->execute()->fetchObject();
  }

  /**
   * Verify the set, queue and remaining callbacks without restoring objects.
   */
  private function ownedQueue(object $record, string $run, bool $lock): ?array {
    if (empty($record->batch) || !str_contains($record->batch, BatchNodeService::class)) {
      return NULL;
    }
    $batch = unserialize($record->batch, ['allowed_classes' => FALSE]);
    $sets = $batch['sets'] ?? [];
    if (!is_array($sets) || count($sets) !== 1 || !isset($sets[0]) || (string) ($batch['id'] ?? '') !== (string) $record->bid) {
      return NULL;
    }
    $set = $sets[0];
    $queue = 'drupal_batch:' . $record->bid . ':0';
    $finished = $set['finished'] ?? [];
    if ($this->callbackClass($finished[0] ?? NULL) !== BatchNodeService::class
      || !in_array($finished[1] ?? NULL, ['batchFinished', 'batchUpdateFinished'], TRUE)
      || ($set['queue']['name'] ?? NULL) !== $queue
      || ($set['queue']['class'] ?? NULL) !== Batch::class) {
      return NULL;
    }

    $marker = $set['cgspace_import_run'] ?? $run;
    $inventory = $set['results']['inventory'] ?? $run;
    if ($marker !== $run || $inventory !== $run) {
      return NULL;
    }
    $identified = isset($set['cgspace_import_run']) || isset($set['results']['inventory']);
    $owned = ['name' => $queue, 'jobs' => 0, 'bytes' => strlen($record->batch)];
    if (!$this->db->schema()->tableExists('queue')) {
      return $identified ? $owned : NULL;
    }
    $items = $this->db->select('queue', 'q')->fields('q', ['data'])
      ->condition('name', $queue)->forUpdate($lock)->execute();
    foreach ($items as $item) {
      $owned['jobs']++;
      $owned['bytes'] += strlen($item->data);
      $operation = unserialize($item->data, ['allowed_classes' => FALSE]);
      $callback = $operation[0] ?? [];
      $class = $this->callbackClass($callback[0] ?? NULL);
      if ($class === BatchNodeService::class && ($callback[1] ?? NULL) === 'batchRecordBackfill') {
        continue;
      }
      if ($class !== InventoryBatch::class || ($operation[1][0] ?? NULL) !== $run
        || !in_array($callback[1] ?? NULL, ['sitemap', 'search', 'import', 'candidates', 'delete'], TRUE)) {
        return NULL;
      }
      $identified = TRUE;
    }
    return $identified ? $owned : NULL;
  }

  private function callbackClass(mixed $target): ?string {
    if (is_string($target)) {
      return $target;
    }
    return ((array) $target)['__PHP_Incomplete_Class_Name'] ?? NULL;
  }

}
