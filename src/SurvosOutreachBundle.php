<?php

declare(strict_types=1);

namespace Survos\OutreachBundle;

use Survos\Kit\AbstractSurvosBundle;
use Survos\Kit\Traits\HasConfigurableRoutes;
use Survos\Kit\Traits\HasDoctrineEntities;
use Survos\OutreachBundle\Controller\ConsentController;
use Survos\OutreachBundle\EventListener\OutreachImportConvertListener;
use Survos\OutreachBundle\Service\ConferenceRegistrantUpserter;
use Survos\OutreachBundle\Service\ConsentLinks;
use Survos\OutreachBundle\Service\ConsentManager;
use Survos\OutreachBundle\Service\OrganizationKeyGuesser;
use Survos\OutreachBundle\Service\OutreachRowMapper;
use Survos\OutreachBundle\Service\SendPolicy;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;

// Symfony\Component\HttpKernel\Bundle\Bundle <-- Flex auto-registration marker (see Survos\Kit\AbstractSurvosBundle)
final class SurvosOutreachBundle extends AbstractSurvosBundle
{
    use HasConfigurableRoutes;
    use HasDoctrineEntities;

    /** Entity manager and DBAL connection name used when storage is sqlite. */
    public const string ENTITY_MANAGER = 'outreach';

    protected string $extensionAlias = 'survos_outreach';

    public function getPath(): string
    {
        return \dirname(__DIR__);
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $this->addRouteOptions($definition->rootNode()->children(), '/outreach', false);
        $definition->rootNode()
            ->children()
                ->enumNode('storage')
                    ->values(['app', 'sqlite'])
                    ->defaultValue('app')
                    ->info('app: entities live in the app database (default entity manager). sqlite: entities live in their own SQLite file, behind an "outreach" entity manager, and never appear in the app schema or migrations. Read at compile time, so it cannot come from an env var.')
                ->end()
                ->scalarNode('database_path')
                    ->defaultValue('')
                    ->info('SQLite file for storage: sqlite, e.g. %kernel.project_dir%/var/outreach.db. Create the tables with doctrine:schema:update --em=outreach --force.')
                ->end()
                ->scalarNode('signing_secret')->defaultValue('%kernel.secret%')->end()
                ->scalarNode('public_base_url')->defaultValue('')->end()
                ->arrayNode('personal_email_domains')
                    ->scalarPrototype()->end()
                    ->defaultValue([
                        'aol.com',
                        'comcast.net',
                        'gmail.com',
                        'hotmail.com',
                        'icloud.com',
                        'mac.com',
                        'me.com',
                        'msn.com',
                        'outlook.com',
                        'proton.me',
                        'protonmail.com',
                        'verizon.net',
                        'yahoo.com',
                    ])
                ->end()
                ->scalarNode('domain_key_prefix')->defaultValue('domain')->end()
                ->scalarNode('organization_key_prefix')->defaultValue('org')->end()
            ->end();
    }

    /**
     * Replaces HasDoctrineEntities' mapping: with storage: sqlite the entities get their own
     * connection and entity manager, so they never float in the app's database.
     */
    protected function prependDoctrineMapping(ContainerBuilder $builder): void
    {
        $mapping = ['SurvosOutreachBundle' => [
            'is_bundle' => false,
            'type' => 'attribute',
            'dir' => \dirname(__DIR__).'/src/Entity',
            'prefix' => 'Survos\\OutreachBundle\\Entity',
        ]];

        [$storage, $path] = self::storage($builder);
        if ('app' === $storage) {
            $builder->prependExtensionConfig('doctrine', ['orm' => ['mappings' => $mapping]]);

            return;
        }

        // Doctrine makes the first configured connection and entity manager the default when the
        // app names none, and prepended config comes first: keep the app's own as the default.
        $named = ['dbal' => 'default_connection', 'orm' => 'default_entity_manager'];
        foreach ($builder->getExtensionConfig('doctrine') as $config) {
            foreach ($named as $section => $key) {
                if (isset($config[$section][$key])) {
                    unset($named[$section]);
                }
            }
        }
        foreach ($named as $section => $key) {
            $builder->prependExtensionConfig('doctrine', [$section => [$key => 'default']]);
        }
        // auto_mapping on the app's entity manager would map src/Entity there as well.
        $builder->prependExtensionConfig('doctrine', ['orm' => ['mappings' => ['SurvosOutreachBundle' => ['mapping' => false]]]]);
        $builder->prependExtensionConfig('doctrine', [
            'dbal' => ['connections' => [self::ENTITY_MANAGER => ['driver' => 'pdo_sqlite', 'path' => $path]]],
            'orm' => ['entity_managers' => [self::ENTITY_MANAGER => [
                'connection' => self::ENTITY_MANAGER,
                'mappings' => $mapping,
            ]]],
        ]);
    }

    /**
     * The bundle config is not processed yet at prepend time, so storage and path are read
     * from the raw config, the last value winning.
     *
     * @return array{0: 'app'|'sqlite', 1: string}
     */
    private static function storage(ContainerBuilder $builder): array
    {
        $storage = 'app';
        $path = '';
        foreach ($builder->getExtensionConfig('survos_outreach') as $config) {
            $storage = $config['storage'] ?? $storage;
            $path = $config['database_path'] ?? $path;
        }
        if (!\in_array($storage, ['app', 'sqlite'], true)) {
            throw new \InvalidArgumentException(sprintf('survos_outreach.storage must be app or sqlite, "%s" given.', $storage));
        }
        if ('sqlite' === $storage && '' === trim((string) $path)) {
            throw new \InvalidArgumentException('survos_outreach.storage: sqlite needs survos_outreach.database_path.');
        }

        return [$storage, (string) $path];
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $entityDir = \dirname(__DIR__).'/src/Entity';

        parent::prependExtension($container, $builder);

        if ($builder->hasExtension('api_platform')) {
            $builder->prependExtensionConfig('api_platform', [
                'mapping' => [
                    'paths' => [$entityDir],
                ],
            ]);
        }
    }

    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        parent::loadExtension($config, $container, $builder);
        $services = $container->services()->defaults()->autowire()->autoconfigure();

        $services->set(OrganizationKeyGuesser::class)
            ->arg('$personalEmailDomains', $config['personal_email_domains'])
            ->arg('$domainKeyPrefix', $config['domain_key_prefix'])
            ->arg('$organizationKeyPrefix', $config['organization_key_prefix'])
            ->public();

        $services->set(OutreachRowMapper::class)
            ->public();

        $services->set(ConferenceRegistrantUpserter::class)
            ->public();

        $services->set(SendPolicy::class)
            ->public();

        $services->set(OutreachImportConvertListener::class)
            ->public();

        $services->set(ConsentManager::class);
        $services->set(ConsentLinks::class)
            ->arg('$secret', $config['signing_secret'])
            ->arg('$publicBaseUrl', $config['public_base_url'])
            ->arg('$routePrefix', $config['route_prefix']);

        if (class_exists(\Survos\TablerBundle\Menu\AbstractAdminMenuSubscriber::class)) {
            $services->set(Menu\OutreachMenuSubscriber::class)
                ->autowire()
                ->autoconfigure();
        }

        // EntityManagerInterface autowires to the default entity manager, so the outreach one is passed by hand.
        if ('sqlite' === $config['storage']) {
            $em = new Reference(\sprintf('doctrine.orm.%s_entity_manager', self::ENTITY_MANAGER));
            foreach ([
                SendPolicy::class => '$em',
                ConsentManager::class => '$em',
                ConferenceRegistrantUpserter::class => '$entityManager',
                ConsentController::class => '$em',
            ] as $id => $argument) {
                if ($builder->hasDefinition($id)) {
                    $builder->getDefinition($id)->setArgument($argument, $em);
                }
            }
        }
    }
}
