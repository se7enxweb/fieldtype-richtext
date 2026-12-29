<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\FieldTypeRichText;

use Ibexa\Contracts\Core\Repository\Exceptions\ContentFieldValidationException;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Test\IbexaKernelTestCase;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;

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
    private const string UNREADABLE = '<section xmlns="http://docbook.org/ns/docbook"><para>first <emphasis>second</para></section>';

    protected function setUp(): void
    {
        self::setAdministratorUser();
    }

    public function testContentIsShown(): void
    {
        $content = $this->createContentWithUnreadableText();

        $field = $content->getField('contents');
        self::assertNotNull($field);
        $fieldType = self::getServiceByClassName(Repository::class)
            ->getFieldTypeService()
            ->getFieldType('ibexa_richtext');
        self::assertTrue($fieldType->isEmptyValue($field->getValue()));
        self::assertSame(self::UNREADABLE, $this->getStoredText($content->id, 1));
    }

    public function testDraftKeepsTheText(): void
    {
        $content = $this->createContentWithUnreadableText();

        $draft = self::getContentService()->createContentDraft($content->contentInfo);

        self::assertSame(self::UNREADABLE, $this->getStoredText($content->id, $draft->getVersionInfo()->versionNo));
        self::assertSame(self::UNREADABLE, $this->getStoredText($content->id, 1));
    }

    public function testChangeOfAnotherFieldKeepsTheText(): void
    {
        $content = $this->createContentWithUnreadableText();

        $published = $this->publishChange($content, ['title' => 'New title'], self::LANGUAGE);

        self::assertSame('New title', (string)$published->getFieldValue('title'));
        self::assertSame(self::UNREADABLE, $this->getStoredText($content->id, 2));
        self::assertSame(self::UNREADABLE, $this->getStoredText($content->id, 1));
    }

    public function testCopyKeepsTheText(): void
    {
        $content = $this->createContentWithUnreadableText();

        $copy = self::getContentService()->copyContent(
            $content->contentInfo,
            self::getLocationService()->newLocationCreateStruct(2)
        );

        self::assertSame(self::UNREADABLE, $this->getStoredText($copy->id, 1));
    }

    public function testNewTranslationKeepsTheText(): void
    {
        $content = $this->createContentWithUnreadableText();

        $published = $this->publishChange($content, ['title' => 'Translated'], self::OTHER_LANGUAGE);

        self::assertSame('Translated', (string)$published->getFieldValue('title', self::OTHER_LANGUAGE));
        self::assertSame(self::UNREADABLE, $this->getStoredText($content->id, 2));
    }

    public function testUnreadableValueIsNotSaved(): void
    {
        $content = $this->createContentWithUnreadableText();
        $value = $content->getFieldValue('contents');

        try {
            $this->publishChange($content, ['contents' => $value], self::LANGUAGE);
            self::fail('The empty document was saved. Stored now: ' . $this->getStoredText($content->id, 2));
        } catch (ContentFieldValidationException) {
            self::assertSame(self::UNREADABLE, $this->getStoredText($content->id, 2));
        }
    }

    public function testNewTextReplacesTheUnreadableOne(): void
    {
        $content = $this->createContentWithUnreadableText();

        $this->publishChange($content, ['contents' => self::READABLE], self::LANGUAGE);

        self::assertStringContainsString('<para>readable</para>', $this->getStoredText($content->id, 2));
        self::assertSame(self::UNREADABLE, $this->getStoredText($content->id, 1));
    }

    private function createContentWithUnreadableText(): Content
    {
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
            ['data_text' => self::UNREADABLE],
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
