<?php

namespace Drupal\cgspace_importer;

use Drupal\Core\Database\Connection;

/**
 * Run-scoped work rows. Sequence numbers retain the source's processing order.
 */
final class ImportInventory {

  private const RUNS = 'cgspace_import_run';
  private const ROWS = 'cgspace_import_row';

  private int $lastTouch = 0;

  public function __construct(private readonly string $id, private readonly Connection $db) {}

  public static function begin(): string {
    $id = \Drupal::service('uuid')->generate();
    \Drupal::database()->insert(self::RUNS)->fields([
      'run_id' => $id, 'changed' => \Drupal::time()->getCurrentTime(),
    ])->execute();
    return $id;
  }

  public static function resume(string $id, ?int $batchId = NULL): self {
    $inventory = new self($id, \Drupal::database());
    $inventory->touch($batchId);
    return $inventory;
  }

  private function touch(?int $batchId = NULL): void {
    $fields = ['changed' => \Drupal::time()->getCurrentTime()];
    if ($batchId !== NULL) {
      $fields['batch_id'] = $batchId;
    }
    $updated = $this->db->update(self::RUNS)->fields($fields)
      ->condition('run_id', $this->id)->condition('expired', 0)->execute();
    // Some drivers report zero when the timestamp already has this value.
    if (!$updated && !$this->db->select(self::RUNS, 'r')->fields('r', ['run_id'])
      ->condition('run_id', $this->id)->condition('expired', 0)->execute()->fetchField()) {
      throw new \RuntimeException('The CGSpace batch expired. Start the import again.');
    }
    $this->lastTouch = $fields['changed'];
  }

  public function heartbeat(): void {
    if (\Drupal::time()->getCurrentTime() - $this->lastTouch >= 60) {
      $this->touch();
    }
  }

  /**
   * Fence each write against expiry, including workers returning from slow I/O.
   */
  public function writeWhileActive(callable $write): mixed {
    $transaction = $this->db->startTransaction();
    try {
      $this->touch();
      $result = $write();
      // Include time spent in slow entity hooks before releasing the row lock.
      $this->heartbeat();
      return $result;
    }
    catch (\Throwable $error) {
      $transaction->rollBack();
      throw $error;
    }
  }

  public function append(string $scope, iterable $uuids, ?callable $onIndexed = NULL): void {
    $insert = NULL;
    $count = 0;
    foreach ($uuids as $uuid) {
      $this->heartbeat();
      if (!\Drupal\Component\Uuid\Uuid::isValid(strtolower($uuid))) {
        throw new \UnexpectedValueException("Invalid CGSpace item UUID in inventory $scope.");
      }
      $insert ??= $this->db->insert(self::ROWS)->fields(['run_id', 'scope', 'identity', 'uuid']);
      $insert->values([$this->id, $scope, strtolower($uuid), $uuid]);
      // Stay below the parameter limit of Drupal's SQLite test driver.
      if (++$count % 200 === 0) {
        $this->writeWhileActive($insert->execute(...));
        if ($onIndexed !== NULL) {
          $onIndexed($count);
        }
        $insert = NULL;
      }
    }
    if ($insert !== NULL) {
      $this->writeWhileActive($insert->execute(...));
      if ($onIndexed !== NULL) {
        $onIndexed($count);
      }
    }
  }

  public function count(?string $scope = NULL, bool $distinct = FALSE): int {
    $query = $this->db->select(self::ROWS, 'r')->condition('run_id', $this->id);
    if ($scope !== NULL) {
      $query->condition('scope', $scope);
    }
    $query->addExpression($distinct ? 'COUNT(DISTINCT identity)' : 'COUNT(*)');
    return (int) $query->execute()->fetchField();
  }

  public function block(int $cursor, int $limit, bool $candidates = FALSE): array {
    $query = $this->db->select(self::ROWS, 'r')->fields('r', ['seq', 'scope', 'identity', 'uuid', 'nid', 'rejected'])
      ->condition('run_id', $this->id)->condition('seq', $cursor, '>')
      ->condition('nid', 0, $candidates ? '>' : '=')->orderBy('seq')->range(0, $limit);
    return $query->execute()->fetchAll();
  }

  public function reject(string $uuid): void {
    $this->db->update(self::ROWS)->fields(['rejected' => 1])
      ->condition('run_id', $this->id)->condition('identity', $uuid)->execute();
  }

  public function presentAmong(array $uuids): array {
    $present = [];
    foreach (array_chunk($uuids, 200) as $group) {
      $found = $this->db->select(self::ROWS, 'r')->distinct()->fields('r', ['identity'])
        ->condition('run_id', $this->id)->condition('nid', 0)
        ->condition('identity', $group, 'IN')->execute()->fetchCol();
      array_push($present, ...$found);
    }
    return $present;
  }

  public function addCandidate(int $nid, string $fingerprint): void {
    $this->db->insert(self::ROWS)->fields([
      'run_id' => $this->id, 'scope' => '', 'identity' => $fingerprint, 'nid' => $nid,
    ])->execute();
  }

  public static function finish(string $id): bool {
    $db = \Drupal::database();
    $transaction = $db->startTransaction();
    try {
      if (!$db->delete(self::RUNS)->condition('run_id', $id)->condition('expired', 0)->execute()) {
        return FALSE;
      }
      $db->delete('cgspace_import_issue')->condition('run_id', $id)->execute();
      $db->delete(self::ROWS)->condition('run_id', $id)->execute();
      return TRUE;
    }
    catch (\Throwable $error) {
      $transaction->rollBack();
      throw $error;
    }
  }

  public static function expire(): void {
    \Drupal::service(InventoryCleanup::class)->expire();
  }

}
