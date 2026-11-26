<?php

namespace Drupal\cgspace_importer;

use Drupal\cgspace_importer\Drush\BatchProgress;
use Drupal\Component\Uuid\Uuid;
use Drupal\node\NodeInterface;

/**
 * Bounded Drupal Batch operations shared by the form and Drush workers.
 */
final class InventoryBatch {

  private static function inventory(string $run, array &$context): ImportInventory {
    // Record the lower bound before any remote read, across worker requests.
    $context['results']['inventory'] = $run;
    $context['results']['total'] ??= ['updated' => 0, 'created' => 0, 'deleted' => 0, 'skipped' => 0];
    $batch = batch_get();
    $set = $batch['sets'][$batch['current_set'] ?? 0] ?? [];
    if (isset($set['cgspace_report'])) {
      $context['results'] = $context['results'] + $set['cgspace_report'];
      // Drush passes the results array by value to its finished callback.
      // This shared object carries the final decision into the worker's JSON.
      $context['results']['outcome'] ??= (object) ['ok' => FALSE];
    }
    $context['results']['started'] ??= \Drupal::time()->getCurrentTime();
    $batchId = $batch['id'] ?? NULL;
    return ImportInventory::resume($run, is_numeric($batchId) ? (int) $batchId : NULL);
  }

  private static function size(): int {
    return max(1, (int) \Drupal::config('cgspace_importer.settings.general')->get('node_chunk_size'));
  }

  private static function releaseBlock(): void {
    \Drupal::service('entity.memory_cache')->deleteAll();
    // Drupal keeps a revision invalidation tag for each saved node in memory.
    // After commit, its checksum backend can forget request-local tag history.
    if (!\Drupal::database()->inTransaction()) {
      \Drupal::service('cache_tags.invalidator.checksum')->reset();
    }
  }

  private static function stop(\Exception $error, array &$context): void {
    $context['results']['stop_reason'] = 'Local batch processing stopped; see the module error log.';
    $context['results']['stopped'] = TRUE;
    $context['results']['failed'] = TRUE;
    $context['finished'] = 1;
    \Drupal::logger('cgspace_importer')->error('CGSpace batch stopped: @error', ['@error' => $error->getMessage()]);
  }

  /**
   * Consumes complete XML documents before publishing their inventory.
   */
  public static function sitemap(string $run, array &$context): void {
    $progress = BatchProgress::forBatch('global sitemap', $context['results']['timings'] ?? []);
    try {
      $rows = self::inventory($run, $context);
      $proxy = CGSpaceProxy::create(\Drupal::getContainer());
      $indexed = 0;
      $onDocument = $onIndexed = NULL;
      if ($progress !== NULL) {
        $progress->fetch('index', 0);
        $onDocument = static function (int $document) use ($progress, &$indexed): void {
          $progress->fetch("sitemap $document", $indexed);
        };
        $onIndexed = static function (int $count) use ($progress, &$indexed): void {
          $first = $indexed === 0;
          $indexed = $count;
          $progress->show('Indexing', $count, force: $first);
        };
      }
      $onError = static function (string $url, \Throwable $error) use (&$context): void {
        ImportReport::issue($context['results'], '', 'Sitemap ' . ImportReport::endpoint($url), $error, 'Unverified entries skipped');
      };
      $rows->append('', $proxy->sitemapItems($onDocument, $onError), $onIndexed);
      $progress?->show('Verifying inventory', $indexed, force: TRUE);
      $distinct = $rows->count('', TRUE);
      try {
        $remote = $proxy->countCollectionItems('');
        if ($remote !== $distinct) {
          throw new \UnexpectedValueException("Sitemap has $distinct distinct items, Discover reports $remote.");
        }
      }
      catch (\GuzzleHttp\Exception\GuzzleException | \JsonException | \UnexpectedValueException $error) {
        ImportReport::issue($context['results'], '', 'Verify sitemap ' . ImportReport::endpoint('/server/api/discover/search/objects'), $error, 'Global inventory incomplete');
      }
      if (empty($context['results']['incomplete'])) {
        $progress?->show('Indexed', $indexed, $indexed, TRUE);
      }
      $progress?->close();
    }
    catch (\Exception $error) {
      $progress?->close();
      self::stop($error, $context);
    }
    finally {
      if ($progress !== NULL) {
        $context['results']['timings'] = $progress->timings();
      }
    }
  }

  /**
   * Advances one page per invocation. Scopes may overlap with each other.
   */
  public static function search(string $run, string $scope, string $query, array &$context): void {
    if (!empty($context['results']['stopped'])) {
      return;
    }
    $progress = BatchProgress::forBatch($scope === '' ? 'global search' : 'collection', $context['results']['timings'] ?? []);
    try {
      $rows = self::inventory($run, $context);
      $cursor = &$context['sandbox'];
      $page = $cursor['page'] ?? 0;
      $indexed = $cursor['indexed'] ?? 0;
      $number = $page + 1;
      $progress?->fetch("page $number", $indexed, $cursor['total'] ?? NULL);
      $location = "Discover page $number (page=$page) " . ImportReport::endpoint('/server/api/discover/search/objects');
      try {
        $result = CGSpaceProxy::create(\Drupal::getContainer())->discoverPage($scope, $query, $page, $cursor['total'] ?? NULL);
        $cursor['total'] = $result['total'];
        foreach ($result['invalid'] as $entry) {
          ImportReport::issue($context['results'], $scope, "$location entry $entry", 'Invalid or missing item UUID', 'Entry skipped');
        }
        $progress?->show("Indexing page $number", $indexed, $result['total'], $page === 0);
        $rows->append($scope, $result['uuids']);
        $cursor['indexed'] = $indexed + count($result['uuids']);
      }
      catch (\GuzzleHttp\Exception\GuzzleException | \JsonException | \UnexpectedValueException $error) {
        $action = $page === 1 && !isset($cursor['total']) ? 'Remaining pages unknown; moving to next collection' : 'Page skipped';
        ImportReport::issue($context['results'], $scope, $location, $error, $action);
      }
      $cursor['page'] = $number;
      // Without a first page, probe page 2 once to recover the page count.
      $pages = isset($cursor['total']) ? (int) ceil($cursor['total'] / \Drupal::config('cgspace_importer.settings.general')->get('page_size')) : 2;
      $context['finished'] = $pages ? min(1, $number / $pages) : 1;
      if ($context['finished'] >= 1) {
        if (empty($context['results']['incomplete'][$scope])) {
          $distinct = $rows->count($scope, TRUE);
          if ($distinct !== $cursor['total']) {
            $verification = 'Verify collection ' . ImportReport::endpoint('/server/api/discover/search/objects');
            ImportReport::issue($context['results'], $scope, $verification, "Indexed $distinct distinct UUIDs, Discover reports {$cursor['total']}", 'Inventory incomplete');
          }
          else {
            if ($cursor['total'] === 0) {
              $context['results']['usable'] = TRUE;
            }
            $progress?->show('Indexed', $cursor['indexed'], $cursor['total'], TRUE);
          }
        }
        $progress?->close();
      }
    }
    catch (\Exception $error) {
      $progress?->close();
      self::stop($error, $context);
    }
    finally {
      if ($progress !== NULL) {
        $context['results']['timings'] = $progress->timings();
      }
    }
  }

  /**
   * Fetches details only when needed and drops each payload after its save.
   */
  public static function import(string $run, bool $createOnly, array &$context): void {
    if (!empty($context['results']['stopped'])) {
      return;
    }
    $progress = BatchProgress::forBatch('publications', $context['results']['timings'] ?? []);
    try {
      $rows = self::inventory($run, $context);
      $cursor = &$context['sandbox'];
      $cursor['total'] ??= $rows->count();
      $block = $rows->block($cursor['last'] ?? 0, self::size());
      if (!$block) {
        return;
      }
      $results = &$context['results'];
      $onThumbnailError = static function (string $url, \Exception $error) use (&$row, &$results): void {
        ImportReport::issue($results, $row->scope, "Thumbnail $row->uuid " . ImportReport::endpoint($url), $error, 'Continuing without thumbnail', TRUE);
      };
      $importer = new NodeImporter($onThumbnailError);
      $ids = $importer->nodeIdsForUuids(array_column($block, 'uuid'));
      $nodes = $createOnly ? [] : \Drupal::entityTypeManager()->getStorage('node')->loadMultiple(array_unique(array_values($ids)));
      $proxy = CGSpaceProxy::create(\Drupal::getContainer());
      $rejected = [];
      $itemEndpoint = ImportReport::endpoint('/server/api/core/items/');
      foreach ($block as $offset => $row) {
        $progress?->publications(($cursor['processed'] ?? 0) + $offset, $cursor['total']);
        $rows->heartbeat();
        $key = $row->identity;
        if ($createOnly && isset($ids[$key])) {
          $results['usable'] = TRUE;
          $results['total']['skipped']++;
          continue;
        }
        if ($row->rejected || isset($rejected[$key])) {
          $results['incomplete'][$row->scope] = TRUE;
          continue;
        }
        $location = "Item $itemEndpoint$row->uuid";
        try {
          $item = $proxy->itemDetail($row->uuid);
        }
        catch (\GuzzleHttp\Exception\GuzzleException | \JsonException | \UnexpectedValueException $error) {
          ImportReport::issue($results, $row->scope, $location, $error, 'Publication skipped');
          $results['total']['skipped']++;
          continue;
        }
        if (!isset($item['uuid']) || !is_string($item['uuid']) || trim($item['uuid']) === '') {
          ImportReport::issue($results, $row->scope, $location, 'Missing UUID in item detail', 'Publication skipped');
          $rejected[$key] = TRUE;
          $rows->writeWhileActive(fn() => $rows->reject($key));
          $results['total']['skipped']++;
          continue;
        }
        if (strtolower($item['uuid']) !== $key) {
          ImportReport::issue($results, $row->scope, $location, 'Detail returned a different UUID', 'Publication skipped');
          $results['total']['skipped']++;
          continue;
        }
        if (empty($item['name']) || $item['name'] === 'null') {
          $results['total']['skipped']++;
          ImportReport::issue($results, $row->scope, $location, 'Missing publication name', 'Publication skipped');
          continue;
        }
        // An item created earlier in the same block may recur in another scope.
        $node = NULL;
        if (isset($ids[$key])) {
          $node = $nodes[$ids[$key]] ?? $importer->get($row->uuid);
        }
        if ($rows->writeWhileActive(fn() => $importer->saveItem($item, $node ?: NULL))) {
          $results['total'][$node ? 'updated' : 'created']++;
          $results['usable'] = TRUE;
          $ids[$key] ??= 0;
        }
        else {
          ImportReport::issue($results, $row->scope, $location, 'Local node save failed', 'Publication skipped; checkpoint retained');
          $results['failed'] = TRUE;
          $results['total']['skipped']++;
        }
      }
      $cursor['last'] = end($block)->seq;
      $cursor['processed'] = ($cursor['processed'] ?? 0) + count($block);
      $context['finished'] = $cursor['processed'] / $cursor['total'];
      if ($progress === NULL) {
        $context['message'] = t('Processed @count of @total publications.', ['@count' => $cursor['processed'], '@total' => $cursor['total']]);
      }
    }
    catch (\Exception $error) {
      $progress?->close();
      self::stop($error, $context);
    }
    finally {
      self::releaseBlock();
      if ($progress !== NULL) {
        $context['results']['timings'] = $progress->timings();
        if (empty($context['results']['stopped']) && isset($cursor['total'])) {
          $progress->publications($cursor['processed'] ?? 0, $cursor['total']);
        }
      }
    }
  }

  /**
   * Collects candidates without deleting until all negative checks succeeded.
   */
  public static function candidates(string $run, bool $global, array &$context): void {
    if (!empty($context['results']['stopped'])) {
      return;
    }
    try {
      $rows = self::inventory($run, $context);
      $mappings = \Drupal::config('cgspace_importer.mappings');
      $field = $mappings->get('uuid_field');
      $storage = \Drupal::entityTypeManager()->getStorage('node');
      $ids = $storage->getQuery()->accessCheck(FALSE)->condition('type', $mappings->get('content_type'))
        ->condition('status', NodeInterface::PUBLISHED)->exists($field)
        ->condition('nid', $context['sandbox']['last'] ?? 0, '>')
        ->sort('nid')->range(0, self::size())->execute();
      $proxy = CGSpaceProxy::create(\Drupal::getContainer());
      $identities = [];
      foreach ($storage->loadMultiple($ids) as $nid => $node) {
        $identities[$nid] = self::identities($node, $field);
      }
      $present = $rows->presentAmong(array_unique(array_merge(...array_values($identities))));
      $confirmed = [];
      $candidates = [];
      foreach ($identities as $nid => $uuids) {
        if (!$uuids || array_intersect($present, $uuids)) {
          continue;
        }
        if ($global) {
          foreach ($uuids as $uuid) {
            $rows->heartbeat();
            if (isset($confirmed[$uuid])) {
              continue;
            }
            try {
              if (!Uuid::isValid($uuid) || $proxy->countCollectionItems('', 'search.resourceid:"' . $uuid . '"') !== 0) {
                throw new \UnexpectedValueException('Cannot confirm absence from CGSpace.');
              }
            }
            catch (\GuzzleHttp\Exception\GuzzleException | \JsonException | \UnexpectedValueException $error) {
              ImportReport::issue($context['results'], '', "Verify $uuid " . ImportReport::endpoint('/server/api/discover/search/objects'), $error, 'All deletions suspended');
            }
            $confirmed[$uuid] = TRUE;
          }
        }
        $candidates[$nid] = self::fingerprint($uuids);
      }
      if ($candidates) {
        $rows->writeWhileActive(function () use ($rows, $candidates) {
          foreach ($candidates as $nid => $fingerprint) {
            $rows->addCandidate((int) $nid, $fingerprint);
          }
        });
      }
      if (count($ids) === self::size()) {
        $context['sandbox']['last'] = (int) end($ids);
        $context['finished'] = 0;
      }
    }
    catch (\Exception $error) {
      self::stop($error, $context);
    }
    finally {
      self::releaseBlock();
    }
  }

  private static function identities(NodeInterface $node, string $field): array {
    $uuids = [];
    foreach ($node->getTranslationLanguages() as $code => $language) {
      foreach ($node->getTranslation($code)->get($field) as $item) {
        if ($item->value !== NULL && $item->value !== '') {
          $uuids[strtolower($item->value)] = TRUE;
        }
      }
    }
    $values = array_keys($uuids);
    sort($values, SORT_STRING);
    return $values;
  }

  private static function fingerprint(array $uuids): string {
    return hash('sha256', serialize($uuids));
  }

  /**
   * Rechecks the local bundle, publication status and UUIDs before deletion.
   */
  public static function delete(string $run, array &$context): void {
    if (!empty($context['results']['stopped']) || !empty($context['results']['incomplete'])) {
      return;
    }
    try {
      $rows = self::inventory($run, $context);
      $block = $rows->block($context['sandbox']['last'] ?? 0, self::size(), TRUE);
      $mappings = \Drupal::config('cgspace_importer.mappings');
      $storage = \Drupal::entityTypeManager()->getStorage('node');
      $expected = array_column($block, 'identity', 'nid');
      $deletions = [];
      foreach ($storage->loadMultiple(array_keys($expected)) as $nid => $node) {
        if ($node->bundle() === $mappings->get('content_type') && $node->isPublished()
            && self::fingerprint(self::identities($node, $mappings->get('uuid_field'))) === $expected[$nid]) {
          $deletions[$nid] = $node;
        }
      }
      if ($deletions) {
        $rows->writeWhileActive(fn() => $storage->delete($deletions));
        $context['results']['total']['deleted'] += count($deletions);
      }
      if (count($block) === self::size()) {
        $context['sandbox']['last'] = end($block)->seq;
        $context['finished'] = 0;
      }
    }
    catch (\Exception $error) {
      self::stop($error, $context);
    }
    finally {
      self::releaseBlock();
    }
  }

}
