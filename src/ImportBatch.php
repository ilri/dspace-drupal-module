<?php

namespace Drupal\cgspace_importer;

use Drupal\cgspace_importer\Drush\BatchProgress;
use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;

/**
 * Builds the publication batches shared by Drush and the synchronization form.
 */
class ImportBatch {

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
  ) {}

  public function create(array $options = ['all' => FALSE]): bool {
    return $this->schedule('create', $options['all'] !== FALSE);
  }

  public function update(string $last_modified = '', array $options = ['all' => FALSE]): bool {
    $since = \Drupal::state()->get('cgspace_importer.last_run');
    if ($last_modified !== '') {
      if (!preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])$/D', $last_modified)) {
        $this->loggerFactory->get('cgspace_importer')->error('Invalid date argument. Use drush cgspace_importer:update YYYY-MM-DD.');
        return FALSE;
      }
      $date = new \DateTimeImmutable($last_modified, new \DateTimeZone('UTC'));
      $since = $date->format('Y-m-d\TH:i:s\Z');
    }
    return $this->schedule('update', $options['all'] !== FALSE, $since);
  }

  public function delete(array $options = ['all' => FALSE]): bool {
    return $this->schedule('delete', $options['all'] !== FALSE);
  }

  private function schedule(string $operation, bool $global, ?string $since = NULL): bool {
    $database = \Drupal::database();
    if (PHP_SAPI === 'cli' && $database->databaseType() === 'mysql') {
      // Drush waits on a separate batch worker, leaving this connection idle.
      $database->query('SET SESSION wait_timeout = GREATEST(@@SESSION.wait_timeout, 604800)');
    }

    $query = $operation === 'update' ? "lastModified:[$since TO *]" : '';
    $delete = $operation === 'delete';
    $sitemap = $global && $operation !== 'update';
    $run = ImportInventory::begin();
    $batch = (new BatchBuilder())
      ->setTitle(t('Synchronizing CGSpace publications'))
      ->setFinishCallback([new BatchNodeService(), $delete ? 'batchFinished' : 'batchUpdateFinished']);
    $pending = \Drupal::state()->get('cgspace_importer.collections_added', []);
    $backfilled = [];
    $collections = [];
    if ($sitemap) {
      $batch->addOperation([InventoryBatch::class, 'sitemap'], [$run]);
    }
    else {
      $collections = $global ? [''] : ($this->configuredCollectionIds() ?? []);
      foreach ($collections as $collection) {
        $backfill = !$global && !$delete && in_array($collection, $pending, TRUE);
        if ($backfill) {
          $backfilled[] = $collection;
        }
        $batch->addOperation([InventoryBatch::class, 'search'], [$run, $collection, $backfill ? '' : $query]);
      }
    }
    if ($delete) {
      $batch->addOperation([InventoryBatch::class, 'candidates'], [$run, $global]);
      $batch->addOperation([InventoryBatch::class, 'delete'], [$run]);
    }
    else {
      $batch->addOperation([InventoryBatch::class, 'import'], [$run, $sitemap]);
      if ($backfilled) {
        $batch->addOperation([new BatchNodeService(), 'batchRecordBackfill'], [$backfilled]);
      }
    }
    $progressMode = BatchProgress::mode();
    batch_set($batch->toArray() + [
      'cgspace_import_run' => $run,
      'cgspace_report' => [
        'operation' => $operation, 'global' => $global, 'console' => $progressMode !== NULL,
        'since' => $since, 'previous' => \Drupal::state()->get('cgspace_importer.last_run'),
        'started' => \Drupal::time()->getCurrentTime(),
      ],
      'cgspace_progress' => $progressMode,
      'cgspace_collections' => count($collections),
    ]);
    if (PHP_SAPI === 'cli') {
      try {
        $result = drush_backend_batch_process();
        foreach ((array) $result as $set) {
          if (($result['drush_batch_process_finished'] ?? FALSE) === TRUE && is_array($set)
            && ($set['inventory'] ?? NULL) === $run && isset($set['outcome']['ok'])) {
            return $set['outcome']['ok'] === TRUE;
          }
        }
      }
      catch (\InvalidArgumentException $error) {
        // Drush throws when an interrupted worker has no valid JSON response.
      }
      ImportReport::line($run, "$operation worker ended without a final result.", $progressMode !== NULL);
      ImportReport::printIssues($run, $progressMode !== NULL);
      return FALSE;
    }
    return TRUE;
  }

  /**
   * NULL means no selected communities. An empty list means no collections.
   */
  public function configuredCollectionIds(): ?array {
    $communities = $this->configFactory->get('cgspace_importer.settings.collections')->get();
    unset($communities['_core'], $communities['langcode']);
    return $communities ? array_values(array_unique(array_merge(...array_values($communities)))) : NULL;
  }

}
