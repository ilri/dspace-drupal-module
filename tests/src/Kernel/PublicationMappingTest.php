<?php

declare(strict_types=1);

namespace Drupal\Tests\cgspace_importer\Kernel;

use Drupal\cgspace_importer\CGSpaceProxy;
use Drupal\cgspace_importer\NodeImporter;
use Drupal\field\Entity\FieldConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Vocabulary;

/**
 * @group cgspace_importer
 */
#[\PHPUnit\Framework\Attributes\Group('cgspace_importer')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(FALSE)]
final class PublicationMappingTest extends ImporterKernelBase {

  private function saved(array $item): NodeInterface {
    (new NodeImporter())->add($item);
    $nodes = $this->publications($item['uuid']);
    self::assertCount(1, $nodes, 'A publication with the external UUID was saved.');
    return reset($nodes);
  }

  public function testScalarMappingsAndDates(): void {
    $item = $this->item(self::A, str_repeat('è', 260));
    $item['handle'] = '10568/123';
    $values = [
      'dcterms.abstract' => '<em>Abstract</em>', 'dcterms.publisher' => 'Publisher',
      'dcterms.bibliographicCitation' => 'A citation', 'dcterms.isPartOf' => str_repeat('漢', 258),
      'dcterms.accessRights' => 'Open', 'dc.identifier.uri' => 'https://example.org/publication',
      'cg.identifier.doi' => 'https://dx.doi.org/10.1234/abc', 'cg.identifier.url' => 'https://example.org/doc',
    ];
    foreach ($values as $source => $value) {
      $item['metadata'][$source] = [['value' => $value]];
    }
    $item['metadata']['cg.coverage.country'] = [['value' => 'Kenya'], ['value' => 'Italy']];
    $node = $this->saved($item);
    self::assertTrue($node->isPublished());
    self::assertSame(str_repeat('è', 255), $node->label());
    $expected = [
      'field_cg_uuid' => self::A, 'field_cg_handle' => '10568/123',
      'body' => '<em>Abstract</em>', 'field_cg_publisher' => 'Publisher',
      'field_cg_citation' => 'A citation', 'field_cg_series' => str_repeat('漢', 255),
      'field_cg_access_rights' => 'Open', 'field_cg_doi' => '10.1234/abc',
      'field_cg_authors' => 'Autore di prova', 'field_cg_published_on' => '2024-05',
      'field_cg_published_on_date' => '2024-05-01',
    ];
    foreach ($expected as $field => $value) {
      self::assertSame($value, $node->get($field)->value, $field);
    }
    self::assertSame('plain_text', $node->body->format);
    self::assertSame('2024', $node->field_cg_publication_year_ref->entity->label());
    self::assertSame(['KE', 'IT'], array_column($node->field_cg_countries->getValue(), 'value'));
    self::assertSame($values['dc.identifier.uri'], $node->field_cg_permanent_link->uri);
    self::assertSame($values['cg.identifier.doi'], $node->field_cg_link_journal->uri);
    self::assertSame($values['cg.identifier.url'], $node->field_cg_link_document->uri);
  }

  public function testOmittedAndExplicitlyEmptyPublisher(): void {
    $item = $this->item();
    $item['metadata']['dcterms.publisher'] = [['value' => 'Stored publisher']];
    $node = $this->saved($item);
    $importer = new NodeImporter();
    unset($item['metadata']['dcterms.publisher']);
    $importer->update($node, $item);
    $nodes = $this->publications(self::A);
    self::assertSame('Stored publisher', $nodes[$node->id()]->field_cg_publisher->value);
    $item['metadata']['dcterms.publisher'] = [['value' => '']];
    $importer->update($nodes[$node->id()], $item);
    $nodes = $this->publications(self::A);
    self::assertTrue($nodes[$node->id()]->field_cg_publisher->isEmpty());
  }

  public function testMultipleAuthorsSurviveImport(): void {
    $source = 'dc.contributor.author';
    $authors = ['Rossi, Mario', 'Zoë Núñez', 'Rossi, Mario'];
    $item = $this->item();
    $item['metadata'][$source] = array_map(static fn($name) => ['value' => $name], $authors);
    $node = $this->saved($item);
    $nid = $node->id();
    self::assertSame($authors, array_column($node->field_cg_authors->getValue(), 'value'));

    $importer = new NodeImporter();
    foreach ([['Zoë Núñez', 'Rossi, Mario'], ['Zoë Núñez']] as $remaining) {
      $item['metadata'][$source] = array_map(static fn($name) => ['value' => $name], $remaining);
      $importer->update($node, $item);
      $nodes = $this->publications(self::A);
      self::assertCount(1, $nodes);
      $node = reset($nodes);
      self::assertSame($nid, $node->id());
      self::assertSame($remaining, array_column($node->field_cg_authors->getValue(), 'value'));
    }
  }

  public function testOmittedAndExplicitlyEmptyAuthors(): void {
    $source = 'dc.contributor.author';
    $item = $this->item();
    $item['metadata'][$source] = [
      ['value' => 'First'], [], ['value' => ''], ['value' => 'Second'],
    ];
    $node = $this->saved($item);
    $authors = ['First', 'Second'];
    self::assertSame($authors, array_column($node->field_cg_authors->getValue(), 'value'));

    $importer = new NodeImporter();
    $cases = [
      'omitted key' => [[], $authors],
      'empty list' => [[$source => []], $authors],
      'missing and null values' => [[$source => [[], ['value' => NULL]]], $authors],
      'explicit empty string' => [[$source => [['value' => '']]], []],
    ];
    foreach ($cases as $case => [$metadata, $expected]) {
      $item['metadata'] = $metadata;
      $importer->update($node, $item);
      $node = $this->publications(self::A)[$node->id()];
      self::assertSame($expected, array_column($node->field_cg_authors->getValue(), 'value'), $case);
    }
  }

  public function testConfiguredTextFormat(): void {
    FilterFormat::create(['format' => 'filtered_html', 'name' => 'Filtered HTML'])->save();
    $item = $this->item();
    $item['metadata']['dcterms.abstract'] = [['value' => '<em>Abstract</em>']];
    self::assertSame('filtered_html', $this->saved($item)->body->format);
  }

  public function testTaxonomyVocabularyOrderAndReuse(): void {
    $item = $this->item();
    $vocabularies = [
      'research_initiatives' => ['field_cg_initiatives_ref', 'cg.contributor.initiative'],
      'impact_areas' => ['field_cg_impact_areas_ref', 'cg.subject.ilri'],
      'tags' => ['field_cg_tags_ref', 'cg.subject.ilri'],
    ];
    $expected = [];
    foreach ($vocabularies as $key => [$field, $source]) {
      $vid = 'fixture_' . $key;
      Vocabulary::create(['vid' => $vid, 'name' => $key])->save();
      \Drupal::configFactory()->getEditable('cgspace_importer.settings.processors.' . $key)->set('vocabulary', $vid)->save();
      $expected[$field] = [$vid, ['One', 'Two']];
      $item['metadata'][$source] = [['value' => 'One'], ['value' => 'Two']];
    }
    $item['metadata']['dcterms.type'] = [['value' => 'Book'], ['value' => 'Report']];
    $expected['field_cg_publication_type_ref'] = ['cgspace_publication_type', ['Book', 'Report']];
    $item['collections'] = ['First', 'Second'];
    $expected['field_cg_collections_ref'] = ['cgspace_collection', $item['collections']];
    $item['communities'] = ['Parent', 'Child'];
    $expected['field_cg_communities_ref'] = ['cgspace_community', $item['communities']];
    $node = $this->saved($item);
    $ids = [];
    foreach ($expected as $field => [$vid, $names]) {
      $terms = $node->get($field)->referencedEntities();
      self::assertSame($names, array_map(static fn($t) => $t->label(), $terms), $field);
      self::assertSame([$vid], array_values(array_unique(array_map(static fn($t) => $t->bundle(), $terms))));
      $ids[$field] = array_map(static fn($term) => $term->id(), $terms);
    }
    (new NodeImporter())->update($node, $item);
    $reloaded = $this->publications(self::A)[$node->id()];
    foreach ($ids as $field => $original) {
      self::assertSame($original, array_map(static fn($t) => $t->id(), $reloaded->get($field)->referencedEntities()));
    }
  }

  private function itemWithBitstreams(): array {
    $item = $this->item() + json_decode(file_get_contents(__DIR__ . '/../../fixtures/embeds.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->serve([self::A => $this->record($item)]);
    return CGSpaceProxy::create($this->container)->getItem(self::A);
  }

  public function testThumbnailStoredAsManagedFile(): void {
    $cover = $this->saved($this->itemWithBitstreams())->field_cg_image;
    self::assertNotNull($cover->entity);
    self::assertSame('cover.png', $cover->alt);
    self::assertSame('cover.png', $cover->title);
    self::assertSame('public://cgspace-publications/cover.png', $cover->entity->getFileUri());
    self::assertSame(file_get_contents(__DIR__ . '/../../fixtures/cover.png'), file_get_contents($cover->entity->getFileUri()));
  }

  public function testOriginalBitstreamDownloadLink(): void {
    $link = $this->saved($this->itemWithBitstreams())->field_cg_download_link;
    self::assertSame([$this->endpoint() . '/content/paper.pdf', 'paper.pdf'], [$link->uri, $link->title]);
  }


  public function testExistingTermsOnlyMapping(): void {
    $field = 'field_cg_publication_type_ref';
    $item = $this->item();
    $item['metadata']['dcterms.type'] = [['value' => 'Book']];
    $node = $this->saved($item);
    $book = $node->get($field)->target_id;
    $config = $this->config('cgspace_importer.mappings');
    $maps = $config->get('mappings');
    foreach ($maps as $index => $map) {
      if ($map['target'] === $field) {
        $maps[$index]['process']['create'] = FALSE;
      }
    }
    $config->set('mappings', $maps)->save();
    $item['metadata']['dcterms.type'][] = ['value' => 'New type'];
    (new NodeImporter())->update($node, $item);
    $after = $this->publications(self::A)[$node->id()];
    $newTerms = $this->container->get('entity_type.manager')->getStorage('taxonomy_term')
      ->loadByProperties(['vid' => 'cgspace_publication_type', 'name' => 'New type']);
    self::assertSame(
      ['references' => [$book], 'new_terms' => 0],
      ['references' => array_column($after->get($field)->getValue(), 'target_id'), 'new_terms' => count($newTerms)]
    );
  }

  public function testFailedThumbnailDownloadPreservesTheStoredFile(): void {
    $item = $this->itemWithBitstreams();
    $node = $this->saved($item);
    $original = $node->field_cg_image->entity;
    self::assertNotNull($original);
    $item['picture'] = ['name' => 'unavailable.png', 'uri' => $this->endpoint() . '/content/missing.png'];
    (new NodeImporter())->update($node, $item);
    $file = $this->publications(self::A)[$node->id()]->field_cg_image->entity;
    self::assertSame($original->id(), $file->id());
    self::assertSame(file_get_contents(__DIR__ . '/../../fixtures/cover.png'), file_get_contents($file->getFileUri()));
  }

  public function testLongThumbnailKeepsItsDirectoryAndExtension(): void {
    $item = $this->itemWithBitstreams();
    $item['picture']['name'] = str_repeat('x', 270) . '.png';
    $image = $this->saved($item)->field_cg_image->entity;
    self::assertNotNull($image);
    $uri = $image->getFileUri();
    self::assertLessThanOrEqual(255, strlen($uri));
    self::assertSame('public://cgspace-publications', dirname($uri));
    self::assertSame('png', pathinfo($uri, PATHINFO_EXTENSION));
    self::assertSame(file_get_contents(__DIR__ . '/../../fixtures/cover.png'), file_get_contents($uri));
  }

  public function testThumbnailUsesConfiguredDirectoryWithTokens(): void {
    $this->config('system.site')->set('name', 'Fixture')->save();
    $field = FieldConfig::loadByName('node', 'cgspace_publication', 'field_cg_image');
    $field->setSetting('file_directory', 'cgspace/[site:name]/covers')->save();
    $item = $this->itemWithBitstreams();
    $node = $this->saved($item);
    $directory = 'public://cgspace/Fixture/covers';
    self::assertSame($directory . '/cover.png', $node->field_cg_image->entity->getFileUri());
    $item['picture']['name'] = str_repeat('p', 260) . '.png';
    (new NodeImporter())->update($node, $item);
    $after = $this->publications(self::A)[$node->id()];
    $uri = $after->field_cg_image->entity->getFileUri();
    self::assertNotSame($directory . '/cover.png', $uri);
    self::assertSame($directory, dirname($uri), 'A shortened filename stays inside the token-expanded directory.');
    self::assertLessThanOrEqual(255, strlen($uri));
    self::assertSame('png', pathinfo($uri, PATHINFO_EXTENSION));
    self::assertSame(file_get_contents(__DIR__ . '/../../fixtures/cover.png'), file_get_contents($uri));
  }
}
