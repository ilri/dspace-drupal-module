<?php

declare(strict_types=1);

namespace Drupal\Tests\cgspace_importer\Kernel;

use Drupal\cgspace_importer\CGSpaceProxy;

/**
 * @group cgspace_importer
 */
#[\PHPUnit\Framework\Attributes\Group('cgspace_importer')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(FALSE)]
final class DiscoveryTest extends ImporterKernelBase {

  public function testScopedSearchAndRowsWithoutAnIdentity(): void {
    $this->serve([
      self::A => $this->record($this->item(self::A), [self::FIRST], '2020-01-01T00:00:00Z'),
      self::B => $this->record($this->item(self::B)) + ['indexable' => ['name' => 'No UUID']],
      self::C => $this->record($this->item(self::C)),
      self::D => $this->record($this->item(self::D), [self::SECOND]),
    ]);
    $proxy = CGSpaceProxy::create($this->container);
    self::assertSame(3, $proxy->countCollectionItems(self::FIRST));
    self::assertSame(4, $proxy->countCollectionItems(''));
    $since = 'lastModified:[2024-01-01T00:00:00Z TO *]';
    self::assertSame(2, $proxy->countCollectionItems(self::FIRST, $since));
    $page = $proxy->getPagedItemsByQuery(self::FIRST);
    self::assertSame([self::A], $page);
    self::assertSame([self::A, self::C], $proxy->getPagedItemsByQuery(self::FIRST, '', 1, $page));
    self::assertSame([self::C], $proxy->getPagedItemsByQuery(self::FIRST, $since));
    self::assertSame([], $proxy->getPagedItemsByQuery(self::FIRST, '', 2));
  }

  public function testCommunityNameFromEndpointAndLocalConfiguration(): void {
    $proxy = CGSpaceProxy::create($this->container);
    self::assertSame('Parent community', $proxy->getCommunityName(self::COMMUNITY));
    $this->config('cgspace_importer.settings.communities')->set(self::COMMUNITY, 'Saved label')->save();
    self::assertSame('Saved label', $proxy->getCommunityName(self::COMMUNITY));
  }

}
