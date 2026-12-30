<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\FieldTypeRichText\Persistence\Legacy\MigrateRichTextNamespaces\Gateway;

use Ibexa\Contracts\FieldTypeRichText\Persistence\Legacy\MigrateRichTextNamespaces\GatewayInterface;
use Ibexa\Core\Persistence\Legacy\Content\Gateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;

/**
 * @internal
 */
final readonly class MongoDb implements GatewayInterface
{
    private const int PORTION = 200;
    private const string FIELD_TYPE_IDENTIFIER = 'ibexa_richtext';

    public function __construct(private Storage $storage) {}

    /**
     * Need not read everything at one moment, as each change names the text it was made from.
     *
     * @return int the number of changed fields
     */
    public function migrate(array $values): int
    {
        if ($values === []) {
            return 0;
        }

        $containsOldValue = ['or' => array_map(
            static fn (int|string $oldValue): array => ['data_text' => ['contains' => (string)$oldValue]],
            array_keys($values)
        )];
        // The keys are read first, as a new value may contain an old one
        $keys = $this->storage->findColumns(
            Gateway::CONTENT_FIELD_TABLE,
            ['id', 'version'],
            ['data_type_string' => self::FIELD_TYPE_IDENTIFIER] + $containsOldValue,
            ['id' => 1, 'version' => 1]
        );

        $changed = 0;
        foreach (array_chunk($keys, self::PORTION) as $portion) {
            $updates = [];
            foreach ($this->findTexts($portion) as $row) {
                $updates[] = [
                    // A field that was saved in the meantime keeps what was saved
                    ['id' => $row['id'], 'version' => $row['version'], 'data_text' => $row['data_text']],
                    ['data_text' => $this->replace((string)$row['data_text'], $values)],
                ];
            }
            if ($updates !== []) {
                $changed += $this->storage->updateEach(Gateway::CONTENT_FIELD_TABLE, $updates);
            }
        }

        return $changed;
    }

    /**
     * @param array<int, array<string, mixed>> $keys
     *
     * @return array<int, array<string, mixed>>
     */
    private function findTexts(array $keys): array
    {
        return $this->storage->findColumns(
            Gateway::CONTENT_FIELD_TABLE,
            ['id', 'version', 'data_text'],
            ['or' => $keys]
        );
    }

    /**
     * One after the other, as REPLACE() in SQL does.
     *
     * @param array<string, string> $values
     */
    private function replace(
        string $text,
        array $values
    ): string {
        return str_replace(array_map('strval', array_keys($values)), array_values($values), $text);
    }
}
