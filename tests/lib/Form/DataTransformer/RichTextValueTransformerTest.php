<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\FieldTypeRichText\Form\DataTransformer;

use DOMDocument;
use Ibexa\Contracts\Core\Repository\FieldType;
use Ibexa\Contracts\FieldTypeRichText\RichText\Converter;
use Ibexa\FieldTypeRichText\FieldType\RichText\Value;
use Ibexa\FieldTypeRichText\Form\DataTransformer\RichTextValueTransformer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Exception\TransformationFailedException;

#[CoversClass(RichTextValueTransformer::class)]
final class RichTextValueTransformerTest extends TestCase
{
    private RichTextValueTransformer $transformer;

    protected function setUp(): void
    {
        $fieldType = self::createStub(FieldType::class);
        $fieldType->method('getEmptyValue')->willReturn(new Value());
        $fieldType->method('fromHash')->willReturnCallback(
            static fn (array $hash): Value => new Value(self::createDocument($hash['xml']))
        );
        $converter = self::createStub(Converter::class);
        $converter->method('convert')->willReturnArgument(0);

        $this->transformer = new RichTextValueTransformer($fieldType, $converter, 'Body');
    }

    #[DataProvider('provideBlankTexts')]
    public function testUntouchedFieldKeepsTheUnreadableText(string $submitted): void
    {
        $value = Value::fromUnreadableText('<section>broken');
        $this->transformer->transform($value);

        self::assertSame($value, $this->transformer->reverseTransform($submitted));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideBlankTexts(): iterable
    {
        yield 'nothing' => [''];
        yield 'empty document' => [Value::EMPTY_VALUE];
        yield 'empty paragraph' => ['<section><para/></section>'];
        yield 'paragraph with a space' => ["<section><para>\u{A0}</para></section>"];
    }

    #[DataProvider('provideNewContents')]
    public function testChangedFieldIsRefusedByName(string $submitted): void
    {
        $this->transformer->transform(Value::fromUnreadableText('<section>broken'));

        try {
            $this->transformer->reverseTransform($submitted);
            self::fail('The unreadable text was replaced');
        } catch (TransformationFailedException $e) {
            self::assertStringContainsString('{{ field }}', (string)$e->getInvalidMessage());
            self::assertSame(['{{ field }}' => 'Body'], $e->getInvalidMessageParameters());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideNewContents(): iterable
    {
        yield 'text' => ['<section><para>new</para></section>'];
        yield 'element without text' => ['<section><ezembed/></section>'];
    }

    public function testReadableTextIsReplaced(): void
    {
        $this->transformer->transform(new Value(self::createDocument('<section><para>old</para></section>')));

        $value = $this->transformer->reverseTransform('<section><para>new</para></section>');

        self::assertInstanceOf(Value::class, $value);
        self::assertStringContainsString('<para>new</para>', (string)$value);
    }

    private static function createDocument(string $xml): DOMDocument
    {
        $document = new DOMDocument();
        $document->loadXML($xml);

        return $document;
    }
}
