<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\FieldTypeRichText\FieldType\RichText\RichTextStorage\Gateway;

use Ibexa\Core\FieldType\Url\UrlStorage\Gateway as UrlGateway;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\FieldTypeRichText\FieldType\RichText\RichTextStorage\Gateway;

/**
 * @internal
 */
final class MongoDbStorage extends Gateway
{
    public function __construct(
        UrlGateway $urlGateway,
        private readonly Storage $storage
    ) {
        parent::__construct($urlGateway);
    }

    public function getContentIds(array $remoteIds): array
    {
        if ($remoteIds === []) {
            return [];
        }

        return array_column(
            $this->storage->findColumns(
                ContentGateway::CONTENT_ITEM_TABLE,
                ['id', 'remote_id'],
                ['remote_id' => ['in' => array_values($remoteIds)]]
            ),
            'id',
            'remote_id'
        );
    }
}
