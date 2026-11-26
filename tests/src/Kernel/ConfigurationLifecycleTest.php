<?php

declare(strict_types=1);

namespace Drupal\Tests\cgspace_importer\Kernel;

use Drupal\cgspace_importer\NodeImporter;
use Drupal\Core\Config\Schema\SchemaCheckTrait;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;

/**
 * @group cgspace_importer
 */
#[\PHPUnit\Framework\Attributes\Group('cgspace_importer')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(FALSE)]
final class ConfigurationLifecycleTest extends ImporterKernelBase {

  use SchemaCheckTrait;

  public function testConsumerAnnotationAndAlterHook(): void {
    $this->enableModules(['cgspace_extension_test']);
    $mappings = $this->config('cgspace_importer.mappings');
    $fields = $mappings->get('mappings');
    foreach ($fields as &$field) {
      if ($field['target'] === 'title') {
        $field['process'] = ['plugin' => 'consumer'];
      }
    }
    unset($field);
    $mappings->set('mappings', $fields)->save();
    (new NodeImporter())->add($this->item(self::A, 'publication'));
    $nodes = $this->publications(self::A);
    self::assertCount(1, $nodes);
    self::assertSame('Consumer publication', reset($nodes)->label());
  }

  public function testConfiguredBundleAndIdentifierScopeAllWrites(): void {
    $type = 'local_paper';
    $idField = 'field_cg_handle';
    NodeType::create(['type' => $type, 'name' => 'Local paper'])->save();
    FieldConfig::create([
      'field_storage' => FieldStorageConfig::loadByName('node', $idField),
      'bundle' => $type, 'label' => 'External identifier',
    ])->save();
    $other = Node::create(['type' => 'cgspace_publication', 'title' => 'Other bundle', $idField => self::A, 'status' => 1]);
    $other->save();
    $this->config('cgspace_importer.mappings')->setData([
      'content_type' => $type, 'uuid_field' => $idField, 'mappings' => [
        ['source' => 'uuid', 'target' => $idField], ['source' => 'name', 'target' => 'title'],
      ],
    ])->save();
    $importer = new NodeImporter();
    self::assertFalse($importer->exists(self::A));
    $importer->add($this->item());
    $paper = $importer->get(self::A);
    self::assertSame($type, $paper->bundle());
    self::assertTrue($importer->exists(self::A));
    $paper->setUnpublished()->save();
    $importer->update($paper, $this->item(self::A, 'Revised draft'));
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $reloaded = $storage->load($paper->id());
    self::assertSame('Revised draft', $reloaded->label());
    self::assertFalse($reloaded->isPublished());
    $context = [];
    self::assertFalse($importer->delete([self::A], $context));
    $reloaded->setPublished()->save();
    self::assertTrue($importer->delete([self::A], $context));
    $storage->resetCache();
    self::assertNull($storage->load($paper->id()));
    self::assertFalse($importer->exists(self::A));
    self::assertSame('Other bundle', $storage->load($other->id())->label());
  }

  public function testConfigSchemaCoversMappingsAndSavedFormSettings(): void {
    $configs = [
      'cgspace_importer.mappings' => $this->config('cgspace_importer.mappings')->get(),
      'cgspace_importer.settings.general' => $this->config('cgspace_importer.settings.general')->get(),
      'cgspace_importer.settings.collections' => [self::COMMUNITY => [self::FIRST]],
      'cgspace_importer.settings.communities' => [self::COMMUNITY => 'Parent community'],
    ];
    foreach (['tags', 'impact_areas', 'research_initiatives'] as $processor) {
      $configs['cgspace_importer.settings.processors.' . $processor] = ['create' => 0, 'vocabulary' => 'cgspace_publication_type'];
    }
    $problems = [];
    foreach ($configs as $name => $data) {
      $check = $this->checkConfigSchema($this->container->get('config.typed'), $name, $data);
      if ($check !== TRUE) {
        $problems[$name] = $check === FALSE ? 'No schema' : implode(', ', array_slice(array_keys($check), 0, 2));
      }
    }
    self::assertSame([], $problems);
  }

  public function testUpdate800102PreservesExistingMappingsAndNodes(): void {
    // Reconstruct the fields, vocabularies and mappings that precede this update.
    $targets = ['field_cg_collections_ref', 'field_cg_communities_ref', 'field_cg_publication_type_ref'];
    $config = $this->config('cgspace_importer.mappings');
    $previous = array_values(array_filter($config->get('mappings'), static fn($map) => !in_array($map['target'], $targets, TRUE)));
    $config->set('mappings', $previous)->save();
    foreach (['field_cg_collections_ref', 'field_cg_communities_ref'] as $field) {
      FieldStorageConfig::loadByName('node', $field)->delete();
    }
    foreach (['cgspace_collection', 'cgspace_community'] as $vid) {
      Vocabulary::load($vid)->delete();
    }
    $multiple = ['field_cg_impact_areas_ref', 'field_cg_initiatives_ref', 'field_cg_publication_type_ref', 'field_cg_tags_ref'];
    foreach ($multiple as $field) {
      FieldStorageConfig::loadByName('node', $field)->setCardinality(1)->save();
    }
    (new NodeImporter())->add($this->item());
    $before = $this->publications(self::A);
    self::assertCount(1, $before);

    $this->container->get('module_handler')->loadInclude('cgspace_importer', 'install');
    cgspace_importer_update_800102();

    foreach (['cgspace_collection', 'cgspace_community'] as $vid) {
      self::assertNotNull(Vocabulary::load($vid));
    }
    foreach (['field_cg_collections_ref', 'field_cg_communities_ref'] as $field) {
      self::assertNotNull(FieldStorageConfig::loadByName('node', $field));
      self::assertNotNull(FieldConfig::loadByName('node', 'cgspace_publication', $field));
    }
    \Drupal::entityTypeManager()->getStorage('field_storage_config')->resetCache();
    foreach ($multiple as $field) {
      self::assertSame(-1, FieldStorageConfig::loadByName('node', $field)->getCardinality(), $field);
    }
    $updated = $this->config('cgspace_importer.mappings')->get('mappings');
    foreach ($previous as $map) {
      self::assertContains($map, $updated);
    }
    $byTarget = array_column($updated, 'source', 'target');
    self::assertSame('collections', $byTarget[$targets[0]]);
    self::assertSame('communities', $byTarget[$targets[1]]);
    self::assertSame('dcterms.type', $byTarget[$targets[2]]);
    self::assertSame(count($previous) + count($targets), count($updated));
    self::assertSame(array_keys($before), array_keys($this->publications(self::A)));
  }

  /**
   * @dataProvider legacyAuthorProcessors
   */
  #[\PHPUnit\Framework\Attributes\DataProvider('legacyAuthorProcessors')]
  public function testUpdate800103ImportsAllAuthors(?array $process): void {
    $source = 'dc.contributor.author';
    $config = $this->config('cgspace_importer.mappings');
    $expected = $config->get('mappings');
    $expected[] = ['source' => 'local.identifier', 'target' => 'field_cg_handle'];
    $legacy = $expected;
    foreach ($legacy as $index => $row) {
      if ($row['source'] === $source && $row['target'] === 'field_cg_authors') {
        unset($legacy[$index]['process']);
        if ($process !== NULL) {
          $legacy[$index]['process'] = $process;
        }
      }
    }
    $config->set('mappings', $legacy)->save();
    $item = $this->item();
    (new NodeImporter())->add($item);
    $nodes = $this->publications(self::A);
    self::assertCount(1, $nodes);
    $node = reset($nodes);
    $nid = $node->id();

    $this->container->get('module_handler')->loadInclude('cgspace_importer', 'install');
    for ($run = 0; $run < 2; $run++) {
      cgspace_importer_update_800103();
      self::assertSame($expected, $this->config('cgspace_importer.mappings')->get('mappings'));
    }
    $item['metadata'][$source][] = ['value' => 'Second author'];
    (new NodeImporter())->update($node, $item);
    $nodes = $this->publications(self::A);
    self::assertCount(1, $nodes);
    $node = reset($nodes);
    self::assertSame($nid, $node->id());
    self::assertSame(['Autore di prova', 'Second author'], array_column($node->field_cg_authors->getValue(), 'value'));
  }

  public static function legacyAuthorProcessors(): array {
    return [
      'implicit default' => [NULL],
      'explicit default' => [['plugin' => 'default']],
    ];
  }

  public function testUpdate800103PreservesCustomAuthorMappings(): void {
    $config = $this->config('cgspace_importer.mappings');
    $custom = [
      ['source' => 'dc.contributor.author', 'target' => 'field_cg_series'],
      ['source' => 'local.author', 'target' => 'field_cg_authors'],
      ['source' => 'dc.contributor.author', 'target' => 'field_cg_authors', 'process' => ['plugin' => 'truncate', 'length' => 90]],
    ];
    $config->set('mappings', $custom)->save();
    $this->container->get('module_handler')->loadInclude('cgspace_importer', 'install');
    cgspace_importer_update_800103();
    self::assertSame($custom, $this->config('cgspace_importer.mappings')->get('mappings'));

    $config->delete();
    cgspace_importer_update_800103();
    self::assertTrue($this->config('cgspace_importer.mappings')->isNew());
  }

}
