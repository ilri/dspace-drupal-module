<?php

namespace Drupal\cgspace_importer;

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;

/**
 * Streams run-specific diagnostics across Batch API requests and Drush workers.
 */
final class ImportReport {

  public static function endpoint(string $url): string {
    if (str_starts_with($url, '/')) {
      $url = rtrim((string) \Drupal::config('cgspace_importer.settings.general')->get('endpoint'), '/') . $url;
    }
    $parts = parse_url($url);
    // Signed query strings and credentials must never enter the report.
    return isset($parts['host']) ? ($parts['scheme'] ?? 'https') . '://' . $parts['host']
      . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '/') : '(unknown endpoint)';
  }

  public static function issue(array &$results, string $scope, string $location, \Throwable|string $cause, string $action, bool $warning = FALSE): void {
    $run = $results['inventory'];
    if ($cause instanceof RequestException && $cause->hasResponse()) {
      $cause = 'HTTP ' . $cause->getResponse()->getStatusCode();
    }
    elseif ($cause instanceof TransferException) {
      $cause = str_contains(strtolower($cause->getMessage()), 'timed out') ? 'HTTP timeout' : 'HTTP transfer failed';
    }
    elseif ($cause instanceof \Throwable) {
      $cause = $cause->getMessage();
    }
    $operation = $results['operation'] ?? 'import';
    $level = $warning ? 'warning' : 'error';
    $collection = $scope === '' ? 'global' : $scope;
    $message = "$operation | $level | $collection | $location | $cause | $action";
    \Drupal::logger('cgspace_importer')->log($level, 'CGSpace @run: @detail', ['@run' => $run, '@detail' => $message]);
    $rows = ImportInventory::resume($run);
    $rows->writeWhileActive(fn() => \Drupal::database()->insert('cgspace_import_issue')
      ->fields(['run_id' => $run, 'message' => $message, 'bytes' => strlen($message)])->execute());
    $results[$level] = ($results[$level] ?? 0) + 1;
    if (!$warning) {
      $results['incomplete'][$scope] = TRUE;
      if (!isset($results['outcome'])) {
        // Older queued batches use the legacy all-or-nothing checkpoint.
        $results['failed'] = TRUE;
      }
    }
  }

  /**
   * Log each line and forward it when the site does not bridge Drupal to Drush.
   */
  public static function line(string $run, string $detail, bool $console): void {
    \Drupal::logger('cgspace_importer')->notice('CGSpace report @run: @detail', ['@run' => $run, '@detail' => $detail]);
    if ($console && !\Drupal::hasService('logger.drupaltodrush')) {
      fwrite(STDERR, "CGSpace report $run: $detail\n");
    }
  }

  /** Replay the same detail lines without loading the whole report into PHP. */
  public static function printIssues(string $run, bool $console): void {
    $last = 0;
    do {
      $query = \Drupal::database()->select('cgspace_import_issue', 'i')->fields('i', ['seq', 'message'])
        ->condition('run_id', $run)->condition('seq', $last, '>')->orderBy('seq')->range(0, 200)->execute();
      $count = 0;
      foreach ($query as $row) {
        self::line($run, $row->message, $console);
        $last = $row->seq;
        $count++;
      }
    } while ($count === 200);
  }

}
