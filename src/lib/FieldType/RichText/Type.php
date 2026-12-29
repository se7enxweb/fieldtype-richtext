<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\FieldTypeRichText\FieldType\RichText;

use DOMDocument;
use Ibexa\Contracts\Core\FieldType\Value as SPIValue;
use Ibexa\Contracts\Core\Persistence\Content\FieldValue;
use Ibexa\Contracts\Core\Repository\Exceptions\InvalidArgumentException;
use Ibexa\Contracts\Core\Repository\Values\ContentType\FieldDefinition;
use Ibexa\Contracts\FieldTypeRichText\RichText\DOMDocumentLoaderInterface;
use Ibexa\Contracts\FieldTypeRichText\RichText\InputHandlerInterface;
use Ibexa\Contracts\FieldTypeRichText\RichText\TextExtractorInterface;
use Ibexa\Core\Base\Exceptions\InvalidArgumentType;
use Ibexa\Core\FieldType\FieldType;
use Ibexa\Core\FieldType\ValidationError;
use Ibexa\Core\FieldType\Value as BaseValue;
use Ibexa\FieldTypeRichText\RichText\DOMDocumentLoader;
use JMS\TranslationBundle\Model\Message;
use JMS\TranslationBundle\Translation\TranslationContainerInterface;
use RuntimeException;

/**
 * RichText field type.
 */
class Type extends FieldType implements TranslationContainerInterface
{
    /**
     * @var InputHandlerInterface
     */
    private $inputHandler;

    private TextExtractorInterface $textExtractor;

    private DOMDocumentLoaderInterface $domDocumentLoader;

    public function __construct(
        InputHandlerInterface $inputHandler,
        TextExtractorInterface $textExtractor,
        ?DOMDocumentLoaderInterface $domDocumentLoader = null
    ) {
        $this->inputHandler = $inputHandler;
        $this->textExtractor = $textExtractor;
        $this->domDocumentLoader = $domDocumentLoader ?? new DOMDocumentLoader();
    }

    /**
     * Returns the field type identifier for this field type.
     *
     * @return string
     */
    public function getFieldTypeIdentifier()
    {
        return 'ezrichtext';
    }

    /**
     * Returns the name of the given field value.
     *
     * It will be used to generate content name and url alias if current field is designated
     * to be used in the content name/urlAlias pattern.
     *
     * @param SPIValue $value
     * @param FieldDefinition $fieldDefinition
     * @param string $languageCode
     *
     * @return string
     */
    public function getName(
        SPIValue $value,
        FieldDefinition $fieldDefinition,
        string $languageCode
    ): string {
        $result = null;
        if ($value->xml->documentElement === null) {
            return '';
        }

        if ($section = $value->xml->documentElement->firstChild) {
            $textDom = $section->firstChild;

            if ($textDom && $textDom->hasChildNodes()) {
                $result = $textDom->firstChild->textContent;
            } elseif ($textDom) {
                $result = $textDom->textContent;
            }
        }

        if ($result === null) {
            $result = $value->xml->documentElement->textContent;
        }

        return trim(preg_replace(['/\n/', '/\s\s+/'], ' ', $result));
    }

    /**
     * Returns the fallback default value of field type when no such default
     * value is provided in the field definition in content types.
     *
     * @return Value
     */
    public function getEmptyValue()
    {
        return new Value();
    }

    /**
     * Returns if the given $value is considered empty by the field type.
     *
     * @param Value $value
     *
     * @return bool
     */
    public function isEmptyValue(SPIValue $value)
    {
        if ($value->xml === null) {
            return true;
        }

        // A text that cannot be read is not empty: a required field can be saved with it. A document without an element
        // is not empty either: validate() refuses it, so it cannot replace a text.
        return $value->getUnreadableText() === null
            && $value->xml->documentElement !== null
            && !$value->xml->documentElement->hasChildNodes();
    }

    /**
     * Inspects given $inputValue and potentially converts it into a dedicated value object.
     *
     * @param Value|DOMDocument|string $inputValue
     *
     * @return Value the potentially converted and structurally plausible value
     */
    protected function createValueFromInput($inputValue)
    {
        if (is_string($inputValue)) {
            $inputValue = $this->inputHandler->fromString($inputValue);
        }

        if ($inputValue instanceof DOMDocument) {
            $inputValue = new Value($this->inputHandler->fromDocument($inputValue));
        }

        return $inputValue;
    }

    /**
     * Throws an exception if value structure is not of expected format.
     *
     * @throws InvalidArgumentException if the value does not match the expected structure
     *
     * @param Value $value
     */
    protected function checkValueStructure(BaseValue $value)
    {
        if (!$value->xml instanceof DOMDocument) {
            throw new InvalidArgumentType(
                '$value->xml',
                'DOMDocument',
                $value
            );
        }
    }

    /**
     * Validates a field based on the validators in the field definition.
     *
     * This is a base implementation, returning an empty array() that indicates
     * that no validation errors occurred. Overwrite in derived types, if
     * validation is supported.
     *
     * @throws InvalidArgumentException
     *
     * @param FieldDefinition $fieldDefinition The field definition of the field
     * @param Value $value The field value for which an action is performed
     *
     * @return \Ibexa\Contracts\Core\FieldType\ValidationError[]
     */
    public function validate(
        FieldDefinition $fieldDefinition,
        SPIValue $value
    ) {
        if ($value->getUnreadableText() !== null) {
            // The stored text is carried over unchanged
            return [];
        }

        if ($value->xml->documentElement === null) {
            return [
                new ValidationError(
                    'The new text of the field "%field%" is no valid XML. The stored text was kept.',
                    null,
                    ['%field%' => $fieldDefinition->getName() ?? $fieldDefinition->getIdentifier()],
                    'xml'
                ),
            ];
        }

        return array_map(static function ($error) {
            return new ValidationError(
                /** @Ignore */
                "Validation of XML content failed:\n" . $error,
                null,
                [],
                'xml'
            );
        }, $this->inputHandler->validate($value->xml));
    }

    /**
     * Returns information for FieldValue->$sortKey relevant to the field type.
     *
     * @see \Ibexa\Core\FieldType
     *
     * @param Value $value
     *
     * @return string|null
     */
    protected function getSortInfo(BaseValue $value)
    {
        return $this->textExtractor->extractText($value->xml);
    }

    /**
     * Converts an $hash to the Value defined by the field type.
     * $hash accepts the following keys:
     *  - xml (XML string which complies internal format).
     *
     * @param mixed $hash
     *
     * @return Value $value
     */
    public function fromHash($hash)
    {
        if (!isset($hash['xml'])) {
            throw new RuntimeException("'xml' index is missing in hash.");
        }

        return $this->acceptValue($hash['xml']);
    }

    /**
     * Converts a $Value to a hash.
     *
     * A text that cannot be read is given in a form that fits into XML and JSON, and that fromHash() refuses.
     *
     * @param Value $value
     *
     * @return mixed
     */
    public function toHash(SPIValue $value)
    {
        $unreadableText = $value->getUnreadableText();

        return ['xml' => $unreadableText === null ? (string)$value : $this->escapeUnreadableText($unreadableText)];
    }

    /**
     * Writes what XML does not allow as character references. XML does not allow these references either, so nobody can
     * save the text by sending it back.
     */
    private function escapeUnreadableText(string $text): string
    {
        if (preg_match('//u', $text) !== 1) {
            // Bytes that are not UTF-8 become DC80 to DCFF, which are no characters
            $text = (string)preg_replace_callback(
                '/[\x00-\x7F]++|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}'
                . '|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}'
                . '|\xF4[\x80-\x8F][\x80-\xBF]{2}|([\x80-\xFF])/',
                static fn (array $match): string => isset($match[1]) ? sprintf('&#xDC%02X;', ord($match[1])) : $match[0],
                $text
            );
        }

        $text = (string)preg_replace_callback(
            '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u',
            static fn (array $match): string => sprintf('&#x%X;', mb_ord($match[0], 'UTF-8')),
            $text
        );

        // In a CDATA section or a comment a reference is plain text
        return $this->domDocumentLoader->loadXML($text)->documentElement === null ? $text : $text . '&#x0;';
    }

    /**
     * Creates a new Value object from persistence data.
     * $fieldValue->data is supposed to be a string.
     *
     * @param FieldValue $fieldValue
     *
     * @return Value
     */
    public function fromPersistenceValue(FieldValue $fieldValue)
    {
        if (!is_string($fieldValue->data) || $fieldValue->data === '') {
            return new Value();
        }

        $document = $this->domDocumentLoader->loadXML($fieldValue->data);
        if ($document->documentElement !== null) {
            return new Value($document);
        }

        // Earlier versions stored an XML declaration without a document, it holds no text
        return preg_match('~^\s*(<\?xml[^>]*\?>)?\s*$~D', $fieldValue->data) === 1
            ? new Value()
            : Value::fromUnreadableText($fieldValue->data);
    }

    /**
     * @param Value $value
     *
     * @return FieldValue
     */
    public function toPersistenceValue(SPIValue $value)
    {
        return new FieldValue(
            [
                'data' => $value->getUnreadableText() ?? $value->xml->saveXML(),
                'externalData' => null,
                'sortKey' => $this->getSortInfo($value),
            ]
        );
    }

    /**
     * Returns whether the field type is searchable.
     *
     * @return bool
     */
    public function isSearchable()
    {
        return true;
    }

    /**
     * Returns relation data extracted from value.
     *
     * Not intended for \Ibexa\Contracts\Core\Repository\Values\Content\Relation::COMMON type relations,
     * there is a service API for handling those.
     *
     * @param SPIValue $value
     *
     * @return array hash with relation type as key and array of destination content ids as value.
     *
     * Example:
     * <code>
     *  array(
     *      \Ibexa\Contracts\Core\Repository\Values\Content\Relation::LINK => array(
     *          "contentIds" => array( 12, 13, 14 ),
     *          "locationIds" => array( 24 )
     *      ),
     *      \Ibexa\Contracts\Core\Repository\Values\Content\Relation::EMBED => array(
     *          "contentIds" => array( 12 ),
     *          "locationIds" => array( 24, 45 )
     *      ),
     *      \Ibexa\Contracts\Core\Repository\Values\Content\Relation::FIELD => array( 12 )
     *  )
     * </code>
     */
    public function getRelations(SPIValue $value)
    {
        $relations = [];

        /** @var Value $value */
        if ($value->xml instanceof DOMDocument) {
            $relations = $this->inputHandler->getRelations($value->xml);
        }

        return $relations;
    }

    public static function getTranslationMessages(): array
    {
        return [
            (new Message('ezrichtext.name', 'ibexa_fieldtypes'))->setDesc('Rich text'),
        ];
    }
}

class_alias(Type::class, 'EzSystems\EzPlatformRichText\eZ\FieldType\RichText\Type');
