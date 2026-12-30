<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\FieldTypeRichText;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Ibexa\Contracts\Core\Repository\Exceptions\ContentFieldValidationException;
use Ibexa\Contracts\Core\Repository\Exceptions\InvalidArgumentException;
use Ibexa\Contracts\Core\Repository\FieldType;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\Field;
use Ibexa\Contracts\Core\Test\IbexaKernelTestCase;
use Ibexa\Contracts\FieldTypeRichText\RichText\Converter;
use Ibexa\Contracts\Rest\Output\Generator;
use Ibexa\Core\Persistence\Legacy\MongoDb\ConnectionProvider;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\FieldTypeRichText\FieldType\RichText\Value;
use Ibexa\FieldTypeRichText\Form\Type\RichTextFieldType;
use Ibexa\Rest\Output\FieldTypeSerializer;
use Ibexa\Rest\Output\Generator\Json;
use Ibexa\Rest\Output\Generator\Xml;
use Ibexa\Tests\Integration\Core\StoredRows;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;

/**
 * A stored text that is no valid XML is shown as an empty field. It is the only copy of what somebody wrote, so nothing
 * but a new text may replace it.
 */
final class UnreadableFieldTest extends IbexaKernelTestCase
{
    private const string LANGUAGE = 'eng-US';
    private const string OTHER_LANGUAGE = 'eng-GB';
    private const string READABLE = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<section xmlns="http://docbook.org/ns/docbook" version="5.0-variant ezpublish-1.0"><para>readable</para></section>';

    protected function setUp(): void
    {
        self::setAdministratorUser();
    }

    #[DataProvider('provideUnreadableTexts')]
    public function testContentIsShown(string $text): void
    {
        $content = $this->createContentWithUnreadableText($text);

        $field = $content->getField('contents');
        self::assertNotNull($field);
        $fieldType = self::getServiceByClassName(Repository::class)
            ->getFieldTypeService()
            ->getFieldType('ibexa_richtext');
        self::assertStringNotContainsString('first', (string)$field->getValue());

        // An import refuses the text, it does not store an empty one
        $hash = $fieldType->toHash($field->getValue());
        self::assertStringContainsString('first', $hash['xml']);
        $this->assertRefused($fieldType, $hash);
    }

    #[DataProvider('provideUnreadableTexts')]
    public function testDraftKeepsTheText(string $text): void
    {
        $content = $this->createContentWithUnreadableText($text);

        $draft = self::getContentService()->createContentDraft($content->contentInfo);

        self::assertSame($text, $this->getStoredText($content->id, $draft->getVersionInfo()->versionNo));
        self::assertSame($text, $this->getStoredText($content->id, 1));
    }

    #[DataProvider('provideUnreadableTexts')]
    public function testChangeOfAnotherFieldKeepsTheText(string $text): void
    {
        $content = $this->createContentWithUnreadableText($text);

        $published = $this->publishChange($content, ['title' => 'New title'], self::LANGUAGE);

        self::assertSame('New title', (string)$published->getFieldValue('title'));
        self::assertSame($text, $this->getStoredText($content->id, 2));
        self::assertSame($text, $this->getStoredText($content->id, 1));
    }

    #[DataProvider('provideUnreadableTexts')]
    public function testCopyKeepsTheText(string $text): void
    {
        $content = $this->createContentWithUnreadableText($text);

        $copy = self::getContentService()->copyContent(
            $content->contentInfo,
            self::getLocationService()->newLocationCreateStruct(2)
        );

        self::assertSame($text, $this->getStoredText($copy->id, 1));
    }

    #[DataProvider('provideUnreadableTexts')]
    public function testNewTranslationKeepsTheText(string $text): void
    {
        $content = $this->createContentWithUnreadableText($text);

        $published = $this->publishChange($content, ['title' => 'Translated'], self::OTHER_LANGUAGE);

        self::assertSame('Translated', (string)$published->getFieldValue('title', self::OTHER_LANGUAGE));
        self::assertSame($text, $this->getStoredText($content->id, 2));
    }

    #[DataProvider('provideUnreadableTexts')]
    public function testUntouchedValueKeepsTheText(string $text): void
    {
        // The edit form sends every field of the item back, a required one too
        $content = $this->createContentWithUnreadableText($text, true);

        $this->publishChange(
            $content,
            ['title' => 'New title', 'contents' => $content->getFieldValue('contents')],
            self::LANGUAGE
        );

        self::assertSame($text, $this->getStoredText($content->id, 2));
    }

    /**
     * One damaged field must not make the answer for a list of items unreadable.
     *
     * @param class-string<Generator> $generatorClass
     */
    #[DataProvider('provideRestFormats')]
    public function testRestAnswerStaysReadable(
        string $generatorClass,
        string $text
    ): void {
        // MySQL and PostgreSQL store no wrong encoding, SQLite does
        $damaged = new Field([
            'value' => Value::fromUnreadableText($text),
            'fieldTypeIdentifier' => 'ibexa_richtext',
        ]);
        $readable = new Field([
            'value' => new Value($this->createDocument(self::READABLE)),
            'fieldTypeIdentifier' => 'ibexa_richtext',
        ]);
        $serializer = self::getServiceByClassName(FieldTypeSerializer::class);
        $generator = self::getServiceByClassName($generatorClass);

        $generator->reset();
        $generator->startDocument('test');
        $generator->startObjectElement('Items');
        $generator->startList('Item');
        foreach ([$readable, $damaged, $readable] as $field) {
            $generator->startObjectElement('Item');
            $serializer->serializeContentFieldValue($generator, $field);
            $generator->endObjectElement('Item');
        }
        $generator->endList('Item');
        $generator->endObjectElement('Items');
        $answer = $generator->endDocument('test');

        if ($generatorClass === Json::class) {
            $items = json_decode($answer, true, 512, JSON_THROW_ON_ERROR)['Items']['Item'];
            $texts = array_map(static fn (array $item): string => $item['fieldValue']['xml'], $items);
        } else {
            $xpath = new DOMXPath($this->createDocument($answer));
            $texts = [];
            foreach ($xpath->query('//Item/fieldValue/value[@key="xml"]') ?: [] as $node) {
                self::assertInstanceOf(DOMElement::class, $node);
                $texts[] = $node->textContent;
            }
        }

        self::assertCount(3, $texts);
        self::assertStringContainsString('readable', $texts[0]);
        self::assertStringContainsString('first', $texts[1]);
        self::assertStringContainsString('readable', $texts[2]);
        $this->assertRefused(
            self::getServiceByClassName(Repository::class)->getFieldTypeService()->getFieldType('ibexa_richtext'),
            ['xml' => $texts[1]]
        );
    }

    /**
     * @return iterable<string, array{class-string<Generator>, string}>
     */
    public static function provideRestFormats(): iterable
    {
        foreach (['XML' => Xml::class, 'JSON' => Json::class] as $format => $generatorClass) {
            yield "$format, control character" => [$generatorClass, "<section><para>first \x0B</para></section>"];
            yield "$format, wrong encoding" => [$generatorClass, "<section><para>first caf\xE9</para></section>"];
            yield "$format, control character in CDATA" => [
                $generatorClass,
                "<section><para><![CDATA[first \x0B]]></para></section>",
            ];
        }
    }

    public function testDocumentWithoutAnElementIsRefusedByName(): void
    {
        $content = $this->createContentWithUnreadableText(self::READABLE);

        try {
            $this->publishChange($content, ['contents' => new Value(new DOMDocument())], self::LANGUAGE);
            self::fail('The text was replaced');
        } catch (ContentFieldValidationException $e) {
            self::assertStringContainsString('"contents"', $this->getFirstErrorMessage($e));
        }
        self::assertXmlStringEqualsXmlString(self::READABLE, $this->getStoredText($content->id, 2));
    }

    #[DataProvider('provideUnreadableTexts')]
    public function testStringThroughTheApiIsRefused(string $text): void
    {
        $content = $this->createContentWithUnreadableText(self::READABLE);

        try {
            $this->publishChange($content, ['contents' => $text], self::LANGUAGE);
            self::fail('The text was stored');
        } catch (InvalidArgumentException) {
            self::assertXmlStringEqualsXmlString(self::READABLE, $this->getStoredText($content->id, 2));
        }
    }

    #[DataProvider('provideInvalidHtml')]
    public function testInvalidHtmlDoesNotReplaceTheText(string $html): void
    {
        $content = $this->createContentWithUnreadableText(self::READABLE);

        // As the HTML input of GraphQL does it
        $document = new DOMDocument();
        $useInternalErrors = libxml_use_internal_errors(true);
        $document->loadXML('<section xmlns="http://ibexa.co/namespaces/ezpublish5/xhtml5/edit">' . $html . '</section>');
        libxml_clear_errors();
        libxml_use_internal_errors($useInternalErrors);

        try {
            $converter = self::getServiceByClassName(Converter::class, 'ibexa.richtext.converter.input.xhtml5');
            $this->publishChange($content, ['contents' => new Value($converter->convert($document))], self::LANGUAGE);
            self::fail('The text was replaced');
        } catch (ContentFieldValidationException $e) {
            self::assertStringContainsString('"contents"', $this->getFirstErrorMessage($e));
        }
        self::assertStringContainsString(
            'readable',
            (string)self::getContentService()->loadContent($content->id)->getFieldValue('contents')
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideInvalidHtml(): iterable
    {
        yield 'entity' => ['<p>new&nbsp;text</p>'];
        yield 'open element' => ['<p>new<br>text</p>'];
    }

    public function testEditFormKeepsAnUntouchedText(): void
    {
        $content = $this->createContentWithUnreadableText('<section>first');
        $value = $content->getFieldValue('contents');

        $form = $this->createForm($value);
        self::assertStringNotContainsString('first', (string)$form->getViewData());
        $form->submit($form->getViewData());

        self::assertTrue($form->isSynchronized());
        self::assertSame($value, $form->getData());
    }

    public function testEditFormRefusesANewText(): void
    {
        $content = $this->createContentWithUnreadableText('<section>first');

        $form = $this->createForm($content->getFieldValue('contents'));
        $form->submit('<section xmlns="http://ibexa.co/namespaces/ezpublish5/xhtml5/edit"><p>new</p></section>');

        self::assertFalse($form->isSynchronized());
        self::assertStringContainsString('"Body"', (string)$form->getErrors());
    }

    #[DataProvider('provideUnreadableTexts')]
    public function testTrashAndRestoreKeepTheText(string $text): void
    {
        $content = $this->createContentWithUnreadableText($text);
        $trashService = self::getTrashService();
        $location = self::getLocationService()->loadLocation((int)$content->contentInfo->mainLocationId);

        $trashItem = $trashService->trash($location);
        self::assertNotNull($trashItem);
        $trashService->recover($trashItem);

        self::assertSame($text, $this->getStoredText($content->id, 1));
    }

    #[DataProvider('provideUnreadableTexts')]
    public function testNewTextReplacesTheUnreadableOne(string $text): void
    {
        $content = $this->createContentWithUnreadableText($text);

        $this->publishChange($content, ['contents' => self::READABLE], self::LANGUAGE);

        self::assertStringContainsString('<para>readable</para>', $this->getStoredText($content->id, 2));
        self::assertSame($text, $this->getStoredText($content->id, 1));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideUnreadableTexts(): iterable
    {
        $document = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<section xmlns="http://docbook.org/ns/docbook" version="5.0-variant ezpublish-1.0"><para>first %s</para></section>';

        yield 'element that is not closed' => [sprintf($document, '<emphasis>second')];
        yield 'control character' => [sprintf($document, "\x0Bsecond")];
        yield 'entity of HTML' => [sprintf($document, '&nbsp;second')];
        yield 'ampersand' => [sprintf($document, '& second')];
        yield 'text cut off' => [substr(sprintf($document, 'second'), 0, -20)];
        yield 'plain text' => ['first second'];
    }

    private function createContentWithUnreadableText(
        string $text,
        bool $isRequired = false
    ): Content {
        $contentTypeService = self::getContentTypeService();
        $typeStruct = $contentTypeService->newContentTypeCreateStruct('unreadable_text');
        $typeStruct->mainLanguageCode = self::LANGUAGE;
        $typeStruct->names = [self::LANGUAGE => 'Unreadable text'];
        $typeStruct->nameSchema = '<title>';
        foreach (['title' => 'ibexa_string', 'contents' => 'ibexa_richtext'] as $identifier => $type) {
            $field = $contentTypeService->newFieldDefinitionCreateStruct($identifier, $type);
            $field->names = [self::LANGUAGE => $identifier];
            $field->position = $identifier === 'title' ? 1 : 2;
            $field->isTranslatable = true;
            $field->isRequired = $isRequired;
            $typeStruct->addFieldDefinition($field);
        }
        $typeDraft = $contentTypeService->createContentType(
            $typeStruct,
            [$contentTypeService->loadContentTypeGroupByIdentifier('Content')]
        );
        $contentTypeService->publishContentTypeDraft($typeDraft);

        $contentService = self::getContentService();
        $struct = $contentService->newContentCreateStruct(
            $contentTypeService->loadContentTypeByIdentifier('unreadable_text'),
            self::LANGUAGE
        );
        $struct->setField('title', 'Title');
        $struct->setField('contents', self::READABLE);
        $draft = $contentService->createContent(
            $struct,
            [self::getLocationService()->newLocationCreateStruct(2)]
        );
        $content = $contentService->publishVersion($draft->getVersionInfo());

        $changedRows = $this->getStoredRows()->update(
            'ibexa_content_field',
            ['contentobject_id' => $content->id, 'data_type_string' => 'ibexa_richtext'],
            ['data_text' => $text]
        );
        self::assertSame(1, $changedRows);
        self::getServiceByClassName(
            TagAwareAdapterInterface::class,
            'ibexa.cache_pool'
        )->clear();

        return $contentService->loadContent($content->id);
    }

    /**
     * @param array<string, mixed> $hash
     */
    private function assertRefused(
        FieldType $fieldType,
        array $hash
    ): void {
        try {
            $fieldType->fromHash($hash);
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);

            return;
        }
        self::fail('The text was accepted');
    }

    private function createDocument(string $xml): DOMDocument
    {
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($xml));

        return $document;
    }

    /**
     * @return FormInterface<mixed>
     */
    private function createForm(mixed $value): FormInterface
    {
        // The edit form of the content sets the value after the field was created
        $form = self::getServiceByClassName(FormFactoryInterface::class, 'form.factory')
            ->create(RichTextFieldType::class, null, ['label' => 'Body']);
        $form->setData($value);

        return $form;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function publishChange(
        Content $content,
        array $fields,
        string $language
    ): Content {
        $contentService = self::getContentService();
        $draft = $contentService->createContentDraft($content->contentInfo);
        $struct = $contentService->newContentUpdateStruct();
        $struct->initialLanguageCode = $language;
        foreach ($fields as $identifier => $value) {
            $struct->setField($identifier, $value, $language);
        }
        $draft = $contentService->updateContent($draft->getVersionInfo(), $struct);
        $contentService->publishVersion($draft->getVersionInfo());

        return $contentService->loadContent($content->id);
    }

    private function getFirstErrorMessage(ContentFieldValidationException $exception): string
    {
        $errors = array_merge(...array_values($exception->getFieldErrors()))[self::LANGUAGE] ?? [];
        $error = is_array($errors) ? $errors[0] : $errors;

        return (string)$error->getTranslatableMessage();
    }

    private function getStoredText(
        int $contentId,
        int $versionNo
    ): string {
        $rows = $this->getStoredRows()->find('ibexa_content_field', [
            'contentobject_id' => $contentId,
            'version' => $versionNo,
            'language_code' => self::LANGUAGE,
            'data_type_string' => 'ibexa_richtext',
        ]);
        self::assertCount(1, $rows);
        self::assertIsString($rows[0]['data_text']);

        return $rows[0]['data_text'];
    }

    private function getStoredRows(): StoredRows
    {
        $connection = self::getDoctrineConnection();

        return new StoredRows(
            $connection,
            ConnectionProvider::isMongoDb($connection) ? self::getServiceByClassName(Storage::class) : null
        );
    }
}
