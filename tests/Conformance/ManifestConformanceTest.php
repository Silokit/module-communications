<?php

declare(strict_types=1);

namespace SiloKit\Communications\Tests\Conformance;

use Opis\JsonSchema\Validator;

final class ManifestConformanceTest extends ContractsTestCase
{
    public function testTheModuleManifestIsValidAndLeastPrivilege(): void
    {
        $manifest = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/silokit-module.json'));
        $v = new Validator();
        $v->resolver()->registerPrefix('https://silokit.local/contracts/', self::dir() . '/');
        self::assertTrue($v->validate($manifest, 'https://silokit.local/contracts/schemas/module/manifest.schema.json')->isValid());
        self::assertSame('optional', $manifest->class);
        self::assertSame('via_core_repositories', $manifest->permissions->database, 'only through Core units of work');
        self::assertSame([], $manifest->permissions->network_hosts, 'provider hosts depend on the DSN the adopter chooses; declared by the bundle');
        self::assertSame(['vault://communications'], $manifest->permissions->secrets);
        self::assertSame(['CONFIGURE', 'DELIVER', 'PURGE', 'READ', 'SEND'], $manifest->permissions->actions);
    }

    public function testEveryPublishedEventIsInTheCatalogue(): void
    {
        $manifest = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/silokit-module.json'), true);
        foreach ($manifest['events']['publishes'] as $type) {
            self::assertFileExists(self::dir() . "/events/{$type}.v1.schema.json");
        }
    }
}
