<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\FieldTypeRichText\Persistence\Legacy;

use Ibexa\Core\FieldType\Url\UrlStorage\Gateway as UrlGateway;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use Ibexa\DoctrineSchema\MongoDb\SchemaInstaller;
use Ibexa\FieldTypeRichText\FieldType\RichText\RichTextStorage\Gateway\MongoDbStorage;
use Ibexa\FieldTypeRichText\Persistence\Legacy\MigrateRichTextNamespaces\Gateway\MongoDb;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MongoDb::class)]
#[CoversClass(MongoDbStorage::class)]
final class MongoDbTest extends TestCase
{
    private Storage $storage;

    protected function setUp(): void
    {
        $url = getenv('MONGODB_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('The environment variable MONGODB_URL names no server');
        }
        $connection = new Connection(ConnectionSettings::fromUrl($url));
        $connection->runOutsideTransaction(['dropDatabase' => 1]);
        $definitions = new CollectionDefinitions();
        self::assertSame([], (new SchemaInstaller($connection, $definitions))->install());
        $names = new ExponentialNames(['ibexa_richtext' => 'ezrichtext']);
        $this->storage = new Storage($connection, $definitions, new IdGenerator($connection), $names);
    }

    public function testContentIsFoundByRemoteId(): void
    {
        foreach ([7 => 'seven', 8 => 'eight'] as $id => $remoteId) {
            $this->storage->insert(ContentGateway::CONTENT_ITEM_TABLE, ['id' => $id, 'remote_id' => $remoteId]);
        }
        $gateway = new MongoDbStorage($this->createStub(UrlGateway::class), $this->storage);

        self::assertSame(['eight' => 8], $gateway->getContentIds(['eight', 'unknown']));
        self::assertSame([], $gateway->getContentIds([]));
    }

    public function testNamespacesAreReplacedInRichTextOnly(): void
    {
        $texts = [
            1 => ['ibexa_richtext', '<a xmlns="http://old.example/x"/><b xmlns="http://old.example/y"/>'],
            2 => ['ibexa_richtext', '<a xmlns="http://current.example/x"/>'],
            3 => ['ibexa_text', 'http://old.example/x'],
        ];
        foreach ($texts as $id => [$type, $text]) {
            $this->storage->insert(ContentGateway::CONTENT_FIELD_TABLE, [
                'id' => $id,
                'version' => 1,
                'contentobject_id' => $id,
                'data_type_string' => $type,
                'data_text' => $text,
            ]);
        }

        self::assertSame(1, (new MongoDb($this->storage))->migrate([
            'http://old.example/x' => 'http://new.example/x',
            'http://old.example/y' => 'http://new.example/y',
        ]));
        $stored = array_column(
            $this->storage->findColumns(ContentGateway::CONTENT_FIELD_TABLE, ['id', 'data_text']),
            'data_text',
            'id'
        );
        self::assertSame('<a xmlns="http://new.example/x"/><b xmlns="http://new.example/y"/>', $stored[1]);
        self::assertSame($texts[2][1], $stored[2]);
        self::assertSame($texts[3][1], $stored[3]);
    }
}
