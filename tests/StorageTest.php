<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Survos\OutreachBundle\Entity\Activity;
use Survos\OutreachBundle\Entity\Contact;
use Survos\OutreachBundle\Entity\Enum\ActivityDirection;
use Survos\OutreachBundle\Entity\Enum\ActivityType;
use Survos\OutreachBundle\Entity\Organization;
use Survos\OutreachBundle\Service\ConsentManager;
use Survos\OutreachBundle\Service\SendPolicy;
use Survos\OutreachBundle\SurvosOutreachBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\Reference;

final class StorageTest extends TestCase
{
    /** @return array{0: ContainerBuilder, 1: list<array<string,mixed>>} the compiled-free container and the prepended doctrine config */
    private function boot(array $config): array
    {
        $builder = new ContainerBuilder(new ParameterBag([
            'kernel.debug' => false,
            'kernel.environment' => 'test',
            'kernel.build_dir' => sys_get_temp_dir(),
            'kernel.project_dir' => sys_get_temp_dir(),
            'kernel.bundles' => [],
            'kernel.bundles_metadata' => [],
            'kernel.secret' => 'x',
        ]));
        $bundle = new SurvosOutreachBundle();
        $extension = $bundle->getContainerExtension();
        $builder->registerExtension($extension);
        $builder->loadFromExtension('survos_outreach', $config);
        $extension->prepend($builder);
        $doctrine = $builder->getExtensionConfig('doctrine');
        $extension->load($builder->getExtensionConfig('survos_outreach'), $builder);

        return [$builder, $doctrine];
    }

    public function testDefaultStorageMapsEntitiesIntoTheAppEntityManager(): void
    {
        [$builder, $doctrine] = $this->boot([]);

        self::assertArrayHasKey('SurvosOutreachBundle', $doctrine[0]['orm']['mappings']);
        self::assertArrayNotHasKey('dbal', $doctrine[0]);
        self::assertNotInstanceOf(Reference::class, $builder->getDefinition(SendPolicy::class)->getArguments()['$em'] ?? null);
    }

    public function testSqliteStorageUsesItsOwnConnectionAndEntityManager(): void
    {
        [$builder, $doctrine] = $this->boot(['storage' => 'sqlite', 'database_path' => '/data/outreach.db']);

        $config = array_replace_recursive(...$doctrine);
        self::assertSame(['driver' => 'pdo_sqlite', 'path' => '/data/outreach.db'], $config['dbal']['connections']['outreach']);
        self::assertSame('outreach', $config['orm']['entity_managers']['outreach']['connection']);
        // Doctrine takes the first configured name as the default when none is set, and prepended config comes first.
        self::assertSame('default', $config['dbal']['default_connection']);
        self::assertSame('default', $config['orm']['default_entity_manager']);
        self::assertArrayHasKey('SurvosOutreachBundle', $config['orm']['entity_managers']['outreach']['mappings']);
        // The app entity manager usually has auto_mapping on, which would map src/Entity a second time.
        self::assertSame(['SurvosOutreachBundle' => ['mapping' => false]], $config['orm']['mappings'], 'No outreach entity may land in the app entity manager.');

        foreach ([SendPolicy::class => '$em', ConsentManager::class => '$em', Survos\OutreachBundle\Controller\ConsentController::class => '$em', Survos\OutreachBundle\Service\ConferenceRegistrantUpserter::class => '$entityManager'] as $id => $argument) {
            self::assertSame('doctrine.orm.outreach_entity_manager', (string) $builder->getDefinition($id)->getArgument($argument));
        }
    }

    public function testSqliteStorageNeedsAPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->boot(['storage' => 'sqlite']);
    }

    public function testUnknownStorageIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->boot(['storage' => 'duckdb', 'database_path' => '/data/outreach.duckdb']);
    }

    public function testEntitiesRoundTripThroughASqliteFile(): void
    {
        $path = sys_get_temp_dir().'/outreach-'.bin2hex(random_bytes(4)).'.db';
        $config = ORMSetup::createAttributeMetadataConfig([dirname(__DIR__).'/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path], $config);
        $em = new EntityManager($connection, $config);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());

        $organization = new Organization();
        $organization->setKey('billmatch:rappnews');
        $organization->setName('Rappahannock News');
        $contact = new Contact();
        $contact->setEmail('editor@example.org');
        $contact->setOrganization($organization);
        $activity = new Activity();
        $activity->setOrganization($organization);
        $activity->setContact($contact);
        $activity->setType(ActivityType::EMAIL);
        $activity->setDirection(ActivityDirection::OUTBOUND);
        $activity->setSubject('Promo link');
        $em->persist($organization);
        $em->persist($contact);
        $em->persist($activity);
        $em->flush();
        $em->clear();

        $found = $em->getRepository(Organization::class)->findOneBy(['key' => 'billmatch:rappnews']);
        self::assertSame('Rappahannock News', $found->getName());
        self::assertSame('editor@example.org', $found->getContacts()->first()->getEmail());
        self::assertSame(ActivityType::EMAIL, $found->getActivities()->first()->getType());
        self::assertFileExists($path);
        $connection->close();
        unlink($path);
    }
}
