<?php

namespace Drupal\cgspace_importer;

use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Messenger\MessengerTrait;
/**
 * Class BatchNodeService.
 */

class BatchNodeService {

  use MessengerTrait;

  /**
   * @var CGSpaceProxy The CGSpaceProxy object
   */
  protected CGSpaceProxy $proxy;

  /**
   * @var  ImmutableConfig The cgspace_importer.settings.general configuration object
   */
  protected ImmutableConfig $configuration;

  /**
   * @var LoggerChannelInterface
   * The Logger Object for cgspace_importer channel
   */
  protected LoggerChannelInterface $logger;

  /**
   * @var NodeImporter the NodeImporter Object
   */
  protected NodeImporter $nodeImporter;


  public function __construct() {
    $configFactory = \Drupal::service('config.factory');
    $httpClient = \Drupal::service('http_client');
    $loggerFactory = \Drupal::service('logger.factory');
    $this->configuration = $configFactory->get('cgspace_importer.settings.general');

    $endpoint = $this->configuration->get('endpoint');
    $this->proxy = new CGSpaceProxy($endpoint, $configFactory, $httpClient, $loggerFactory);
    $this->logger = $loggerFactory->get('cgspace_importer');
    $this->nodeImporter = new NodeImporter();

  }

  /**
   * Load item from CGSpace and stores it on the Batch process $context['results'][$item_id]
   * @param $current
   * The current item index previosly stored on context['results']['items'] by List processes
   * @param $total
   * The total amount of items.
   * @param $context
   * The Batch Process context
   * @return void
   */
  public function batchLoadProcess($current, $total, &$context):void {
    //avoid to process skipped elements
    if(isset($context['results']['items'][$current])) {
      $item_id = $context['results']['items'][$current];

      $this->initContext($context);
      $context['results'][$item_id] = $this->loadItem($item_id, $context);

      $this->printMessage("Getting", $current, $total, $context['message']);

    }
  }

  /**
   * Loads a detail and counts rejected items before they reach the importer.
   */
  private function loadItem(string $uuid, &$context): array {
    // A publication can appear in several collections or sitemap pages.
    if (isset($context['results']['missing_uuid'][$uuid])) {
      return [];
    }
    $item = $this->proxy->getItem($uuid);
    if ($item === []) {
      $context['results']['failed'] = TRUE;
    }
    elseif ($this->nodeImporter->validateItemUuid($item, $uuid)) {
      return $item;
    }
    else {
      $context['results']['missing_uuid'][$uuid] = TRUE;
    }
    $context['results']['total']['skipped']++;
    return [];
  }

  /**
   * Load the full list of items from CGSpace sitemap and stores it on the Batch process $context['results']['items']
   * @param $context
   * The Batch Process context
   * @return void
   */
  public function batchListFromSitemapProcess(&$context):void {
    $this->initContext($context);

    $context['results']['items'] = $this->proxy->getItemsFromSitemap();

  }

  /**
   * Returns the list of items UUIDs for the passed collection applying
   * optional query and page parameters for CGSpace API
   * @param $collection
   * The CGSpace collection UUID
   * @param $query
   * The query parameter for CGSpace API
   * @param $page
   * The page for the CGSpace query
   * @param $context
   * The Batch Process context
   * @return void
   */
  public function batchListProcess($collection, $query, $page, &$context): void {
    $this->batchListPage($collection, $query, $page, NULL, $context);
  }

  /**
   * Indexes one page of the import and checks the count used to plan the batch.
   */
  public function batchListPage($collection, $query, $page, ?int $expectedTotal, &$context): void {
    $this->initContext($context);
    $items = $this->proxy->getPagedItemsByQuery($collection, $query, $page, [], $expectedTotal);
    if ($expectedTotal !== NULL) {
      // A repeated or unidentified row may hide a change on a later page.
      $context['results']['seen'][$collection] ??= [];
      $context['results']['seen'][$collection] += array_fill_keys($items, TRUE);
      if (($page + 1) * $this->configuration->get('page_size') >= $expectedTotal) {
        if (count($context['results']['seen'][$collection]) !== $expectedTotal) {
          $context['results']['failed'] = TRUE;
        }
        unset($context['results']['seen'][$collection]);
      }
    }
    $context['results']['items'] ??= [];
    foreach ($items as $uuid) {
      $context['results']['items'][] = $uuid;
    }
    $total = ($context['results']['list'][$collection] ?? 0) + count($items);
    $context['results']['list'][$collection] = $total;
    $context['message'] = t('@items items indexed for collection @collection', [
      '@items' => $total,
      '@collection' => $collection,
    ]);
  }

  /**
   * Collects identifiable items per scope until the deletion list is complete.
   */
  public function batchListDeletionPage(string $collection, int $page, int $expectedTotal, &$context): void {
    $items = $this->proxy->getPagedItemsByQuery($collection, '', $page, [], $expectedTotal);
    foreach ($items as $uuid) {
      $uuid = strtolower($uuid);
      if (!Uuid::isValid($uuid)) {
        throw new \UnexpectedValueException("Invalid item UUID in CGSpace collection $collection.");
      }
      $context['results']['listed_by_collection'][$collection][$uuid] = TRUE;
    }
  }

  /**
   * Publishes the inventory only after every selected scope has been verified.
   */
  public function batchVerifyDeletionList(array $counts, &$context): void {
    $present = [];
    foreach ($counts as $collection => $expectedTotal) {
      $listed = $context['results']['listed_by_collection'][$collection] ?? [];
      if (count($listed) !== $expectedTotal) {
        throw new \UnexpectedValueException("Incomplete CGSpace inventory for collection $collection.");
      }
      $present += $listed;
    }
    $context['results']['items'] = array_keys($present);
    unset($context['results']['listed_by_collection']);
  }

  /**
   * Create a new Node if node with current UUID doesn't exist otherwise update it
   * @param $current
   * The current item index previosly stored on context['results']['items'] by List processes
   * @param $total
   * The total amount of items.
   * @param $context
   * The Batch Process context
   * @return void
   */
  public function batchUpdateProcess($current, $total, &$context): void {
    $this->initContext($context);
    $uuid = $context['results']['items'][$current] ?? NULL;
    if ($uuid === NULL) {
      return;
    }
    $item = $context['results'][$uuid];
    unset($context['results'][$uuid]);
    if ($item === []) {
      return;
    }
    if (empty($item['name']) || $item['name'] === 'null') {
      $context['results']['total']['skipped']++;
      return;
    }
    $node = $this->nodeImporter->get($uuid);
    if (!$this->nodeImporter->saveItem($item, $node ?: NULL)) {
      $context['results']['failed'] = TRUE;
      return;
    }
    $context['results']['total'][$node ? 'updated' : 'created']++;
    $this->printMessage($node ? 'Updating' : 'Adding', $current, $total, $context['message']);
  }

  /**
   * Creates a list of Nodes loading them from CGSpace from the array of UUIDs passed as argument
   * @param $uuids
   * an array of CGSpace items uuids
   * @param $current
   * current process operation
   * @param $total
   * number of total operations
   * @param $context
   * the Batch process context
   * @return void
   */
  public function batchCreateFromSitemapProcess($uuids, $current, $total, &$context):void {

    $this->initContext($context);

    $previousSkipped = $context['results']['total']['skipped'];
    $added = 0;
    foreach ($uuids as $uuid) {
      if ($this->nodeImporter->exists($uuid)) {
        $context['results']['total']['skipped']++;
        continue;
      }
      $item = $this->loadItem($uuid, $context);
      $this->printMessage("Getting", $current, $total, $context['message']);

      if ($item === []) {
        continue;
      }
      if (empty($item['name']) || $item['name'] === 'null') {
        $this->logger->warning('CGSpace Item @uuid has invalid name: @name.', [
          '@uuid' => $uuid,
          '@name' => $item['name'] ?? '',
        ]);
        $context['results']['total']['skipped']++;
        continue;
      }
      if ($this->nodeImporter->saveItem($item)) {
        $context['results']['total']['created']++;
        $added++;
      }
      else {
        $context['results']['failed'] = TRUE;
      }
    }

    $processed = $current * $this->configuration->get('node_chunk_size') + count($uuids);
    $skipped = $context['results']['total']['skipped'] - $previousSkipped;
    $this->printMessage("$processed Processed, $added Added, $skipped Skipped Chunk:", $current, $total, $context['message']);
  }

  /**
   * Delete a list of Nodes with field mapped as uuid_field in the array of UUIDs passed as argument
   * @param $uuids
   * an array of CGSpace items uuids
   * @param $current
   * current process operation
   * @param $total
   * number of total operations
   * @param $context
   * the Batch process context
   * @return void
   */
  public function batchDeleteProcess($uuids, $current, $total, &$context): void {
    $this->initContext($context);
    if ($uuids) {
      if (!isset($context['results']['items'])) {
        throw new \UnexpectedValueException('Missing verified CGSpace inventory for deletion.');
      }
      $present = array_fill_keys(array_map('strtolower', $context['results']['items']), TRUE);
      $missing = array_filter($uuids, static fn ($uuid) => !isset($present[strtolower($uuid)]));
      if ($missing) {
        $context['results']['total']['deleted'] += $this->nodeImporter->deletePublishedNodes($missing, $context);
      }
    }
    $this->printMessage("Deleting...", $current, $total, $context['message']);
  }

  /**
   * Print final results
   * @param $success
   * The Batch process status
   * @param $results
   * The batch process results
   * @param $operations
   * the Batch process operations
   * @return void
   */
  public function batchFinished($success, $results, $operations):void {
    if (isset($results['outcome'])) {
      $this->finishReportedBatch($success, $results);
      return;
    }
    // Batches queued before reports were introduced still use their old results.
    if (isset($results['inventory']) && !ImportInventory::finish($results['inventory'])) {
      $results['failed'] = TRUE;
    }

    if(!isset($results['total'])) {
      $results['total'] = [
        'updated' => 0,
        'created' => 0,
        'deleted' => 0,
        'skipped' => 0,
      ];
    }

    if ($success) {

      $recap_message =  t("@created/@updated/@deleted/@skipped (created/updated/deleted/skipped) nodes.",
        [
          "@created" => $results['total']['created'],
          "@updated" => $results['total']['updated'],
          "@deleted" => $results['total']['deleted'],
          "@skipped" => $results['total']['skipped']
        ]);

      $summary_message = t("@total Processed items.",
        [
          "@total" => $results['total']['created'] + $results['total']['updated'] + $results['total']['deleted'],
          "@skipped" => $results['total']['skipped']
        ]);


      if (!empty($results['failed'])) {
        $warning = t('The import was incomplete. The synchronization checkpoint was retained.');
        $this->logger->error($warning);
        if (PHP_SAPI !== 'cli') {
          $this->messenger()->addError($warning);
        }
      }
      $this->logger->notice($recap_message);
      $this->logger->notice($summary_message);

      if(PHP_SAPI !== 'cli') {
        $this->messenger()->addMessage($recap_message);
        $this->messenger()->addMessage($summary_message);
      }

    }
    else {
      $error_operation = reset($operations);
      $this->logger->error(
        t("An error occurred while processing @operation with arguments : @args",
          [
            '@operation' => $error_operation[0],
            '@args' => print_r($error_operation[0], TRUE)
          ])
      );
    }
  }

  /**
   * On Batch success set the cgspace_importer.last_run State variable
   * @param $success
   * The Batch process status
   * @param $results
   * The batch process results
   * @param $operations
   * the Batch process operations
   * @return void
   */
  public function batchUpdateFinished($success, $results, $operations): void {
    if (isset($results['outcome'])) {
      $this->finishReportedBatch($success, $results);
      return;
    }
    // Batches queued before reports were introduced still use their old results.
    // A late finish callback must not checkpoint an inventory claimed by cron.
    if (isset($results['inventory'])) {
      if (!ImportInventory::finish($results['inventory'])) {
        $results['failed'] = TRUE;
      }
      unset($results['inventory']);
    }
    if ($success && empty($results['failed'])) {
      $state = \Drupal::state();
      if (!empty($results['backfilled'])) {
        $state->resetCache();
        $pending = $state->get('cgspace_importer.collections_added', []);
        $state->set('cgspace_importer.collections_added', array_values(array_diff($pending, $results['backfilled'])));
      }
      // Already queued batches from an older release lack a start timestamp.
      $started = $results['started'] ?? \Drupal::time()->getCurrentTime();
      $state->set('cgspace_importer.last_run', gmdate('Y-m-d\TH:i:s\Z', $started));
    }
    $this->batchFinished($success, $results, $operations);
  }

  /**
   * Publishes a bounded report before removing its work rows.
   */
  private function finishReportedBatch(bool $success, array $results): void {
    $run = $results['inventory'];
    $operation = $results['operation'];
    $errors = $results['error'] ?? 0;
    $warnings = $results['warning'] ?? 0;
    $total = $results['total'];
    ImportReport::printIssues($run, $results['console']);
    // Commit the checkpoint, pending histories, report and inventory cleanup together.
    $transaction = \Drupal::database()->startTransaction();
    try {
      $closed = ImportInventory::finish($run);
      $fatal = !$success || !$closed || !empty($results['failed']);
      if (!$success || !$closed || !empty($results['stopped'])) {
        $errors++;
      }
      $complete = !$fatal && !$errors;
      $advance = $operation !== 'delete' && ($complete || (!$fatal && $operation === 'update' && !empty($results['usable'])));
      $state = \Drupal::state();
      if ($advance) {
        $state->set('cgspace_importer.last_run', gmdate('Y-m-d\TH:i:s\Z', $results['started']));
      }
      if (!$fatal && !empty($results['backfilled'])) {
        $finished = array_diff($results['backfilled'], array_keys($results['incomplete'] ?? []));
        $state->resetCache();
        $pending = $state->get('cgspace_importer.collections_added', []);
        $state->set('cgspace_importer.collections_added', array_values(array_diff($pending, $finished)));
      }

      $status = $complete ? 'Complete' : ($fatal || empty($results['usable']) ? 'Incomplete' : 'Partial');
      $summary = "$operation: $status. {$total['created']} created, {$total['updated']} updated, {$total['deleted']} deleted, {$total['skipped']} skipped. $errors errors, $warnings warnings.";
      if ($operation !== 'delete') {
        $summary .= $advance ? ' Checkpoint advanced.' : ' Checkpoint retained.';
      }
      if (!$complete) {
        $date = substr((string) ($results['since'] ?? ''), 0, 10);
        $retry = $operation === 'update' && $date ? "update $date" : $operation;
        if (!empty($results['previous']) && $operation === 'update') {
          $summary .= ' Previous checkpoint: ' . $results['previous'] . '.';
        }
        if ($operation === 'delete' && !empty($results['incomplete'])) {
          $summary .= ' Deletion suspended because the inventory could not be verified.';
        }
        $summary .= ' Retry: drush cgspace_importer:' . $retry . ($results['global'] ? ' --all' : '') . '.';
        if (!$closed) {
          $summary .= ' Inventory expired before completion.';
        }
        if (isset($results['stop_reason'])) {
          $summary .= ' ' . $results['stop_reason'];
        }
      }
      ImportReport::line($run, $summary, $results['console']);
    }
    catch (\Throwable $error) {
      $transaction->rollBack();
      throw $error;
    }
    unset($transaction);
    if (PHP_SAPI !== 'cli') {
      $message = t('CGSpace report @run: @summary', ['@run' => $run, '@summary' => $summary]);
      $this->messenger()->addMessage($message, $complete ? 'status' : 'warning');
    }
    $results['outcome']->ok = $complete;
  }

  /**
   * Passes the scopes of the full collection imports to the finish callback.
   */
  public function batchRecordBackfill(array $collections, &$context): void {
    $context['results']['backfilled'] = $collections;
  }

  /**
   * Internal function to initialize context variables
   * @param $context
   * The batch process context
   * @return void
   */
  private function initContext(&$context):void {
    $context['results']['started'] ??= \Drupal::time()->getCurrentTime();
    if(!isset($context['results']['total'])) {
      $context['results']['total'] = [
        'updated' => 0,
        'created' => 0,
        'deleted' => 0,
        'skipped' => 0,
      ];
    }
  }

  /**
   * Internal function to print report messages
   *
   * @param $action
   * The initial text before statistics
   * @param $current
   * current process index
   * @param $total
   * number of items to process
   * @param $message
   * the Batch process context['message']
   * @return void
   */
  private function printMessage($action, $current, $total, &$message):void {

    $message = t("@action @current/@total - @percentage%.",
      [
        '@action' => $action,
        '@current' => $current + 1,
        '@total' => $total,
        '@percentage' => round(($current + 1) * 100 / $total, 1),
      ]);
  }
}
