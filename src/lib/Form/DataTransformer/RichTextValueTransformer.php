<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\FieldTypeRichText\Form\DataTransformer;

use DOMXPath;
use Ibexa\Contracts\Core\Repository\FieldType;
use Ibexa\Contracts\FieldTypeRichText\RichText\Converter;
use Ibexa\FieldTypeRichText\FieldType\RichText\Value;
use Symfony\Component\Form\DataTransformerInterface;
use Symfony\Component\Form\Exception\TransformationFailedException;

/**
 * DataTransformer for RichText\Value.
 */
class RichTextValueTransformer implements DataTransformerInterface
{
    /** @var FieldType */
    private $fieldType;

    /**
     * @var Converter Converter
     */
    protected $docbookToXhtml5EditConverter;

    private string $fieldName;

    private ?Value $unreadableValue = null;

    public function __construct(
        FieldType $fieldType,
        Converter $docbookToXhtml5EditConverter,
        string $fieldName = ''
    ) {
        $this->fieldName = $fieldName;
        $this->fieldType = $fieldType;
        $this->docbookToXhtml5EditConverter = $docbookToXhtml5EditConverter;
    }

    /**
     * @param mixed $value
     *
     * @return string
     */
    public function transform($value)
    {
        $this->unreadableValue = null;
        if (!$value instanceof Value) {
            return '';
        }

        if ($value->getUnreadableText() !== null) {
            $this->unreadableValue = $value;
        }

        return $this->docbookToXhtml5EditConverter->convert($value->xml)->saveXML();
    }

    /**
     * @param mixed $value
     *
     * @return Value|null
     */
    public function reverseTransform($value)
    {
        $newValue = empty($value)
            ? $this->fieldType->getEmptyValue()
            : $this->fieldType->fromHash(['xml' => $value]);

        if ($this->unreadableValue === null) {
            return $newValue;
        }

        // The form showed an empty text. If it is still empty, nobody has changed the field.
        if ($this->isBlank($newValue)) {
            return $this->unreadableValue;
        }

        $exception = new TransformationFailedException('The stored text of the field cannot be read');
        $exception->setInvalidMessage(
            'The stored text of the field "{{ field }}" cannot be read. It was kept and not replaced.'
            . ' Leave the field empty to save the other fields,'
            . ' or create a new draft from an earlier version in which the text is readable.',
            ['{{ field }}' => $this->fieldName]
        );

        throw $exception;
    }

    private function isBlank(Value $value): bool
    {
        $xpath = new DOMXPath($value->xml);

        return $xpath->evaluate('count(//*[not(local-name() = "section" or local-name() = "para")])') === 0.0
            && preg_match('/^[\s\x{A0}\x{200B}]*$/u', $value->xml->documentElement === null ? '' : $value->xml->documentElement->textContent) === 1;
    }
}

class_alias(RichTextValueTransformer::class, 'EzSystems\EzPlatformRichText\Form\DataTransformer\RichTextValueTransformer');
