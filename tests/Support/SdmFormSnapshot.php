<?php

namespace Tests\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

final class SdmFormSnapshot
{
    public static function capture(string $html, string $url, ?string $action = null): array
    {
        $document = new DOMDocument;
        @$document->loadHTML(preg_replace('/\s@([a-z][\w.:-]*)=/i', ' x-on:$1=', $html));
        $xpath = new DOMXPath($document);
        $form = null;
        foreach ($xpath->query('//form') as $candidate) {
            if ($candidate->getAttribute('action') !== $url) {
                continue;
            }
            if ($action !== null && $xpath->query('.//*[@name="action" and @value="'.$action.'"]', $candidate)->length === 0) {
                continue;
            }
            $form = $candidate;
            break;
        }
        if (! $form instanceof DOMElement) {
            throw new RuntimeException('No rendered SDM form for '.$url.' / '.$action);
        }

        $fields = [];
        $id = $form->getAttribute('id');
        foreach ($xpath->query('//input | //select | //textarea') as $field) {
            $owner = $xpath->query('ancestor::form[1]', $field)->item(0);
            if ($field->hasAttribute('form') ? $id === '' || $field->getAttribute('form') !== $id : $owner !== $form) {
                continue;
            }
            if ($xpath->query('ancestor::template', $field)->length > 0
                && ! ($action === 'request_cancellation' && $field->getAttribute('id') === 'sdm-cancellation-remarks')) {
                continue;
            }
            $data = self::attributes($field);
            $data['fieldsetDisabled'] = [];
            foreach ($xpath->query('ancestor::fieldset[@disabled or @*[name()=":disabled"]]', $field) as $fieldset) {
                $data['fieldsetDisabled'][] = self::attributes($fieldset);
            }
            $data['type'] = match ($field->tagName) {
                'textarea' => 'textarea', 'select' => 'select-one', default => $field->getAttribute('type') ?: 'text',
            };
            $data['value'] = $field->tagName === 'textarea' ? $field->textContent : $field->getAttribute('value');
            if ($field->tagName === 'select') {
                $data['dynamicOptions'] = $xpath->query('.//template', $field)->length > 0;
                $data['options'] = [];
                foreach ($xpath->query('.//option', $field) as $option) {
                    $data['options'][] = ['value' => $option->getAttribute('value'), 'disabled' => $option->hasAttribute('disabled')];
                    if ($option->hasAttribute('selected')) {
                        $data['value'] = $option->getAttribute('value');
                    }
                }
            }
            $autocomplete = $xpath->query('ancestor::*[@data-employee-autocomplete][1]', $field)->item(0);
            if ($autocomplete instanceof DOMElement) {
                $data['candidates'] = json_decode($autocomplete->getAttribute('data-candidates'), true);
            }
            $fields[] = $data;
        }
        $section = $xpath->query('ancestor::*[@data-assessment-clauses][1]', $form)->item(0);
        $selection = $xpath->query('ancestor::*[@data-actions or @data-destinations][1]', $form)->item(0);

        return [
            'attributes' => self::attributes($form),
            'fields' => $fields,
            'assessment' => $section instanceof DOMElement ? self::attributes($section) : null,
            'selection' => $selection instanceof DOMElement ? self::attributes($selection) : null,
            'deficiencyCheckbox' => ($prototype = $xpath->query('.//input[@name="deficiencies[]"]', $form)->item(0)) instanceof DOMElement ? self::attributes($prototype) : null,
        ];
    }

    private static function attributes(DOMElement $element): array
    {
        $attributes = [];
        foreach ($element->attributes as $attribute) {
            $attributes[$attribute->name] = $attribute->value;
        }

        return $attributes;
    }
}
