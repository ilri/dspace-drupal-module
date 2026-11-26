<?php

namespace Drupal\cgspace_importer\Drush\Commands;

use Consolidation\AnnotatedCommand\Attributes as CLI;
use Drupal\cgspace_importer\ImportBatch;
use Drupal\cgspace_importer\InventoryCleanup;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

/**
 * Exposes the same import operations to Drush 12.5 and Drush 13.
 */
final class ImporterCommands extends DrushCommands {

  use AutowireTrait;

  public function __construct(
    private readonly ImportBatch $batch,
    private readonly InventoryCleanup $cleanup,
  ) {
    parent::__construct();
  }

  #[CLI\Command(name: 'cgspace_importer:create', aliases: ['cgspace-create'])]
  #[CLI\Option(name: 'all', description: 'Import the global sitemap.')]
  public function createPublications(array $options = ['all' => FALSE]): int {
    return $this->batch->create($options) ? 0 : 1;
  }

  #[CLI\Command(name: 'cgspace_importer:update', aliases: ['cgspace-update'])]
  #[CLI\Argument(name: 'last_modified', description: 'Start date in UTC, YYYY-MM-DD.')]
  #[CLI\Option(name: 'all', description: 'Search all CGSpace collections.')]
  public function updatePublications(string $last_modified = '', array $options = ['all' => FALSE]): int {
    return $this->batch->update($last_modified, $options) ? 0 : 1;
  }

  #[CLI\Command(name: 'cgspace_importer:delete', aliases: ['cgspace-delete'])]
  #[CLI\Option(name: 'all', description: 'Compare published nodes with the global sitemap.')]
  public function deletePublications(array $options = ['all' => FALSE]): int {
    return $this->batch->delete($options) ? 0 : 1;
  }

  /**
   * Clean up temporary imports after 24 hours without a heartbeat.
   */
  #[CLI\Command(name: 'cgspace_importer:purge', aliases: ['cgspace-purge'])]
  #[CLI\Option(name: 'dry-run', description: 'Show inventories, eligibility and estimated logical size.')]
  public function purge(array $options = ['dry-run' => FALSE]): void {
    $dryRun = $options['dry-run'] || $this->getConfig()->simulate();
    if ($dryRun) {
      $preview = $this->cleanup->preview();
      $rows = [];
      foreach ($preview['inventories'] as $run) {
        $batch = $run['bid'] ?: '—';
        if ($run['bid'] && !$run['batches']) {
          $batch .= ' (linked only)';
        }
        $rows[] = [
          $run['id'], $batch, gmdate('Y-m-d H:i:s', $run['changed']),
          $run['eligible'] ? 'Eligible' : 'Recent', gmdate('Y-m-d H:i:s', $run['eligible_at']),
          $run['rows'], $run['jobs'], sprintf('%.2f', $run['bytes'] / 1048576),
        ];
      }
      if ($rows) {
        $this->io()->table(['Inventory', 'Batch', 'Last activity (UTC)', 'Status', 'Eligible from (UTC)', 'Work rows', 'Queue jobs', 'Logical MiB'], $rows);
      }
      else {
        $this->io()->writeln('No temporary inventories found.');
      }
      $totals = $preview['totals'];
    }
    else {
      $totals = $this->cleanup->purge();
    }
    $this->io()->table(['Metric', $dryRun ? 'Eligible for purge' : 'Removed'], [
      ['Drupal batches', $totals['batches']],
      ['Inventories', $totals['inventories']],
      ['Work rows', $totals['rows']],
      ['Queue jobs', $totals['jobs']],
      ['Logical payload', sprintf('%.2f MiB (%d bytes)', $totals['bytes'] / 1048576, $totals['bytes'])],
    ]);
  }

}
