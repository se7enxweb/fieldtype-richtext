<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\FieldTypeRichText\RichText\Converter;

use DOMDocument;
use Ibexa\FieldTypeRichText\RichText\Converter\ProgramListing;
use PHPUnit\Framework\TestCase;

final class ProgramListingTest extends TestCase
{
    public function testDocumentWithoutAnElementStaysAsItIs(): void
    {
        $document = new DOMDocument();

        self::assertSame($document, (new ProgramListing())->convert($document));
        self::assertNull($document->documentElement);
    }

    public function testEndOfCdataIsSplit(): void
    {
        $document = new DOMDocument();
        $document->loadXML('<section xmlns="http://ibexa.co/namespaces/ezpublish5/xhtml5/edit"><pre>a]]&gt;b</pre></section>');

        $converted = (new ProgramListing())->convert($document);

        self::assertSame('a]]]]><![CDATA[>b', $converted->textContent);
    }
}
