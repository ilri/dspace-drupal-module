<?php

declare(strict_types=1);

namespace Drupal\Tests\cgspace_importer\Functional;

use Drupal\cgspace_importer\ImportInventory;
use Drupal\node\Entity\Node;

/**
 * @group cgspace_importer
 */
#[\PHPUnit\Framework\Attributes\Group('cgspace_importer')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(FALSE)]
final class PurgeCommandsTest extends ImporterBrowserBase {

  public function testPreviewAndPurge(): void {
    $stale = ImportInventory::begin();
    // A linked ID alone does not prove who owns the Drupal batch.
    $bid = \Drupal::service('batch.storage')->getId();
    ImportInventory::resume($stale, $bid)->append('', [self::A, self::B]);
    $recent = ImportInventory::begin();
    $changed = time() - 90000;
    $db = \Drupal::database();
    $db->update('cgspace_import_run')->fields(['changed' => $changed])->condition('run_id', $stale)->execute();
    $checkpoint = '2024-01-02T03:04:05Z';
    \Drupal::state()->set('cgspace_importer.last_run', $checkpoint);
    $node = Node::create(['type' => 'cgspace_publication', 'title' => 'Keep', 'field_cg_uuid' => self::A]);
    $node->save();

    $preview = $this->runDrush('cgspace-purge', ['--dry-run'], returnStdout: TRUE);
    self::assertStringContainsString($stale, $preview);
    self::assertStringContainsString($recent, $preview);
    self::assertStringContainsString("$bid (linked only)", $preview);
    self::assertStringContainsString('Recent', $preview);
    self::assertStringContainsString(gmdate('Y-m-d H:i:s', $changed + 86400), $preview);
    self::assertStringContainsString('Eligible for purge', $preview);
    self::assertStringContainsString('216 bytes', $preview);
    self::assertSame(2, (int) $db->select('cgspace_import_row')->condition('run_id', $stale)->countQuery()->execute()->fetchField());
    self::assertStringContainsString('Eligible for purge', $this->runDrush('cgspace-purge', ['--simulate'], returnStdout: TRUE));
    $output = $this->runDrush('cgspace_importer:purge', returnStdout: TRUE);
    self::assertStringContainsString('Removed', $output);
    self::assertMatchesRegularExpression('/Drupal batches\s+0/', $output);
    self::assertMatchesRegularExpression('/Inventories\s+1/', $output);
    self::assertMatchesRegularExpression('/Work rows\s+2/', $output);
    self::assertStringContainsString('216 bytes', $output);
    self::assertEquals([$recent], $db->select('cgspace_import_run', 'r')->fields('r', ['run_id'])->execute()->fetchCol());
    self::assertSame(0, (int) $db->select('cgspace_import_row')->countQuery()->execute()->fetchField());
    self::assertSame(1, (int) $db->select('batch')->condition('bid', $bid)->countQuery()->execute()->fetchField());
    self::assertSame($checkpoint, \Drupal::state()->get('cgspace_importer.last_run'));
    self::assertCount(1, $this->publications(self::A));
    $again = $this->runDrush('cgspace-purge', returnStdout: TRUE);
    self::assertMatchesRegularExpression('/Inventories\s+0/', $again);
    self::assertStringContainsString('0.00 MiB (0 bytes)', $again);
  }

}
