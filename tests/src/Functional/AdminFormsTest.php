<?php

declare(strict_types=1);

namespace Drupal\Tests\cgspace_importer\Functional;

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\field\Entity\FieldConfig;
use Drupal\node\Entity\Node;
use Drupal\taxonomy\Entity\Vocabulary;

/**
 * @group cgspace_importer
 */
#[\PHPUnit\Framework\Attributes\Group('cgspace_importer')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(FALSE)]
final class AdminFormsTest extends ImporterBrowserBase {

  private const SETTINGS = 'admin/config/cgspace/settings';

  private function loginAdmin(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer cgspace', 'access administration pages']));
  }

  public function testCleanInstallDisplaysOnlyEditablePublicationFields(): void {
    $display = EntityFormDisplay::load('node.cgspace_publication.default');
    self::assertNotNull($display, 'The optional form display was installed with the publication type.');
    $this->drupalLogin($this->drupalCreateUser(['access content', 'create cgspace_publication content']));
    $this->drupalGet('node/add/cgspace_publication');
    $this->assertSession()->statusCodeEquals(200);
    foreach (['field_cg_collections_ref', 'field_cg_communities_ref'] as $field) {
      self::assertNotNull(FieldConfig::loadByName('node', 'cgspace_publication', $field));
      self::assertTrue($display->get('hidden')[$field] ?? FALSE, $field);
      self::assertNull($display->getComponent($field));
      $this->assertSession()->elementNotExists('css', '[name*="' . $field . '"]');
    }
    self::assertNotNull($display->getComponent('field_cg_overridden_image'));
    $this->assertSession()->elementExists('css', 'input[name*="field_cg_overridden_image"]');
  }

  public function testAdministrationLandingPermission(): void {
    $this->loginAdmin();
    $this->drupalGet(self::SETTINGS);
    self::assertSame(200, $this->getSession()->getStatusCode(), 'CGSpace administrators can open their settings landing page.');
    foreach (['General Settings', 'Communities', 'Collections', 'Processors'] as $section) {
      $this->assertSession()->linkExists($section);
    }
  }

  public function testSyncOnlyPermission(): void {
    $this->drupalGet('admin/content/cgspace');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalLogin($this->drupalCreateUser(['sync content from CGSpace']));
    $this->drupalGet(self::SETTINGS . '/general');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet('admin/content/cgspace');
    self::assertSame(200, $this->getSession()->getStatusCode(), 'The dedicated permission grants access to synchronization.');
  }

  public function testGeneralSettingsValidationAndPersistence(): void {
    $this->drupalGet(self::SETTINGS . '/general');
    $this->assertSession()->statusCodeEquals(403);
    $this->loginAdmin();
    $this->drupalGet(self::SETTINGS . '/general');
    $values = ['page_size' => '20', 'node_chunk_size' => '12', 'importer' => 'Test importer', 'debug' => TRUE];
    $this->submitForm(['endpoint' => 'bad-url'] + $values, 'Save configuration');
    $this->assertSession()->pageTextContains('Please submit a valid endpoint URL');
    self::assertSame($this->endpoint(), $this->config('cgspace_importer.settings.general')->get('endpoint'));
    $this->submitForm(['endpoint' => $this->endpoint()] + $values, 'Save configuration');
    $this->assertSession()->pageTextContains('configuration options have been saved');
    $settings = $this->config('cgspace_importer.settings.general');
    self::assertSame($this->endpoint(), $settings->get('endpoint'));
    self::assertSame('Test importer', $settings->get('importer'));
    self::assertSame(20, (int) $settings->get('page_size'));
    self::assertSame(12, (int) $settings->get('node_chunk_size'));
    self::assertTrue((bool) $settings->get('debug'));
  }

  public function testHierarchyAndNewCollectionSelection(): void {
    $this->config('cgspace_importer.settings.collections')->setData([])->save();
    $this->loginAdmin();
    $this->drupalGet(self::SETTINGS . '/communities');
    $this->assertSession()->pageTextContains('Parent community');
    $this->assertSession()->pageTextContains('Child community');
    $this->submitForm(['communities[' . self::COMMUNITY . ']' => TRUE, 'communities[' . self::CHILD . ']' => TRUE], 'Save configuration');
    $selected = $this->config('cgspace_importer.settings.collections');
    self::assertSame([], $selected->get(self::COMMUNITY));
    self::assertSame([], $selected->get(self::CHILD));
    $names = $this->config('cgspace_importer.settings.communities');
    self::assertStringContainsString('Child community', $names->get(self::CHILD));
    $this->drupalGet(self::SETTINGS . '/collections');
    $this->assertSession()->pageTextContains('First collection');
    $this->assertSession()->pageTextContains('Second collection');
    $field = 'collections[' . self::COMMUNITY . ']';
    $this->submitForm([$field . '[' . self::FIRST . ']' => TRUE], 'Save configuration');
    self::assertSame([self::FIRST], $this->config('cgspace_importer.settings.collections')->get(self::COMMUNITY));
    $this->drupalGet(self::SETTINGS . '/collections');
    $this->assertSession()->checkboxChecked($field . '[' . self::FIRST . ']');
    $this->assertSession()->checkboxNotChecked($field . '[' . self::SECOND . ']');
    \Drupal::state()->resetCache();
    self::assertSame([self::FIRST], \Drupal::state()->get('cgspace_importer.collections_added'), 'Backfill should only include the checked collection.');

    $this->submitForm([], 'Save configuration');
    \Drupal::state()->resetCache();
    self::assertSame([self::FIRST], \Drupal::state()->get('cgspace_importer.collections_added'), 'Saving again must retain pending work.');

    $this->submitForm([$field . '[' . self::FIRST . ']' => FALSE, $field . '[' . self::SECOND . ']' => TRUE], 'Save configuration');
    \Drupal::state()->resetCache();
    self::assertSame([self::SECOND], $this->config('cgspace_importer.settings.collections')->get(self::COMMUNITY));
    self::assertSame([self::SECOND], \Drupal::state()->get('cgspace_importer.collections_added'));
    self::assertNull(\Drupal::state()->get('cgspace_importer.full_imported'));
  }

  public function testProcessorFormCreatesAndReusesVocabularies(): void {
    $this->loginAdmin();
    $this->drupalGet(self::SETTINGS . '/processors');
    $this->submitForm([
      'research_initiatives[create]' => '1', 'impact_areas[create]' => '0',
      'impact_areas[vocabulary]' => 'cgspace_publication_type', 'tags[create]' => '1',
    ], 'Save configuration');
    $this->assertSession()->statusCodeEquals(200);
    $expected = [
      'field_cg_initiatives_ref' => 'cgspace_research_initiatives',
      'field_cg_impact_areas_ref' => 'cgspace_publication_type',
      'field_cg_tags_ref' => 'cgspace_tags',
    ];
    self::assertSame('cgspace_publication_type', $this->config('cgspace_importer.settings.processors.impact_areas')->get('vocabulary'));
    foreach ($expected as $field => $vid) {
      self::assertNotNull(Vocabulary::load($vid), $vid);
      $definition = FieldConfig::loadByName('node', 'cgspace_publication', $field);
      self::assertSame([$vid => $vid], $definition->getSetting('handler_settings')['target_bundles']);
    }
    $item = $this->item();
    $item['metadata']['cg.contributor.initiative'] = [['value' => 'Initiative']];
    $item['metadata']['cg.subject.ilri'] = [['value' => 'Soil']];
    $this->serve([self::A => $this->record($item)]);
    $this->runDrush('cgspace-create');
    $nodes = $this->publications(self::A);
    self::assertCount(1, $nodes);
    $node = reset($nodes);
    $used = [];
    foreach ($expected as $field => $vid) {
      $used[$field] = $node->get($field)->entity?->bundle();
    }
    self::assertSame($expected, $used, 'Imported terms use the vocabularies selected on the form.');
  }

  public function testBrowserSyncSearchesAllCGSpaceWhenSelectionIsEmpty(): void {
    $this->config('cgspace_importer.settings.collections')->delete();
    $this->config('cgspace_importer.settings.communities')->set(self::COMMUNITY, 'Discovered community')->save();
    $this->config('system.date')->set('timezone.default', 'Pacific/Auckland')->save();
    $before = '2020-01-01T23:45:00Z';
    \Drupal::state()->set('cgspace_importer.last_run', $before);
    \Drupal::state()->set('cgspace_importer.full_imported', FALSE);
    $this->serve([
      self::A => $this->record($this->item(), [self::FIRST], '2020-01-01T00:00:00Z'),
      self::B => $this->record($this->item(self::B), [self::SECOND]),
      self::C => $this->record($this->item(self::C), [self::SECOND], '2019-12-31T23:59:59Z'),
    ]);
    $this->loginAdmin();
    $this->drupalGet('admin/content/cgspace');
    $this->assertSession()->fieldNotExists('all');
    $this->assertSession()->pageTextContains('All CGSpace publications');
    $this->assertSession()->fieldValueEquals('last_run[date]', '2020-01-01');
    $this->submitForm([], 'Sync');
    $this->assertSession()->statusCodeEquals(200);
    foreach ([self::A, self::B] as $uuid) {
      self::assertCount(1, $this->publications($uuid), $uuid);
    }
    self::assertCount(0, $this->publications(self::C));
    \Drupal::state()->resetCache();
    self::assertNotSame($before, \Drupal::state()->get('cgspace_importer.last_run'));
  }

  public function testUninstallRemovesSettingsAndSyncState(): void {
    $keys = ['cgspace_importer.last_run', 'cgspace_importer.collections_added', 'cgspace_importer.full_imported'];
    foreach (array_combine($keys, ['2024-01-01', [self::FIRST], TRUE]) as $key => $value) {
      \Drupal::state()->set($key, $value);
    }
    $this->runDrush('pm:uninstall', ['cgspace_importer', '--yes']);
    self::assertArrayNotHasKey('cgspace_importer', $this->config('core.extension')->get('module'));
    self::assertSame([], \Drupal::service('config.storage')->listAll('cgspace_importer.'));
    $remaining = array_filter(\Drupal::state()->getMultiple($keys), static fn($value) => $value !== NULL);
    self::assertSame([], $remaining, 'Module state left behind after uninstall.');
  }


  public function testBrowserSyncUsesCurrentSelectionDespiteLegacyGlobalOption(): void {
    $checkpoint = '2024-06-16T12:00:00Z';
    \Drupal::state()->set('cgspace_importer.last_run', $checkpoint);
    \Drupal::state()->set('cgspace_importer.full_imported', TRUE);
    $node = Node::create(['type' => 'cgspace_publication', 'title' => 'Original title', 'field_cg_uuid' => self::A]);
    $node->save();
    $this->serve([
      self::A => $this->record($this->item(self::A, 'Revised title')),
      self::B => $this->record($this->item(self::B)),
      self::C => $this->record($this->item(self::C), [self::SECOND]),
      self::D => $this->record($this->item(self::D), [self::FIRST], '2024-06-14T23:59:59Z'),
    ]);
    $selection = $this->config('cgspace_importer.settings.collections');
    $selection->setData([])->save();
    $this->loginAdmin();
    $this->drupalGet('admin/content/cgspace');
    $this->assertSession()->pageTextContains('All CGSpace publications');

    // Another administrator narrows the scope after the first one opens Sync.
    $selection->setData([self::COMMUNITY => [self::FIRST], self::CHILD => []])->save();
    $this->postSync('2024-06-15', ['all' => '1']);
    $this->assertSession()->fieldNotExists('all');
    $this->assertSession()->pageTextContains('1 selected collection');
    $updated = $this->publications(self::A);
    self::assertCount(1, $updated);
    self::assertSame('Revised title', $updated[$node->id()]->label());
    self::assertCount(1, $this->publications(self::B));
    self::assertCount(0, $this->publications(self::C), 'An empty community must not expand the scope.');
    self::assertCount(0, $this->publications(self::D), 'The submitted date applies to the selected collection.');
    \Drupal::state()->resetCache();
    self::assertNotSame($checkpoint, \Drupal::state()->get('cgspace_importer.last_run'));
  }

  public function testBrowserSyncBlocksCommunitiesWithoutCollections(): void {
    $state = \Drupal::state();
    $checkpoint = '2024-06-15T12:00:00Z';
    $state->set('cgspace_importer.last_run', $checkpoint);
    $state->set('cgspace_importer.collections_added', [self::FIRST]);
    $this->serve([self::A => $this->record($this->item())]);
    $this->loginAdmin();
    $this->drupalGet('admin/content/cgspace');
    self::assertFalse($this->assertSession()->buttonExists('Sync')->hasAttribute('disabled'));
    $this->config('cgspace_importer.settings.collections')->setData([self::COMMUNITY => [], self::CHILD => []])->save();

    // Both the previously enabled form and a freshly rendered form must be safe.
    $message = 'Select at least one collection in the Collections settings';
    $this->postSync('2024-06-15', ['all' => '1']);
    $this->assertSession()->elementTextContains('css', '[role="alert"]', $message);
    $this->drupalGet('admin/content/cgspace');
    $this->assertSession()->pageTextContains($message);
    $this->assertSession()->fieldNotExists('all');
    self::assertTrue($this->assertSession()->buttonExists('Sync')->hasAttribute('disabled'));
    $this->postSync('2024-06-15');
    $this->assertSession()->elementTextContains('css', '[role="alert"]', $message);
    self::assertSame([], $this->fixtureRequests());
    self::assertCount(0, \Drupal::entityTypeManager()->getStorage('node')->loadByProperties(['type' => 'cgspace_publication']));
    $state->resetCache();
    self::assertSame($checkpoint, $state->get('cgspace_importer.last_run'));
    self::assertSame([self::FIRST], $state->get('cgspace_importer.collections_added'));
  }

  public function testBrowserSyncBackfillsOnlyNewCollectionsAndCanRetry(): void {
    $state = \Drupal::state();
    $checkpoint = '2024-06-15T00:00:00Z';
    $state->set('cgspace_importer.last_run', $checkpoint);
    $unselected = '10000000-0000-4000-8000-000000000003';
    $pending = [self::SECOND, $unselected];
    $state->set('cgspace_importer.collections_added', $pending);
    $this->config('cgspace_importer.settings.collections')->setData([
      self::COMMUNITY => [self::FIRST], self::CHILD => [self::SECOND],
    ])->save();
    $old = '2010-01-01T00:00:00Z';
    $items = [
      self::A => $this->record($this->item()),
      self::B => $this->record($this->item(self::B), [self::FIRST], $old),
      self::C => $this->record($this->item(self::C), [self::SECOND], $old),
      self::D => $this->record($this->item(self::D), [$unselected]),
    ];
    $route = '/server/api/core/items/' . self::C;
    $this->serve($items, NULL, [$route => ['status' => 503, 'body' => 'Unavailable']]);
    $this->loginAdmin();
    $this->drupalGet('admin/content/cgspace');
    $this->assertSession()->pageTextContains('2 selected collections');
    $this->assertSession()->pageTextContains('full history');
    $this->submitForm([], 'Sync');
    $this->assertFixtureErrorServed($route);
    self::assertCount(0, $this->publications(self::C));
    $state->resetCache();
    self::assertGreaterThan($checkpoint, $state->get('cgspace_importer.last_run'));
    $this->assertSession()->pageTextContains('CGSpace report');
    self::assertSame($pending, $state->get('cgspace_importer.collections_added'));

    $this->serve($items);
    $this->drupalGet('admin/content/cgspace');
    $this->submitForm([], 'Sync');
    self::assertCount(1, $this->publications(self::A));
    self::assertCount(0, $this->publications(self::B), 'The established collection uses the date filter.');
    self::assertCount(1, $this->publications(self::C), 'The newly selected collection includes its history.');
    self::assertCount(0, $this->publications(self::D));
    $state->resetCache();
    self::assertNotSame($checkpoint, $state->get('cgspace_importer.last_run'));
    self::assertSame([$unselected], $state->get('cgspace_importer.collections_added'));
  }

  public function testFirstSyncRequiresDrush(): void {
    \Drupal::state()->set('cgspace_importer.collections_added', [self::FIRST]);
    $this->serve([self::A => $this->record($this->item())]);
    $this->loginAdmin();
    foreach (['drush cgspace_importer:create' => [self::COMMUNITY => [self::FIRST]], 'drush cgspace_importer:create --all' => []] as $command => $selection) {
      $this->config('cgspace_importer.settings.collections')->setData($selection)->save();
      $this->drupalGet('admin/content/cgspace');
      $this->assertSession()->pageTextContains('A start date is required');
      self::assertSame($command, $this->assertSession()->elementExists('css', 'form code')->getText());
      self::assertTrue($this->assertSession()->buttonExists('Sync')->hasAttribute('disabled'));
      foreach (['', '2024-06-15'] as $date) {
        $this->postSync($date, ['all' => '1']);
        $this->assertSession()->elementTextContains('css', '[role="alert"]', $date === '' ? 'required' : $command);
      }
    }
    $this->config('cgspace_importer.settings.collections')->setData([self::COMMUNITY => []])->save();
    $this->drupalGet('admin/content/cgspace');
    $this->assertSession()->pageTextContains('Select at least one collection');
    $this->assertSession()->pageTextNotContains('drush cgspace_importer:create --all');
    self::assertTrue($this->assertSession()->buttonExists('Sync')->hasAttribute('disabled'));
    self::assertSame([], $this->fixtureRequests());
    self::assertCount(0, \Drupal::entityTypeManager()->getStorage('node')->loadByProperties(['type' => 'cgspace_publication']));
    \Drupal::state()->resetCache();
    self::assertNull(\Drupal::state()->get('cgspace_importer.last_run'));
    self::assertSame([self::FIRST], \Drupal::state()->get('cgspace_importer.collections_added'));
  }

  /**
   * Posts the rendered form with its token, including obsolete client values.
   */
  private function postSync(string $date, array $extra = []): void {
    $browser = $this->getSession()->getDriver()->getClient();
    $form = $browser->getCrawler()->filter('#cgspace-importer-sync-form')->form();
    $form->setValues(['last_run[date]' => $date]);
    $this->prepareRequest();
    $browser->request('POST', $form->getUri(), ['op' => 'Sync'] + $extra + $form->getPhpValues());
    $this->refreshVariables();
    if ($this->checkForMetaRefresh()) {
      $this->metaRefreshCount = 0;
    }
    $this->assertSession()->statusCodeEquals(200);
  }

  public function testDrushCreateEnablesIncrementalBrowserSync(): void {
    $state = \Drupal::state();
    $state->set('cgspace_importer.collections_added', [self::FIRST, self::SECOND]);
    $this->serve([self::A => $this->record($this->item(self::A, 'First import'))]);
    $this->loginAdmin();
    $this->drupalGet('admin/content/cgspace');
    self::assertTrue($this->assertSession()->buttonExists('Sync')->hasAttribute('disabled'));

    $this->runDrush('cgspace_importer:create');
    $nodes = $this->publications(self::A);
    self::assertCount(1, $nodes);
    $node = reset($nodes);
    self::assertSame('First import', $node->label());
    $nid = $node->id();
    $checkpoint = $state->get('cgspace_importer.last_run');
    self::assertNotEmpty($checkpoint);
    self::assertSame([self::SECOND], $state->get('cgspace_importer.collections_added'));
    $midnight = (new \DateTimeImmutable($checkpoint))->setTime(0, 0);
    $this->serve([
      self::A => $this->record($this->item(self::A, 'Revised publication'), [self::FIRST], $midnight->format(DATE_ATOM)),
      self::B => $this->record($this->item(self::B), [self::FIRST], $midnight->modify('-1 second')->format(DATE_ATOM)),
    ]);
    $requests = $this->fixtureRequests();
    $this->drupalGet('admin/content/cgspace');
    self::assertFalse($this->assertSession()->buttonExists('Sync')->hasAttribute('disabled'));
    $this->assertSession()->fieldValueEquals('last_run[date]', $midnight->format('Y-m-d'));
    $this->assertSession()->fieldNotExists('last_run[time]');
    $this->submitForm(['last_run[date]' => ''], 'Sync');
    $this->assertSession()->elementTextContains('css', '[role="alert"]', 'required');
    self::assertSame($requests, $this->fixtureRequests());
    self::assertSame('First import', $this->publications(self::A)[$nid]->label());
    $state->resetCache();
    self::assertSame($checkpoint, $state->get('cgspace_importer.last_run'));

    $this->drupalGet('admin/content/cgspace');
    $this->submitForm([], 'Sync');
    $this->assertSession()->statusCodeEquals(200);
    $nodes = $this->publications(self::A);
    self::assertCount(1, $nodes);
    self::assertSame('Revised publication', $nodes[$nid]->label());
    self::assertCount(0, $this->publications(self::B), 'The first web sync respects the date for the collection imported by Drush.');
    $state->resetCache();
    self::assertSame([self::SECOND], $state->get('cgspace_importer.collections_added'));
  }

  public function testFailedDrushCreateKeepsFirstSyncLocked(): void {
    $state = \Drupal::state();
    $pending = [self::FIRST, self::SECOND];
    $state->set('cgspace_importer.collections_added', $pending);
    $items = [self::A => $this->record($this->item()), self::B => $this->record($this->item(self::B))];
    $route = '/server/api/core/items/' . self::B;
    $this->serve($items, NULL, [$route => ['status' => 503, 'body' => 'Unavailable']]);
    $this->runDrush('cgspace_importer:create', [], 1);
    $this->assertFixtureErrorServed($route);
    $saved = $this->publications(self::A);
    self::assertCount(1, $saved);
    self::assertCount(0, $this->publications(self::B));
    self::assertNull($state->get('cgspace_importer.last_run'));
    self::assertSame($pending, $state->get('cgspace_importer.collections_added'));
    $this->loginAdmin();
    $this->drupalGet('admin/content/cgspace');
    self::assertTrue($this->assertSession()->buttonExists('Sync')->hasAttribute('disabled'));

    $this->serve($items);
    $this->runDrush('cgspace_importer:create');
    self::assertSame(array_keys($saved), array_keys($this->publications(self::A)));
    self::assertCount(1, $this->publications(self::B));
    self::assertNotEmpty($state->get('cgspace_importer.last_run'));
    self::assertSame([self::SECOND], $state->get('cgspace_importer.collections_added'));
  }
}
