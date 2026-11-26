<?php

declare(strict_types=1);

namespace Drupal\Tests\cgspace_importer\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\cgspace_importer\FixtureTrait;
use Drush\TestTraits\DrushTestTrait;
use Symfony\Component\Process\Process;

abstract class ImporterBrowserBase extends BrowserTestBase {

  use DrushTestTrait;
  use FixtureTrait;

  protected static $modules = ['cgspace_importer', 'dblog'];
  protected $defaultTheme = 'stark';
  protected $profile = 'minimal';

  protected function setUp(): void {
    $this->requireIsolatedSite();
    parent::setUp();
    $this->configureImporter();
  }

  /**
   * Confirm the effective site, including its table prefix, before every CLI run.
   */
  protected function runDrush(string $command, array $args = [], int $expectedExit = 0, bool $returnStdout = FALSE): string {
    $target = ['root' => $this->root, 'uri' => 'http://cgspace-' . basename($this->siteDirectory) . '.localhost'];
    $this->drush('status', [], $target + ['fields' => 'root,site,db-driver,db-name', 'format' => 'json'], NULL, $this->root);
    $status = json_decode($this->getOutputRaw(), TRUE, 512, JSON_THROW_ON_ERROR);
    self::assertSame(realpath($this->root), realpath($status['root']));
    self::assertSame($this->siteDirectory, $status['site']);
    self::assertSame('sqlite', $status['db-driver']);
    self::assertSame(realpath(\Drupal::database()->getConnectionOptions()['database']), realpath($status['db-name']));
    $this->drush('php:eval', ["echo \\Drupal::database()->getPrefix();"], $target, NULL, $this->root);
    self::assertSame(\Drupal::database()->getPrefix(), trim($this->getOutputRaw()));
    $process = new Process([
      $this->getPathToDrush(), '--root=' . $target['root'], '--uri=' . $target['uri'],
      '--no-interaction', $command, ...$args,
    ], $this->root, ['HTTP_USER_AGENT' => drupal_generate_test_ua($this->databasePrefix)]);
    $process->setTimeout(90);
    $exit = $process->run();
    self::assertSame($expectedExit, $exit, $process->getErrorOutput());
    \Drupal::state()->resetCache();
    \Drupal::configFactory()->reset();
    return $returnStdout ? $process->getOutput() : $process->getErrorOutput();
  }

  protected function assertFixtureErrorServed(string $route): void {
    $file = getenv('CGSPACE_TEST_ROOT') . '/fixtures/' . $this->scenario . '.json.errors';
    self::assertFileExists($file, 'The fixture must actually deliver the injected fault.');
    self::assertContains($route, file($file, FILE_IGNORE_NEW_LINES));
  }
}
