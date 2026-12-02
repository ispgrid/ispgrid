<?php

namespace App\Support;

use Illuminate\Translation\Translator;

/**
 * In right-to-left languages a value put into a sentence (":old to :new" with plan names such as "25 Mbps") would
 * be reordered with the sentence and read "Mbps 25". Each value is wrapped in Unicode first-strong isolate marks
 * (U+2068 ... U+2069), so it keeps its own direction. Left-to-right languages get the values as they are.
 */
class IsolatingTranslator extends Translator
{
    public static function from(Translator $translator): self
    {
        $isolating = new self($translator->getLoader(), $translator->getLocale());
        $isolating->setFallback($translator->getFallback());

        return $isolating;
    }

    /**
     * @param  string  $line
     * @param  array<array-key, mixed>  $replace
     * @return string
     */
    protected function makeReplacements($line, array $replace)
    {
        if (in_array($this->locale, (array) config('app.rtl_locales'), true)) {
            foreach ($replace as $key => $value) {
                if (is_string($value) || is_int($value) || is_float($value)) {
                    $replace[$key] = "\u{2068}{$value}\u{2069}";
                }
            }
        }

        return parent::makeReplacements($line, $replace);
    }
}
