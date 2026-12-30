<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\FieldTypeRichText\Repository\SetupFactory;

use Ibexa\Tests\Integration\Core\Persistence\MongoDb\SetupFactory;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Runs the Repository integration tests on MongoDB. DATABASE_URL has to be a mongodb:// address.
 */
final class MongoDbSetupFactory extends SetupFactory
{
    use RichTextSetupFactoryTrait;

    protected function externalBuildContainer(ContainerBuilder $containerBuilder): void
    {
        parent::externalBuildContainer($containerBuilder);

        $this->loadRichTextSettings($containerBuilder);
    }
}
