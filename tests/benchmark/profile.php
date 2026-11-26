<?php

// Active only in the CLI processes started by run.py in a benchmark project.
if (!getenv('CGSPACE_METRICS')) {
  return;
}
$GLOBALS['cg_profile'] = ['map_ns' => 0, 'save_ns' => 0, 'writes' => 0, 'http' => [], 'start' => microtime(TRUE)];
function cg_profile_emit(string $event): void {
  $row = $GLOBALS['cg_profile'] + [
    'pid' => getmypid(), 'time' => microtime(TRUE), 'event' => $event,
    'php_bytes' => memory_get_usage(TRUE), 'peak_bytes' => memory_get_peak_usage(TRUE),
    'limit' => ini_get('memory_limit'), 'role' => implode(' ', array_slice($_SERVER['argv'] ?? [], 1, 3)),
  ];
  file_put_contents(getenv('CGSPACE_METRICS'), json_encode($row) . "\n", FILE_APPEND | LOCK_EX);
}
function cg_profile_queries(): void {
  static $started = FALSE;
  if ($started || !getenv('CGSPACE_BENCH_DIAGNOSTICS')) {
    return;
  }
  $started = TRUE;
  $end = \Drupal\Core\Database\Event\StatementExecutionEndEvent::class;
  \Drupal::database()->enableEvents([\Drupal\Core\Database\Event\StatementExecutionStartEvent::class, $end]);
  \Drupal::service('event_dispatcher')->addListener($end, static function ($event): void {
    if (!str_starts_with(ltrim($event->queryString), 'SELECT')) {
      return;
    }
    foreach (['uuid' => 'node__field_cg_uuid', 'term' => 'taxonomy_term_field_data', 'file' => 'file_managed', 'node' => 'node_field_data'] as $kind => $table) {
      if (str_contains($event->queryString, $table)) {
        $metric = &$GLOBALS['cg_profile']['lookups'][$kind];
        $metric ??= ['count' => 0, 'seconds' => 0.0];
        $metric['count']++;
        $metric['seconds'] += $event->getElapsedTime();
        break;
      }
    }
  });
}

function cg_profile_boundary(array $context): void {
  if (getenv('CGSPACE_BENCH_DIAGNOSTICS')) {
    // Force the same write Drupal performs between requests, outside the timed series.
    $batch = batch_get();
    if (isset($batch['id'])) {
      \Drupal::service('batch.storage')->update($batch);
      $db = \Drupal::database();
      $bytes = $db->query('SELECT OCTET_LENGTH(batch) FROM {batch} WHERE bid = :id', [':id' => $batch['id']])->fetchField();
      $queueBytes = $db->query("SELECT COALESCE(SUM(OCTET_LENGTH(data)), 0) FROM {queue} WHERE name LIKE 'drupal_batch:%'")->fetchField();
      foreach (['batch' => $bytes, 'queue' => $queueBytes] as $field => $size) {
        $GLOBALS['cg_profile']['persisted'][$field] = max((int) $size, $GLOBALS['cg_profile']['persisted'][$field] ?? 0);
      }
    }
    foreach (['results', 'sandbox'] as $field) {
      $size = strlen(serialize($context[$field] ?? []));
      $GLOBALS['cg_profile']['serialized'][$field] = max($size, $GLOBALS['cg_profile']['serialized'][$field] ?? 0);
    }
  }
  static $last = 0;
  if (microtime(TRUE) - $last >= 1) {
    cg_profile_emit('block');
    $last = microtime(TRUE);
  }
  if (getenv('CGSPACE_STOP_AFTER') && $GLOBALS['cg_profile']['writes'] >= (int) getenv('CGSPACE_STOP_AFTER')) {
    cg_profile_emit('controlled-stop');
    posix_kill(getmypid(), SIGSTOP);
  }
}
register_shutdown_function('cg_profile_emit', 'shutdown');
