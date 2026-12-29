<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\FieldTypeRichText;

use Ibexa\Contracts\Core\Repository\Exceptions\InvalidArgumentException;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Test\IbexaKernelTestCase;
use Ibexa\FieldTypeRichText\Form\Type\RichTextFieldType;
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

        // An import refuses the text or stores all of it, never an empty one
        $hash = $fieldType->toHash($field->getValue());
        self::assertSame(['xml' => $text], $hash);

        try {
            $imported = (string)$fieldType->fromHash($hash);
        } catch (InvalidArgumentException) {
            return;
        }
        self::assertStringContainsString('first', $imported);
        self::assertStringContainsString('second', $imported);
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

        $changedRows = self::getDoctrineConnection()->update(
            'ibexa_content_field',
            ['data_text' => $text],
            ['contentobject_id' => $content->id, 'data_type_string' => 'ibexa_richtext']
        );
        self::assertSame(1, (int)$changedRows);
        self::getServiceByClassName(
            TagAwareAdapterInterface::class,
            'ibexa.cache_pool'
        )->clear();

        return $contentService->loadContent($content->id);
    }

    /**
     * @return FormInterface<mixed>
     */
    private function createForm(mixed $value): FormInterface
    {
        return self::getServiceByClassName(FormFactoryInterface::class, 'form.factory')
            ->create(RichTextFieldType::class, $value, ['label' => 'Body']);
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

    private function getStoredText(
        int $contentId,
        int $versionNo
    ): string {
        $text = self::getDoctrineConnection()->fetchOne(
            'SELECT data_text FROM ibexa_content_field WHERE contentobject_id = ? AND version = ?'
            . ' AND language_code = ? AND data_type_string = ?',
            [$contentId, $versionNo, self::LANGUAGE, 'ibexa_richtext']
        );
        self::assertIsString($text);

        return $text;
    }
}
