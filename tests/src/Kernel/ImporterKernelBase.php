<?php

declare(strict_types=1);

namespace Drupal\Tests\cgspace_importer\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\cgspace_importer\FixtureTrait;

abstract class ImporterKernelBase extends KernelTestBase {

  use FixtureTrait;

  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'file', 'image',
    'taxonomy', 'datetime', 'link', 'country', 'serialization', 'cgspace_importer',
  ];

  protected function setUp(): void {
    $this->requireIsolatedSite();
    parent::setUp();
    foreach (['user', 'node', 'taxonomy_term', 'file'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'user', 'field', 'filter', 'node', 'image', 'cgspace_importer']);
    $this->configureImporter();
  }

}
