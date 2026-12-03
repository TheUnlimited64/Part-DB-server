<?php

declare(strict_types=1);

namespace App\Tests\Lending;

use ApiPlatform\Metadata\Post;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\UserSystem\ApiToken;
use App\Entity\UserSystem\ApiTokenLevel;
use App\Entity\UserSystem\Group;
use App\Entity\UserSystem\User;
use App\Mcp\DTO\StocktakePartLotInput;
use App\Services\EntityMergers\Mergers\PartMerger;
use App\Services\ImportExportSystem\EntityImporter;
use App\Services\Lending\LendingCalendar;
use App\Services\Lending\LendingConflict;
use App\Services\Lending\LendingInventory;
use App\Services\LogSystem\TimeTravel;
use App\Services\Parts\PartLotWithdrawAddHelper;
use App\Services\UserSystem\PermissionManager;
use App\Settings\AISettings\McpSettings;
use App\State\Mcp\StocktakePartLotProcessor;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

#[TestGroup('DB')]
final class LendingWorkflowTest extends WebTestCase
{
    private function addItem(EntityManagerInterface $em, string $name = 'Lending test item'): Part
    {
        $category = (new Category())->setName('Lending test category');
        $lot = (new PartLot())->setAmount(1);
        $part = (new Part())->setName($name);
        $part->setCategory($category)->addPartLot($lot);
        $em->persist($category);
        $em->persist($part);
        $em->flush();

        return $part;
    }

    /** @param list<string> $grants */
    private function user(EntityManagerInterface $em, string $name, array $grants): User
    {
        $group = (new Group())->setName($name.' group');
        $user = (new User())->setName($name);
        $user->setGroup($group)->setNeedPwChange(false);
        $permissions = self::getContainer()->get(PermissionManager::class);
        $permissions->setPermission($group, 'parts', 'read', true);
        foreach ($grants as $grant) {
            $permissions->setPermission($group, 'lending', $grant, true);
        }
        $em->persist($group);
        $em->persist($user);
        $em->flush();

        return $user;
    }

    public function testRoundTripAndNativeWritesWhileOnLoan(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $inventory = self::getContainer()->get(LendingInventory::class);
        $part = $this->addItem($em);
        $lot = $part->getPartLots()->first();
        self::assertInstanceOf(PartLot::class, $lot);
        $location = (new StorageLocation())->setName('Lending home');
        $em->persist($location);
        $lot->setStorageLocation($location);
        $em->flush();
        $db = $em->getConnection();
        $partId = $part->getID();
        $lotId = $lot->getID();
        $category = $part->getCategory()->getID();
        $token = str_repeat('a', 32);
        $today = self::getContainer()->get(LendingCalendar::class)->today()->format('Y-m-d');

        self::assertSame([], $inventory->catalogue());
        $inventory->setCategory($category, true);
        self::assertSame('available', $inventory->availability($part, 1)['status']);
        $inventory->checkout($partId, 1, $token, 'Private Name', 'borrower@example.org', $today, $today);
        self::assertSame(0.0, $part->getAmountSum());
        self::assertSame(0.0, (float) $db->fetchOne('SELECT amount FROM part_lots WHERE id = ?', [$lotId]));

        foreach ([
            ['UPDATE part_lots SET amount = 5 WHERE id = ?', $lotId],
            ['UPDATE part_lots SET instock_unknown = TRUE WHERE id = ?', $lotId],
            ['DELETE FROM part_lots WHERE id = ?', $lotId],
            ['DELETE FROM parts WHERE id = ?', $partId],
        ] as [$query, $id]) {
            try {
                $db->transactional(fn () => $db->executeStatement($query, [$id]));
                self::fail('Native SQL must respect the open loan.');
            } catch (DatabaseException $exception) {
                self::assertTrue(LendingConflict::protectsStock($exception), $exception->getMessage());
            }
        }

        try {
            $inventory->checkout($partId, 1, str_repeat('b', 32), 'Second borrower', 'other@example.org', $today, $today);
            self::fail('A second checkout must fail.');
        } catch (LendingConflict) {
            self::assertCount(1, $inventory->openLoans(true, true));
        }
        $location->setIsFull(true);
        $em->flush();
        $inventory->setCategory($category, false);
        $inventory->returnLoan($token, $partId, 1);
        self::assertSame(1.0, $part->getAmountSum());
        self::assertSame($location->getID(), $lot->getStorageLocation()?->getID());
        self::assertSame([], $inventory->openLoans(false, false));
        $closed = $db->fetchAssociative('SELECT borrower_name, borrower_email, returned_by FROM internal_lending_loan WHERE id = ?', [$token]);
        self::assertNull($closed['borrower_name']);
        self::assertNull($closed['borrower_email']);
        self::assertSame(1, (int) $closed['returned_by']);

        $inventory->setCategory($category, true);
        foreach ([
            fn () => $inventory->returnLoan($token, $partId, 1),
            fn () => $inventory->checkout($partId, 1, $token, 'Private Name', 'borrower@example.org', $today, $today),
        ] as $repeat) {
            try {
                $repeat();
                self::fail('An old checkout or return submission must not change stock.');
            } catch (LendingConflict) {
                self::assertSame(1.0, (float) $db->fetchOne('SELECT amount FROM part_lots WHERE id = ?', [$lotId]));
            }
        }
    }

    public function testCatalogueDoesNotRevealAvailabilityAndDateAndBorrowerGrantsAreIndependent(): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $inventory = self::getContainer()->get(LendingInventory::class);
        $item = $this->addItem($em);
        $itemId = $item->getID();
        $inventory->setCategory($item->getCategory()->getID(), true);
        $inventory->checkout($itemId, 1, str_repeat('c', 32), 'Private Name', 'private@example.org', '2020-01-01', '2020-01-02');
        $catalogue = $this->user($em, 'lending-catalogue', ['view_catalogue']);
        $dates = $this->user($em, 'lending-dates', ['view_availability', 'view_due_dates']);
        $borrowers = $this->user($em, 'lending-borrowers', ['view_availability', 'view_borrower']);
        $operator = $this->user($em, 'lending-operator', ['view_availability', 'return']);

        $client->loginUser($catalogue);
        $client->request('GET', '/en/lending/catalogue');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', $item->getName());
        self::assertStringNotContainsString('On loan', (string) $client->getResponse()->getContent());
        $client->request('GET', '/en/lending');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', "/en/lending/checkout/$itemId");
        self::assertResponseStatusCodeSame(403);

        $client->loginUser($dates);
        $client->request('GET', '/en/lending');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('tr.table-danger', 'Overdue');
        self::assertStringNotContainsString('private@example.org', (string) $client->getResponse()->getContent());
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));

        $client->loginUser($borrowers);
        $client->request('GET', '/en/lending');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'private@example.org');
        self::assertSelectorNotExists('tr.table-danger');
        self::assertStringNotContainsString('2020-01-02', (string) $client->getResponse()->getContent());

        $client->loginUser($operator);
        $page = $client->request('GET', '/en/lending');
        $form = $page->selectButton('Record return')->form();
        $token = $form->get('_token')->getValue();
        $client->submit($form, ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        $client->submit($form, ['_token' => $token]);
        self::assertResponseRedirects('/en/lending', 303);
        $client->followRedirect();
        self::assertSelectorNotExists('table tbody tr');
    }

    public function testCheckoutFormValidatesDatesAndPersistsOneLoan(): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $item = $this->addItem($em);
        $itemId = $item->getID();
        $inventory = self::getContainer()->get(LendingInventory::class);
        $inventory->setCategory($item->getCategory()->getID(), true);
        $operator = $this->user($em, 'lending-checkout', ['view_catalogue', 'view_availability', 'checkout']);
        $client->loginUser($operator);

        $page = $client->request('GET', "/en/lending/checkout/$itemId");
        self::assertResponseIsSuccessful();
        $form = $page->selectButton('Check out')->form();
        $values = [
            'form[borrower_name]' => 'Checkout Borrower',
            'form[borrower_email]' => 'checkout@example.org',
            'form[lent_on]' => '2025-01-02',
            'form[due_on]' => '2025-01-01',
        ];
        $client->submit($form, $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[name="form"]', 'The due date must be on or after the loan date.');
        $values['form[lent_on]'] = '0000-01-01';
        $client->submit($form, $values);
        self::assertResponseStatusCodeSame(422);

        $values['form[lent_on]'] = '2025-01-02';
        $values['form[due_on]'] = '2025-01-02';
        $client->submit($form, $values);
        self::assertResponseRedirects('/en/lending', 303);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $db = $em->getConnection();
        self::assertSame(0.0, (float) $db->fetchOne('SELECT amount FROM part_lots WHERE id_part = ?', [$itemId]));
        self::assertSame('checkout@example.org', $db->fetchOne('SELECT borrower_email FROM internal_lending_loan WHERE active_part_id = ?', [$itemId]));
    }

    public function testCategorySettingsRequireBothGrantsAndDoNotEnableChildren(): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $parent = $this->addItem($em, 'Parent category item')->getCategory();
        $child = $this->addItem($em, 'Child category item')->getCategory();
        $child->setParent($parent);
        $manager = $this->user($em, 'lending-manager', ['manage_categories']);
        $client->loginUser($manager);
        $client->request('GET', '/en/lending/categories');
        self::assertResponseStatusCodeSame(403);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $permissions = self::getContainer()->get(PermissionManager::class);
        $manager = $em->find(User::class, $manager->getID());
        $permissions->setPermission($manager, 'categories', 'edit', true);
        $em->flush();
        $client->loginUser($manager);
        $page = $client->request('GET', '/en/lending/categories');
        self::assertResponseIsSuccessful();
        $form = $page->filter(sprintf('form[action="/en/lending/categories/%d"]', $parent->getID()))
            ->selectButton('Enable lending')->form();
        $client->submit($form);
        self::assertResponseRedirects('/en/lending/categories', 303);
        $inventory = self::getContainer()->get(LendingInventory::class);
        self::assertSame([$parent->getID()], $inventory->enabledCategories());
        self::assertSame(['Parent category item'], array_column($inventory->catalogue(), 'name'));
    }

    public function testRestApiUsesNativeStockAndCannotChangeTheReservedLot(): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $part = $this->addItem($em);
        $partId = $part->getID();
        $lotId = $part->getPartLots()->first()->getID();
        $operator = $this->user($em, 'lending-api', ['view_catalogue', 'view_availability', 'view_borrower']);
        $permissions = self::getContainer()->get(PermissionManager::class);
        $permissions->setPermission($operator, 'parts', 'edit', true);
        $permissions->setPermission($operator, 'api', 'access_api', true);
        $token = (new ApiToken())->setName('Lending test API')->setUser($operator)->setLevel(ApiTokenLevel::EDIT);
        $em->persist($token);
        $em->flush();

        $inventory = self::getContainer()->get(LendingInventory::class);
        $inventory->setCategory($part->getCategory()->getID(), true);
        $inventory->checkout($partId, 1, str_repeat('d', 32), 'Private name', 'private@example.org', '2020-01-01', '2020-01-02');

        $headers = ['HTTP_AUTHORIZATION' => 'Token '.$token->getToken(), 'HTTP_ACCEPT' => 'application/ld+json'];
        $client->request('GET', "/api/part_lots/$lotId", server: $headers);
        self::assertResponseIsSuccessful();
        $body = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('private@example.org', $body);
        self::assertSame(0.0, (float) json_decode($body, true, flags: JSON_THROW_ON_ERROR)['amount']);

        $client->request('PATCH', "/api/part_lots/$lotId",
            server: $headers + ['CONTENT_TYPE' => 'application/merge-patch+json'], content: '{"amount":2}');
        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('This item is on loan', (string) $client->getResponse()->getContent());

        $client->request('GET', '/en/lending', server: $headers);
        self::assertResponseStatusCodeSame(403);
    }

    public function testMcpStocktakeIsBlockedOnAnOpenLoan(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $part = $this->addItem($em);
        $lotId = $part->getPartLots()->first()->getID();
        $inventory = $container->get(LendingInventory::class);
        $inventory->setCategory($part->getCategory()->getID(), true);
        $inventory->checkout($part->getID(), 1, str_repeat('e', 32), 'Borrower', 'private@example.org', '2020-01-01', '2020-01-02');
        $settings = clone $container->get(McpSettings::class);
        $settings->editingEnabled = true;
        $permission = $this->createStub(AuthorizationCheckerInterface::class);
        $permission->method('isGranted')->willReturn(true);
        $processor = new StocktakePartLotProcessor($em, $permission, $settings, $container->get(PartLotWithdrawAddHelper::class));

        try {
            $processor->process(new StocktakePartLotInput($lotId, 5), new Post());
            self::fail('MCP must not be able to change the stock of a loaned item.');
        } catch (DatabaseException $exception) {
            self::assertTrue(LendingConflict::protectsStock($exception), $exception->getMessage());
        }

        self::assertSame(0.0, (float) $em->getConnection()->fetchOne('SELECT amount FROM part_lots WHERE id = ?', [$lotId]));
    }

    public function testMergeCannotDeleteAnItemWithAnOpenLoan(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $source = $this->addItem($em, 'Loaned merge source');
        $target = $this->addItem($em, 'Merge target');
        $sourceId = $source->getID();
        $targetId = $target->getID();
        $inventory = $container->get(LendingInventory::class);
        $inventory->setCategory($source->getCategory()->getID(), true);
        $inventory->checkout($sourceId, 1, str_repeat('e', 32), 'Borrower', 'private@example.org', '2020-01-01', '2020-01-02');

        $container->get(PartMerger::class)->merge($target, $source);
        $em->remove($source);
        try {
            $em->flush();
            self::fail('A merge must not delete an item with an open loan.');
        } catch (DatabaseException $exception) {
            self::assertTrue(LendingConflict::protectsStock($exception), $exception->getMessage());
        }

        $db = $em->getConnection();
        self::assertSame('Merge target', $db->fetchOne('SELECT name FROM parts WHERE id = ?', [$targetId]));
        self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM internal_lending_loan WHERE active_part_id = ?', [$sourceId]));
    }

    public function testHistoryCannotRestoreStockWhileTheItemIsOnLoan(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $operator = $this->user($em, 'lending-history', []);
        $container->get('security.token_storage')->setToken(new UsernamePasswordToken($operator, 'main', $operator->getRoles()));
        $part = $this->addItem($em);
        $lot = $part->getPartLots()->first();
        $lotId = $lot->getID();
        $inventory = $container->get(LendingInventory::class);
        $inventory->setCategory($part->getCategory()->getID(), true);
        $inventory->checkout($part->getID(), 1, str_repeat('e', 32), 'Borrower', 'private@example.org', '2020-01-01', '2020-01-02');

        $container->get(TimeTravel::class)->revertEntityToTimestamp($lot, new \DateTimeImmutable('-1 day'));
        self::assertSame(1.0, $lot->getAmount());
        try {
            $em->flush();
            self::fail('History must not restore a reserved unit to stock.');
        } catch (DatabaseException $exception) {
            self::assertTrue(LendingConflict::protectsStock($exception), $exception->getMessage());
        }

        self::assertSame(0.0, (float) $em->getConnection()->fetchOne('SELECT amount FROM part_lots WHERE id = ?', [$lotId]));
    }

    public function testBulkImportInAnEnabledCategoryLeavesOpenLoansIntact(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $operator = $this->user($em, 'lending-import', []);
        $container->get('security.token_storage')->setToken(new UsernamePasswordToken($operator, 'main', $operator->getRoles()));
        $part = $this->addItem($em);
        $category = $part->getCategory();
        $inventory = $container->get(LendingInventory::class);
        $inventory->setCategory($category->getID(), true);
        $inventory->checkout($part->getID(), 1, str_repeat('e', 32), 'Borrower', 'private@example.org', '2020-01-01', '2020-01-02');

        $imported = [];
        $file = tempnam(sys_get_temp_dir(), 'lending-import-');
        self::assertIsString($file);
        try {
            file_put_contents($file, '[{"name":"Imported bulk stock","instock":5}]');
            $errors = $container->get(EntityImporter::class)->importFileAndPersistToDB(new File($file), [
                'class' => Part::class, 'format' => 'json', 'part_category' => $category,
            ], $imported);
        } finally {
            unlink($file);
        }
        self::assertSame([], $errors);
        self::assertCount(1, $imported);
        self::assertSame(5.0, $imported[0]->getAmountSum());
        self::assertSame('unavailable', $inventory->availability($imported[0], 1)['status']);
        self::assertSame('loaned', $inventory->availability($part, 1)['status']);
        self::assertSame(0.0, $part->getAmountSum());
    }

    public function testBulkFractionalAndUnknownStockAreIneligible(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $part = $this->addItem($em);
        $lot = $part->getPartLots()->first();
        $inventory = self::getContainer()->get(LendingInventory::class);
        $inventory->setCategory($part->getCategory()->getID(), true);
        foreach ([2.0, 0.9, null] as $amount) {
            $lot->setAmount($amount);
            $em->flush();
            self::assertFalse($inventory->availability($part, 1)['canCheckout']);
        }
    }
}
